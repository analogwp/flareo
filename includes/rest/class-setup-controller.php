<?php
/**
 * The Setup wizard's own route (D9, onboarding-spec §2). Core: Setup turns the modules on and off.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Rest;

use P21\Flareo\Admin\Setup;
use P21\Flareo\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET and POST /p21-flareo/v1/admin/setup.
 */
final class Setup_Controller {

	/**
	 * Routes, from Plugin::register_routes(): manage_options and the REST nonce (cookie auth), as every
	 * Flareo admin route.
	 */
	public static function routes(): void {
		register_rest_route(
			Plugin::REST_NS,
			'/admin/setup',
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
	 * GET: modules, progress, done, configured_1_0, user, post_types, home_url.
	 */
	public static function get(): \WP_REST_Response {
		return new \WP_REST_Response( Setup::state() );
	}

	/**
	 * POST {progress?: {step?, skipped?}, done?}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save( \WP_REST_Request $request ) {
		$input = array_intersect_key( (array) $request->get_json_params(), array_flip( array( 'progress', 'done' ) ) );
		if ( array() === $input ) {
			return new \WP_Error( 'invalid_setting', __( 'Send progress or done.', 'flareo' ), array( 'status' => 400 ) );
		}
		$saved = Setup::update( $input );
		return is_wp_error( $saved ) ? $saved : self::get();
	}
}
