<?php
/**
 * The MCP Server screen's REST API (WAD's UI, design §1–4): state, settings, connected apps, approvals,
 * change log, undo, self-test.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Everything under /p21-flareo/v1/admin/mcp. Administrators (p21_flareo_mcp_approve) see and answer
 * everything; other users who may connect apps (p21_flareo_mcp_connect) see their own apps and changes.
 * Cookie auth with the REST nonce, as every Flareo admin route.
 */
final class Rest_Controller {

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Routes.
	 */
	public static function routes(): void {
		$ns      = Plugin::REST_NS;
		$approve = static fn(): bool => current_user_can( Caps::APPROVE );
		$connect = static fn(): bool => current_user_can( Caps::CONNECT );
		$id      = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		register_rest_route(
			$ns,
			'/admin/mcp',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'state' ),
				'permission_callback' => $connect,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'save_settings' ),
				'permission_callback' => $approve,
				'args'                => array(
					'default_server'   => array( 'type' => 'boolean' ),
					'bypass_approvals' => array( 'type' => 'boolean' ),
					'retention_days'   => array(
						'type' => 'integer',
						'enum' => Mcp_Options::RETENTION,
					),
					'rate_per_minute'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 600,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/others',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( Others::state() ),
					'permission_callback' => $approve,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'save_others' ),
					'permission_callback' => $approve,
					'args'                => array(
						'enabled' => array( 'type' => 'boolean' ),
						'sources' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'boolean' ),
						),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/apps',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'apps' ),
				'permission_callback' => $connect,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/apps/(?P<user>\d+)/(?P<id>[a-f0-9]{16})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( self::class, 'revoke' ),
				'permission_callback' => static fn( \WP_REST_Request $r ): bool => current_user_can( Caps::APPROVE ) || ( current_user_can( Caps::CONNECT ) && get_current_user_id() === (int) $r['user'] ),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/apps/revoke-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'revoke_all' ),
				'permission_callback' => $approve,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/approvals',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'approvals' ),
				'permission_callback' => $approve,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/approvals/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'answer' ),
				'permission_callback' => $approve,
				'args'                => array(
					'id'       => $id,
					'decision' => array(
						'type'     => 'string',
						'enum'     => array( 'approve', 'decline' ),
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/changes',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'changes' ),
				'permission_callback' => $connect,
				'args'                => array(
					'status'   => array(
						'type' => 'string',
						'enum' => array_merge( array( '' ), Changes::STATUSES ),
					),
					'client'   => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'user'     => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'from'     => array(
						'type'    => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
					),
					'to'       => array(
						'type'    => 'string',
						'pattern' => '^(\d{4}-\d{2}-\d{2})?$',
					),
					'search'   => array(
						'type'      => 'string',
						'maxLength' => 200,
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/changes/(?P<id>\d+)/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'undo' ),
				'permission_callback' => $connect,
				'args'                => array(
					'id'    => $id,
					'force' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/self-test',
			array(
				'methods'             => 'POST',
				'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( Self_Test::run() ),
				'permission_callback' => $approve,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/self-test/fix',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'fix' ),
				'permission_callback' => $approve,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/health',
			array(
				'methods'             => 'GET',
				'callback'            => static fn(): \WP_REST_Response => new \WP_REST_Response( Self_Test::health() ),
				'permission_callback' => static fn(): bool => current_user_can( 'view_site_health_checks' ),
			)
		);
	}

	/**
	 * GET /admin/mcp: what the screen draws first.
	 */
	public static function state(): \WP_REST_Response {
		$admin = current_user_can( Caps::APPROVE );
		return new \WP_REST_Response(
			array(
				'url'       => OAuth::resource(),
				'adapter'   => Mcp_Adapter::state() + array( 'install_slug' => Mcp_Adapter::SLUG ),
				'https'     => 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
				'oauth'     => OAuth::at_origin(), // false: a site in a subdirectory connects with an Application Password.
				'settings'  => $admin ? Mcp_Options::all() : null,
				'pending'   => $admin ? count( Approvals::pending() ) : null,
				'can'       => array(
					'approve' => $admin,
					'connect' => current_user_can( Caps::CONNECT ),
				),
				'abilities' => Gateway::catalog(), // D14: what the four tools reach, by class.
				'tools'     => Gateway::TOOLS,
			)
		);
	}

	/**
	 * POST /admin/mcp/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_settings( \WP_REST_Request $request ) {
		$input   = array_intersect_key( (array) $request->get_json_params(), Mcp_Options::DEFAULTS );
		$updated = Mcp_Options::update( $input );
		return is_wp_error( $updated ) ? $updated : new \WP_REST_Response( $updated );
	}

	/**
	 * POST /admin/mcp/others: { enabled?, sources?: { namespace: bool } }. Answers with the new checklist.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_others( \WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'enabled', 'sources' ) as $field ) {
			if ( $request->has_param( $field ) ) {
				$input[ $field ] = $request->get_param( $field ); // Validated and cast by the route's args ("false" is false).
			}
		}
		$updated = Others::update( $input );
		return is_wp_error( $updated ) ? $updated : new \WP_REST_Response( Others::state() );
	}

	/**
	 * GET /admin/mcp/apps: everyone's for an administrator, else the user's own.
	 */
	public static function apps(): \WP_REST_Response {
		return new \WP_REST_Response( OAuth::grants( current_user_can( Caps::APPROVE ) ? 0 : get_current_user_id() ) );
	}

	/**
	 * DELETE /admin/mcp/apps/{user}/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function revoke( \WP_REST_Request $request ) {
		if ( ! OAuth::revoke_grant( (int) $request['user'], (string) $request['id'] ) ) {
			return new \WP_Error( 'not_found', __( 'That app is not connected.', 'flareo' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( array( 'revoked' => true ) );
	}

	/**
	 * POST /admin/mcp/apps/revoke-all: the kill switch.
	 */
	public static function revoke_all(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'revoked' => OAuth::revoke_all() ) );
	}

	/**
	 * GET /admin/mcp/approvals.
	 */
	public static function approvals(): \WP_REST_Response {
		return new \WP_REST_Response( Approvals::pending() );
	}

	/**
	 * POST /admin/mcp/approvals/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function answer( \WP_REST_Request $request ) {
		$result = 'approve' === $request['decision'] ? Approvals::approve( (int) $request['id'] ) : Approvals::decline( (int) $request['id'] );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * GET /admin/mcp/changes: an administrator's filters apply to everyone; others see only their own.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function changes( \WP_REST_Request $request ): \WP_REST_Response {
		$filter = array_intersect_key( $request->get_params(), array_flip( array( 'status', 'client', 'user', 'from', 'to', 'search', 'page', 'per_page' ) ) );
		if ( ! current_user_can( Caps::APPROVE ) ) {
			$filter['user'] = get_current_user_id();
		}
		return new \WP_REST_Response( Changes::query( $filter ) );
	}

	/**
	 * POST /admin/mcp/changes/{id}/undo: the row's own user or an administrator; the post's own checks too.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function undo( \WP_REST_Request $request ) {
		$row = Changes::get( (int) $request['id'] );
		if ( null === $row || ( ! current_user_can( Caps::APPROVE ) && get_current_user_id() !== $row['user_id'] ) ) {
			return new \WP_Error( 'not_found', __( 'No such change.', 'flareo' ), array( 'status' => 404 ) );
		}
		$result = Tools::undo( (int) $request['id'], (bool) $request['force'] );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * POST /admin/mcp/self-test/fix: add WordPress's Authorization line to .htaccess (the admin clicked).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function fix() {
		if ( ! Self_Test::fix_htaccess() ) {
			return new \WP_Error( 'not_fixable', __( 'Flareo AI can\'t change .htaccess here (not Apache, not writable, or the line is already there).', 'flareo' ), array( 'status' => 409 ) );
		}
		return new \WP_REST_Response( Self_Test::run() );
	}
}
