<?php
/**
 * Flareo's own SEO fields on the front end (Core, always loaded): the title, meta description, noindex and
 * canonical an AI app set through the MCP Server (flareo/seo-update) when the site runs no SEO plugin. They
 * keep printing with the MCP Server off. With an SEO plugin active, it prints its own and Flareo prints none.
 *
 * Stores nothing itself: the values are post meta `_p21_flareo_seo_*`, written by the MCP SEO tools.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

defined( 'ABSPATH' ) || exit;

/**
 * SEO meta.
 */
final class Seo_Meta {

	/** Flareo's own fields: field => post meta key. */
	public const KEYS = array(
		'title'         => '_p21_flareo_seo_title',
		'description'   => '_p21_flareo_seo_description',
		'focus_keyword' => '_p21_flareo_seo_focus_keyword',
		'canonical'     => '_p21_flareo_seo_canonical',
		'noindex'       => '_p21_flareo_seo_noindex',
	);

	/** SEO plugins Flareo can't write to: their constant => name. With one active, Flareo neither writes nor prints. */
	private const OTHERS = array(
		'SEOPRESS_VERSION'          => 'SEOPress',
		'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
		'SLIM_SEO_VER'              => 'Slim SEO',
		'SQ_VERSION'                => 'Squirrly SEO',
	);

	/**
	 * Front-end hooks.
	 */
	public static function hooks(): void {
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 20 );
		add_action( 'wp_head', array( self::class, 'head' ), 1 );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'get_canonical_url', array( self::class, 'canonical' ), 10, 2 );
	}

	/**
	 * Which SEO plugin holds the fields: yoast, rankmath, aioseo, other (an SEO plugin Flareo can't write to),
	 * or flareo (none active). Filterable with p21_flareo_seo_plugin.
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
	public static function other(): string {
		foreach ( self::OTHERS as $constant => $name ) {
			if ( defined( $constant ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Flareo's field for the post being shown, when Flareo holds them.
	 *
	 * @param string $field Field.
	 */
	private static function current( string $field ): string {
		if ( ! is_singular() || 'flareo' !== self::plugin() ) {
			return '';
		}
		return (string) get_post_meta( (int) get_queried_object_id(), self::KEYS[ $field ], true );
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
		$own = (string) get_post_meta( $post->ID, self::KEYS['canonical'], true );
		return '' !== $own ? $own : $url;
	}
}
