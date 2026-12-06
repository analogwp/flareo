<?php
/**
 * The bot's icon in wp-admin (§8.8): the Settings header icon and the icon choices. The menu shows the Flareo AI mark.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Admin;

use P21\Flareo\Settings;
use P21\Flareo\Team\Avatars;

defined( 'ABSPATH' ) || exit;

/**
 * One icon is the bot's identity (`launcher_icon`). The path data comes from the same files the widget
 * build imports (assets/icons/*.svg, and assets/bot-face.svg for `face`), so the admin header and the
 * widget cannot drift apart.
 *
 * The wp-admin menu shows the Flareo AI mark (assets/menu-icon.svg), whatever the bot's icon: one
 * fill colour, so wp-admin's svg-painter tints it for every admin colour scheme.
 */
final class Bot_Icon {

	/** The built-in icons. */
	public const BUILTINS = array( 'assistant', 'face', 'chat', 'sparkles', 'help' );

	/**
	 * Mark colours on the brand disc: warm ink or white, whichever contrasts more (D29 palette v3). The widget's
	 * launcher still uses its 1.0 ink (apps/widget color.ts) until 1.2; both are near-black on the brand colour.
	 */
	private const ON_BRAND = array( '#1e1c18', '#ffffff' );

	/** The widget's default brand colour (R4 "Solar flare" yellow), used while the owner has set none. */
	public const DEFAULT_BRAND = '#ffc531';

	/**
	 * Shapes read from the asset files, by icon.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private static array $shapes = array();

	/**
	 * The icon shown now: the setting, with `image` falling back to `assistant` while there is no copy.
	 */
	public static function current(): string {
		$icon = (string) Settings::get( 'launcher_icon' );
		if ( 'image' === $icon ) {
			return '' !== self::avatar_url() ? 'image' : 'assistant';
		}
		return in_array( $icon, self::BUILTINS, true ) ? $icon : 'assistant';
	}

	/** The Flareo AI mark for the wp-admin menu (one fill colour, tinted by wp-admin). */
	public const MENU_ICON = 'assets/menu-icon.svg';

	/**
	 * The bot's avatar copy, or '' (also while the chatbot, which owns the team's avatars, is off).
	 */
	private static function avatar_url(): string {
		return class_exists( Avatars::class ) ? Avatars::bot_url() : '';
	}

