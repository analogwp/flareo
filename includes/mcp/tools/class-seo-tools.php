<?php
/**
 * SEO abilities (PR 4b-2): a post's SEO title, description, focus keyword, canonical URL and noindex, through
 * the SEO plugin the site runs (Yoast SEO, Rank Math, All in One SEO), or Flareo's own post meta when there is
 * none (printed in the page head then), and an audit of published content.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * SEO.
 */
final class Seo_Tools extends Group {

	/** The fields, as the app reads and writes them. */
	public const FIELDS = array( 'title', 'description', 'focus_keyword', 'canonical', 'noindex' );

	/** Post meta per plugin (Rank Math's robots and AIOSEO's table are handled apart). */
	private const META = array(
		'yoast'    => array(
			'title'         => '_yoast_wpseo_title',
			'description'   => '_yoast_wpseo_metadesc',
			'focus_keyword' => '_yoast_wpseo_focuskw',
			'canonical'     => '_yoast_wpseo_canonical',
			'noindex'       => '_yoast_wpseo_meta-robots-noindex',
		),
		'rankmath' => array(
			'title'         => 'rank_math_title',
			'description'   => 'rank_math_description',
			'focus_keyword' => 'rank_math_focus_keyword',
			'canonical'     => 'rank_math_canonical_url',
			'noindex'       => 'rank_math_robots',
		),
		'flareo'   => array(
			'title'         => '_p21_flareo_seo_title',
			'description'   => '_p21_flareo_seo_description',
			'focus_keyword' => '_p21_flareo_seo_focus_keyword',
			'canonical'     => '_p21_flareo_seo_canonical',
			'noindex'       => '_p21_flareo_seo_noindex',
		),
	);

	/** What the audit flags (search engines cut longer ones; shorter descriptions say little). */
	private const TITLE_MAX       = 60;
	private const DESCRIPTION_MIN = 50;
	private const DESCRIPTION_MAX = 160;
	private const THIN_WORDS      = 300;

