<?php
/**
 * The module switches (D11): MCP Server, AI Chatbot, AI Admin Assistant.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

defined( 'ABSPATH' ) || exit;

/**
 * Which modules are on, and loading only those. An off module's files are never included: no hooks,
 * routes, crons, assets or blocks. Turning one off keeps its data and stops its jobs; uninstall removes
 * every module's data without loading any module.
 */
final class Features {

	/** The switches: `{ "mcp": bool, "chatbot": bool, "assistant": bool }`. */
	public const OPTION = 'p21_flareo_features';

	/** Set while the chatbot is off and its pending background jobs were deleted. */
	public const JOBS_CLEARED = 'p21_flareo_features_jobs_cleared';

	/** The admin-post action of the off-state page's "Turn on". */
	public const ACTION = 'p21_flareo_features';

	/** Defaults for a new site and for a site upgrading from 1.0.x (both modules in use there too). */
	public const DEFAULTS = array(
		'mcp'       => true,
		'chatbot'   => true,
		'assistant' => false,
	);

	/**
	 * Each module's files, relative to the plugin folder, in load order. The module's own class
	 * (includes/modules/class-{module}.php) comes last. Core never includes any of these.
	 *
	 * @var array<string, list<string>>
	 */
	public const FILES = array(
		'chatbot' => array(
			'includes/security/class-visitor-token.php',
			'includes/security/class-cloudflare.php',
			'includes/security/class-rate-limiter.php',
			'includes/security/class-ask-slots.php',
			'includes/security/class-turnstile.php',
			'includes/knowledge/class-extractor.php',
			'includes/knowledge/class-retriever.php',
			'includes/knowledge/class-corpus-text.php',
			'includes/knowledge/class-vectors.php',
			'includes/knowledge/class-chunks.php',
			'includes/knowledge/class-search.php',
			'includes/knowledge/class-index.php',
			'includes/knowledge/class-knowledge-base.php',
			'includes/ai/class-holdback.php',
			'includes/ai/class-link-filter.php',
			'includes/ai/class-citations.php',
			'includes/ai/class-answerer.php',
			'includes/mail/class-transport.php',
			'includes/mail/class-smtp-check.php',
			'includes/mail/class-mailer.php',
			'includes/team/class-team.php',
			'includes/team/class-avatar-status.php',
			'includes/team/class-avatars.php',
			'includes/team/class-profile.php',
			'includes/rest/class-sse.php',
			'includes/rest/class-visitor-controller.php',
			'includes/rest/class-admin-controller.php',
			'includes/rest/class-knowledge-controller.php',
			'includes/class-widget-strings.php',
			'includes/class-widget.php',
			'includes/modules/class-chatbot.php',
		),
		'mcp'     => array(
			'includes/mcp/class-mask.php',
			'includes/mcp/class-context.php',
			'includes/mcp/class-changes.php',
			'includes/mcp/class-caps.php',
			'includes/mcp/class-oauth.php',
			'includes/mcp/class-consent.php',
			'includes/mcp/class-tools.php',
			'includes/mcp/tools/class-group.php',
			'includes/mcp/tools/class-media-tools.php',
			'includes/mcp/tools/class-term-tools.php',
			'includes/mcp/tools/class-menu-tools.php',
			'includes/mcp/tools/class-comment-tools.php',
			'includes/mcp/tools/class-user-tools.php',
			'includes/mcp/tools/class-post-meta-tools.php',
			'includes/mcp/tools/class-option-tools.php',
			'includes/mcp/tools/class-extension-tools.php',
			'includes/mcp/tools/class-woo-tools.php',
			'includes/mcp/tools/class-chatbot-tools.php',
			'includes/mcp/tools/class-skill-tools.php',
			'includes/mcp/class-others.php',
			'includes/mcp/class-gateway.php',
			'includes/mcp/class-server.php',
			'includes/mcp/class-self-test.php',
			'includes/mcp/class-rest-controller.php',
			'includes/mcp/class-admin-ui.php',
			'includes/modules/class-mcp.php',
		),
	);

	/**
	 * Each module's WP-Cron hooks, which Core clears while the module is off (it may have been turned off
	 * by the filter, the constant or a direct option write, so without its stop()).
	 *
	 * @var array<string, list<string>>
	 */
	public const CRONS = array(
		'chatbot' => array( 'p21_flareo_refresh_avatars', 'p21_flareo_refresh_avatars_soon', 'p21_flareo_rebuild_corpus' ),
		'mcp'     => array( 'p21_flareo_mcp_changes_daily', 'p21_flareo_mcp_grants_daily' ),
	);

	/**
	 * Each module's class: boot(), and stop() for turning it off.
	 *
	 * @var array<string, class-string>
	 */
	private const CLASSES = array(
		'chatbot' => Modules\Chatbot::class,
		'mcp'     => Modules\Mcp::class,
	);

	/**
	 * The modules this request loaded.
	 *
	 * @var list<string>
	 */
	private static array $loaded = array();