	/**
	 * The add_menu_page() icon: the Flareo AI mark as a base64 SVG data URI ('' if the file is missing).
	 */
	public static function menu_icon(): string {
		$file = P21_FLAREO_DIR . '/' . self::MENU_ICON;
		$svg  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A bundled asset.
		return '' === $svg ? '' : 'data:image/svg+xml;base64,' . base64_encode( trim( $svg ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- wp-admin wants a base64 SVG data URI.
	}

	/**
	 * The Settings header icon (24 px): a built-in on the brand disc, or the round avatar copy.
	 *
	 * @return array{kind: string, url: string}
	 */
	public static function header_icon(): array {
		$icon = self::current();
		if ( 'image' === $icon ) {
			return array(
				'kind' => 'image',
				'url'  => self::avatar_url(),
			);
		}
		return array(
			'kind' => 'builtin',
			'url'  => self::data_uri( self::disc_svg( $icon ) ),
		);
	}

	/**
	 * Every built-in on the brand disc, for the radio choices in Settings.
	 *
	 * @return array<string, string> Data URI by icon.
	 */
	public static function choices(): array {
		$out = array();
		foreach ( self::BUILTINS as $icon ) {
			$out[ $icon ] = self::data_uri( self::disc_svg( $icon ) );
		}
		return $out;
	}

	/**
	 * A built-in on the brand disc, in full colour (24×24).
	 *
	 * @param string $icon Built-in icon.
	 */
	public static function disc_svg( string $icon ): string {
		$brand = self::brand();
		$on    = self::on_brand( $brand );
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="12" fill="' . $brand . '"/>' . self::mark( $icon, $on, $brand, false ) . '</svg>';
	}

	/**
	 * The brand colour of the light scheme (the admin screen is light), #rrggbb: the owner's, else the widget's default.
	 */
	public static function brand(): string {
		$color = strtolower( (string) Settings::get( 'color_light' ) );
		return 1 === preg_match( '/^#[0-9a-f]{6}$/', $color ) ? $color : self::DEFAULT_BRAND;
	}

	/**
	 * The mark colour on a brand colour: whichever of the widget's two text colours contrasts more.
	 *
	 * @param string $brand #rrggbb.
	 */
	public static function on_brand( string $brand ): string {
		return self::ratio( $brand, self::ON_BRAND[0] ) >= self::ratio( $brand, self::ON_BRAND[1] ) ? self::ON_BRAND[0] : self::ON_BRAND[1];
	}

	/**
	 * WCAG contrast ratio of two #rrggbb colours.
	 *
	 * @param string $a Colour.
	 * @param string $b Colour.
	 */
	public static function ratio( string $a, string $b ): float {
		$l = static function ( string $hex ): float {
			$sum = 0.0;
			foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
				$v    = hexdec( substr( $hex, 1 + 2 * $i, 2 ) ) / 255;
				$sum += $weight * ( $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4 );
			}
			return $sum;
		};
		$x = $l( $a );
		$y = $l( $b );
		return ( max( $x, $y ) + 0.05 ) / ( min( $x, $y ) + 0.05 );
	}

	/**
	 * The icon's mark placed inside the 24×24 disc.
	 *
	 * @param string $icon  Built-in icon.
	 * @param string $ink   Colour of the mark.
	 * @param string $back  Colour of details drawn back on the mark (the bot's eyes).
	 * @param bool   $plain No fill attributes at all (the menu mask).
	 */
	private static function mark( string $icon, string $ink, string $back, bool $plain ): string {
		$shape = self::shape( $icon ) ?? self::shape( 'assistant' );
		if ( null === $shape ) {
			return '';
		}
		$fill = $plain ? '' : ' fill="' . $ink . '"';
		if ( 'face' === $shape['type'] ) {
			// The 96-unit avatar scaled to the disc: the bubble in ink, the eyes drawn back as round lines.
			$eyes = '';
			foreach ( $shape['eyes'] as [ $x, $y, $w, $h ] ) {
				$cx    = $x + $w / 2;
				$eyes .= sprintf( '<path d="M%1$s %2$sV%3$s" stroke="%4$s" stroke-width="%5$s" stroke-linecap="round"/>', self::num( $cx ), self::num( $y + $w / 2 ), self::num( $y + $h - $w / 2 ), $back, self::num( $w ) );
			}
			return '<g transform="scale(.25)"><g transform="' . esc_attr( $shape['transform'] ) . '"><path d="' . esc_attr( $shape['d'] ) . '"' . $fill . '/>' . $eyes . '</g></g>';
		}
		$box = (float) $shape['size'];
		if ( 'fill' === $shape['type'] ) {
			// Fill marks (the plugin mark) are drawn for a disc of their own viewBox: scale to fit. The mark's
			// own placement (a transform on its group) and every path of it come along.
			$paths = '';
			foreach ( (array) ( $shape['paths'] ?? array( $shape['d'] ) ) as $d ) {
				$paths .= '<path d="' . esc_attr( (string) $d ) . '"/>';
			}
			$inner = '' !== (string) ( $shape['transform'] ?? '' ) ? '<g transform="' . esc_attr( (string) $shape['transform'] ) . '">' . $paths . '</g>' : $paths;
			return '<g transform="scale(' . self::num( 24 / $box ) . ')"' . ( $plain ? '' : ' fill="' . $ink . '"' ) . '>' . $inner . '</g>';
		}
		// Line icons: 15 units wide in the middle of the disc, the stroke 1.7 units after scaling (about
		// 1.4 px in the 20 px menu).
		$scale = 15 / $box;
		return sprintf(
			'<g transform="translate(4.5 4.5) scale(%1$s)"><path d="%2$s" fill-opacity="0" stroke="%3$s" stroke-width="%4$s" stroke-linecap="round" stroke-linejoin="round"/></g>',
			self::num( $scale ),
			esc_attr( $shape['d'] ),
			$ink,
			self::num( 1.7 / $scale )
		);
	}

	/**
	 * The shape of a built-in from its asset file, or null when the file is missing or unreadable.
	 *
	 * @param string $icon Built-in icon.
	 * @return array<string, mixed>|null
	 */
	public static function shape( string $icon ): ?array {
		if ( array_key_exists( $icon, self::$shapes ) ) {
			return self::$shapes[ $icon ];
		}
		$file                  = 'face' === $icon ? P21_FLAREO_DIR . '/assets/bot-face.svg' : P21_FLAREO_DIR . '/assets/icons/' . $icon . '.svg';
		$svg                   = in_array( $icon, self::BUILTINS, true ) && is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A bundled asset.
		self::$shapes[ $icon ] = '' === $svg ? null : self::parse( $icon, $svg );
		return self::$shapes[ $icon ];
	}

	/**
	 * Forget the cached shapes (tests).
	 */
	public static function flush(): void {
		self::$shapes = array();
	}

	/**
	 * Parse an icon file.
	 *
	 * @param string $icon Icon.
	 * @param string $svg  SVG markup.
	 * @return array<string, mixed>|null
	 */
	private static function parse( string $icon, string $svg ): ?array {
		if ( 'face' === $icon ) {
			if ( ! preg_match( '/<g[^>]*\stransform="([^"]+)"/', $svg, $t ) || ! preg_match( '/<path[^>]*\sd="([^"]+)"/', $svg, $p ) ) {
				return null;
			}
			preg_match_all( '/<rect[^>]*\sx="([\d.]+)"[^>]*\sy="([\d.]+)"[^>]*\swidth="([\d.]+)"[^>]*\sheight="([\d.]+)"/', $svg, $r, PREG_SET_ORDER );
			return array(
				'type'      => 'face',
				'transform' => $t[1],
				'd'         => $p[1],
				'eyes'      => array_map( static fn( array $m ): array => array( (float) $m[1], (float) $m[2], (float) $m[3], (float) $m[4] ), $r ),
			);
		}
		if ( ! preg_match( '/viewBox="0 0 ([\d.]+) [\d.]+"/', $svg, $v ) || ! preg_match( '/<path[^>]*\sd="([^"]+)"/', $svg, $p ) ) {
			return null;
		}
		preg_match_all( '/<path[^>]*\sd="([^"]+)"/', $svg, $all );
		return array(
			'type'      => 1 === preg_match( '/<path[^>]*\sstroke="currentColor"/', $svg ) ? 'stroke' : 'fill',
			'size'      => (float) $v[1],
			'd'         => $p[1],
			'paths'     => $all[1],
			'transform' => 1 === preg_match( '/<g[^>]*\stransform="([^"]+)"/', $svg, $t ) ? $t[1] : '',
		);
	}

	/**
	 * An SVG as a data URI for an <img>.
	 *
	 * @param string $svg SVG markup.
	 */
	private static function data_uri( string $svg ): string {
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- An image data URI.
	}

	/**
	 * A short number for SVG attributes.
	 *
	 * @param float $n Number.
	 */
	private static function num( float $n ): string {
		return rtrim( rtrim( number_format( $n, 4, '.', '' ), '0' ), '.' );
	}
}
