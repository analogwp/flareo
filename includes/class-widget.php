<?php
/**
 * Prints the visitor widget (apps/widget, built to build/widget/).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

defined( 'ABSPATH' ) || exit;

/**
 * One deferred script on the front end; the bubble loads its panel chunk itself on first click. No
 * REST call until the visitor opens it. Nothing per-user in the page, which is cached, except while
 * "Show to admins only" is on: then only admins get the widget (pages are not cached for them) and
 * it carries a REST nonce so the API can tell an admin is asking.
 */
final class Widget {

	/** Inline JSON flags (audit L1): no raw <, >, &, ' or " can end the script tag or open a comment. */
	public const INLINE_JSON = Plugin::INLINE_JSON;

	public const HANDLE = 'flareo-widget';

	/** The embed shortcode (W8, contract §1.6). */
	public const SHORTCODE = 'p21_flareo_chat';

	/** The embed block (W8). WAD ships it in build/block. */
	public const BLOCK = 'p21-flareo/chat';

	/**
	 * Whether the script is enqueued on this request.
	 *
	 * @var bool
	 */
	private static bool $loaded = false;

	/**
	 * Whether an embed rendered on this request.
	 *
	 * @var bool
	 */
	private static bool $embedded = false;

	/**
	 * Register the shortcode and the block (on init).
	 */
	public static function register_embeds(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		/**
		 * Filters the folder of the built embed block (tests).
		 *
		 * @param string $dir Folder with block.json.
		 */
		$dir = (string) Hooks::filter( 'block_dir', P21_FLAREO_DIR . '/build/block' );
		if ( is_readable( $dir . '/block.json' ) && ! \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			register_block_type(
				$dir,
				array(
					'render_callback' => array( self::class, 'render_block' ),
				)
			);
		}
	}

	/**
	 * `[p21_flareo_chat mode="inline|fullscreen" height="600"]`.
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'mode'   => 'inline',
				'height' => '600',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		return self::embed( (string) $atts['mode'], (int) $atts['height'], array( 'class' => 'p21-flareo-chat' ) );
	}

	/**
	 * Server render of the `p21-flareo/chat` block.
	 *
	 * @param array<string, mixed> $attributes Block attributes (mode, height, align).
	 */
	public static function render_block( array $attributes ): string {
		$wrapper = array( 'class' => 'p21-flareo-chat' );
		if ( function_exists( 'get_block_wrapper_attributes' ) && \WP_Block_Supports::$block_to_render ) {
			$wrapper = array( 'raw' => get_block_wrapper_attributes( array( 'class' => 'p21-flareo-chat' ) ) );
		}
		return self::embed( (string) ( $attributes['mode'] ?? 'inline' ), (int) ( $attributes['height'] ?? 600 ), $wrapper );
	}

	/**
	 * The embed markup (contract §1.6), and the widget script for it. An embed renders wherever it is
	 * placed (the placement rules are for the popup only); one chat per page, so the popup stays off.
	 *
	 * @param string                $mode    inline|fullscreen.
	 * @param int                   $height  Pixels, inline only, 320–1200.
	 * @param array<string, string> $wrapper `class`, or `raw` wrapper attributes from the block editor.
	 */
	private static function embed( string $mode, int $height, array $wrapper ): string {
		if ( ! self::should_load() ) {
			return '';
		}
		$mode   = in_array( $mode, array( 'inline', 'fullscreen' ), true ) ? $mode : 'inline';
		$height = min( 1200, max( 320, $height > 0 ? $height : 600 ) );
		if ( self::$loaded && ! self::$embedded ) {
			// The popup's boot data went out already: switch it off for this page.
			wp_add_inline_script( self::HANDLE, 'window.FlareoWidget&&(window.FlareoWidget.popup=false);', 'before' );
		}
		self::$embedded = true;
		self::load();
		$attrs = isset( $wrapper['raw'] ) ? $wrapper['raw'] : 'class="' . esc_attr( $wrapper['class'] ) . '"';
		return sprintf(
			'<div %1$s data-flareo-chat data-mode="%2$s"%3$s></div>',
			$attrs, // Built by get_block_wrapper_attributes() (escaped) or esc_attr() above.
			esc_attr( $mode ),
			'inline' === $mode ? ' data-height="' . esc_attr( (string) $height ) . '"' : ''
		);
	}

	/**
	 * Whether the popup shows on this page (W8 placement rules): all pages, or only singular pages of
	 * chosen post types, never on an excluded post ID.
	 */
	public static function popup_allowed(): bool {
		$placement = (array) Settings::get( 'placement' );
		$id        = is_singular() || is_home() ? (int) get_queried_object_id() : 0;
		if ( $id > 0 && in_array( $id, array_map( 'intval', (array) ( $placement['exclude_ids'] ?? array() ) ), true ) ) {
			return false;
		}
		if ( 'post_types' === ( $placement['where'] ?? 'all' ) ) {
			return is_singular( (array) ( $placement['post_types'] ?? array() ) );
		}
		return true;
	}

