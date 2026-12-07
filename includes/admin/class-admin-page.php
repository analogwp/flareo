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
 * The menu (D10, D12): MCP Server (the top level), AI Chatbot (its settings tabs plus Knowledge and
 * Conversations as `&tab=`), AI API Provider. Setup and the 1.0 slugs are hidden pages; the 1.0 ones
 * redirect. All manage_options (audit L2). The chatbot app's assets load only on its page. React comes from
 * WordPress (wp-element), never bundled. Every admin link is built by url() (CI checks it).
 */
final class Admin_Page {

	/** The top level: Connections (D19; tabs mcp|providers|changes). Also Freemius's menu slug, where the opt-in screen lives. */
	public const SLUG = 'flareo';

	/** AI Chatbot: settings tabs (#chat-box, #agent, #human), &tab=knowledge, &tab=conversations. */
	public const CHATBOT = 'flareo-chatbot';

	/** 1.0: AI API Provider (D8). D19: hidden, redirects to Connections → API Providers. */
	public const PROVIDERS = 'flareo-providers';

	/** Context (D19): the AI's context. Tabs abilities|skills|rules; Skills and Rules are "Coming soon" cards in 1.1. */
	public const CONTEXT = 'flareo-context';

	/** Context's tabs (?tab=); no tab is Abilities. */
	public const CONTEXT_TABS = array( 'abilities', 'skills', 'rules' );

	/** Settings (D15): plugin-wide settings (features, plugin data, usage data, setup). Core; always the last item. */
	public const SETTINGS = 'flareo-settings';

	/** Setup (D12): hidden; "Run setup again" and empty states link to it. */
	public const SETUP = 'flareo-setup';

	/** 1.0: hidden, redirects to the AI Chatbot tab (links in sent emails). */
	public const CONVERSATIONS = 'flareo-conversations';

	/** 1.0: hidden, redirects to the AI Chatbot tab. */
	public const KNOWLEDGE = 'flareo-knowledge';

	/** The AI Chatbot page's tabs that are screens of their own. */
	public const TABS = array( 'knowledge', 'conversations' );

	/**
	 * Screen hook suffixes, set when the menu is added.
	 *
	 * @var array<string, string>
	 */
	private static array $screens = array();

