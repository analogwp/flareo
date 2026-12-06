<?php
/**
 * The wp-admin menu and the React app (apps/admin, built to build/admin/).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Admin;

use P21\Flareo\Features;
use P21\Flareo\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Three screens: Settings, Knowledge and Conversations, all manage_options in 1.0 (audit L2). Assets load
 * only on these screens. React comes from WordPress (wp-element), never bundled.
 */
final class Admin_Page {

	public const SLUG          = 'flareo';
	public const CONVERSATIONS = 'flareo-conversations';
	public const KNOWLEDGE     = 'flareo-knowledge';

	/**
	 * Screen hook suffixes, set when the menu is added.
	 *
	 * @var array<string, string>
	 */
	private static array $screens = array();

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( P21_FLAREO_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * The menu.
	 */
	public static function menu(): void {
		// 1.0: every screen is manage_options (contract C2, audit L2), as the REST routes behind them.
		add_menu_page(
			__( 'Flareo AI', 'flareo' ),
			__( 'Flareo AI', 'flareo' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render' ),
			Bot_Icon::menu_icon(), // The Flareo AI mark, tinted by wp-admin.
			81
		);
		self::$screens['settings'] = (string) add_submenu_page( self::SLUG, __( 'Flareo AI settings', 'flareo' ), __( 'Settings', 'flareo' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
		// D11: with the chatbot off, Knowledge and Conversations have no menu item; their old links still
		// open (hidden pages) and show the off-state page.
		$parent = Features::loaded( 'chatbot' ) ? self::SLUG : '';
		// §7.6: between Settings and Conversations, as in the design mockup.
		self::$screens['knowledge']     = (string) add_submenu_page( $parent, __( 'Knowledge', 'flareo' ), __( 'Knowledge', 'flareo' ), 'manage_options', self::KNOWLEDGE, array( self::class, 'render' ) );
		self::$screens['conversations'] = (string) add_submenu_page( $parent, __( 'Conversations', 'flareo' ), __( 'Conversations', 'flareo' ), 'manage_options', self::CONVERSATIONS, array( self::class, 'render' ) );
	}

	/**
	 * The plugin's page slugs.
	 *
	 * @return list<string>
	 */
	public static function slugs(): array {
		return array( self::SLUG, self::KNOWLEDGE, self::CONVERSATIONS );
	}

	/**
	 * The off-state page (D11), drawn by Core with none of the module's code: what is kept, and "Turn on"
	 * for those who may. DSGN's design replaces the markup; the form stays.
	 *
	 * @param string $module The module that is off.
	 * @param string $label  Its name, translated.
	 * @param string $page   The page to come back to.
	 */
	public static function render_off( string $module, string $label, string $page ): void {
		echo '<div class="wrap flareo-off" data-module="' . esc_attr( $module ) . '">';
		/* translators: %s: a feature name such as "AI Chatbot". */
		echo '<h1>' . esc_html( sprintf( __( '%s is turned off', 'flareo' ), $label ) ) . '</h1>';
		echo '<p>' . esc_html__( 'Its code is not running on your site. Its settings and data are kept, so it comes back as it was.', 'flareo' ) . '</p>';
		if ( Features::forced_off( $module ) ) {
			echo '<p>' . esc_html__( 'This site\'s configuration keeps it off (the p21_flareo_features filter or the P21_FLAREO_DISABLE_MODULES constant), so it can\'t be turned on here. Ask whoever manages the site\'s code.', 'flareo' ) . '</p>';
		} elseif ( current_user_can( 'manage_options' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( Features::ACTION . '_' . $module );
			echo '<input type="hidden" name="action" value="' . esc_attr( Features::ACTION ) . '" />';
			echo '<input type="hidden" name="module" value="' . esc_attr( $module ) . '" />';
			echo '<input type="hidden" name="back" value="' . esc_attr( $page ) . '" />';
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Turn on', 'flareo' ) . '</button></p>';
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * The app root.
	 */
	public static function render(): void {
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : self::SLUG; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which screen to show; no action.
		$screen = self::CONVERSATIONS === $page ? 'conversations' : ( self::KNOWLEDGE === $page ? 'knowledge' : 'settings' );
		if ( in_array( $screen, array( 'settings', 'knowledge' ), true ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'flareo' ) );
		}
		if ( ! Features::loaded( 'chatbot' ) ) {
			self::render_off( 'chatbot', __( 'AI Chatbot', 'flareo' ), $page );
			return;
		}
		// 0.2.5: the screen's frame as the app draws it (no "Loading…" text, no layout jump). Its data is in the
		// page already (preload, see enqueue()), so the app replaces this as soon as its script has run.
		printf(
			'<div class="wrap">%4$s<div id="flareo-admin" data-screen="%1$s">%2$s</div><noscript>%3$s</noscript></div>',
			esc_attr( $screen ),
			is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ? self::skeleton( $screen ) : self::failed_notice(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			esc_html__( 'This screen needs JavaScript.', 'flareo' ),
			self::build_notice() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		);
		self::frame_script();
	}

	/**
	 * The stale-build notice, printed by PHP in the page frame (0.2.5, ARCH): it exists for the case where the app is
	 * old or missing, so it must not depend on the app. It sits just before the app's root (an old app replaces
	 * everything inside its root); the frame script moves it into the content column, under the header, whenever any
	 * app version draws its page body. With JS off it stays here, visible. The app skips its own copy. Escaped.
	 */
	public static function build_notice(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		foreach ( Notices::collect() as $notice ) {
			if ( 'build-stale' !== $notice['id'] ) {
				continue;
			}
			$text = (string) preg_replace( '/`([^`]+)`/', '<code>$1</code>', esc_html( (string) $notice['text'] ) );
			// .notice-error/.inline: wp-admin's own styling if Flareo AI's CSS is missing, and common.js leaves it in place.
			return '<div id="flareo-build-notice" class="flareo-admin flareo-build-frame"><div class="notice notice--danger notice-error inline" role="alert"><p>' . $text . '</p></div></div>';
		}
		return '';
	}

	/** How long the app may take to start before the frame says it couldn't load, in milliseconds. */
	public const APP_START_TIMEOUT = 10000;

	/**
	 * The frame the app draws, with Alpha skeleton rows where the content goes: the Flareo AI header, the screen's
	 * title and, on Settings, the tabs and the side panel. Escaped.
	 *
	 * @param string $screen settings|knowledge|conversations.
	 */
	public static function skeleton( string $screen ): string {
		$rows   = static function ( int $n, string $label ): string {
			$widths = array( '', ' skeleton__line--half', '', ' skeleton__line--third', '' );
			$out    = '';
			for ( $i = 0; $i < $n; $i++ ) {
				$out .= '<span class="skeleton__line' . $widths[ $i % 5 ] . '"></span>';
			}
			return '' !== $label
				? '<div class="skeleton" role="status" aria-label="' . esc_attr( $label ) . '">' . $out . '</div>'
				: '<div class="skeleton">' . $out . '</div>';
		};
		$icon   = Bot_Icon::header_icon();
		$header = '<header class="plugin__topbar"><h1 class="plugin__brand"><span class="cluster">'
			. ( '' !== (string) $icon['url'] ? '<img class="brand-mark brand-mark--face" src="' . esc_url( (string) $icon['url'], array( 'http', 'https', 'data' ) ) . '" alt="" width="24" height="24" />' : '' )
			. esc_html__( 'Flareo AI', 'flareo' ) . '</span></h1>'
			// The light/dark switcher as the app draws it (moon in light, sun in dark, by data-theme), inert until the app
			// replaces the frame: no header jump, and the right icon on the first paint.
			. '<div class="plugin__topbar-actions"><span class="plugin__theme-toggle" aria-hidden="true">'
			. '<span class="theme-toggle__icon theme-toggle__icon--moon"><svg class="icon icon--sm" viewBox="0 0 24 24" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3h.393a7.5 7.5 0 0 0 7.92 12.446A9 9 0 1 1 12 2.992z"/></svg></span>'
			. '<span class="theme-toggle__icon theme-toggle__icon--sun"><svg class="icon icon--sm" viewBox="0 0 24 24" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="M8 12a4 4 0 1 0 8 0a4 4 0 1 0-8 0"/><path d="M3 12h1m8-9v1m8 8h1m-9 8v1M5.6 5.6l.7.7m12.1-.7l-.7.7m0 11.4l.7.7m-12.1-.7l-.7.7"/></g></svg></span>'
			. '</span></div></header>';
		$title = static fn( string $text, string $lead ): string => '<div class="card__header"><header class="page-header"><h2 class="page-header__title">' . esc_html( $text ) . '</h2><p class="page-header__lead">' . esc_html( $lead ) . '</p></header></div>';

		if ( 'settings' === $screen ) {
			$tabs = '';
			foreach ( array( __( 'Chat box', 'flareo' ), __( 'Chatbot', 'flareo' ), __( 'Human support', 'flareo' ) ) as $tab ) {
				$tabs .= '<span class="tabs__tab">' . esc_html( $tab ) . '</span>';
			}
			$body = '<div class="plugin__body"><div class="columns"><div class="columns__main"><section class="card card--flush">'
				. $title( __( 'Settings', 'flareo' ), __( 'The chat box on your site: a chatbot that answers from your content, and your team for the rest.', 'flareo' ) )
				. '<nav class="tabs tabs--card tabs--nav" aria-hidden="true">' . $tabs . '</nav>'
				. '<div class="card__body">' . $rows( 8, __( 'Loading settings', 'flareo' ) ) . '</div></section></div>'
				. '<aside class="columns__aside" aria-hidden="true"><section class="card"><div class="card__body">' . $rows( 4, '' ) . '</div></section></aside></div></div>';
		} elseif ( 'knowledge' === $screen ) {
			$body = '<div class="plugin__body plugin__body--full"><section class="card card--flush">'
				. $title( __( 'Knowledge', 'flareo' ), __( 'Notes the chatbot reads before it answers: prices, policies, how-tos. Write them in Markdown, or import .md files.', 'flareo' ) )
				. '<div class="knowledge__notice">' . $rows( 6, __( 'Loading entries', 'flareo' ) ) . '</div></section></div>';
		} else {
			$body = '<div class="plugin__body plugin__body--full"><section class="card card--flush">'
				. $title( __( 'Conversations', 'flareo' ), __( 'Read-only transcripts.', 'flareo' ) )
				. '<div class="card__body">' . $rows( 6, __( 'Loading conversations', 'flareo' ) ) . '</div></section></div>';
		}
		return '<div class="flareo-admin">' . $header . $body . '</div>';
	}

	/**
	 * The message when the app can't run (its script missing, or not started in time). Escaped.
	 */
	public static function failed_notice(): string {
		return '<div class="notice notice-error inline"><p>' . sprintf(
			/* translators: %s: the command, "npm run build". */
			esc_html__( 'This screen couldn\'t load. If you installed Flareo AI from git, run %s in the plugin folder; otherwise reinstall the plugin.', 'flareo' ),
			'<code>npm run build</code>'
		) . '</p></div>';
	}

	/**
	 * A few lines after the frame: the dark mode saved by the app (so the skeleton matches it), and the
	 * fallback when the app hasn't started within APP_START_TIMEOUT (main.tsx sets data-mounted).
	 */
	private static function frame_script(): void {
		$script = sprintf(
			'(function(){var r=document.getElementById("flareo-admin");if(!r)return;var b=document.getElementById("flareo-build-notice");var t="light";try{if(localStorage.getItem("flareo-admin-theme")==="dark")t="dark";}catch(e){}var s=r.querySelector(".flareo-admin");if(s)s.setAttribute("data-theme",t);if(b)b.setAttribute("data-theme",t);if(b&&b.firstElementChild){var n=b.firstElementChild,p=function(){var y=r.querySelector(".plugin__body");if(y){if(n.parentNode!==y)y.insertBefore(n,y.firstChild);}else if(n.parentNode!==b){b.appendChild(n);}};new MutationObserver(p).observe(r,{childList:true,subtree:true});p();}setTimeout(function(){if(!r.dataset.mounted){r.innerHTML=%1$s;}},%2$d);})();',
			wp_json_encode( self::failed_notice(), Plugin::INLINE_JSON ),
			self::APP_START_TIMEOUT
		);
		wp_print_inline_script_tag( $script, array( 'id' => 'flareo-admin-frame' ) );
	}

	/**
	 * The REST paths a screen requests as soon as it starts, exactly as the app asks for them (query keys in
	 * any order: apiFetch normalises both sides).
	 *
	 * @param string $screen settings|knowledge|conversations.
	 * @return list<string>
	 */
	public static function preload_paths( string $screen ): array {
		switch ( $screen ) {
			case 'settings':
				// The provider list (Connection) and the 30-day usage report (Pricing and cost) load with the screen.
				return array( '/p21-flareo/v1/admin/settings', '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/usage' );
			case 'knowledge':
				$paths = array( '/p21-flareo/v1/admin/knowledge?page=1&per_page=20&search=&status=all', '/p21-flareo/v1/admin/index/status' );
				$edit  = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which entry the drawer opens; no action.
				if ( $edit ) {
					$paths[] = '/p21-flareo/v1/admin/knowledge/' . $edit;
				}
				return $paths;
			case 'conversations':
				return array( '/p21-flareo/v1/admin/conversations?page=1&per_page=20&search=&status=' );
		}
		return array();
	}

	/**
	 * Assets on the plugin's screens only.
	 *
	 * @param string $hook Screen hook suffix.
	 */
	public static function enqueue( $hook ): void {
		if ( ! in_array( $hook, self::$screens, true ) || ! Features::loaded( 'chatbot' ) ) {
			return; // The off-state page needs no assets.
		}
		$js = P21_FLAREO_DIR . '/build/admin/admin.js';
		if ( ! is_readable( $js ) ) {
			return;
		}
		if ( ( self::$screens['settings'] ?? '' ) === $hook && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media(); // Settings → the bot → Avatar picks from the Media Library.
		}
		wp_enqueue_script(
			'flareo-admin',
			plugins_url( 'build/admin/admin.js', P21_FLAREO_FILE ),
			array( 'wp-element', 'react-jsx-runtime', 'wp-api-fetch', 'wp-i18n' ),
			(string) filemtime( $js ),
			true
		);
		// §19.3: the admin app's strings from languages/flareo-{locale}-{md5 of build/admin/admin.js}.json, or
		// from WordPress's own language packs folder.
		wp_set_script_translations( 'flareo-admin', 'flareo', P21_FLAREO_DIR . '/languages' );
		// 0.2.5: the screen's first requests are answered from the page (WordPress's own preloading, as the block
		// editor does), so the app draws real content with no extra round trip, which boots WordPress again.
		$preload = self::preload_paths( (string) array_search( $hook, self::$screens, true ) );
		if ( $preload ) {
			wp_add_inline_script(
				'wp-api-fetch',
				sprintf( 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );', wp_json_encode( array_reduce( $preload, 'rest_preload_api_request', array() ), Plugin::INLINE_JSON ) ),
				'after'
			);
		}
		wp_add_inline_script(
			'flareo-admin',
			'window.FlareoAdmin=' . wp_json_encode(
				array(
					'canManage'  => current_user_can( 'manage_options' ),
					'adminUrl'   => admin_url( 'admin.php' ),
					'homeUrl'    => home_url( '/' ),
					'restRoot'   => esc_url_raw( rest_url( 'p21-flareo/v1/' ) ),
					'nonce'      => wp_create_nonce( 'wp_rest' ),
					'botIcon'    => Bot_Icon::header_icon(),
					'botName'    => \P21\Flareo\Settings::bot_name(), // The AI's label in transcripts (no hard-coded name, 0.2.1).
					'widgetI18n' => (object) \P21\Flareo\Widget_Strings::translated(), // The live preview's chat box strings (§19.3).
					'notices'    => Notices::for_screen( (string) array_search( $hook, self::$screens, true ) ), // Shown in the content column, not by admin_notices (0.2.5).
				),
				Plugin::INLINE_JSON
			) . ';',
			'before'
		);
		$css = P21_FLAREO_DIR . '/build/admin/admin.css';
		if ( is_readable( $css ) ) {
			wp_enqueue_style( 'flareo-admin', plugins_url( 'build/admin/admin.css', P21_FLAREO_FILE ), array(), (string) filemtime( $css ) );
		}
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return list<string>
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ), esc_html__( 'Settings', 'flareo' ) ) );
		return $links;
	}
}