	/**
	 * Whether the page's own content has an embed (so the popup is off from the start).
	 */
	public static function embed_in_content(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_post( get_queried_object_id() );
		if ( ! $post ) {
			return false;
		}
		return has_shortcode( (string) $post->post_content, self::SHORTCODE ) || has_block( self::BLOCK, $post );
	}

	/**
	 * Forget this request's state (tests).
	 */
	public static function reset(): void {
		self::$loaded   = false;
		self::$embedded = false;
	}

	/**
	 * Path of the built bubble script, relative to the plugin folder.
	 */
	public static function script_path(): string {
		return 'build/widget/widget.js';
	}

	/**
	 * Whether this front-end request gets the widget.
	 */
	public static function should_load(): bool {
		if ( is_admin() || Plugin::killed() ) {
			return false;
		}
		if ( Settings::get( 'admins_only' ) && ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		/**
		 * Filters whether the widget loads on this page.
		 *
		 * @param bool $load Load it.
		 */
		return (bool) \P21\Flareo\Hooks::filter( 'show_widget', true );
	}

	/**
	 * Enqueue on wp_enqueue_scripts: only on pages where the popup shows or the content has an embed
	 * (contract §1.6: other pages load no Flareo assets). An embed elsewhere (a template part, a
	 * widget) loads the script when it renders.
	 */
	public static function enqueue(): void {
		if ( ! self::should_load() ) {
			return;
		}
		if ( self::embed_in_content() ) {
			self::$embedded = true;
		}
		if ( self::$embedded || self::popup_allowed() ) {
			self::$loaded = false; // A new enqueue run (tests call it more than once).
			self::load();
		}
	}

	/**
	 * Enqueue the script and its boot data once.
	 */
	private static function load(): void {
		if ( self::$loaded || ! is_readable( P21_FLAREO_DIR . '/' . self::script_path() ) ) {
			return;
		}
		self::$loaded = true;
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( self::script_path(), P21_FLAREO_FILE ),
			array(),
			(string) filemtime( P21_FLAREO_DIR . '/' . self::script_path() ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script( self::HANDLE, 'window.FlareoWidget=' . wp_json_encode( self::boot_data(), self::INLINE_JSON ) . ';', 'before' );
	}

	/**
	 * The boot data (contract §1.1), `window.FlareoWidget`.
	 *
	 * @return array<string, mixed>
	 */
	public static function boot_data(): array {
		// The look, so the launcher has its colour and side before /config loads. Settings only:
		// the same for every visitor, so cached pages stay correct.
		$data = array(
			'root'           => esc_url_raw( rest_url( 'p21-flareo/v1/' ) ),
			// §8.5: the teaser and pulse run before the chat opens, so they travel here, not in /config.
			'bot_name'       => Settings::bot_name(),
			'bot_avatar_url' => Team\Avatars::bot_url(), // The teaser shows it before any REST call.
			'teaser'         => array(
				'enabled' => (bool) Settings::get( 'teaser_enabled' ),
				'text'    => Settings::text( 'teaser_text' ),
			),
			'pulse'          => (bool) Settings::get( 'launcher_pulse' ),
			'voice_input'    => (bool) Settings::get( 'voice_input' ), // §19.4: the panel shows the mic only when the browser can, too.
			'brand'          => array(
				'name'          => Settings::brand_name(),
				'font'          => (string) Settings::get( 'font' ),
				'color_light'   => (string) Settings::get( 'color_light' ),
				'color_dark'    => (string) Settings::get( 'color_dark' ),
				// Panel palette and launcher icon (#41); empty colours = the defaults.
				'bg_light'      => (string) Settings::get( 'color_bg_light' ),
				'bg_dark'       => (string) Settings::get( 'color_bg_dark' ),
				'text_light'    => (string) Settings::get( 'color_text_light' ),
				'text_dark'     => (string) Settings::get( 'color_text_dark' ),
				'launcher_icon' => (string) Settings::get( 'launcher_icon' ),
				'scheme'        => (string) Settings::get( 'scheme' ),
				'position'      => (string) Settings::get( 'position' ),
				'offset_x'      => (int) Settings::get( 'offset_x' ),
				'offset_y'      => (int) Settings::get( 'offset_y' ),
				'theme'         => Settings::THEME, // R4: the one theme; the launcher draws with it before /config.
			),
			'popup'          => ! self::$embedded, // Contract §1.1: one chat per page; an embed switches the popup off.
		);
		if ( Settings::get( 'admins_only' ) ) {
			$data['nonce'] = wp_create_nonce( 'wp_rest' );
		}
		// §19.3: the chat box's strings in the site's language (only those that differ from English).
		$i18n = Widget_Strings::translated();
		if ( $i18n ) {
			$data['i18n'] = $i18n;
		}
		return $data;
	}
}