	/** Connections' tabs (?tab=, D19). No tab: MCP Server, or API Providers while MCP is off. */
	public const MCP_TABS = array( 'mcp', 'providers', 'changes' );

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( P21_FLAREO_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * An admin page's URL. The only place a Flareo page address is built (D10; a CI test greps for others).
	 *
	 * @param string               $page A slug of this class.
	 * @param string               $tab  An AI Chatbot tab (knowledge|conversations), or ''.
	 * @param array<string, mixed> $args More query args.
	 */
	public static function url( string $page = self::SLUG, string $tab = '', array $args = array() ): string {
		return admin_url( self::path( $page, $tab, $args ) );
	}

	/**
	 * The same, relative to wp-admin (what Freemius's menu settings take).
	 *
	 * @param string               $page A slug of this class.
	 * @param string               $tab  An AI Chatbot tab, or ''.
	 * @param array<string, mixed> $args More query args.
	 */
	public static function path( string $page = self::SLUG, string $tab = '', array $args = array() ): string {
		$query = array( 'page' => $page );
		if ( '' !== $tab ) {
			$query['tab'] = $tab;
		}
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query + $args ) ), 'admin.php' );
	}

	/**
	 * The plugin's page slugs, visible and hidden.
	 *
	 * @return list<string>
	 */
	public static function slugs(): array {
		return array( self::SLUG, self::CONTEXT, self::CHATBOT, self::SETTINGS, self::SETUP, self::PROVIDERS, self::KNOWLEDGE, self::CONVERSATIONS );
	}

	/**
	 * The menu.
	 */
	public static function menu(): void {
		// 1.0: every screen is manage_options (contract C2, audit L2), as the REST routes behind them.
		self::$screens['mcp'] = (string) add_menu_page(
			__( 'Flareo AI', 'flareo' ),
			__( 'Flareo AI', 'flareo' ),
			'manage_options',
			self::SLUG,
			array( self::class, 'render_mcp' ),
			Bot_Icon::menu_icon(), // The Flareo AI mark, tinted by wp-admin.
			81
		);
		// D9: after a new activation, the first visit here (the opt-in answered) goes to Setup once.
		add_action( 'load-' . self::$screens['mcp'], array( Setup::class, 'maybe_redirect' ) );
		// D19: Connections · Context · AI Chatbot · (AI Admin Assistant, 1.2) · Settings.
		add_submenu_page( self::SLUG, __( 'Connections', 'flareo' ), __( 'Connections', 'flareo' ), 'manage_options', self::SLUG, array( self::class, 'render_mcp' ) );
		self::$screens['context'] = (string) add_submenu_page( self::SLUG, __( 'Context', 'flareo' ), __( 'Context', 'flareo' ), 'manage_options', self::CONTEXT, array( self::class, 'render_context' ) );
		self::$screens['chatbot'] = (string) add_submenu_page( self::SLUG, __( 'AI Chatbot', 'flareo' ), __( 'AI Chatbot', 'flareo' ), 'manage_options', self::CHATBOT, array( self::class, 'render' ) );
		// D15: Settings is always the last item; a new page goes above it.
		self::$screens['plugin-settings'] = (string) add_submenu_page( self::SLUG, __( 'Settings', 'flareo' ), __( 'Settings', 'flareo' ), 'manage_options', self::SETTINGS, array( self::class, 'render_settings' ) );
		// Setup (D9): a page of its own, out of the menu.
		self::$screens['setup'] = (string) add_submenu_page( '', __( 'Set up Flareo AI', 'flareo' ), '', 'manage_options', self::SETUP, array( self::class, 'render_setup' ) );
		// Hidden pages (D10, D12): no menu item, the same capability. Each redirects before any output.
		foreach ( array( self::PROVIDERS, self::KNOWLEDGE, self::CONVERSATIONS ) as $hidden ) {
			$hook = add_submenu_page( '', __( 'Flareo AI', 'flareo' ), '', 'manage_options', $hidden, '__return_null' );
			if ( is_string( $hook ) ) {
				add_action( 'load-' . $hook, array( self::class, 'redirect_hidden' ) );
			}
		}
	}

	/**
	 * Where a hidden page goes: Knowledge and Conversations to their AI Chatbot tab, AI API Provider (1.0) to
	 * Connections → API Providers (other query args kept; a conversation's #/<uuid> stays in the browser).
	 */
	public static function redirect_hidden(): void {
		wp_safe_redirect( self::hidden_target() );
		exit;
	}

	/**
	 * The hidden page's target, from the request.
	 */
	public static function hidden_target(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A redirect that keeps the query; no action.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$args = array();
		foreach ( $_GET as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) && ! in_array( $key, array( 'page', 'tab' ), true ) ) {
				$args[ sanitize_key( $key ) ] = sanitize_text_field( wp_unslash( $value ) );
			}
		}
		// phpcs:enable
		return match ( $page ) {
			self::KNOWLEDGE     => self::url( self::CHATBOT, 'knowledge', $args ),
			self::CONVERSATIONS => self::url( self::CHATBOT, 'conversations', $args ),
			self::PROVIDERS     => self::url( self::SLUG, 'providers', $args ),
			default             => self::url( self::CHATBOT, '', $args ),
		};
	}

	/**
	 * Connections' tab, from ?tab=: mcp|providers|changes. 1.1 development builds' "connect" is mcp. No tab (or an
	 * unknown one) opens MCP Server, or API Providers while MCP is off (D19); an explicit mcp or changes tab still
	 * opens, and the app draws its off state there.
	 */
	public static function mcp_tab(): string {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which tab to show; no action.
		if ( 'connect' === $tab ) {
			return 'mcp';
		}
		if ( in_array( $tab, self::MCP_TABS, true ) ) {
			return $tab;
		}
		return Features::loaded( 'mcp' ) ? 'mcp' : 'providers';
	}

	/**
	 * Connections (the top level, D19; Core): the app's mcp screen, its tab from ?tab=. The app always runs here:
	 * API Providers works whatever the modules' state, and the MCP tabs draw their off state. Also forwards the 1.0 Settings hashes (#chat-box, #agent, #human, #setup) from links in
	 * sent emails and bookmarks: kept for at least 1.1 and 1.2 (remove no earlier than 1.3).
	 */
	public static function render_mcp(): void {
		self::legacy_hash_forward();
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'flareo' ) );
		}
		$tab = self::mcp_tab();
		printf(
			'<div class="wrap"><hr class="wp-header-end">%4$s<div id="flareo-admin" data-screen="mcp" data-tab="%1$s">%2$s</div><noscript>%3$s</noscript></div>',
			esc_attr( $tab ),
			is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ? self::skeleton( 'mcp', $tab ) : self::failed_notice(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			esc_html__( 'This screen needs JavaScript.', 'flareo' ),
			self::build_notice() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		);
		self::frame_script();
	}

	/**
	 * The 1.0 hashes on page=flareo go to their AI Chatbot tab (or Setup), before anything else draws.
	 */
	private static function legacy_hash_forward(): void {
		$script = sprintf(
			'(function(){var h=location.hash,c=%1$s,s=%2$s;if(h==="#chat-box"||h==="#agent"||h==="#human"){location.replace(c+h);}else if(h==="#setup"){location.replace(s);}})();',
			wp_json_encode( self::url( self::CHATBOT ), Plugin::INLINE_JSON ),
			wp_json_encode( self::url( self::SETUP ), Plugin::INLINE_JSON )
		);
		wp_print_inline_script_tag( $script, array( 'id' => 'flareo-legacy-hash' ) );
	}

	/**
	 * Context's tab, from ?tab=: abilities|skills|rules (no tab, or an unknown one: abilities).
	 */
	public static function context_tab(): string {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which tab to show; no action.
		return in_array( $tab, self::CONTEXT_TABS, true ) ? $tab : 'abilities';
	}

	/**
	 * Context (D19; Core): the app's context screen, its tab from ?tab=. Skills and Rules are "Coming soon"
	 * cards in 1.1 (owner): no data, no routes. The app draws the MCP-off card on Abilities (the abilities are
	 * MCP Server code until 1.2). .wp-header-end: wp-admin's common.js puts other plugins' notices (Freemius's)
	 * there, above the app, not after the first h1 (the brand, in the top bar).
	 */
	public static function render_context(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'flareo' ) );
		}
		$tab = self::context_tab();
		printf(
			'<div class="wrap"><hr class="wp-header-end">%4$s<div id="flareo-admin" data-screen="context" data-tab="%1$s">%2$s</div><noscript>%3$s</noscript></div>',
			esc_attr( $tab ),
			is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ? self::skeleton( 'context', $tab ) : self::failed_notice(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			esc_html__( 'This screen needs JavaScript.', 'flareo' ),
			self::build_notice() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		);
		self::frame_script();
	}

	/**
	 * Settings (D15): plugin-wide settings, Core, whatever the modules' state. WAD's SettingsScreen
	 * (data-screen="plugin-settings").
	 */
	public static function render_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'flareo' ) );
		}
		printf(
			'<div class="wrap"><hr class="wp-header-end">%3$s<div id="flareo-admin" data-screen="plugin-settings">%1$s</div><noscript>%2$s</noscript></div>',
			is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ? self::skeleton( 'plugin-settings' ) : self::failed_notice(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			esc_html__( 'This screen needs JavaScript.', 'flareo' ),
			self::build_notice() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		);
		self::frame_script();
	}

	/** The Setup wizard's steps (?step=); none is the first. */
	public static function setup_step(): string {
		$step = isset( $_GET['step'] ) && is_string( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which step to show; no action.
		return in_array( $step, Setup::STEPS, true ) ? $step : Setup::STEPS[0];
	}

	/**
	 * Setup (D9, onboarding-spec §2): the wizard, Core, whatever the modules' state.
	 */
	public static function render_setup(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'flareo' ) );
		}
		printf(
			'<div class="wrap"><hr class="wp-header-end">%4$s<div id="flareo-admin" data-screen="setup" data-step="%1$s">%2$s</div><noscript>%3$s</noscript></div>',
			esc_attr( self::setup_step() ),
			is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ? self::skeleton( 'setup' ) : self::failed_notice(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
			esc_html__( 'This screen needs JavaScript.', 'flareo' ),
			self::build_notice() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		);
		self::frame_script();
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
	 * The AI Chatbot page's screen, from its tab: settings|knowledge|conversations.
	 */
	public static function screen(): string {
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which screen to show; no action.
		return in_array( $tab, self::TABS, true ) ? $tab : 'settings';
	}

	/**
	 * The AI Chatbot app root.
	 */
	public static function render(): void {
		$screen = self::screen();
		if ( in_array( $screen, array( 'settings', 'knowledge' ), true ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage these settings.', 'flareo' ) );
		}
		if ( ! Features::loaded( 'chatbot' ) ) {
			self::render_off( 'chatbot', __( 'AI Chatbot', 'flareo' ), self::CHATBOT );
			return;
		}
		// 0.2.5: the screen's frame as the app draws it (no "Loading…" text, no layout jump). Its data is in the
		// page already (preload, see enqueue()), so the app replaces this as soon as its script has run.
		// .wp-header-end: where wp-admin's common.js moves other plugins' notices (not into the top bar).
		printf(
			'<div class="wrap"><hr class="wp-header-end">%4$s<div id="flareo-admin" data-screen="%1$s">%2$s</div><noscript>%3$s</noscript></div>',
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
	 * @param string $screen settings|knowledge|conversations|providers|plugin-settings|setup|mcp.
	 * @param string $tab    The MCP Server page's tab (mcp only).
	 */
	public static function skeleton( string $screen, string $tab = '' ): string {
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
		// D25: a tab's own heading above its cards, as McpScreen and ContextScreen draw it.
		$head = static fn( string $text, string $lead ): string => '<header class="page-header"><h2 class="page-header__title">' . esc_html( $text ) . '</h2><p class="page-header__lead">' . esc_html( $lead ) . '</p></header>';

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
		} elseif ( 'context' === $screen ) {
			// D19: Abilities · Skills · Rules, as the app draws them; Skills and Rules are short cards in 1.1.
			$tabs = array(
				'abilities' => __( 'Abilities', 'flareo' ),
				'skills'    => __( 'Skills', 'flareo' ),
				'rules'     => __( 'Rules', 'flareo' ),
			);
			$tab  = isset( $tabs[ $tab ] ) ? $tab : 'abilities';
			$nav  = '';
			foreach ( $tabs as $id => $label ) {
				$nav .= '<span class="tabs__tab' . ( $id === $tab ? ' tabs__tab--current' : '' ) . '">' . esc_html( $label ) . '</span>';
			}
			// D24: Abilities is the category nav · the table · the other plugins' card (.ab-layout, as ContextScreen draws
			// it), so nothing jumps sideways when the app starts. With MCP Server off the app draws one off card.
			$aside     = current_user_can( 'manage_options' ); // The other plugins' card: administrators only, as the app (canManage).
			$abilities = Features::loaded( 'mcp' )
				? '<div class="ab-layout' . ( $aside ? '' : ' ab-layout--solo' ) . '"><div class="ab-nav" aria-hidden="true">' . $rows( 10, '' ) . '</div>'
					. '<section class="card ab-main"><div class="card__header card__header--stacked"><h3 class="ab-head__title">' . esc_html__( 'All abilities', 'flareo' ) . '</h3></div>'
					. '<div class="card__body">' . $rows( 8, __( 'Loading abilities', 'flareo' ) ) . '</div></section>'
					. ( $aside ? '<aside class="ab-aside" aria-hidden="true"><section class="card"><div class="card__body">' . $rows( 4, '' ) . '</div></section></aside>' : '' ) . '</div>'
				: '<section class="card"><div class="card__body">' . $rows( 2, __( 'Loading abilities', 'flareo' ) ) . '</div></section>';
			$heads     = array(
				'abilities' => array( __( 'Abilities', 'flareo' ), __( 'Everything AI apps can do on this site, limited by each app\'s Read and Edit access and its user\'s role.', 'flareo' ) ),
				'skills'    => array( __( 'Skills', 'flareo' ), __( 'Coming soon: show your AI how a job is done here once, and it repeats it the same way.', 'flareo' ) ),
				'rules'     => array( __( 'Rules', 'flareo' ), __( 'Coming soon: house rules every AI app follows on this site, from your tone of voice to what\'s off-limits.', 'flareo' ) ),
			);
			$body      = '<div class="plugin__body plugin__body--full">' . $head( ...$heads[ $tab ] )
				. ( 'abilities' === $tab ? $abilities : '<section class="card"><div class="card__body">' . $rows( 2, __( 'Loading', 'flareo' ) ) . '</div></section>' )
				. '</div>';
			return '<div class="flareo-admin">' . $header . '<nav class="tabs tabs--nav plugin__pagenav" aria-hidden="true">' . $nav . '</nav>' . $body . '</div>';
		} elseif ( 'plugin-settings' === $screen ) {
			$body = '<div class="plugin__body plugin__body--full"><section class="card card--flush">'
				. $title( __( 'Settings', 'flareo' ), __( 'Settings for the whole plugin: which features are on, your data, usage data and setup.', 'flareo' ) )
				. '<div class="card__body">' . $rows( 6, __( 'Loading settings', 'flareo' ) ) . '</div></section></div>';
			return '<div class="flareo-admin">' . $header . $body . '</div>'; // No page tabs.
		} elseif ( 'setup' === $screen ) {
			$body = '<div class="plugin__body plugin__body--full"><section class="card card--flush">'
				. $title( __( 'Set up Flareo AI', 'flareo' ), __( 'Choose what Flareo AI does on this site. You can change everything later.', 'flareo' ) )
				. '<div class="card__body">' . $rows( 6, __( 'Loading setup', 'flareo' ) ) . '</div></section></div>';
			return '<div class="flareo-admin">' . $header . $body . '</div>'; // No page tabs.
		} elseif ( 'mcp' === $screen ) {
			// Connections (D19): its three tabs, as the app draws them.
			$tabs = array(
				'mcp'       => __( 'MCP Server', 'flareo' ),
				'providers' => __( 'API Providers', 'flareo' ),
				'changes'   => __( 'Change log', 'flareo' ),
			);
			$tab  = isset( $tabs[ $tab ] ) ? $tab : 'mcp';
			$nav  = '';
			foreach ( $tabs as $id => $label ) {
				$nav .= '<span class="tabs__tab' . ( $id === $tab ? ' tabs__tab--current' : '' ) . '">' . esc_html( $label ) . '</span>';
			}
			if ( 'providers' === $tab ) {
				// Main column and the side panel, as ProvidersScreen draws them (.columns, MakerCard): no sideways shift.
				$body = '<div class="plugin__body"><div class="columns"><div class="columns__main"><section class="card card--flush">'
					. $title( __( 'API Providers', 'flareo' ), __( 'Your AI keys, in one place. Each feature picks one of these providers and its own model; the keys stay on this site, encrypted.', 'flareo' ) )
					. '<div class="card__body">' . $rows( 6, __( 'Loading providers', 'flareo' ) ) . '</div></section></div>'
					. '<aside class="columns__aside" aria-hidden="true"><section class="card"><div class="card__body">' . $rows( 4, '' ) . '</div></section></aside></div></div>';
			} else {
				$body = '<div class="plugin__body plugin__body--full">'
					. ( 'changes' === $tab
						? $head( __( 'Change log', 'flareo' ), __( 'Every change your AI apps made on this site, before and after, with Undo for most of them.', 'flareo' ) )
						: $head( __( 'MCP Server', 'flareo' ), __( 'Approve the AI apps that can work on this site, choose Read, Edit or both, and revoke any time.', 'flareo' ) ) )
					. '<section class="card"><div class="card__body">' . $rows( 6, __( 'Loading', 'flareo' ) ) . '</div></section></div>';
			}
			return '<div class="flareo-admin">' . $header . '<nav class="tabs tabs--nav plugin__pagenav" aria-hidden="true">' . $nav . '</nav>' . $body . '</div>';
		} else {
			$body = '<div class="plugin__body plugin__body--full"><section class="card card--flush">'
				. $title( __( 'Conversations', 'flareo' ), __( 'Read-only transcripts.', 'flareo' ) )
				. '<div class="card__body">' . $rows( 6, __( 'Loading conversations', 'flareo' ) ) . '</div></section></div>';
		}
		// The AI Chatbot page's own tabs, as ui.tsx ChatbotNav draws them: no jump when the app mounts.
		$nav = '';
		foreach (
			array(
				'settings'      => __( 'Settings', 'flareo' ),
				'knowledge'     => __( 'Knowledge', 'flareo' ),
				'conversations' => __( 'Conversations', 'flareo' ),
			) as $id => $label
		) {
			$nav .= '<span class="tabs__tab' . ( $id === $screen ? ' tabs__tab--current' : '' ) . '">' . esc_html( $label ) . '</span>';
		}
		$nav = '<nav class="tabs tabs--nav plugin__pagenav" aria-hidden="true">' . $nav . '</nav>';
		return '<div class="flareo-admin">' . $header . $nav . $body . '</div>';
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
	 * @param string $screen settings|knowledge|conversations|plugin-settings|setup|mcp|context.
	 * @param string $tab    Connections' tab (mcp): mcp|providers|changes; Context's (context): abilities|skills|rules.
	 * @return list<string>
	 */
	public static function preload_paths( string $screen, string $tab = '' ): array {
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
			case 'plugin-settings':
				return array( '/p21-flareo/v1/features', '/p21-flareo/v1/admin/plugin' );
			case 'setup':
				return Features::loaded( 'mcp' )
					? array( '/p21-flareo/v1/admin/setup', '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/mcp' )
					: array( '/p21-flareo/v1/admin/setup', '/p21-flareo/v1/admin/providers' );
			case 'mcp':
				// Connections (D19). API Providers is Core; the MCP tabs have no routes while MCP is off (their off state).
				if ( 'providers' === $tab ) {
					return array( '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/plugin' );
				}
				if ( ! Features::loaded( 'mcp' ) ) {
					return array();
				}
				return array(
					'/p21-flareo/v1/admin/mcp',
					'changes' === $tab ? '/p21-flareo/v1/admin/mcp/changes?page=1&per_page=20&status=' : '/p21-flareo/v1/admin/mcp/apps',
				);
			case 'context':
				// Abilities, and the other plugins' abilities block below it (MCP's route, D19). Skills and Rules: no data.
				if ( in_array( $tab, array( 'skills', 'rules' ), true ) ) {
					return array();
				}
				return Features::loaded( 'mcp' )
					? array( '/p21-flareo/v1/admin/context/abilities', '/p21-flareo/v1/admin/mcp/others' )
					: array( '/p21-flareo/v1/admin/context/abilities' );
		}
		return array();
	}

	/**
	 * D36: the Skills and Rules tabs are a lazy chunk (build/admin-skills/skills.js) that admin.js injects itself,
	 * so WordPress never prints its translations. Its handle is registered (never enqueued) only to find its
	 * language file, and the strings are merged into the 'flareo' domain before admin.js runs, as
	 * WP_Scripts::print_translations() does.
	 *
	 * @param string $ver The admin app's version (the chunk shares it).
	 */
	private static function skills_chunk_translations( string $ver ): void {
		$handle = 'flareo-admin-skills';
		wp_register_script( $handle, plugins_url( 'build/admin-skills/skills.js', P21_FLAREO_FILE ), array( 'flareo-admin' ), $ver, true );
		wp_set_script_translations( $handle, 'flareo', P21_FLAREO_DIR . '/languages' );
		$json = load_script_textdomain( $handle, 'flareo', P21_FLAREO_DIR . '/languages' );
		if ( is_string( $json ) && '' !== $json ) {
			wp_add_inline_script( 'flareo-admin', "( function( domain, translations ) { var localeData = translations.locale_data[ domain ] || translations.locale_data.messages; localeData[''].domain = domain; wp.i18n.setLocaleData( localeData, domain ); } )( 'flareo', {$json} );", 'before' );
		}
	}

	/**
	 * Assets on the plugin's screens only.
	 *
	 * @param string $hook Screen hook suffix.
	 */
	public static function enqueue( $hook ): void {
		$tab = '';
		if ( ( self::$screens['context'] ?? '' ) === $hook ) {
			$screen = 'context'; // Core (D19): the app draws the MCP-off card.
			$tab    = self::context_tab();
		} elseif ( ( self::$screens['plugin-settings'] ?? '' ) === $hook ) {
			$screen = 'plugin-settings'; // Core (D15).
		} elseif ( ( self::$screens['setup'] ?? '' ) === $hook ) {
			$screen = 'setup'; // Core (D9): whatever the modules' state.
		} elseif ( ( self::$screens['mcp'] ?? '' ) === $hook ) {
			$screen = 'mcp'; // Connections, Core (D19): API Providers always works; the MCP tabs draw their off state.
			$tab    = self::mcp_tab();
		} elseif ( ( self::$screens['chatbot'] ?? '' ) === $hook && Features::loaded( 'chatbot' ) ) {
			$screen = self::screen();
		} else {
			return; // No app here; the chatbot's off-state page needs no assets.
		}
		$chatbot = Features::loaded( 'chatbot' );
		$js      = P21_FLAREO_DIR . '/build/admin/admin.js';
		if ( ! is_readable( $js ) ) {
			return;
		}
		if ( 'settings' === $screen && current_user_can( 'upload_files' ) ) {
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
		if ( 'context' === $screen ) {
			self::skills_chunk_translations( (string) filemtime( $js ) );
		}
		// 0.2.5: the screen's first requests are answered from the page (WordPress's own preloading, as the block
		// editor does), so the app draws real content with no extra round trip, which boots WordPress again.
		$preload = self::preload_paths( $screen, $tab );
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
					'userLogin'  => wp_get_current_user()->user_login, // MCP Server's WP-CLI step: wp mcp-adapter serve --user=<login>.
					'adminUrl'   => admin_url( 'admin.php' ),
					'homeUrl'    => home_url( '/' ),
					'restRoot'   => esc_url_raw( rest_url( 'p21-flareo/v1/' ) ),
					'nonce'      => wp_create_nonce( 'wp_rest' ),
					'botIcon'    => Bot_Icon::header_icon(),
					'botName'    => \P21\Flareo\Settings::bot_name(), // The AI's label in transcripts (no hard-coded name, 0.2.1).
					'widgetI18n' => $chatbot ? (object) \P21\Flareo\Widget_Strings::translated() : new \stdClass(), // The live preview's chat box strings (§19.3); the chatbot's code.
					'notices'    => Notices::for_screen( $screen ), // Shown in the content column, not by admin_notices (0.2.5).
					// D19: which modules run (the tabs' off states), and which this site's code keeps off (no "Turn on").
					'modules'    => array(
						'mcp'       => Features::loaded( 'mcp' ),
						'chatbot'   => $chatbot,
						'assistant' => Features::loaded( 'assistant' ),
					),
					'forcedOff'  => array(
						'mcp'       => Features::forced_off( 'mcp' ),
						'chatbot'   => Features::forced_off( 'chatbot' ),
						'assistant' => Features::forced_off( 'assistant' ),
					),
				),
				Plugin::INLINE_JSON
			) . ';',
			'before'
		);
		$css = P21_FLAREO_DIR . '/build/admin/admin.css';
		if ( is_readable( $css ) ) {
			wp_enqueue_style( 'flareo-admin', plugins_url( 'build/admin/admin.css', P21_FLAREO_FILE ), array(), (string) filemtime( $css ) );
			// Freemius hangs its plugin-name label below its notice (absolute, in a 30 px margin); on a narrow screen
			// it wraps to two lines and covers the app's top bar. One line here, cut with an ellipsis.
			wp_add_inline_style( 'flareo-admin', '.wrap>.fs-notice label.fs-plugin-title{max-width:calc(100% - 40px);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}' );
		}
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return list<string>
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'flareo' ) ) );
		return $links;
	}
}
