<?php
/**
 * Boot order and hooks.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Mail\Transport;
use P21\Flareo\Team\Avatars;
use P21\Flareo\Team\Profile;
use P21\Flareo\Privacy\Privacy;
use P21\Flareo\Rest\Admin_Controller;
use P21\Flareo\Rest\Visitor_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Wires every part of the plugin to WordPress. Nothing here does work itself.
 */
final class Plugin {

	/** Capability: read transcripts (§9). */
	public const CAP_VIEW = 'p21_flareo_view_logs';

	/** Capability: answer live chats (§9, release 2). */
	public const CAP_REPLY = 'p21_flareo_reply';

	/** The plugin version that last ran on this site. */
	public const VERSION_OPTION = 'p21_flareo_version';

	/** Daily retention purge (§11). */
	public const CRON_PURGE = 'p21_flareo_purge';

	/**
	 * Add the hooks. Runs once, when the plugin file loads.
	 */
	public static function boot(): void {
		add_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ) );
		add_action( 'plugins_loaded', array( Settings::class, 'maybe_migrate' ) );
		// On init, not plugins_loaded: spawn_cron() needs WP_CRON_LOCK_TIMEOUT, defined after plugins_loaded.
		add_action( 'init', array( self::class, 'maybe_version_change' ), 20 );
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( Widget::class, 'enqueue' ) );
		add_action( 'init', array( Widget::class, 'register_embeds' ) ); // W8: shortcode and block.
		add_action( self::CRON_PURGE, array( Privacy::class, 'purge' ) );
		add_action( Privacy::CRON_MORE, array( Privacy::class, 'purge' ) );
		add_action( 'init', array( self::class, 'ensure_purge_scheduled' ), 30 );
		add_action( 'admin_notices', array( \P21\Flareo\Security\Turnstile::class, 'notices' ) );

		Visitor_Controller::hooks();
		Knowledge\Index::hooks();
		Knowledge\Knowledge_Base::hooks();
		Transport::hooks();
		Avatars::hooks();
		Profile::hooks();
		Privacy::hooks();
		Admin_Page::hooks();
		Admin\Build_Check::hooks();
		Admin\Notices::hooks();
	}

	/**
	 * REST routes (§8).
	 */
	public static function register_routes(): void {
		( new Visitor_Controller() )->register_routes();
		( new Admin_Controller() )->register_routes();
		( new Rest\Knowledge_Controller() )->register_routes();
		( new Rest\Providers_Controller() )->register_routes();
	}

	/**
	 * Whether the kill switch is on: the constant or the Settings toggle (§9). The bubble is not
	 * printed and the visitor API answers 503.
	 */
	public static function killed(): bool {
		if ( Config::get( 'DISABLED' ) ) {
			return true;
		}
		return ! Settings::get( 'enabled' );
	}

	/**
	 * After an update (the stored version is older or missing), run the one-off jobs a new version
	 * needs: today, the team's avatar copies. Cheap: one autoloaded option.
	 */
	public static function maybe_version_change(): void {
		$stored = (string) get_option( self::VERSION_OPTION, '' );
		if ( P21_FLAREO_VERSION === $stored ) {
			return;
		}
		update_option( self::VERSION_OPTION, P21_FLAREO_VERSION, true );
		if ( '' === $stored || version_compare( $stored, P21_FLAREO_VERSION, '<' ) ) {
			Avatars::refresh_soon();
		}
		self::clear_legacy_colours();
	}

	/**
	 * The old neutral defaults (#1d1d1f light, #f5f5f7 dark), saved by the alphas, become '' (the
	 * theme's own brand colour), as the widget no longer treats them as "not customised" (WAD #21).
	 */
	public static function clear_legacy_colours(): void {
		$stored = get_option( Settings::OPTION );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$clean = $stored;
		foreach ( array(
			'color_light' => '#1d1d1f',
			'color_dark'  => '#f5f5f7',
		) as $name => $legacy ) {
			if ( isset( $clean[ $name ] ) && strtolower( (string) $clean[ $name ] ) === $legacy ) {
				$clean[ $name ] = '';
			}
		}
		if ( $clean !== $stored ) {
			update_option( Settings::OPTION, $clean );
			Settings::flush();
		}
	}

	/**
	 * The daily purge is rescheduled if it went missing (§10b self-heal).
	 */
	public static function ensure_purge_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_PURGE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PURGE );
		}
	}

	/**
	 * Activation: tables, capabilities, the purge job.
	 */
	public static function activate(): void {
		Schema::install_locked(); // Under the lock: a request racing the activation does not install a second time.
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP_VIEW );
		}
		if ( ! wp_next_scheduled( self::CRON_PURGE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PURGE );
		}
		update_option( self::VERSION_OPTION, P21_FLAREO_VERSION, true );
		self::clear_legacy_colours();
		Avatars::refresh_soon(); // Copies for a team kept from before (deactivate → activate, or an upgrade by upload).
	}

	/**
	 * Deactivation: stop the jobs. Data and capabilities stay (uninstall removes them).
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_PURGE );
		wp_clear_scheduled_hook( Privacy::CRON_MORE );
		wp_clear_scheduled_hook( 'p21_flareo_rebuild_corpus' ); // 0.2 corpus job.
		Knowledge\Index::unschedule_all();
		wp_clear_scheduled_hook( Avatars::CRON );
		wp_clear_scheduled_hook( Avatars::CRON_SOON );
		Admin\Optin::clear_states(); // An opt-in link from before must not work after a reactivation.
	}
}