	/**
	 * Every switch: the stored option over the defaults, then the `p21_flareo_features` filter, then
	 * the emergency constant `P21_FLAREO_DISABLE_MODULES` (a comma list, e.g. "chatbot").
	 *
	 * @return array<string, bool>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return self::resolve( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * The switches from a stored value, through the filter and the constant.
	 *
	 * @param array<string, mixed> $stored Stored switches.
	 * @return array<string, bool>
	 */
	private static function resolve( array $stored ): array {
		$out = self::DEFAULTS;
		foreach ( $stored as $module => $on ) {
			if ( isset( $out[ $module ] ) ) {
				$out[ $module ] = (bool) $on;
			}
		}
		$filtered = Hooks::filter( 'features', $out );
		foreach ( is_array( $filtered ) ? $filtered : array() as $module => $on ) {
			if ( isset( $out[ $module ] ) ) {
				$out[ $module ] = (bool) $on;
			}
		}
		if ( defined( 'P21_FLAREO_DISABLE_MODULES' ) ) {
			foreach ( array_map( 'trim', explode( ',', (string) constant( 'P21_FLAREO_DISABLE_MODULES' ) ) ) as $module ) {
				if ( isset( $out[ $module ] ) ) {
					$out[ $module ] = false;
				}
			}
		}
		// A module without code in this version (the assistant before 1.2) is never on.
		foreach ( $out as $module => $on ) {
			$out[ $module ] = $on && isset( self::FILES[ $module ] );
		}
		return $out;
	}

	/**
	 * Whether the site's configuration (the filter or the constant) keeps a module off whatever is stored,
	 * so "Turn on" can't work here.
	 *
	 * @param string $module Module.
	 */
	public static function forced_off( string $module ): bool {
		if ( ! isset( self::FILES[ $module ] ) ) {
			return false;
		}
		$on = array_fill_keys( array_keys( self::DEFAULTS ), true );
		return ! ( self::resolve( $on )[ $module ] ?? false );
	}

