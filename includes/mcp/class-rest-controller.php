<?php
/**
 * The MCP Server screen's REST API (WAD's UI, design §1–4): state, settings, connected apps, change log,
 * undo, self-test.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Everything under /p21-flareo/v1/admin/mcp. Administrators (p21_flareo_mcp_manage) see and manage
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
		$manage  = static fn(): bool => current_user_can( Caps::MANAGE );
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
				'permission_callback' => $manage,
				'args'                => array(
					'default_server'  => array( 'type' => 'boolean' ),
					'retention_days'  => array(
						'type' => 'integer',
						'enum' => Mcp_Options::RETENTION,
					),
					'rate_per_minute' => array(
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
					'permission_callback' => $manage,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'save_others' ),
					'permission_callback' => $manage,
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
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'revoke' ),
					'permission_callback' => array( self::class, 'own_or_manage' ),
				),
				// D22: change a connected app's access (Read, Edit or both) without reconnecting.
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'set_access' ),
					'permission_callback' => array( self::class, 'own_or_manage' ),
					'args'                => array(
						'scope' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array(
								'type' => 'string',
								'enum' => array( 'read', 'edit' ),
							),
						),
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/apps/revoke-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'revoke_all' ),
				'permission_callback' => $manage,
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
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			$ns,
			'/admin/mcp/self-test/fix',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'fix' ),
				'permission_callback' => $manage,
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
		$admin = current_user_can( Caps::MANAGE );
		return new \WP_REST_Response(
			array(
				'url'       => OAuth::resource(),
				'adapter'   => Mcp_Adapter::state() + array( 'install_slug' => Mcp_Adapter::SLUG ),
				'https'     => 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
				'oauth'     => OAuth::at_origin(), // false: a site in a subdirectory connects with an Application Password.
				'settings'  => $admin ? Mcp_Options::all() : null,
				'can'       => array(
					'manage'  => $admin,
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
		return new \WP_REST_Response( OAuth::grants( current_user_can( Caps::MANAGE ) ? 0 : get_current_user_id() ) );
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
	 * An app's own user, or an administrator (revoke, change access).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function own_or_manage( \WP_REST_Request $request ): bool {
		return current_user_can( Caps::MANAGE ) || ( current_user_can( Caps::CONNECT ) && get_current_user_id() === (int) $request['user'] );
	}

	/**
	 * POST /admin/mcp/apps/{user}/{id} {scope: ['read', 'edit']}: the app as GET /admin/mcp/apps lists it. It
	 * applies on the app's next call.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function set_access( \WP_REST_Request $request ) {
		$access = OAuth::access( (array) $request['scope'] );
		if ( array() === $access ) {
			return new \WP_Error( 'no_access', __( 'Tick Read, Edit or both.', 'flareo' ), array( 'status' => 400 ) );
		}
		$app = OAuth::set_access( (int) $request['user'], (string) $request['id'], $access );
		if ( null === $app ) {
			return new \WP_Error( 'not_found', __( 'That app is not connected.', 'flareo' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( $app );
	}

	/**
	 * POST /admin/mcp/apps/revoke-all: the kill switch.
	 */
	public static function revoke_all(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'revoked' => OAuth::revoke_all() ) );
	}

	/**
	 * GET /admin/mcp/changes: an administrator's filters apply to everyone; others see only their own.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function changes( \WP_REST_Request $request ): \WP_REST_Response {
		$filter = array_intersect_key( $request->get_params(), array_flip( array( 'status', 'client', 'user', 'from', 'to', 'search', 'page', 'per_page' ) ) );
		if ( ! current_user_can( Caps::MANAGE ) ) {
			$filter['user'] = get_current_user_id();
		}
		$result = Changes::query( $filter );
		foreach ( $result['items'] as &$row ) {
			$row['undoable'] = self::undoable( $row ); // D21: the screen no longer works it out from access classes.
		}
		unset( $row );
		return new \WP_REST_Response( $result );
	}

	/**
	 * Whether a change can be undone from the change log: applied, by an ability that has an undo (not another
	 * plugin's, not an undo itself), and its earlier version was kept.
	 *
	 * @param array<string, mixed> $row A change row.
	 */
	private static function undoable( array $row ): bool {
		if ( Changes::APPLIED !== $row['status'] ) {
			return false;
		}
		$def = Tools::defs()[ (string) $row['ability'] ] ?? null;
		return null !== $def && null !== $def['undo'] && ! ( is_array( $row['before_data'] ) && isset( $row['before_data']['_too_large'] ) );
	}

	/**
	 * POST /admin/mcp/changes/{id}/undo: the row's own user or an administrator; the post's own checks too.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function undo( \WP_REST_Request $request ) {
		$row = Changes::get( (int) $request['id'] );
		if ( null === $row || ( ! current_user_can( Caps::MANAGE ) && get_current_user_id() !== $row['user_id'] ) ) {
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