	/**
	 * The front end, for Flareo's own fields (only with no SEO plugin: theirs print their own).
	 */
	public static function hooks(): void {
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 20 );
		add_action( 'wp_head', array( self::class, 'head' ), 1 );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'get_canonical_url', array( self::class, 'canonical' ), 10, 2 );
	}

	/** SEO plugins Flareo can't write to: their constant => name. With one active, Flareo neither writes nor prints. */
	private const OTHERS = array(
		'SEOPRESS_VERSION'          => 'SEOPress',
		'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
		'SLIM_SEO_VER'              => 'Slim SEO',
		'SQ_VERSION'                => 'Squirrly SEO',
	);

	/**
	 * Which SEO plugin holds the fields: yoast, rankmath, aioseo, other (an SEO plugin Flareo can't write to),
	 * or flareo (none active). Filterable.
	 */
	public static function plugin(): string {
		$plugin = 'flareo';
		if ( defined( 'WPSEO_VERSION' ) ) {
			$plugin = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			$plugin = 'rankmath';
		} elseif ( defined( 'AIOSEO_VERSION' ) ) {
			$plugin = 'aioseo';
		} elseif ( '' !== self::other() ) {
			$plugin = 'other';
		}
		$plugin = (string) apply_filters( 'p21_flareo_seo_plugin', $plugin );
		if ( 'aioseo' === $plugin && ! class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
			$plugin = 'other'; // Not the All in One SEO Flareo knows.
		}
		return in_array( $plugin, array( 'yoast', 'rankmath', 'aioseo', 'flareo', 'other' ), true ) ? $plugin : 'flareo';
	}

	/**
	 * The name of an active SEO plugin Flareo can't write to, or ''.
	 */
	private static function other(): string {
		foreach ( self::OTHERS as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		return array(
			'flareo/seo-get'    => Tools::def(
				'view',
				__( 'Get SEO fields', 'flareo' ),
				'A post\'s SEO fields: title, description, focus_keyword, canonical, noindex, and which SEO plugin holds them (yoast, rankmath, aioseo, or flareo when none is active). Empty means the plugin\'s default (e.g. the post title).',
				array( 'id' => self::id( 'Post ID.' ) ),
				array( 'id' ),
				array( self::class, 'get' )
			),
			'flareo/seo-update' => Tools::def(
				'edit',
				__( 'Change SEO fields', 'flareo' ),
				'Set one or more SEO fields of a post, in the site\'s SEO plugin: title (keep it under 60 characters), description (50–160), focus_keyword, canonical (a full URL, or "" for the default), noindex. Fields left out stay. Can be undone.',
				array(
					'id'            => self::id( 'Post ID.' ),
					'title'         => self::text( 'SEO title; "" for the default.', 300 ),
					'description'   => self::text( 'Meta description; "" for the default.', 1000 ),
					'focus_keyword' => self::text( 'The focus keyword or phrase.', 255 ),
					'canonical'     => self::text( 'Canonical URL (https://…), or "".', 2000 ),
					'noindex'       => array(
						'type'        => 'boolean',
						'description' => 'true: ask search engines not to index this post.',
					),
				),
				array( 'id' ),
				array( self::class, 'update' ),
				self::undoer( 'undo' ),
				array( Tools::class, 'draft_post' )
			),
			'flareo/seo-audit'  => Tools::def(
				'view',
				__( 'Audit SEO', 'flareo' ),
				'Check published posts for SEO problems: missing or too long/short description, too long title, noindex, duplicate titles, images without alt text, thin content (under 300 words). Pages through post_type (default post), newest first; only items with problems are listed, with a summary.',
				array( 'post_type' => self::text( 'Post type, e.g. post or page.', 20 ) ) + self::paging(),
				array(),
				array( self::class, 'audit' )
			),
		);
	}

	/**
	 * A post the user may work with, or the error.
	 *
	 * @param int    $id  Post ID.
	 * @param string $cap read_post or edit_post.
	 * @return \WP_Post|\WP_Error
	 */
	private static function post( int $id, string $cap ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, Tools::post_types(), true ) ) {
			return self::not_found( __( 'post', 'flareo' ) );
		}
		if ( ! current_user_can( $cap, $post->ID ) ) {
			return self::forbidden( 'edit_post' === $cap ? __( 'edit this post', 'flareo' ) : __( 'read this post', 'flareo' ) );
		}
		return $post;
	}

	/**
	 * The fields as stored now.
	 *
	 * @param int $id Post ID.
	 * @return array{title: string, description: string, focus_keyword: string, canonical: string, noindex: bool}
	 */
	public static function fields( int $id ): array {
		$plugin = self::plugin();
		if ( 'aioseo' === $plugin ) {
			$m = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
			return array(
				'title'         => (string) $m->title,
				'description'   => (string) $m->description,
				'focus_keyword' => self::aioseo_keyword( $m ),
				'canonical'     => (string) $m->canonical_url,
				'noindex'       => ! $m->robots_default && (bool) $m->robots_noindex,
			);
		}
		$keys = self::META[ $plugin ];
		$out  = array();
		foreach ( array( 'title', 'description', 'focus_keyword', 'canonical' ) as $field ) {
			$out[ $field ] = (string) get_post_meta( $id, $keys[ $field ], true );
		}
		if ( 'rankmath' === $plugin ) {
			$out['focus_keyword'] = trim( (string) strtok( $out['focus_keyword'], ',' ) ); // The first is the focus one.
		}
		$noindex        = get_post_meta( $id, $keys['noindex'], true );
		$out['noindex'] = 'rankmath' === $plugin ? in_array( 'noindex', (array) $noindex, true ) : ( 'yoast' === $plugin ? '1' === (string) $noindex : (bool) $noindex );
		return $out;
	}

	/**
	 * All in One SEO's focus keyphrase: its own column (5.x), else the first of its keyphrases.
	 *
	 * @param object $m Its post model.
	 */
	private static function aioseo_keyword( object $m ): string {
		if ( ! empty( $m->focus_keyword ) && is_string( $m->focus_keyword ) ) {
			return $m->focus_keyword;
		}
		$phrases = is_string( $m->keyphrases ?? null ) ? json_decode( $m->keyphrases ) : ( $m->keyphrases ?? null );
		return is_object( $phrases ) && isset( $phrases->focus->keyphrase ) && is_string( $phrases->focus->keyphrase ) ? $phrases->focus->keyphrase : '';
	}

	/**
	 * Why the fields can't be changed here, or null. An All in One SEO older than its patch-style saves resets
	 * every field a save leaves out, so changing one would wipe the others.
	 */
	private static function unwritable(): ?\WP_Error {
		if ( 'other' === self::plugin() ) {
			$name = self::other();
			return new \WP_Error(
				'unsupported',
				'' === $name
					? __( 'The SEO plugin on this site isn\'t one Flareo AI can read or change (it supports Yoast SEO, Rank Math and All in One SEO).', 'flareo' )
					/* translators: %s: an SEO plugin's name. */
					: sprintf( __( 'Flareo AI can\'t read or change %s\'s fields (it supports Yoast SEO, Rank Math and All in One SEO).', 'flareo' ), $name ),
				array( 'status' => 409 )
			);
		}
		if ( 'aioseo' === self::plugin() && ! method_exists( \AIOSEO\Plugin\Common\Models\Post::class, 'applyPatchFields' ) ) {
			return new \WP_Error( 'unsupported', __( 'This version of All in One SEO can\'t be changed safely from here. Update it, then try again.', 'flareo' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Store fields (only the ones given).
	 *
	 * @param int                  $id     Post ID.
	 * @param array<string, mixed> $values Fields.
	 */
	private static function store( int $id, array $values ): void {
		$plugin = self::plugin();
		if ( 'aioseo' === $plugin ) {
			$data = array();
			foreach ( array( 'title', 'description', 'focus_keyword' ) as $field ) {
				if ( array_key_exists( $field, $values ) ) {
					$data[ $field ] = '' === $values[ $field ] ? null : $values[ $field ];
				}
			}
			if ( array_key_exists( 'canonical', $values ) ) {
				$data['canonical_url'] = $values['canonical'];
			}
			if ( array_key_exists( 'noindex', $values ) ) {
				// Its keys, not the columns: default (robots_default) and noindex (robots_noindex). A post's own
				// robots apply only with the default off; turning noindex off goes back to the site's default.
				$data['default'] = ! $values['noindex'];
				$data['noindex'] = (bool) $values['noindex'];
			}
			\AIOSEO\Plugin\Common\Models\Post::savePost( $id, $data );
			return;
		}
		$keys = self::META[ $plugin ];
		foreach ( $values as $field => $value ) {
			if ( 'noindex' === $field ) {
				continue;
			}
			if ( 'rankmath' === $plugin && 'focus_keyword' === $field ) {
				$rest  = array_slice( array_map( 'trim', explode( ',', (string) get_post_meta( $id, $keys[ $field ], true ) ) ), 1 );
				$value = implode( ',', array_filter( array_merge( array( (string) $value ), $rest ), 'strlen' ) ); // Keep the secondary ones.
			}
			if ( '' === $value ) {
				delete_post_meta( $id, $keys[ $field ] );
			} else {
				update_post_meta( $id, $keys[ $field ], wp_slash( (string) $value ) );
			}
		}
		if ( array_key_exists( 'noindex', $values ) ) {
			$noindex = (bool) $values['noindex'];
			if ( 'rankmath' === $plugin ) {
				$robots = get_post_meta( $id, $keys['noindex'], true ); // '' when none yet.
				$robots = array_values( array_diff( array_filter( is_array( $robots ) ? $robots : array(), 'is_string' ), array( 'noindex', 'index', '' ) ) );
				$robots = array_merge( array( $noindex ? 'noindex' : 'index' ), $robots );
				update_post_meta( $id, $keys['noindex'], $robots );
			} elseif ( 'yoast' === $plugin ) {
				update_post_meta( $id, $keys['noindex'], $noindex ? '1' : '2' );
			} elseif ( $noindex ) {
				update_post_meta( $id, $keys['noindex'], '1' );
			} else {
				delete_post_meta( $id, $keys['noindex'] );
			}
		}
	}

	/**
	 * Get.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$post = self::post( (int) ( (array) $input )['id'], 'edit_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$no = self::unwritable();
		if ( null !== $no && 'other' === self::plugin() ) {
			return $no;
		}
		return array(
			'id'         => $post->ID,
			'post_title' => $post->post_title,
			'url'        => (string) get_permalink( $post ),
			'plugin'     => self::plugin(),
			'seo'        => self::fields( $post->ID ),
		);
	}

	/**
	 * Check and clean the fields given.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function clean( array $input ) {
		$out = array();
		foreach ( array( 'title', 'description', 'focus_keyword' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$out[ $field ] = sanitize_text_field( (string) $input[ $field ] );
			}
		}
		if ( array_key_exists( 'canonical', $input ) ) {
			$url = trim( (string) $input['canonical'] );
			// A full http(s) URL; no DNS or port checks (staging and intranet sites have valid canonicals too).
			$parts = '' === $url ? array() : wp_parse_url( $url );
			if ( '' !== $url && ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || '' === (string) ( $parts['host'] ?? '' ) || preg_match( '/\s/', $url ) ) ) {
				return new \WP_Error( 'bad_value', __( 'canonical must be a full http(s) URL, or empty.', 'flareo' ) );
			}
			$out['canonical'] = '' === $url ? '' : esc_url_raw( $url );
		}
		if ( array_key_exists( 'noindex', $input ) ) {
			$out['noindex'] = (bool) $input['noindex'];
		}
		if ( array() === $out ) {
			return new \WP_Error( 'bad_value', __( 'Give at least one field to change.', 'flareo' ) );
		}
		return $out;
	}

	/**
	 * Update.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'], 'edit_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$values = self::clean( $input );
		if ( is_wp_error( $values ) ) {
			return $values;
		}
		$no = self::unwritable();
		if ( null !== $no ) {
			return $no;
		}
		$before = self::fields( $post->ID ) + self::raw( $post->ID );
		self::store( $post->ID, $values );
		$after = self::fields( $post->ID );
		Tools::log(
			array(
				'ability'     => 'flareo/seo-update',
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				/* translators: 1: field names, 2: a post title. */
				'summary'     => sprintf( __( 'Change SEO (%1$s) of “%2$s”', 'flareo' ), implode( ', ', array_keys( $values ) ), $post->post_title ),
				'before'      => $before,
				'after'       => $after,
			)
		);
		return array(
			'id'     => $post->ID,
			'plugin' => self::plugin(),
			'seo'    => $after,
		);
	}

	/**
	 * The plugin's own stored meta for these fields, as it is (null: none), so undo puts back "the plugin's
	 * default" rather than an explicit value (Yoast's noindex '2', Rank Math's ['index']). AIOSEO: none.
	 *
	 * @param int $id Post ID.
	 * @return array{_meta?: array<string, mixed>, _plugin?: string}
	 */
	private static function raw( int $id ): array {
		$plugin = self::plugin();
		if ( ! isset( self::META[ $plugin ] ) ) {
			return array();
		}
		$meta = array();
		foreach ( self::META[ $plugin ] as $key ) {
			$meta[ $key ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : null;
		}
		return array(
			'_meta'   => $meta,
			'_plugin' => $plugin,
		);
	}

	/**
	 * Undo: the earlier fields back, unless they changed again.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$id = (int) $row['object_id'];
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return self::forbidden( __( 'edit this post', 'flareo' ) );
		}
		$ok = self::unwritable() ?? self::unchanged( self::fields( $id ), (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$before = (array) $row['before_data'];
		if ( isset( $before['_meta'] ) && is_array( $before['_meta'] ) && self::plugin() === ( $before['_plugin'] ?? '' ) ) {
			foreach ( self::META[ self::plugin() ] as $key ) {
				$was = $before['_meta'][ $key ] ?? null;
				if ( null === $was ) {
					delete_post_meta( $id, $key );
				} else {
					update_post_meta( $id, $key, is_string( $was ) ? wp_slash( $was ) : $was );
				}
			}
			return true;
		}
		self::store( $id, array_intersect_key( $before, array_flip( self::FIELDS ) ) );
		return true;
	}

	/**
	 * Audit published posts of one type, one page at a time.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function audit( $input = array() ) {
		$input = (array) $input;
		$type  = sanitize_key( (string) ( $input['post_type'] ?? 'post' ) );
		if ( ! in_array( $type, Tools::post_types(), true ) ) {
			return self::not_found( __( 'post type', 'flareo' ) );
		}
		$object = get_post_type_object( $type );
		if ( ! current_user_can( $object->cap->edit_posts ) ) {
			return self::forbidden( __( 'edit these posts', 'flareo' ) );
		}
		if ( 'other' === self::plugin() ) {
			return self::unwritable();
		}
		list( $page, $per ) = self::page( $input );
		$query              = new \WP_Query(
			array(
				'post_type'              => $type,
				'post_status'            => 'publish',
				'posts_per_page'         => $per,
				'paged'                  => $page,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => false,
				'update_post_term_cache' => false,
			)
		);
		$items              = array();
		$titles             = array();
		$counts             = array();
		foreach ( $query->posts as $post ) {
			$seo    = self::fields( $post->ID );
			$title  = '' !== $seo['title'] && ! preg_match( '/%|#\w/', $seo['title'] ) ? $seo['title'] : $post->post_title; // A template (%%title%%, #post_title): the post title.
			$issues = array();
			if ( '' === $seo['description'] ) {
				$issues[] = 'missing_description';
			} elseif ( mb_strlen( $seo['description'] ) > self::DESCRIPTION_MAX ) {
				$issues[] = 'description_too_long';
			} elseif ( mb_strlen( $seo['description'] ) < self::DESCRIPTION_MIN ) {
				$issues[] = 'description_too_short';
			}
			if ( mb_strlen( $title ) > self::TITLE_MAX ) {
				$issues[] = 'title_too_long';
			}
			if ( $seo['noindex'] ) {
				$issues[] = 'noindex';
			}
			$key = strtolower( trim( $title ) );
			if ( isset( $titles[ $key ] ) ) {
				$issues[] = 'duplicate_title';
			}
			$titles[ $key ] = true;
			$missing_alt    = preg_match_all( '/<img\b(?![^>]*\balt=["\'][^"\']+["\'])[^>]*>/i', $post->post_content );
			if ( $missing_alt > 0 ) {
				$issues[] = 'images_missing_alt';
			}
			if ( str_word_count( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ) < self::THIN_WORDS ) {
				$issues[] = 'thin_content';
			}
			foreach ( $issues as $issue ) {
				$counts[ $issue ] = ( $counts[ $issue ] ?? 0 ) + 1;
			}
			if ( array() !== $issues ) {
				$items[] = array(
					'id'                 => $post->ID,
					'title'              => $post->post_title,
					'url'                => (string) get_permalink( $post ),
					'issues'             => $issues,
					'title_length'       => mb_strlen( $title ),
					'description_length' => mb_strlen( $seo['description'] ),
					'images_missing_alt' => (int) $missing_alt,
				);
			}
		}
		$out            = self::listing( $items, (int) $query->found_posts, $page, $per );
		$out['plugin']  = self::plugin();
		$out['checked'] = count( $query->posts );
		$out['summary'] = $counts;
		$out['note']    = 'total counts all published items; items lists only this page\'s ones with issues. duplicate_title compares within this page.';
		return $out;
	}

	/* ------------------------------------------------- the front end (flareo only) */

	/**
	 * Flareo's field for the post being shown, when Flareo holds them.
	 *
	 * @param string $field Field.
	 */
	private static function current( string $field ): string {
		if ( ! is_singular() || 'flareo' !== self::plugin() ) {
			return '';
		}
		return (string) get_post_meta( (int) get_queried_object_id(), self::META['flareo'][ $field ], true );
	}

	/**
	 * The document title.
	 *
	 * @param mixed $title Title so far.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		$own = self::current( 'title' );
		return '' !== $own ? $own : $title;
	}

	/**
	 * The meta description.
	 */
	public static function head(): void {
		$description = self::current( 'description' );
		if ( '' !== $description ) {
			echo '<meta name="description" content="' . esc_attr( $description ) . '" />' . "\n";
		}
	}

	/**
	 * Noindex.
	 *
	 * @param array<string, mixed> $robots Directives.
	 * @return array<string, mixed>
	 */
	public static function robots( $robots ): array {
		$robots = (array) $robots;
		if ( '' !== self::current( 'noindex' ) ) {
			$robots['noindex'] = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}

	/**
	 * The canonical URL.
	 *
	 * @param mixed    $url  URL.
	 * @param \WP_Post $post Post.
	 * @return mixed
	 */
	public static function canonical( $url, $post = null ) {
		if ( 'flareo' !== self::plugin() || ! $post instanceof \WP_Post ) {
			return $url;
		}
		$own = (string) get_post_meta( $post->ID, self::META['flareo']['canonical'], true );
		return '' !== $own ? $own : $url;
	}
}