	/**
	 * Why this site's code keeps a module off, for the off page (D37): the site's own text from the
	 * `p21_flareo_feature_off_reason` filter ( $reason, $module ), plain text, up to 200 characters. '' when none.
	 *
	 * @param string $module Module.
	 */
	public static function forced_reason( string $module ): string {
		$reason = Hooks::filter( 'feature_off_reason', '', $module );
		$reason = is_string( $reason ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $reason ) ) ) : '';
		return mb_substr( $reason, 0, 200 );
	}

	/**
	 * A module's name, translated (the off page and its notices).
	 *
	 * @param string $module Module.
	 */
	public static function label( string $module ): string {
		$labels = array(
			'mcp'       => __( 'MCP Server', 'flareo' ),
			'chatbot'   => __( 'AI Chatbot', 'flareo' ),
			'assistant' => __( 'AI Admin Assistant', 'flareo' ),
		);
		return $labels[ $module ] ?? __( 'Flareo AI', 'flareo' );
	}

	/**
	 * Whether a module is on.
	 *
	 * @param string $module mcp|chatbot|assistant.
	 */
	public static function enabled( string $module ): bool {
		return self::all()[ $module ] ?? false;
	}

	/**
	 * Whether this request loaded a module (it was on when the plugin file ran).
	 *
	 * @param string $module Module.
	 */
	public static function loaded( string $module ): bool {
		return in_array( $module, self::$loaded, true );
	}

	/**
	 * Include and boot the modules that are on. Runs when the plugin file loads, not on plugins_loaded:
	 * Action Scheduler and the MCP Adapter need their files before then (D11, accepted).
	 */
	public static function boot(): void {
		foreach ( self::FILES as $module => $files ) {
			if ( ! self::enabled( $module ) || self::loaded( $module ) ) {
				continue;
			}
			foreach ( $files as $file ) {
				require_once P21_FLAREO_DIR . '/' . $file;
			}
			self::$loaded[] = $module;
			call_user_func( array( self::CLASSES[ $module ], 'boot' ) );
		}
	}

	/**
	 * Stop every loaded module's jobs (plugin deactivation).
	 */
	public static function stop_loaded(): void {
		foreach ( self::$loaded as $module ) {
			call_user_func( array( self::CLASSES[ $module ], 'stop' ) );
		}
	}

	/**
	 * Turn a module on or off. Off: its jobs stop now, while its code is still loaded, and its data
	 * stays. On: the next request loads it, and it schedules its jobs again itself.
	 *
	 * @param string $module Module.
	 * @param bool   $on     On or off.
	 * @return true|\WP_Error
	 */
	public static function set( string $module, bool $on ) {
		if ( ! isset( self::DEFAULTS[ $module ] ) ) {
			return new \WP_Error( 'unknown_module', __( 'There is no such feature.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( $on && ! isset( self::FILES[ $module ] ) ) {
			return new \WP_Error( 'not_available', __( 'This feature is not in this version of Flareo AI yet.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( $on && self::forced_off( $module ) ) {
			return new \WP_Error( 'forced_off', __( 'This site\'s configuration keeps this feature off (the p21_flareo_features filter or the P21_FLAREO_DISABLE_MODULES constant).', 'flareo' ), array( 'status' => 409 ) );
		}
		if ( ! $on && self::loaded( $module ) ) {
			call_user_func( array( self::CLASSES[ $module ], 'stop' ) );
		}
		$stored            = get_option( self::OPTION, array() );
		$stored            = array_intersect_key( array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() ), self::DEFAULTS );
		$stored[ $module ] = $on;
		update_option( self::OPTION, array_map( 'boolval', $stored ), true );
		return true;
	}

	/* ---------------------------------------------------------------- hooks */

	/**
	 * Core hooks: the REST route and the off-state page's form.
	 */
	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'admin_post' ) );
		add_action( 'init', array( self::class, 'clear_off_crons' ), 40 );
	}

	/**
	 * No cron event or pending background job of a module that is off. Cheap: the cron array is autoloaded,
	 * and the Action Scheduler rows are cleared once per change (a marker option, kept only while off).
	 */
	public static function clear_off_crons(): void {
		foreach ( self::CRONS as $module => $hooks ) {
			if ( self::loaded( $module ) ) {
				continue;
			}
			foreach ( $hooks as $hook ) {
				if ( false !== wp_next_scheduled( $hook ) ) {
					wp_clear_scheduled_hook( $hook );
				}
			}
		}
		$cleared = get_option( self::JOBS_CLEARED );
		if ( self::loaded( 'chatbot' ) ) {
			if ( false !== $cleared ) {
				delete_option( self::JOBS_CLEARED ); // On again: clear again after the next off.
			}
			return;
		}
		if ( false === $cleared ) {
			self::clear_jobs();
			update_option( self::JOBS_CLEARED, '1', true );
		}
	}

	/**
	 * Delete the chatbot's pending Action Scheduler jobs straight from its table. Action Scheduler isn't loaded
	 * while the chatbot is off, but another plugin's copy would otherwise run them with no callback.
	 */
	private static function clear_jobs(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_actions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hook LIKE %s AND status = 'pending'", $wpdb->esc_like( 'p21_flareo_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is the site prefix and a constant.
	}

	/**
	 * GET and POST /p21-flareo/v1/features (manage_options; the REST nonce on POST).
	 */
	public static function routes(): void {
		register_rest_route(
			Plugin::REST_NS,
			'/features',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( self::all() ),
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'rest_set' ),
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'args'                => array(
						'module' => array(
							'type'     => 'string',
							'enum'     => array_keys( self::DEFAULTS ),
							'required' => true,
						),
						'on'     => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * POST /features.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_set( \WP_REST_Request $request ) {
		$result = self::set( (string) $request['module'], (bool) $request['on'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( self::all() );
	}

	/** The off page's failed "Turn on" message, per user, for one minute (D37). */
	public const OFF_ERROR = 'p21_flareo_off_error_';

	/**
	 * The off-state page's "Turn on" (admin-post.php, nonce and manage_options), then back to the page:
	 * with &flareo_on={module} when it worked (the app's toast), or &flareo_off_error={module} and the
	 * message in a short-lived transient when it didn't (D37: the off page's danger notice, no bare wp_die()).
	 */
	public static function admin_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Where to go back to and which module; the nonce is checked next, before any change.
		$module = isset( $_POST['module'] ) && is_string( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';
		$back   = isset( $_POST['back'] ) && is_string( $_POST['back'] ) ? sanitize_key( wp_unslash( $_POST['back'] ) ) : '';
		$tab    = isset( $_POST['tab'] ) && is_string( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$nonce  = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $back, Admin\Admin_Page::slugs(), true ) ) {
			$back = Admin\Admin_Page::SLUG;
		}
		$tab = in_array( $tab, Admin\Admin_Page::TABS, true ) ? $tab : '';
		if ( ! isset( self::DEFAULTS[ $module ] ) ) {
			$module = '';
		}
		if ( '' === $module || ! wp_verify_nonce( $nonce, self::ACTION . '_' . $module ) ) {
			$result = new \WP_Error( 'expired', __( 'The link you followed has expired.' ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress's own string.
		} elseif ( ! current_user_can( 'manage_options' ) ) {
			$result = new \WP_Error( 'forbidden', __( 'Sorry, you are not allowed to change Flareo AI features.', 'flareo' ) );
		} else {
			$result = self::set( $module, true );
		}
		if ( is_wp_error( $result ) ) {
			if ( '' !== $module ) { // An unknown module has no off page to read it.
				set_transient( self::OFF_ERROR . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
			}
			wp_safe_redirect( Admin\Admin_Page::url( $back, $tab, array( 'flareo_off_error' => '' === $module ? 'unknown' : $module ) ) );
			exit;
		}
		wp_safe_redirect( Admin\Admin_Page::url( $back, $tab, array( 'flareo_on' => $module ) ) );
		exit;
	}

	/**
	 * The failed "Turn on" message for this user, once (the off page reads it after the redirect).
	 */
	public static function take_off_error(): string {
		$key     = self::OFF_ERROR . get_current_user_id();
		$message = get_transient( $key );
		if ( false === $message ) {
			return '';
		}
		delete_transient( $key );
		return is_string( $message ) ? $message : '';
	}
}
