<?php
/**
 * The AI Chatbot module (D11): the chat box, its REST routes, Knowledge, Conversations' screens, the
 * hand-off mail, Turnstile, the team's avatars and the knowledge index jobs.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Modules;

use P21\Flareo\Knowledge\Index;
use P21\Flareo\Knowledge\Knowledge_Base;
use P21\Flareo\Mail\Transport;
use P21\Flareo\Rest\Admin_Controller;
use P21\Flareo\Rest\Knowledge_Controller;
use P21\Flareo\Rest\Visitor_Controller;
use P21\Flareo\Security\Turnstile;
use P21\Flareo\Team\Avatars;
use P21\Flareo\Team\Profile;
use P21\Flareo\Widget;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by Features::boot() only while the chatbot is on.
 */
final class Chatbot {

	/** The 0.2 corpus job, cleared wherever it may still be scheduled. */
	public const LEGACY_CRON = 'p21_flareo_rebuild_corpus';

	/**
	 * Core's copy of the cron hooks (Features::CRONS) must match the module's.
	 */
	public static function crons(): array {
		return array( Avatars::CRON, Avatars::CRON_SOON, self::LEGACY_CRON );
	}

	/**
	 * The module's hooks.
	 */
	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts', array( Widget::class, 'enqueue' ) );
		add_action( 'init', array( Widget::class, 'register_embeds' ) ); // W8: shortcode and block.
		add_action( 'admin_notices', array( Turnstile::class, 'notices' ) );

		Visitor_Controller::hooks();
		Index::hooks();
		Knowledge_Base::hooks();
		Transport::hooks();
		Avatars::hooks(); // Its init hook schedules the daily refresh again after the module is turned back on.
		Profile::hooks();
	}

	/**
	 * REST routes (§8).
	 */
	public static function register_routes(): void {
		( new Visitor_Controller() )->register_routes();
		( new Admin_Controller() )->register_routes();
		( new Knowledge_Controller() )->register_routes();
	}

	/**
	 * After an update or an activation: the team's avatar copies.
	 */
	public static function version_changed(): void {
		Avatars::refresh_soon();
	}

	/**
	 * Stop every job (the module turned off, or the plugin deactivated). The data stays.
	 */
	public static function stop(): void {
		wp_clear_scheduled_hook( self::LEGACY_CRON );
		Index::unschedule_all();
		wp_clear_scheduled_hook( Avatars::CRON );
		wp_clear_scheduled_hook( Avatars::CRON_SOON );
	}
}
