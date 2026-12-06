<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Answerer;
use P21\Flareo\AI\Mock_Embedder;
use P21\Flareo\Knowledge\Chunks;
use P21\Flareo\Knowledge\Index;
use P21\Flareo\Knowledge\Search;
use P21\Flareo\Schema;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * The knowledge index (W1–W3): the chunks table, background indexing, modes, search.
 *
 * @covers \P21\Flareo\Knowledge\Index
 * @covers \P21\Flareo\Knowledge\Chunks
 * @covers \P21\Flareo\Knowledge\Search
 * @covers \P21\Flareo\Schema
 */
final class Index_Test extends Integration_Test_Case {

	/**
	 * Docs as their titles, from the table.
	 *
	 * @return list<string>
	 */
	private static function titles(): array {
		return array_column( Chunks::doc_list(), 'title' );
	}

	public function test_only_published_public_posts_of_the_sources_go_in(): void {
		$this->doc( 'Public doc', '<p>Visible.</p>' );
		$this->doc( 'Draft doc', '<p>Draft.</p>', array( 'post_status' => 'draft' ) );
		$this->doc( 'Locked doc', '<p>Secret.</p>', array( 'post_password' => 'pw' ) );
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'A page',
			)
		);
		$this->settings( array( 'sources' => array( 'post' ) ) );
		Index::rebuild_now();
		$this->assertSame( array( 'Public doc' ), self::titles() );
		$this->assertFalse( get_option( 'p21_flareo_corpus' ), 'no corpus option any more' );
	}

	public function test_editing_a_source_post_queues_it_once(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$id = $this->doc( 'Doc', '<p>One.</p>' );
		Index::unschedule_all();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Two.</p>',
			)
		);
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<p>Three.</p>',
			)
		);
		$this->assertCount( 1, $this->pending( Index::ACTION_POST, array( $id ) ), 'one pending action per post' );
		$this->assertSame( array(), Chunks::doc_list(), 'nothing is indexed inside the request' );
		Index::run_post( $id );
		$this->assertSame( array( 'Doc' ), self::titles() );
		$this->assertStringContainsString( 'Three.', Chunks::docs( array( 'post' ) )[0]['text'] );
		$this->assertCount( 1, $this->pending( Index::ACTION_FINALIZE ), 'the stats follow, debounced' );
	}

	public function test_a_post_outside_the_sources_queues_nothing(): void {
		$this->settings( array( 'sources' => array( 'page' ) ) );
		Index::unschedule_all();
		$id = $this->doc( 'Doc', '<p>One.</p>' );
		$this->assertSame( array(), $this->pending( Index::ACTION_POST, array( $id ) ) );
	}

	public function test_trash_and_unpublish_remove_the_chunks(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$a = $this->doc( 'A', '<p>Alpha.</p>' );
		$b = $this->doc( 'B', '<p>Beta.</p>' );
		Index::rebuild_now();
		$this->assertSame( array( 'A', 'B' ), self::titles() );
		wp_trash_post( $a );
		Index::run_post( $a );
		wp_update_post(
			array(
				'ID'          => $b,
				'post_status' => 'draft',
			)
		);
		Index::run_post( $b );
		$this->assertSame( array(), self::titles() );
	}

	public function test_a_rebuild_runs_in_batches_of_25_and_drops_what_it_did_not_see(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->doc( 'Doc ' . $i, '<p>Text ' . $i . '.</p>' );
		}
		Index::queue_rebuild();
		$this->assertCount( 1, $this->pending( Index::ACTION_REBUILD ) );
		Index::unschedule_all();
		$this->assertTrue( Index::run_rebuild() );
		$this->assertSame( 25, get_option( Index::REBUILD_OPTION )['done'], 'one action, 25 posts' );
		Index::unschedule_all();
		while ( Index::run_rebuild() ) {
			Index::unschedule_all();
		}
		$this->assertCount( 30, self::titles() );

		$this->settings( array( 'sources' => array( 'page' ) ) );
		Index::rebuild_now();
		$this->assertSame( array(), self::titles(), 'a switched-off type leaves the index' );
	}

	public function test_an_upgrade_from_the_corpus_option_builds_the_index_and_drops_the_option(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Doc', '<p>One.</p>' );
		update_option( 'p21_flareo_corpus', array( 'mode' => 'whole' ), false );
		update_option( 'p21_flareo_corpus_meta', array( 'docs' => 1 ), false );
		wp_schedule_single_event( time() + 60, 'p21_flareo_rebuild_corpus' );
		Index::unschedule_all();
		Schema::install(); // What plugins_loaded runs when the stored schema is older (and activation).
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
		Index::maybe_build_after_upgrade();
		$this->assertFalse( get_option( 'p21_flareo_corpus' ) );
		$this->assertFalse( get_option( 'p21_flareo_corpus_meta' ) );
		$this->assertFalse( wp_next_scheduled( 'p21_flareo_rebuild_corpus' ) );
		$this->assertCount( 1, $this->pending( Index::ACTION_REBUILD ), 'the index is built in the background' );
		$this->assertFalse( get_option( Schema::NEEDS_INDEX_OPTION ), 'once' );
	}

	public function test_the_schema_is_additive_and_the_chunks_table_has_its_fulltext_indexes(): void {
		global $wpdb;
		Schema::install();
		Schema::install(); // Twice: no error, nothing dropped.
		$messages = $wpdb->get_col( 'DESCRIBE ' . Schema::messages() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array( 'id', 'conversation_id', 'sender', 'user_id', 'body', 'meta', 'created_at', 'request_id' ) as $column ) {
			$this->assertContains( $column, $messages );
		}
		$conversations = $wpdb->get_col( 'DESCRIBE ' . Schema::conversations() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertContains( 'handoff_key', $conversations, 'v4 columns stay' );
		$this->assertTrue( Schema::has_fulltext() );
		$this->assertNotEmpty( $wpdb->get_col( 'DESCRIBE ' . Schema::usage() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_small_docs_use_whole_mode_and_large_docs_keyword_mode_with_the_reason(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Small', '<h2>Part</h2><p>Short text.</p>' );
		Index::rebuild_now();
		$this->assertSame(
			array(
				'mode'   => 'whole',
				'reason' => 'fits_context',
			),
			Index::mode()
		);

		$this->settings(
			array(
				'context_budget' => 1000,
				'embed_provider' => 'none',
			)
		);
		$this->doc( 'Big', '<h2>One</h2><p>' . str_repeat( 'Lorem ipsum dolor sit amet. ', 400 ) . '</p>' );
		Index::rebuild_now();
		$this->assertSame(
			array(
				'mode'   => 'keyword',
				'reason' => 'no_embed_provider',
			),
			Index::mode(),
			'embeddings switched off'
		);
		$status = Index::status();
		$this->assertSame( 'keyword', $status['mode'] );
		$this->assertGreaterThan( 1, $status['chunks'] );
	}

	public function test_retrieval_puts_the_doc_map_in_the_cached_block_and_numbered_chunks_in_the_other(): void {
		$this->settings(
			array(
				'sources'        => array( 'post' ),
				'context_budget' => 1000,
			)
		);
		$this->doc( 'Fonts Manager', '<h2>Linking a font is refused</h2><p>Acme hosts fonts itself.</p>' );
		$this->doc( 'Filler', '<p>' . str_repeat( 'Unrelated words about something else. ', 300 ) . '</p>' );
		Index::rebuild_now();
		$built  = Answerer::prompt(
			array(
				array(
					'role'    => 'user',
					'content' => 'Why is linking a font refused?',
				),
			),
			home_url( '/' )
		);
		$prompt = $built['prompt'];
		$this->assertStringContainsString( '<doc_map>', $prompt->cached );
		$this->assertStringContainsString( '- Fonts Manager: ', $prompt->cached );
		$this->assertStringNotContainsString( 'Acme hosts fonts itself', $prompt->cached, 'chunks are not in the cached prefix' );
		$this->assertStringContainsString( '<doc n="1" url="', $prompt->dynamic, 'the best doc is number 1' );
		$this->assertStringContainsString( 'Acme hosts fonts itself', $prompt->dynamic );
		$this->assertSame( 'Fonts Manager', $built['sources'][0]['title'] );
		$this->assertSame( 1, $built['sources'][0]['n'] );
	}

	public function test_whole_mode_numbers_docs_in_their_stable_order_and_ranks_the_sources(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Billing', '<p>Invoices are sent monthly.</p>' );
		$this->doc( 'Fonts', '<p>Upload a font file.</p>' );
		$question = array(
			array(
				'role'    => 'user',
				'content' => 'How do I upload a font?',
			),
		);
		Index::rebuild_now();
		$one = Answerer::prompt( $question, home_url( '/' ) );
		$two = Answerer::prompt( array( array( 'role' => 'user', 'content' => 'Invoices?' ) ), home_url( '/' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( $one['prompt']->cached, $two['prompt']->cached, 'the cached prefix does not depend on the question' );
		$this->assertStringContainsString( '<doc n="1" url="', $one['prompt']->cached );
		$this->assertSame( 'Fonts', $one['sources'][0]['title'], 'the cards are ranked for the question' );
		$this->assertSame( 2, $one['sources'][0]['n'], 'with the doc\'s stable number' );
	}

	public function test_docs_are_numbered_from_one_and_knowledge_from_901_in_both_modes(): void {
		// Contract C1 (D5): models cite docs by position, so docs come first and knowledge sits at 901….
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Billing', '<p>Invoices are sent monthly.</p>' );
		$this->doc( 'Fonts', '<p>Upload a font file.</p>' );
		$entry    = \P21\Flareo\Knowledge\Knowledge_Base::create( 'Font discount', 'Fonts are free for students.', true );
		$question = array(
			array(
				'role'    => 'user',
				'content' => 'How do I upload a font?',
			),
		);
		Index::rebuild_now();
		foreach ( array( 'whole', 'keyword' ) as $mode ) {
			$force = static fn(): string => $mode;
			add_filter( 'p21_flareo_retrieval_mode', $force );
			$built = Answerer::prompt( $question, home_url( '/' ) );
			remove_filter( 'p21_flareo_retrieval_mode', $force );
			$this->assertSame( $mode, $built['mode'] );
			$docs = array_keys( array_filter( $built['map'], static fn( array $i ): bool => 'doc' === $i['kind'] ) );
			$kb   = array_filter( $built['map'], static fn( array $i ): bool => 'knowledge' === $i['kind'] );
			$this->assertSame( range( 1, count( $docs ) ), $docs, "$mode: docs are 1..N" );
			$this->assertSame( array( 901 ), array_keys( $kb ), "$mode: knowledge starts at 901" );
			$this->assertSame( $entry, $kb[901]['id'] );
			$this->assertStringContainsString( 'id="kb-' . $entry . '" n="901"', $built['prompt']->cached, "$mode: the prompt carries the same number" );
			$this->assertStringNotContainsString( '<reminder>', $built['prompt']->dynamic, "$mode: no reminder with the default instructions (D7)" );
			$custom = Answerer::prompt( $question, home_url( '/' ), 'Never discuss fonts.' );
			$this->assertStringEndsWith( '</reminder>', $custom['prompt']->dynamic, "$mode: custom instructions come again last, after the context and the docs (D7)" );
		}
	}

	public function test_the_fulltext_index_is_rebuilt_in_the_background_after_a_rebuild_and_daily(): void {
		// Deleted rows skew InnoDB FULLTEXT ranking until OPTIMIZE (keyword eval 31/35 → 26/35).
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Fonts', '<p>Upload a font file.</p>' );
		Index::unschedule_all();
		Index::rebuild_now();
		$this->assertCount( 1, $this->pending( Index::ACTION_OPTIMIZE ), 'queued after a full rebuild, never run in the request' );
		Index::unschedule_all();
		update_option( Index::OPTIMIZED_OPTION, time() - 600, false );
		Index::finalize();
		$this->assertCount( 0, $this->pending( Index::ACTION_OPTIMIZE ), 'an edit within a day of the last one: not again' );
		update_option( Index::OPTIMIZED_OPTION, time() - DAY_IN_SECONDS - 1, false );
		Index::finalize();
		$this->assertCount( 1, $this->pending( Index::ACTION_OPTIMIZE ), 'a day later: once more' );
	}

	public function test_whole_mode_stops_at_the_measured_limit_even_when_forced(): void {
		// D6: whole mode answers only up to Index::WHOLE_MAX_TOKENS (the size where docs reach 90%).
		$this->settings(
			array(
				'sources'        => array( 'post' ),
				'context_budget' => 100000,
			)
		);
		$this->doc( 'Fonts', '<p>Upload a font file.</p>' );
		Index::rebuild_now();
		$this->assertSame( 'whole', Index::mode()['mode'], 'a small site: whole' );
		$status = Index::status();
		$this->assertSame( Index::WHOLE_MAX_TOKENS, $status['whole_max_tokens'] );
		$this->assertTrue( $status['whole_allowed'] );

		// The same index at 50k tokens: under the context budget, over the limit.
		$meta                 = Index::meta();
		$meta['tokens']       = 50000;
		$meta['tokens_exact'] = null;
		update_option( Index::META_OPTION, $meta, false );
		$this->assertTrue( 50000 + 3000 <= 100000, 'it would fit the budget' );
		$auto = Index::mode();
		$this->assertNotSame( 'whole', $auto['mode'], 'auto: not whole' );
		$this->assertFalse( Index::status()['whole_allowed'] );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$refused = $this->rest( 'POST', '/admin/settings', array( 'retrieval' => 'whole' ) );
		$this->assertSame( 400, $refused->get_status(), 'the admin cannot choose whole mode now' );
		$this->assertSame( 'retrieval', $refused->get_data()['data']['field'] );
		$this->assertSame( 'auto', Settings::get( 'retrieval' ) );

		// A setting saved earlier (or a filter) asking for whole is still refused at answer time.
		add_filter( 'p21_flareo_retrieval_mode', static fn(): string => 'whole' );
		$this->assertSame(
			array(
				'mode'   => $auto['mode'],
				'reason' => 'whole_too_large',
			),
			Index::mode()
		);
		$this->assertSame( $auto['mode'], Answerer::prompt( array( array( 'role' => 'user', 'content' => 'Fonts?' ) ), home_url( '/' ) )['mode'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_the_exact_count_comes_from_count_tokens_and_decides_the_mode(): void {
		$this->settings(
			array(
				'sources'       => array( 'post' ),
				'provider'      => 'anthropic',
				'anthropic_key' => 'sk-ant-test-key-0000',
			)
		);
		$this->doc( 'Small', '<p>Short.</p>' );
		$this->answer_http( fn() => self::json( 200, array( 'input_tokens' => 95000 ) ) );
		Index::rebuild_now();
		$this->assertSame( 95000, Index::meta()['tokens_exact'] );
		$this->assertSame( 'keyword', Index::mode()['mode'], 'the exact count, not the tiny estimate, decides' );
		$this->assertSame( 'no_embed_provider', Index::mode()['reason'], 'Anthropic has no embeddings API' );
		$this->assertStringEndsWith( '/v1/messages/count_tokens', $this->http[0]['url'] );
	}

	public function test_hybrid_embeds_in_the_background_and_reembeds_only_what_changed(): void {
		$this->settings(
			array(
				'sources'        => array( 'post' ),
				'context_budget' => 1000,
				'embed_provider' => '',
			)
		);
		add_filter( 'p21_flareo_embedder', static fn() => new Mock_Embedder() );
		$id = $this->doc( 'Fonts', '<h2>Upload</h2><p>Upload a font file.</p><h2>Delete</h2><p>Remove a font.</p>' );
		$this->doc( 'Billing', '<p>Invoices are sent monthly. ' . str_repeat( 'Billing words. ', 300 ) . '</p>' );
		Index::rebuild_now();
		$status = Index::status();
		$this->assertSame( 'hybrid', $status['mode'] );
		$this->assertSame( 'embeddings_ready', $status['reason'] );
		$this->assertSame( $status['chunks'], $status['embedded'] );

		global $wpdb;
		$before = $wpdb->get_results( $wpdb->prepare( 'SELECT heading, vec FROM ' . Schema::chunks() . ' WHERE source_id = %d ORDER BY idx', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<h2>Upload</h2><p>Upload a font file.</p><h2>Delete</h2><p>Remove a font forever.</p>',
			)
		);
		Index::run_post( $id );
		$after = $wpdb->get_results( $wpdb->prepare( 'SELECT heading, vec FROM ' . Schema::chunks() . ' WHERE source_id = %d ORDER BY idx', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( $before[0]['vec'], $after[0]['vec'], 'the unchanged chunk keeps its vector' );
		$this->assertNull( $after[1]['vec'], 'the edited chunk waits for a new one' );
		$this->assertSame( 'keyword', Index::mode()['mode'], 'keyword search until every chunk is embedded' );
		$this->assertSame( 'embedding_in_progress', Index::mode()['reason'] );

		$ranked = Search::rank( 'upload a font', 'hybrid' );
		$this->assertNotEmpty( $ranked );
		$top = Chunks::get( array( (int) array_key_first( $ranked ) ) );
		$this->assertSame( 'Fonts', reset( $top )['title'] );
	}

	public function test_the_vector_scan_finds_the_nearest_chunks_across_batches(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		add_filter( 'p21_flareo_embedder', static fn() => new Mock_Embedder() );
		for ( $i = 1; $i <= 6; $i++ ) {
			$this->doc( 'Doc ' . $i, '<p>' . ( 3 === $i ? 'Webhooks retry failed deliveries.' : 'Plain filler text number ' . $i . '.' ) . '</p>' );
		}
		Index::rebuild_now();
		$query = ( new Mock_Embedder() )->embed( array( 'webhooks retry' ), 'query' )['vectors'][0];
		$top   = Search::vector( \P21\Flareo\Knowledge\Vectors::normalize( $query ), 'mock-embed', 64, 2 );
		$this->assertCount( 2, $top );
		$rows = Chunks::get( array_keys( $top ) );
		$this->assertSame( 'Doc 3', $rows[ array_key_first( $top ) ]['title'] );
	}

	public function test_bm25_fallback_weighs_the_title_over_the_body(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Fonts', '<p>Pick weights.</p>' );
		$this->doc( 'Other', '<p>Mentions fonts once among many other words here.</p>' );
		Index::rebuild_now();
		$ranked = Search::bm25( 'fonts', 10 );
		$rows   = Chunks::get( array_keys( $ranked ) );
		$this->assertSame( 'Fonts', $rows[ array_key_first( $ranked ) ]['title'] );
	}

	public function test_fulltext_search_weighs_title_and_heading_and_matches_plurals(): void {
		global $wpdb;
		remove_all_filters( 'p21_flareo_keyword_engine' );
		$this->assertSame( 'fulltext', Search::engine() );
		// InnoDB FULLTEXT sees committed rows only: these rows are committed, then removed. Deleted rows
		// stay in the FULLTEXT statistics until OPTIMIZE, so this test uses words no other test writes
		// (another test's "Snippets" rows changed the weights and made this flaky).
		Chunks::replace( 'post', 990001, array( self::row( 'Quokkas', '', 'Run small pieces of code.' ) ) );
		Chunks::replace( 'post', 990002, array( self::row( 'Other page', 'Quokka limits', 'Unrelated body text.' ) ) );
		Chunks::replace( 'post', 990003, array( self::row( 'Third page', '', 'A long body that mentions quokkas once among filler words.' ) ) );
		$this->commit_transaction();
		try {
			$ranked = Search::keyword( 'quokka', 10 );
			$rows   = Chunks::get( array_keys( $ranked ) );
			$titles = array_map( static fn( int $id ): string => $rows[ $id ]['title'], array_keys( $ranked ) );
			$this->assertSame( array( 'Quokkas', 'Other page', 'Third page' ), $titles, 'title ×3, heading ×2, body; "quokka" finds "Quokkas"' );
		} finally {
			foreach ( array( 990001, 990002, 990003 ) as $source ) {
				Chunks::delete_source( 'post', $source );
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	public function test_a_question_with_a_short_word_or_no_fulltext_rows_falls_back_to_bm25(): void {
		global $wpdb;
		remove_all_filters( 'p21_flareo_keyword_engine' );
		$this->assertTrue( Search::has_short_term( 'Can I add JS?' ) );
		$this->assertTrue( Search::has_short_term( 'AI?' ) );
		$this->assertFalse( Search::has_short_term( 'Can I add CSS?' ), '3 characters is enough for FULLTEXT' );
		$this->assertFalse( Search::has_short_term( 'Is it on?' ), 'stop words do not count' );
		Chunks::replace( 'post', 990011, array( self::row( 'Snippets', '', 'Add PHP, CSS or JS to your pages.' ) ) );
		Chunks::replace( 'post', 990012, array( self::row( 'Pages', '', 'Add a page and add blocks to it.' ) ) );
		$this->commit_transaction();
		try {
			$ranked = Search::keyword( 'Can I add JS?', 10 );
			$this->assertSame( 'short_terms', Search::$last['fallback'] ?? '' );
			$this->assertSame( 'Snippets', Chunks::get( array( array_key_first( $ranked ) ) )[ array_key_first( $ranked ) ]['title'], 'BM25 counts "js"' );
			$this->assertNotEmpty( Search::keyword( 'snippets', 10 ) );
			$this->assertArrayNotHasKey( 'fallback', Search::$last, 'a FULLTEXT hit needs no fallback' );
			$this->assertSame( array(), Search::keyword( 'zebra', 10 ) );
			$this->assertSame( 'no_rows', Search::$last['fallback'] ?? '' );
		} finally {
			foreach ( array( 990011, 990012 ) as $source ) {
				Chunks::delete_source( 'post', $source );
			}
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Audit N1: above the scan ceiling a visitor's short or made-up word no longer makes BM25 read every
	 * chunk; it ranks FULLTEXT hits for the longer words plus chunks with a title word starting with a term.
	 */
	public function test_a_large_site_falls_back_to_a_bounded_bm25_not_a_full_scan(): void {
		global $wpdb;
		remove_all_filters( 'p21_flareo_keyword_engine' );
		$this->assertSame( 'fulltext', Search::engine() );
		$table = Schema::chunks();
		$now   = gmdate( 'Y-m-d H:i:s' );
		for ( $batch = 0; $batch < 31; $batch++ ) {
			$values = array();
			for ( $i = 0; $i < 100; $i++ ) {
				$values[] = $wpdb->prepare( "('post', %d, 'post', 0, '', 'Filler page', '', 'plain words here', 3, '', %s)", 800000 + $batch * 100 + $i, $now );
			}
			$wpdb->query( "INSERT INTO {$table} (source_type, source_id, post_type, idx, url, title, heading, content, tokens, hash, indexed_at) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		Chunks::replace( 'post', 990021, array( self::row( 'AI tools', '', 'Use AI to draft replies.' ) ) );
		Chunks::replace( 'post', 990022, array( self::row( 'Using AI well', '', 'Tips.' ) ) );
		Chunks::replace( 'post', 990023, array( self::row( 'Painting', '', 'Mentions ai only in the body.' ) ) );
		$this->assertGreaterThan( \P21\Flareo\Knowledge\Index::SCAN_CEILING, Chunks::counts()['chunks'] );

		$scans = array();
		$log   = static function ( string $sql ) use ( &$scans, $table ): string {
			if ( str_starts_with( ltrim( $sql ), 'SELECT id, title, heading, content FROM ' . $table ) ) {
				$scans[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $log );
		try {
			$ranked = Search::keyword( 'AI?', 10 );
			$this->assertSame( 'short_terms', Search::$last['fallback'] ?? '' );
			$this->assertTrue( Search::$last['fallback_bounded'] ?? false );
			$titles = array_column( Chunks::get( array_keys( $ranked ) ), 'title' );
			sort( $titles );
			$this->assertSame( array( 'AI tools', 'Using AI well' ), $titles, 'title words starting with "ai" (first word or not); not "Painting", nor body-only mentions' );
			$this->assertSame( array(), Search::keyword( 'zqxv', 10 ), 'a made-up word' );
			$this->assertSame( 'no_rows', Search::$last['fallback'] ?? '' );
			$this->assertTrue( Search::$last['fallback_bounded'] ?? false );
		} finally {
			remove_filter( 'query', $log );
		}
		$this->assertNotEmpty( $scans, 'BM25 ran on the candidates' );
		foreach ( $scans as $sql ) {
			$this->assertStringContainsString( ' AND id IN (', $sql, 'never a scan of the whole table' );
		}
	}

	public function test_the_vector_scan_of_3000_chunks_at_512_dims_stays_under_16_mb(): void {
		global $wpdb;
		$table = Schema::chunks();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$vec   = \P21\Flareo\Knowledge\Vectors::pack( \P21\Flareo\Knowledge\Vectors::normalize( array_map( static fn( int $i ): float => sin( $i ), range( 1, 512 ) ) ) );
		for ( $batch = 0; $batch < 30; $batch++ ) {
			$values = array();
			for ( $i = 0; $i < 100; $i++ ) {
				$values[] = $wpdb->prepare( "('post', %d, 'post', 0, '', 't', '', %s, 10, '', %s, 'bench-embed', 512, %s)", 900000 + $batch * 100 + $i, str_repeat( 'word ', 200 ), $vec, $now );
			}
			$wpdb->query( "INSERT INTO {$table} (source_type, source_id, post_type, idx, url, title, heading, content, tokens, hash, vec, embed_model, dims, indexed_at) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		}
		$query = \P21\Flareo\Knowledge\Vectors::unpack( $vec );
		gc_collect_cycles();
		$base = memory_get_usage();
		memory_reset_peak_usage();
		$top  = Search::vector( $query, 'bench-embed', 512, 50 );
		$peak = memory_get_peak_usage() - $base;
		$this->assertCount( 50, $top );
		$this->assertEqualsWithDelta( 1.0, reset( $top ), 1e-4, 'the same vector scores 1' );
		$this->assertLessThan( 16 * 1024 * 1024, $peak, sprintf( 'peak extra memory %.1f MB', $peak / 1048576 ) );
	}

	/**
	 * A chunk row for Chunks::replace().
	 *
	 * @param string $title   Title.
	 * @param string $heading Heading.
	 * @param string $content Text.
	 */
	private static function row( string $title, string $heading, string $content ): array {
		return array(
			'post_type' => 'post',
			'url'       => 'https://example.org/' . sanitize_title( $title ) . '/',
			'title'     => $title,
			'heading'   => $heading,
			'content'   => $content,
			'tokens'    => 10,
			'updated'   => '2026-12-05',
		);
	}
}
