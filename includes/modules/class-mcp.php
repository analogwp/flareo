<?php
/**
 * The MCP Server module (D11, PR 4): OAuth, the endpoint on the MCP Adapter, tools, approvals, the change
 * log and its crons. Core keeps the adapter's default server off whatever this module's state.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Modules;

use P21\Flareo\Mcp\Admin_Ui;
use P21\Flareo\Mcp\Caps;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Self_Test;
use P21\Flareo\Mcp\Tools\Seo_Tools;
use P21\Flareo\Mcp\Server;
use P21\Flareo\Mcp\Rest_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by Features::boot() only while MCP Server is on.
 */
final class Mcp {

	/**
	 * The module's hooks. The endpoint and OAuth wait for plugins_loaded: the adapter loads after Flareo.
	 */
	public static function boot(): void {
		Caps::hooks();
		Rest_Controller::hooks();
		Admin_Ui::hooks();
		Self_Test::hooks();
		Seo_Tools::hooks(); // The SEO fields Flareo keeps when no SEO plugin runs, printed in the page head.
		add_action( 'plugins_loaded', array( Server::class, 'boot' ), 20 );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( Changes::CRON, array( Changes::class, 'daily' ) );
		add_action( OAuth::CRON, array( OAuth::class, 'delete_expired' ) );
	}

	/**
	 * The daily jobs: expire unanswered approvals, apply the change-log retention, drop expired grants.
	 */
	public static function schedule(): void {
		foreach ( self::crons() as $hook ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
			}
		}
	}

	/**
	 * Turned off (D11): every pending approval is declined and logged, so a held change never runs later
	 * by surprise; the jobs stop. Connected apps and the change log are kept.
	 */
	public static function stop(): void {
		Changes::decline_pending( __( 'Declined: MCP Server turned off', 'flareo' ) );
		foreach ( self::crons() as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * The module's cron hooks (Features::CRONS['mcp'] lists the same).
	 *
	 * @return list<string>
	 */
	public static function crons(): array {
		return array( Changes::CRON, OAuth::CRON );
	}
}
