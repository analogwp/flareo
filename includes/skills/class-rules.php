<?php
/**
 * Rules (D36): short, always-on instructions (voice, don'ts, site conventions). Every connected AI app gets
 * the enabled ones in get-started; the chatbot adds them to its instructions when Follow Rules is on.
 *
 * Stored as a private post type in Core: content = the text, status publish = on, draft = off, menu_order =
 * the position. The enabled rules total at most MAX_TOTAL characters: a save that would go over is refused.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Rules.
 */
final class Rules {

	public const POST_TYPE = 'p21_flareo_rule';
	public const MAX_TEXT  = 1000;
	public const MAX_TOTAL = 6000;
	public const MAX_RULES = 200;

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
	}

	/**
	 * Register the post type.
	 */
	public static function register(): void {
		Skills::register_type( self::POST_TYPE, __( 'Rules', 'flareo' ), array( 'editor', 'page-attributes', 'revisions' ) );
	}

	/**
	 * Every rule, in order.
	 *
	 * @return list<\WP_Post>
	 */
	public static function posts(): array {
		return get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'draft' ),
				'numberposts'      => self::MAX_RULES,
				'orderby'          => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'suppress_filters' => true,
			)
		);
	}

	/**
	 * A rule by id.
	 *
	 * @param int $id Id.
	 */
	public static function find( int $id ): ?\WP_Post {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post instanceof \WP_Post && self::POST_TYPE === $post->post_type && in_array( $post->post_status, array( 'publish', 'draft' ), true ) ? $post : null;
	}

	/**
	 * The enabled rules' texts, in order.
	 *
	 * @return list<string>
	 */
	public static function enabled(): array {
		$out = array();
		foreach ( self::posts() as $post ) {
			if ( 'publish' === $post->post_status ) {
				$out[] = (string) $post->post_content;
			}
		}
		return $out;
	}

	/**
	 * Characters used by the enabled rules.
	 */
	public static function total(): int {
		return array_sum( array_map( 'mb_strlen', self::enabled() ) );
	}

	/**
	 * A rule for the admin screen and the abilities.
	 *
	 * @param \WP_Post $post Rule.
	 * @return array{id: int, text: string, enabled: bool}
	 */
	public static function to_array( \WP_Post $post ): array {
		return array(
			'id'      => (int) $post->ID,
			'text'    => (string) $post->post_content,
			'enabled' => 'publish' === $post->post_status,
		);
	}

	/**
	 * The list, as GET /admin/rules and flareo/rules-list return it.
	 *
	 * @return array<string, mixed>
	 */
	public static function listing(): array {
		return array(
			'items'     => array_map( array( self::class, 'to_array' ), self::posts() ),
			'total'     => self::total(),
			'max_total' => self::MAX_TOTAL,
			'max_text'  => self::MAX_TEXT,
		);
	}

	/**
	 * Check a text.
	 *
	 * @param mixed $text Text.
	 * @return string|\WP_Error
	 */
	private static function clean_text( $text ) {
		$text = trim( str_replace( array( "\r\n", "\0" ), array( "\n", '' ), is_string( $text ) ? $text : '' ) );
		if ( '' === $text || '' === wp_check_invalid_utf8( $text ) ) {
			return Skills::invalid( 'bad_value', 'text', __( 'Write the rule first.', 'flareo' ) );
		}
		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			return Skills::invalid( 'too_long', 'text', __( 'A rule can be up to 1,000 characters.', 'flareo' ), self::MAX_TEXT );
		}
		return $text;
	}

	/**
	 * The refusal when the enabled rules would total more than MAX_TOTAL.
	 *
	 * @param int $total The total it would be.
	 */
	private static function over( int $total ): \WP_Error {
		return new \WP_Error(
			'rules_total',
			__( 'Rules that are on can\'t be longer than 6,000 characters in total. Shorten a rule or turn one off.', 'flareo' ),
			array(
				'status' => 400,
				'field'  => 'text',
				'total'  => $total,
				'max'    => self::MAX_TOTAL,
			)
		);
	}

	/**
	 * Add a rule at the end, or at a 1-based position.
	 *
	 * @param mixed $text     Text.
	 * @param bool  $enabled  On.
	 * @param int   $position 1-based; 0 = the end.
	 * @return \WP_Post|\WP_Error
	 */
	public static function create( $text, bool $enabled = true, int $position = 0 ) {
		$text = self::clean_text( $text );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$posts = self::posts();
		if ( count( $posts ) >= self::MAX_RULES ) {
			return Skills::invalid( 'rules_max', '', __( 'You have 200 rules, the most a site can have. Delete one to add another.', 'flareo' ) );
		}
		if ( $enabled && self::total() + mb_strlen( $text ) > self::MAX_TOTAL ) {
			return self::over( self::total() + mb_strlen( $text ) );
		}
		$id = Skills::insert(
			array(
				'post_type'    => self::POST_TYPE,
				'post_title'   => wp_html_excerpt( $text, 60 ),
				'post_content' => $text,
				'post_status'  => $enabled ? 'publish' : 'draft',
				'menu_order'   => count( $posts ) + 1,
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( $position > 0 && $position <= count( $posts ) ) {
			$ids = array_map( static fn( \WP_Post $p ): int => (int) $p->ID, $posts );
			array_splice( $ids, $position - 1, 0, array( $id ) );
			self::write_order( $ids );
		}
		return get_post( $id );
	}

	/**
	 * Change a rule's text, on/off or position.
	 *
	 * @param \WP_Post             $post  Rule.
	 * @param array<string, mixed> $input text, enabled, position (1-based).
	 * @return \WP_Post|\WP_Error
	 */
	public static function update( \WP_Post $post, array $input ) {
		$input = array_intersect_key( $input, array_flip( array( 'text', 'enabled', 'position' ) ) );
		if ( array() === $input ) {
			return Skills::invalid( 'bad_value', '', __( 'Send at least one field to change.', 'flareo' ) );
		}
		$text    = (string) $post->post_content;
		$enabled = 'publish' === $post->post_status;
		if ( array_key_exists( 'text', $input ) ) {
			$text = self::clean_text( $input['text'] );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
		}
		if ( array_key_exists( 'enabled', $input ) ) {
			$enabled = (bool) filter_var( $input['enabled'], FILTER_VALIDATE_BOOLEAN );
		}
		$others = self::total() - ( 'publish' === $post->post_status ? mb_strlen( (string) $post->post_content ) : 0 );
		if ( $enabled && $others + mb_strlen( $text ) > self::MAX_TOTAL ) {
			return self::over( $others + mb_strlen( $text ) );
		}
		if ( (string) $post->post_content !== $text || ( 'publish' === $post->post_status ) !== $enabled ) {
			$id = Skills::insert(
				array(
					'ID'           => $post->ID,
					'post_title'   => wp_html_excerpt( $text, 60 ),
					'post_content' => $text,
					'post_status'  => $enabled ? 'publish' : 'draft',
				)
			);
			if ( is_wp_error( $id ) ) {
				return $id;
			}
		}
		if ( array_key_exists( 'position', $input ) ) {
			$ids = array_values( array_diff( array_map( static fn( \WP_Post $p ): int => (int) $p->ID, self::posts() ), array( (int) $post->ID ) ) );
			$at  = max( 1, min( count( $ids ) + 1, (int) $input['position'] ) );
			array_splice( $ids, $at - 1, 0, array( (int) $post->ID ) );
			self::write_order( $ids );
		}
		clean_post_cache( $post->ID );
		return get_post( $post->ID );
	}

	/**
	 * Delete a rule for good.
	 *
	 * @param \WP_Post $post Rule.
	 * @return true|\WP_Error
	 */
	public static function delete( \WP_Post $post ) {
		return wp_delete_post( $post->ID, true ) ? true : new \WP_Error( 'save_failed', __( 'WordPress couldn\'t delete that rule.', 'flareo' ), array( 'status' => 500 ) );
	}

	/**
	 * A new order: every rule's id, once.
	 *
	 * @param mixed $ids Ids.
	 * @return true|\WP_Error
	 */
	public static function reorder( $ids ) {
		$ids  = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		$have = array_map( static fn( \WP_Post $p ): int => (int) $p->ID, self::posts() );
		$a    = $ids;
		$b    = $have;
		sort( $a );
		sort( $b );
		if ( count( $ids ) !== count( array_unique( $ids ) ) || $a !== $b ) {
			return Skills::invalid( 'bad_value', 'ids', __( 'Send every rule\'s id once, in the new order.', 'flareo' ) );
		}
		self::write_order( $ids );
		return true;
	}

	/**
	 * Store menu_order 1..n for these ids (only the ones that change).
	 *
	 * @param array<int> $ids Ids in order.
	 */
	private static function write_order( array $ids ): void {
		global $wpdb;
		foreach ( array_values( $ids ) as $i => $id ) {
			$post = get_post( $id );
			if ( $post && (int) $post->menu_order !== $i + 1 ) {
				// Only the column: wp_update_post() would add a revision and run every save hook per row.
				$wpdb->update( $wpdb->posts, array( 'menu_order' => $i + 1 ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_post_cache( $id );
			}
		}
		do_action( 'p21_flareo_rules_changed' );
	}

	/**
	 * A 404.
	 */
	public static function missing(): \WP_Error {
		return new \WP_Error( 'not_found', __( 'There is no such rule.', 'flareo' ), array( 'status' => 404 ) );
	}
}
