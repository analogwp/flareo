<?php
/**
 * Context → Skills and Rules (D36): the admin routes. manage_options and the REST nonce, as every Flareo
 * admin route; each item saves on its own (no page save bar). Changes here aren't in the MCP change log
 * (only changes made by AI apps are).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Rest;

use P21\Flareo\Plugin;
use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Skills and Rules routes.
 */
final class Skills_Controller {

	/** A skill's slug in a route. */
	private const SLUG = '(?P<slug>[a-z0-9_-]{1,200})';

	/**
	 * Routes, from Plugin::register_routes().
	 */
	public static function routes(): void {
		$can = array( self::class, 'can_manage' );
		register_rest_route(
			Plugin::REST_NS,
			'/admin/skills',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'list_skills' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create_skill' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			Plugin::REST_NS,
			'/admin/skills/' . self::SLUG,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'get_skill' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( self::class, 'update_skill' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'delete_skill' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			Plugin::REST_NS,
			'/admin/skills/' . self::SLUG . '/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'duplicate_skill' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			Plugin::REST_NS,
			'/admin/rules',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'list_rules' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create_rule' ),
					'permission_callback' => $can,
				),
			)
		);
		// Before /admin/rules/{id}: "order" isn't an id.
		register_rest_route(
			Plugin::REST_NS,
			'/admin/rules/order',
			array(
				'methods'             => 'PUT',
				'callback'            => array( self::class, 'reorder_rules' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			Plugin::REST_NS,
			'/admin/rules/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( self::class, 'update_rule' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'delete_rule' ),
					'permission_callback' => $can,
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

	/* ----------------------------------------------------------------- skills */

	/**
	 * GET /admin/skills.
	 */
	public static function list_skills(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'items'  => array_map( static fn( \WP_Post $p ): array => Skills::to_array( $p ), Skills::posts() ),
				'max'    => Skills::MAX_SKILLS,
				'limits' => array(
					'name' => Skills::MAX_NAME,
					'when' => Skills::MAX_WHEN,
					'body' => Skills::MAX_BODY,
				),
			)
		);
	}

	/**
	 * The skill of the route, or a 404.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Post|\WP_Error
	 */
	private static function skill( \WP_REST_Request $request ) {
		$post = Skills::find( (string) $request['slug'] );
		return null === $post ? Skills::missing() : $post;
	}

	/**
	 * GET /admin/skills/{slug}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_skill( \WP_REST_Request $request ) {
		$post = self::skill( $request );
		return is_wp_error( $post ) ? $post : new \WP_REST_Response( Skills::to_array( $post, true ) );
	}

	/**
	 * POST /admin/skills.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_skill( \WP_REST_Request $request ) {
		$post = Skills::create( (array) $request->get_json_params() );
		return is_wp_error( $post ) ? $post : new \WP_REST_Response( Skills::to_array( $post, true ), 201 );
	}

	/**
	 * PUT /admin/skills/{slug}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update_skill( \WP_REST_Request $request ) {
		$post = self::skill( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$post = Skills::update( $post, (array) $request->get_json_params() );
		return is_wp_error( $post ) ? $post : new \WP_REST_Response( Skills::to_array( $post, true ) );
	}

	/**
	 * DELETE /admin/skills/{slug}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_skill( \WP_REST_Request $request ) {
		$post = self::skill( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$done = Skills::delete( $post );
		return is_wp_error( $done ) ? $done : new \WP_REST_Response( array( 'deleted' => (string) $post->post_name ) );
	}

	/**
	 * POST /admin/skills/{slug}/duplicate.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function duplicate_skill( \WP_REST_Request $request ) {
		$post = self::skill( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$copy = Skills::duplicate( $post );
		return is_wp_error( $copy ) ? $copy : new \WP_REST_Response( Skills::to_array( $copy, true ) + array( 'turned_off' => (string) $post->post_name ), 201 );
	}

	/* ----------------------------------------------------------------- rules */

	/**
	 * GET /admin/rules.
	 */
	public static function list_rules(): \WP_REST_Response {
		return new \WP_REST_Response( Rules::listing() );
	}

	/**
	 * The rule of the route, or a 404.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Post|\WP_Error
	 */
	private static function rule( \WP_REST_Request $request ) {
		$post = Rules::find( (int) $request['id'] );
		return null === $post ? Rules::missing() : $post;
	}

	/**
	 * POST /admin/rules: the rule, and the new total.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_rule( \WP_REST_Request $request ) {
		$input = (array) $request->get_json_params();
		$post  = Rules::create( $input['text'] ?? '', ! array_key_exists( 'enabled', $input ) || (bool) filter_var( $input['enabled'], FILTER_VALIDATE_BOOLEAN ) );
		return is_wp_error( $post ) ? $post : new \WP_REST_Response( Rules::to_array( $post ) + array( 'total' => Rules::total() ), 201 );
	}

	/**
	 * PUT /admin/rules/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update_rule( \WP_REST_Request $request ) {
		$post = self::rule( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$post = Rules::update( $post, array_intersect_key( (array) $request->get_json_params(), array_flip( array( 'text', 'enabled' ) ) ) );
		return is_wp_error( $post ) ? $post : new \WP_REST_Response( Rules::to_array( $post ) + array( 'total' => Rules::total() ) );
	}

	/**
	 * DELETE /admin/rules/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_rule( \WP_REST_Request $request ) {
		$post = self::rule( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$done = Rules::delete( $post );
		return is_wp_error( $done ) ? $done : new \WP_REST_Response(
			array(
				'deleted' => (int) $post->ID,
				'total'   => Rules::total(),
			)
		);
	}

	/**
	 * PUT /admin/rules/order { ids }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function reorder_rules( \WP_REST_Request $request ) {
		$done = Rules::reorder( ( (array) $request->get_json_params() )['ids'] ?? null );
		return is_wp_error( $done ) ? $done : new \WP_REST_Response( Rules::listing() );
	}
}
