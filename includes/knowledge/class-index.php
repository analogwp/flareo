<?php
/**
 * The knowledge index (W1): keeps the chunks table in step with the source posts, through Action
 * Scheduler, and decides how a question is answered (whole corpus, hybrid or keyword).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Knowledge;

use P21\Flareo\AI\Anthropic_Provider;
use P21\Flareo\AI\Answerer;
use P21\Flareo\AI\Embeddings;
use P21\Flareo\AI\Prompt;
use P21\Flareo\Schema;
use P21\Flareo\Settings;
use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Indexing never runs inside a visitor's or an admin's request:
 * - A saved, trashed, deleted or (un)published source post queues one `index_post` action (unique per post).
 *   Action Scheduler runs them in batches of 25.
 * - A full rebuild walks the sources 25 posts per action, then drops what it did not see.
 * - After any change, `finalize` (debounced 20 s) refreshes the stats and the exact token count,
 *   and `embed` adds the missing vectors when an embedding provider is set (W3).
 *
 * Posts are read as a logged-out visitor, so members-only content never reaches the index.
 */
final class Index {

	/** Action Scheduler group. */
	public const GROUP = 'p21-flareo';

	/** Actions. */
	public const ACTION_POST     = 'p21_flareo_index_post';
	public const ACTION_REBUILD  = 'p21_flareo_index_rebuild';
	public const ACTION_FINALIZE = 'p21_flareo_index_finalize';

	/** Action: rebuild the FULLTEXT index so deleted rows stop skewing its ranking. */
	public const ACTION_OPTIMIZE = 'p21_flareo_index_optimize';

	/** When the FULLTEXT index was last rebuilt (Unix time). */
	public const OPTIMIZED_OPTION = 'p21_flareo_fulltext_optimized';
	public const ACTION_EMBED     = 'p21_flareo_index_embed';

	/** D36: index one skill (Use Skills on). */
	public const ACTION_SKILL = 'p21_flareo_index_skill';

	/** Posts per rebuild action (W1). */
	public const BATCH = 25;

	/** Chunks per embedding request. */
	public const EMBED_BATCH = 64;

	/** Index stats, written by finalize (autoload no). */
	public const META_OPTION = 'p21_flareo_index';

	/** Rebuild cursor while a rebuild runs (autoload no). */
	public const REBUILD_OPTION = 'p21_flareo_index_rebuild';

	/** Knowledge entries block, cached by knowledge revision (autoload no). */
	public const KB_OPTION = 'p21_flareo_kb_block';

	/**
	 * Largest corpus (rules + knowledge + every doc, in tokens) answered in whole mode (D6). Measured
	 * with Claude Haiku 5.5: docs 27/30, 27/30 and 26/30 at about 40k tokens (36 docs), 27/35 at about
	 * 85k (59 docs): with many docs in one prompt the model cites the wrong doc number. Above it, auto
	 * uses hybrid or keyword retrieval, and the admin cannot force whole mode.
	 */
	public const WHOLE_MAX_TOKENS = 40000;

	/** Full vector scan up to this many chunks; above it, FULLTEXT prefilter → vector rerank (PLAN §6). */
	public const SCAN_CEILING = 3000;

