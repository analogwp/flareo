<?php
/**
 * The always-on AI API Provider page's own settings (D8 §2, D12): the site's monthly spend cap and
 * "Delete data on uninstall". Core, so they work with the chatbot module off.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Rest;

use P21\Flareo\Features;
use P21\Flareo\Plugin;
use P21\Flareo\Settings;
use P21\Flareo\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * GET and POST /p21-flareo/v1/admin/plugin. Stored where 1.0 keeps them (p21_flareo_settings), so
 * uninstall and the chatbot read them unchanged.
 */
final class Plugin_Controller {

	/** The fields this route reads and writes. */
	private const FIELDS = array( 'delete_on_uninstall', 'budget_month_usd' );

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Routes: manage_options and the REST nonce (cookie auth), as every Flareo admin route.
	 */
	public static function routes(): void {
		register_rest_route(
			Plugin::REST_NS,
			'/admin/plugin',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'save' ),
					'permission_callback' => array( self::class, 'can_manage' ),
				),
			)
		);
	}

	/**
	 * Who may.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET: the two settings, this month's estimated spend, and which modules are on.
	 */
	public static function get(): \WP_REST_Response {
		$features = Features::all();
		return new \WP_REST_Response(
			array(
				'delete_on_uninstall' => (bool) Settings::get( 'delete_on_uninstall' ),
				'budget_month_usd'    => (float) Settings::get( 'budget_month_usd' ),
				'spent_month_usd'     => round( Usage::month_cost(), 2 ), // One option read (the month's counters).
				'modules'             => array(
					'chatbot' => (bool) $features['chatbot'],
					'mcp'     => (bool) $features['mcp'],
				),
			)
		);
	}

	/**
	 * POST: either field, through Settings::update()'s own validation (same messages as 1.0).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( \WP_REST_Request $request ) {
		$input = array_intersect_key( (array) $request->get_json_params(), array_flip( self::FIELDS ) );
		if ( array() === $input ) {
			return new \WP_Error(
				'invalid_setting',
				__( 'Send delete_on_uninstall or budget_month_usd.', 'flareo' ),
				array( 'status' => 400 )
			);
		}
		$updated = Settings::update( $input );
		return is_wp_error( $updated ) ? $updated : self::get();
	}
}