	/** Options of the 0.2 corpus, removed by the upgrade. */
	private const OLD_OPTIONS = array( 'p21_flareo_corpus', 'p21_flareo_corpus_meta' );

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'save_post', array( self::class, 'post_changed' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'post_changed' ), 10, 2 );
		add_action( 'transition_post_status', array( self::class, 'status_changed' ), 10, 3 );
		add_action( self::ACTION_POST, array( self::class, 'run_post' ) );
		add_action( self::ACTION_REBUILD, array( self::class, 'run_rebuild' ) );
		add_action( self::ACTION_FINALIZE, array( self::class, 'finalize' ) );
		add_action( self::ACTION_OPTIMIZE, array( self::class, 'optimize' ) );
		add_action( self::ACTION_EMBED, array( self::class, 'run_embed' ) );
		add_action( self::ACTION_SKILL, array( self::class, 'run_skill' ) );
		// D36: a skill or rule changed (in the admin, over MCP or by the built-in sync).
		add_action( 'save_post_' . Skills::POST_TYPE, array( self::class, 'skill_changed' ) );
		add_action( 'save_post_' . Rules::POST_TYPE, array( self::class, 'rules_changed' ) );
		add_action( 'deleted_post', array( self::class, 'skill_or_rule_deleted' ), 10, 2 );
		add_action( 'p21_flareo_rules_changed', array( self::class, 'rules_changed' ) );
		add_action( 'init', array( self::class, 'maybe_build_after_upgrade' ), 25 );
		add_filter( 'posts_where', array( self::class, 'keyset_where' ), 10, 2 );
	}

	/**
	 * A post was saved or deleted.
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $post    Post.
	 */
	public static function post_changed( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && self::is_source_type( $post ) ) {
			self::queue_post( (int) $post->ID );
		}
	}

	/**
	 * A post changed status (published, unpublished, trashed).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public static function status_changed( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status && $post instanceof \WP_Post && self::is_source_type( $post ) ) {
			self::queue_post( (int) $post->ID );
		}
	}

	/**
	 * Whether a post is of a source type (revisions and autosaves are not).
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function is_source_type( \WP_Post $post ): bool {
		return in_array( $post->post_type, self::source_types(), true ) && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post );
	}

	/**
	 * The source post types that exist and are allowed, in the stored order.
	 *
	 * @return list<string>
	 */
	public static function source_types(): array {
		return array_values( array_filter( array_map( 'strval', (array) Settings::get( 'sources' ) ), static fn( string $type ): bool => post_type_exists( $type ) && Settings::source_allowed( $type ) ) );
	}

	/**
	 * Queue one post for (re)indexing.
	 *
	 * @param int $post_id Post id.
	 */
	public static function queue_post( int $post_id ): void {
		self::enqueue( self::ACTION_POST, array( $post_id ) );
	}

	/**
	 * Queue a full rebuild (admin button, settings change, upgrade, CLI without --now).
	 */
	public static function queue_rebuild(): void {
		update_option(
			self::REBUILD_OPTION,
			array(
				'started' => gmdate( 'Y-m-d H:i:s' ),
				'types'   => self::source_types(),
				'type'    => 0,
				'after'   => 0,
				'done'    => 0,
			),
			false
		);
		self::unschedule( self::ACTION_REBUILD );
		self::enqueue( self::ACTION_REBUILD, array() );
	}

	/**
	 * D36: a skill was saved. With Use Skills on, it is (re)indexed in Action Scheduler.
	 *
	 * @param int|string $post_id Post id.
	 */
	public static function skill_changed( $post_id ): void {
		if ( Settings::get( 'use_skills' ) ) {
			self::enqueue( self::ACTION_SKILL, array( (int) $post_id ) );
		}
	}

	/**
	 * D36: the rules changed. With Follow Rules on, they are in the counted prefix: recount in finalize.
	 */
	public static function rules_changed(): void {
		if ( Settings::get( 'follow_rules' ) ) {
			self::queue_finalize();
		}
	}

	/**
	 * D36: a skill or rule was deleted.
	 *
	 * @param int           $post_id Post id.
	 * @param \WP_Post|null $post    Post.
	 */
	public static function skill_or_rule_deleted( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( Skills::POST_TYPE === $post->post_type ) {
			Chunks::delete_source( 'skill', (int) $post_id );
			self::queue_finalize();
		} elseif ( Rules::POST_TYPE === $post->post_type ) {
			self::rules_changed();
		}
	}

	/**
	 * Action: index one skill now.
	 *
	 * @param int|string $post_id Post id.
	 */
	public static function run_skill( $post_id ): void {
		self::index_skill( (int) $post_id );
		self::queue_finalize();
	}

	/**
	 * Index one skill as its own source type (never a cited page: no url), or remove it when it is off,
	 * gone or Use Skills is off. The when-to-use line leads its text, so a question that matches it finds it.
	 *
	 * @param int $post_id Skill id.
	 * @return int Chunks written.
	 */
	public static function index_skill( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! Settings::get( 'use_skills' ) || ! $post instanceof \WP_Post || Skills::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status || '' === trim( (string) $post->post_content ) ) {
			Chunks::delete_source( 'skill', $post_id );
			return 0;
		}
		$doc  = array(
			'url'     => '',
			'title'   => (string) $post->post_title,
			'updated' => substr( (string) $post->post_modified_gmt, 0, 10 ),
			'text'    => 'When to use: ' . $post->post_excerpt . "\n\n" . $post->post_content,
		);
		$rows = array();
		foreach ( Retriever::chunk( array( $doc ), self::chars_per_token() ) as $chunk ) {
			$rows[] = array(
				'post_type' => Skills::POST_TYPE,
				'url'       => '',
				'title'     => $doc['title'],
				'heading'   => (string) $chunk['heading'],
				'content'   => (string) $chunk['text'],
				'tokens'    => (int) $chunk['tokens'],
				'updated'   => $doc['updated'],
			);
		}
		return Chunks::replace( 'skill', $post_id, $rows );
	}

	/**
	 * D36: the skills in the index match the enabled skills (all of them out when Use Skills is off).
	 * Runs at the end of every rebuild, and so after the switch is saved (it queues a rebuild).
	 */
	public static function sync_skills(): void {
		if ( ! Settings::get( 'use_skills' ) ) {
			Chunks::delete_source_type( 'skill' );
			return;
		}
		$keep = array();
		foreach ( Skills::enabled() as $skill ) {
			if ( self::index_skill( $skill['id'] ) > 0 ) {
				$keep[] = $skill['id'];
			}
		}
		foreach ( array_diff( Chunks::source_ids( 'skill' ), $keep ) as $gone ) {
			Chunks::delete_source( 'skill', (int) $gone );
		}
	}

	/**
	 * Knowledge entries changed: the next answer rebuilds their block (KB_OPTION is per revision);
	 * the stats and mode follow in finalize.
	 */
	public static function knowledge_changed(): void {
		self::queue_finalize();
	}

	/**
	 * Tables created or upgraded: build the index once Action Scheduler is ready, drop the old
	 * corpus options.
	 */
	public static function maybe_build_after_upgrade(): void {
		if ( ! get_option( Schema::NEEDS_INDEX_OPTION ) || ! self::scheduler_ready() ) {
			return;
		}
		delete_option( Schema::NEEDS_INDEX_OPTION );
		foreach ( self::OLD_OPTIONS as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( 'p21_flareo_rebuild_corpus' );
		self::queue_rebuild();
	}

	/**
	 * Action: index one post now.
	 *
	 * @param int|string $post_id Post id.
	 */
	public static function run_post( $post_id ): void {
		self::as_visitor( static fn() => self::index_post( (int) $post_id ) );
		self::queue_finalize();
	}

	/**
	 * Index one post (or remove it when it is no longer a published, public source).
	 *
	 * @param int $post_id Post id.
	 * @return int Chunks written.
	 */
	public static function index_post( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! self::indexable( $post ) ) {
			Chunks::delete_source( 'post', $post_id );
			return 0;
		}
		$text = Extractor::text( $post );
		if ( '' === $text ) {
			Chunks::delete_source( 'post', $post_id );
			return 0;
		}
		$doc    = array(
			'url'     => (string) get_permalink( $post ),
			'title'   => wp_specialchars_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES ),
			'updated' => substr( (string) $post->post_modified_gmt, 0, 10 ),
			'text'    => $text,
		);
		$chunks = Retriever::chunk( array( $doc ), self::chars_per_token() );
		$rows   = array();
		foreach ( $chunks as $chunk ) {
			$rows[] = array(
				'post_type' => $post->post_type,
				'url'       => $doc['url'],
				'title'     => $doc['title'],
				'heading'   => (string) $chunk['heading'],
				'content'   => (string) $chunk['text'],
				'tokens'    => (int) $chunk['tokens'],
				'updated'   => $doc['updated'],
			);
		}
		return Chunks::replace( 'post', $post_id, $rows );
	}

	/**
	 * Whether a post belongs in the index: a source type, published, no password.
	 *
	 * @param \WP_Post $post Post.
	 */
	private static function indexable( \WP_Post $post ): bool {
		return in_array( $post->post_type, self::source_types(), true ) && 'publish' === $post->post_status && '' === (string) $post->post_password && ! wp_is_post_revision( $post );
	}

	/**
	 * Action: one rebuild step of BATCH posts. Queues the next step, or ends the rebuild.
	 *
	 * @return bool Whether more steps remain.
	 */
	public static function run_rebuild(): bool {
		$state = get_option( self::REBUILD_OPTION );
		if ( ! is_array( $state ) ) {
			return false;
		}
		$types = (array) $state['types'];
		$type  = (int) $state['type'];
		if ( $type >= count( $types ) ) {
			self::sync_skills(); // D36: before the sweep below, which drops what this rebuild didn't write.
			// Done: drop what the rebuild did not write (unpublished, deleted, type switched off).
			Chunks::delete_older_than( (string) $state['started'] );
			Chunks::delete_other_types( self::source_types() );
			delete_option( self::REBUILD_OPTION );
			self::finalize();
			self::queue_optimize( true );
			return false;
		}
		$ids = get_posts(
			array(
				'post_type'        => (string) $types[ $type ],
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => self::BATCH,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'p21_flareo_after' => (int) $state['after'],
			)
		);
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > (int) $state['after'] ) );
		self::as_visitor(
			static function () use ( $ids ): void {
				foreach ( $ids as $id ) {
					self::index_post( $id );
				}
			}
		);
		if ( count( $ids ) < self::BATCH ) {
			$state['type']  = $type + 1;
			$state['after'] = 0;
		} else {
			$state['after'] = (int) end( $ids );
		}
		$state['done'] = (int) $state['done'] + count( $ids );
		update_option( self::REBUILD_OPTION, $state, false );
		self::enqueue( self::ACTION_REBUILD, array() );
		return true;
	}

	/**
	 * `WHERE ID > after` for the rebuild's keyset paging (a query var only the rebuild sets).
	 *
	 * @param string    $where Where clause.
	 * @param \WP_Query $query Query.
	 */
	public static function keyset_where( string $where, \WP_Query $query ): string {
		$after = (int) $query->get( 'p21_flareo_after' );
		if ( $after > 0 ) {
			global $wpdb;
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
		}
		return $where;
	}

	/**
	 * Rebuild everything now, in this process (WP-CLI). Embeds too, when a provider is set.
	 *
	 * @param callable|null $log Progress lines.
	 * @return array<string, mixed> status()
	 */
	public static function rebuild_now( ?callable $log = null ): array {
		self::queue_rebuild();
		self::unschedule( self::ACTION_REBUILD );
		while ( self::run_rebuild() ) {
			self::unschedule( self::ACTION_REBUILD );
			$state = get_option( self::REBUILD_OPTION );
			if ( $log && is_array( $state ) ) {
				$log( sprintf( 'Indexed %d posts.', (int) $state['done'] ) );
			}
		}
		self::unschedule( self::ACTION_REBUILD );
		while ( self::embed_step() > 0 ) {
			if ( $log ) {
				$counts = self::counts();
				$log( sprintf( 'Embedded %d of %d chunks.', $counts['embedded'], $counts['chunks'] ) );
			}
		}
		self::unschedule( self::ACTION_EMBED );
		self::unschedule( self::ACTION_FINALIZE );
		self::finalize();
		return self::status();
	}

	/**
	 * Action: embed the next chunks; queues itself again while some are left.
	 */
	public static function run_embed(): void {
		$done = self::embed_step();
		if ( $done > 0 ) {
			self::enqueue( self::ACTION_EMBED, array() );
		} elseif ( 0 === $done ) {
			self::queue_finalize();
		}
	}

	/**
	 * Embed up to EMBED_BATCH chunks that have no vector for the current model.
	 *
	 * @return int Chunks embedded; 0 when none are left; -1 on an error (the next change retries).
	 */
	public static function embed_step(): int {
		$embedder = Embeddings::current();
		if ( ! $embedder ) {
			return 0;
		}
		$rows = Chunks::unembedded( $embedder->embed_model(), $embedder->dims(), self::EMBED_BATCH );
		if ( ! $rows ) {
			return 0;
		}
		$texts = array_map( static fn( array $r ): string => Embeddings::document_text( $r['title'], $r['heading'], $r['content'] ), $rows );
		$out   = $embedder->embed( $texts, 'document' );
		if ( is_wp_error( $out ) ) {
			update_option(
				self::META_OPTION,
				array_merge(
					(array) get_option( self::META_OPTION, array() ),
					array(
						'embed_error'    => $out->get_error_message(),
						'embed_error_at' => gmdate( 'Y-m-d H:i:s' ),
					)
				),
				false
			);
			return -1;
		}
		Embeddings::record_usage( $embedder, $out['usage'] );
		foreach ( $rows as $i => $row ) {
			if ( isset( $out['vectors'][ $i ] ) ) {
				Chunks::set_vector( $row['id'], Vectors::normalize( $out['vectors'][ $i ] ), $embedder->embed_model() );
			}
		}
		return count( $rows );
	}

	/**
	 * Queue a FULLTEXT rebuild: after a full rebuild, else at most once a day after edits. InnoDB keeps
	 * deleted rows in its FULLTEXT statistics until the index is rebuilt; after three rebuilds the
	 * keyword eval fell from 31/35 to 26/35 until OPTIMIZE ran. It runs in Action Scheduler only
	 * (it copies the table and commits), never in a visitor's or an admin's request.
	 *
	 * @param bool $force After a full rebuild.
	 */
	public static function queue_optimize( bool $force ): void {
		if ( ! Schema::has_fulltext() ) {
			return;
		}
		if ( ! $force && time() - (int) get_option( self::OPTIMIZED_OPTION, 0 ) < DAY_IN_SECONDS ) {
			return;
		}
		self::enqueue( self::ACTION_OPTIMIZE, array() );
	}

	/**
	 * Action: rebuild the FULLTEXT index (OPTIMIZE TABLE on the chunk table).
	 */
	public static function optimize(): void {
		Chunks::optimize();
		update_option( self::OPTIMIZED_OPTION, time(), false );
	}

	/**
	 * Action: refresh the stats, the hash and the exact token count; queue embedding when needed.
	 */
	public static function finalize(): void {
		$embedder = Embeddings::current();
		$counts   = self::counts();
		$kb       = self::knowledge();
		$meta     = array(
			'hash'      => Chunks::fingerprint(),
			'built_at'  => gmdate( 'Y-m-d H:i:s' ),
			'sources'   => self::source_types(),
			'docs'      => $counts['docs'],
			'chunks'    => $counts['chunks'],
			'tokens'    => $counts['tokens'] + Corpus_Text::estimate_tokens( $kb['text'] ),
			'knowledge' => count( $kb['entries'] ),
		);
		// The exact count needs the whole text: only worth it when the estimate is near the budget.
		$meta['tokens_exact'] = null;
		if ( $meta['tokens'] + 3000 <= (int) ( Settings::get( 'context_budget' ) * 1.3 ) && $counts['chunks'] > 0 ) {
			$exact = self::count_exact( Answerer::rules( 'whole' ) . Corpus_Text::knowledge_block( $kb['text'] ) . "\n\n<docs>\n" . Corpus_Text::format( Chunks::docs( self::source_types() ) ) . "\n</docs>" );
			if ( is_int( $exact ) ) {
				$meta['tokens_exact'] = $exact;
				$meta['tokens_model'] = (string) Settings::get( 'anthropic_model' );
			}
		}
		$meta['whole'] = self::fits( $meta );
		update_option( self::META_OPTION, $meta, false );
		self::queue_optimize( false );
		if ( $embedder && $counts['embedded'] < $counts['chunks'] && ! self::is_scheduled( self::ACTION_EMBED ) ) {
			self::enqueue( self::ACTION_EMBED, array() );
		}
	}

	/**
	 * Whether whole mode may answer from this index: rules + knowledge + every doc fit the context
	 * budget (the exact count leaves 2,000 tokens for the chat, the estimate 3,000; §7.4) and stay
	 * within WHOLE_MAX_TOKENS (D6).
	 *
	 * @param array<string, mixed> $meta Index meta.
	 */
	public static function fits( array $meta ): bool {
		$used = isset( $meta['tokens_exact'] ) && is_int( $meta['tokens_exact'] ) ? $meta['tokens_exact'] + 2000 : (int) ( $meta['tokens'] ?? 0 ) + 3000;
		return $used <= (int) Settings::get( 'context_budget' ) && self::corpus_tokens( $meta ) <= self::WHOLE_MAX_TOKENS;
	}

	/**
	 * The whole corpus in tokens: the exact count when there is one, else the estimate.
	 *
	 * @param array<string, mixed> $meta Index meta.
	 */
	public static function corpus_tokens( array $meta ): int {
		return isset( $meta['tokens_exact'] ) && is_int( $meta['tokens_exact'] ) ? $meta['tokens_exact'] : (int) ( $meta['tokens'] ?? 0 );
	}

	/**
	 * Whether the admin may choose whole mode now (D6; the setting screen greys it out otherwise).
	 */
	public static function whole_allowed(): bool {
		return self::fits( self::meta() );
	}

	/**
	 * Index meta (stats of the last finalize).
	 *
	 * @return array<string, mixed>
	 */
	public static function meta(): array {
		$meta = get_option( self::META_OPTION );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Counts with the current embedding model.
	 *
	 * @return array{chunks: int, docs: int, tokens: int, embedded: int}
	 */
	public static function counts(): array {
		$embedder = Embeddings::current();
		return Chunks::counts( $embedder ? $embedder->embed_model() : '', $embedder ? $embedder->dims() : 0 );
	}

	/**
	 * How questions are answered now, and why (contract §3.1).
	 *
	 * @return array{mode: string, reason: string}
	 */
	public static function mode(): array {
		$meta   = self::meta();
		$forced = (string) Settings::get( 'retrieval' );
		/**
		 * Filters the retrieval setting (auto|keyword|whole). The evals force each mode once.
		 *
		 * @param string $forced Setting.
		 */
		$forced = (string) \P21\Flareo\Hooks::filter( 'retrieval_mode', $forced );
		if ( empty( $meta['chunks'] ) && empty( $meta['knowledge'] ) ) {
			return array(
				'mode'   => 'empty',
				'reason' => 'no_sources',
			);
		}
		$fits = self::fits( $meta ); // Live, so a new limit or budget applies before the next rebuild.
		if ( 'whole' === $forced && $fits ) {
			return array(
				'mode'   => 'whole',
				'reason' => 'forced_whole',
			);
		}
		if ( 'whole' === $forced ) {
			// D6: whole mode is refused above WHOLE_MAX_TOKENS even when the setting asks for it.
			$counts = self::counts();
			return array(
				'mode'   => Embeddings::current() && $counts['embedded'] >= $counts['chunks'] ? 'hybrid' : 'keyword',
				'reason' => 'whole_too_large',
			);
		}
		if ( 'keyword' !== $forced && $fits ) {
			return array(
				'mode'   => 'whole',
				'reason' => 'fits_context',
			);
		}
		if ( 'keyword' === $forced ) {
			return array(
				'mode'   => 'keyword',
				'reason' => 'forced_keyword',
			);
		}
		$embedder = Embeddings::current();
		if ( ! $embedder ) {
			return array(
				'mode'   => 'keyword',
				'reason' => 'no_embed_provider',
			);
		}
		$counts = self::counts();
		if ( $counts['embedded'] < $counts['chunks'] ) {
			return array(
				'mode'   => 'keyword',
				'reason' => 'embedding_in_progress',
			);
		}
		return array(
			'mode'   => 'hybrid',
			'reason' => 'embeddings_ready',
		);
	}

	/**
	 * Whether there is anything to answer from: chunks or active knowledge entries. Cheap (the meta
	 * option and one knowledge check). With nothing yet, a build is queued.
	 */
	public static function available(): bool {
		$meta    = self::meta();
		$running = get_option( self::REBUILD_OPTION ) || self::is_scheduled( self::ACTION_REBUILD );
		if ( $meta && ( $meta['sources'] ?? null ) !== self::source_types() && ! $running && self::scheduler_ready() ) {
			self::queue_rebuild(); // The sources changed outside Settings (a type registered or removed): answer from the index as it is meanwhile.
			self::spawn();
		}
		if ( ! empty( $meta['chunks'] ) || Knowledge_Base::has_active() ) {
			return true;
		}
		if ( self::scheduler_ready() && ! $running && self::source_types() ) {
			if ( Chunks::counts()['chunks'] > 0 ) {
				self::queue_finalize(); // Chunks exist but were never finalized.
			} else {
				self::queue_rebuild();
			}
			self::spawn();
		}
		return false;
	}

	/**
	 * Ask WP-Cron to run now (a non-blocking loopback), so Action Scheduler starts on a quiet site
	 * instead of waiting for the next visit. The work still runs in its own request, never this one.
	 */
	private static function spawn(): void {
		if ( function_exists( 'spawn_cron' ) && ! wp_doing_cron() ) {
			spawn_cron();
		}
	}

	/**
	 * Status for wp-admin and the CLI (contract §3.1).
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$meta     = self::meta();
		$counts   = self::counts();
		$mode     = self::mode();
		$embedder = Embeddings::current();
		$rebuild  = get_option( self::REBUILD_OPTION );
		$pending  = self::pending_count();
		$kb       = self::knowledge();
		return array(
			'mode'                => $mode['mode'],
			'reason'              => $mode['reason'],
			'chunks'              => $counts['chunks'],
			'embedded'            => $counts['embedded'],
			'docs'                => $counts['docs'],
			'sources'             => array(
				'post_types'        => self::source_types(),
				'knowledge_entries' => (int) ( $meta['knowledge'] ?? 0 ),
			),
			'queue'               => array(
				'pending' => $pending,
				'running' => is_array( $rebuild ) || $pending > 0,
				'rebuilt' => is_array( $rebuild ) ? (int) $rebuild['done'] : null,
			),
			'last_built'          => isset( $meta['built_at'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $meta['built_at'] . ' UTC' ) ) : null,
			'embed_model'         => $embedder ? $embedder->embed_model() : '',
			'dims'                => $embedder ? $embedder->dims() : 0,
			'embed_error'         => (string) ( $meta['embed_error'] ?? '' ),
			'fulltext'            => Schema::has_fulltext(),
			'whole_corpus_tokens' => self::corpus_tokens( $meta ),
			'whole_max_tokens'    => self::WHOLE_MAX_TOKENS,
			'whole_allowed'       => self::fits( $meta ),
			// D11: active knowledge entries that did not fit half the context budget (oldest first
			// are kept, for the prompt cache), so the admin can see what the AI does not read.
			'kb_left_out'         => array_map(
				static fn( int $id ): array => array(
					'id'    => $id,
					'title' => get_the_title( $id ),
				),
				array_map( 'intval', $kb['left_out'] )
			),
			'kb_tokens'           => (int) $kb['tokens'],
			'kb_budget'           => (int) $kb['budget'],
			'tokens_exact'        => isset( $meta['tokens_exact'] ) && is_int( $meta['tokens_exact'] ),
			'context_budget'      => (int) Settings::get( 'context_budget' ),
		);
	}

	/**
	 * Active knowledge entries as the prompt block, oldest first, as long as they fit in half the
	 * context budget (§7.6). Cached per knowledge revision, so a change is seen by the next answer.
	 *
	 * @return array{text: string, entries: list<array{id: int, title: string, chars: int}>, left_out: list<int>, tokens: int, budget: int}
	 */
	public static function knowledge(): array {
		$rev    = Knowledge_Base::revision();
		$cached = get_option( self::KB_OPTION );
		$budget = (int) floor( (int) Settings::get( 'context_budget' ) / 2 );
		if ( is_array( $cached ) && ( $cached['rev'] ?? null ) === $rev && ( $cached['budget'] ?? null ) === $budget && isset( $cached['text'] ) ) {
			return array(
				'text'     => (string) $cached['text'],
				'entries'  => (array) $cached['entries'],
				'left_out' => (array) $cached['left_out'],
				'tokens'   => (int) ( $cached['tokens'] ?? 0 ),
				'budget'   => $budget,
			);
		}
		$used    = 0;
		$entries = array();
		$left    = array();
		foreach ( Knowledge_Base::active_posts() as $post ) {
			$text = trim( (string) $post->post_content ); // Raw Markdown: never the_content (§7.6).
			if ( '' === $text ) {
				continue;
			}
			$tokens = Corpus_Text::estimate_tokens( $text );
			if ( $used + $tokens > $budget ) {
				$left[] = (int) $post->ID;
				continue;
			}
			$used     += $tokens;
			$entries[] = array(
				'id'      => (int) $post->ID,
				'title'   => (string) $post->post_title,
				'updated' => substr( Knowledge_Base::modified_gmt( $post ), 0, 10 ),
				'text'    => $text,
			);
		}
		$out = array(
			'rev'      => $rev,
			'text'     => Corpus_Text::format_knowledge( $entries ),
			'entries'  => array_map(
				static fn( array $e ): array => array(
					'id'    => $e['id'],
					'title' => $e['title'],
					'chars' => strlen( $e['text'] ),
				),
				$entries
			),
			'left_out' => $left,
			'tokens'   => $used,
			'budget'   => $budget,
		);
		update_option( self::KB_OPTION, $out, false );
		unset( $out['rev'] );
		return $out;
	}

	/**
	 * Characters per token for chunk sizes: from the exact count when there is one, else 2.8 (§7.4).
	 */
	private static function chars_per_token(): float {
		$meta = self::meta();
		if ( isset( $meta['tokens_exact'], $meta['tokens'] ) && is_int( $meta['tokens_exact'] ) && $meta['tokens_exact'] > 0 && (int) $meta['tokens'] > 0 ) {
			return max( 2.0, min( 5.0, ( (int) $meta['tokens'] * Corpus_Text::CHARS_PER_TOKEN ) / $meta['tokens_exact'] ) );
		}
		return Corpus_Text::CHARS_PER_TOKEN;
	}

	/**
	 * Exact tokens from Anthropic's free count_tokens endpoint, when Anthropic is the provider and a
	 * key is set; null otherwise.
	 *
	 * @param string $block Cached system block.
	 * @return int|\WP_Error|null
	 */
	private static function count_exact( string $block ) {
		if ( 'anthropic' !== Settings::get( 'provider' ) ) {
			return null;
		}
		$key = Settings::api_key( 'anthropic' );
		if ( '' === $key ) {
			return null;
		}
		$prompt = new Prompt( $block, Answerer::context( home_url( '/' ) ) );
		return ( new Anthropic_Provider( $key ) )->count_tokens( $prompt, (string) Settings::get( 'anthropic_model' ) );
	}

	/**
	 * Run as a logged-out visitor (§10b): the_content filters that show members-only content to a
	 * logged-in user must never put it in the index.
	 *
	 * @param callable $work Work.
	 */
	private static function as_visitor( callable $work ): void {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			$work();
		} finally {
			wp_set_current_user( $user );
		}
	}

	/**
	 * Debounced finalize, 20 s from the last change.
	 */
	private static function queue_finalize(): void {
		if ( ! self::scheduler_ready() ) {
			return;
		}
		self::unschedule( self::ACTION_FINALIZE );
		as_schedule_single_action( time() + 20, self::ACTION_FINALIZE, array(), self::GROUP );
	}

	/**
	 * Whether Action Scheduler can take actions now (it initialises on `init`).
	 */
	public static function scheduler_ready(): bool {
		return function_exists( 'as_enqueue_async_action' ) && ( ! class_exists( 'ActionScheduler' ) || \ActionScheduler::is_initialized() );
	}

	/**
	 * Queue an async action, unless one with the same hook and args is already pending. (Action
	 * Scheduler's own `unique` flag matches by hook and group only, and counts the running action,
	 * so a chain could not queue its next step.)
	 *
	 * @param string $hook Hook.
	 * @param int[]  $args Args.
	 */
	private static function enqueue( string $hook, array $args ): void {
		if ( ! self::scheduler_ready() ) {
			// Before Action Scheduler is up (very early saves): the flag makes init rebuild.
			update_option( Schema::NEEDS_INDEX_OPTION, 1, false );
			return;
		}
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $pending ) {
			as_enqueue_async_action( $hook, $args, self::GROUP );
		}
	}

	/**
	 * Whether an action of this hook is pending.
	 *
	 * @param string $hook Hook.
	 */
	private static function is_scheduled( string $hook ): bool {
		return self::scheduler_ready() && false !== as_has_scheduled_action( $hook, null, self::GROUP );
	}

	/**
	 * Cancel pending actions of a hook.
	 *
	 * @param string $hook Hook.
	 */
	private static function unschedule( string $hook ): void {
		if ( self::scheduler_ready() ) {
			as_unschedule_all_actions( $hook, null, self::GROUP );
		}
	}

	/**
	 * Pending post actions (queue length for the admin screen).
	 */
	private static function pending_count(): int {
		if ( ! self::scheduler_ready() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		return count(
			(array) as_get_scheduled_actions(
				array(
					'hook'     => self::ACTION_POST,
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1000,
				),
				'ids'
			)
		);
	}

	/**
	 * Cancel every pending Flareo action (deactivation).
	 */
	public static function unschedule_all(): void {
		if ( self::scheduler_ready() ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}
}
