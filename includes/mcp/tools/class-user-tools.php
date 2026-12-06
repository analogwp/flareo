<?php
/**
 * User abilities, read only: list and get. No email, login name, password data or other secrets.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Users.
 */
final class User_Tools extends Group {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		return array(
			'flareo/users-list' => self::needs(
				'list_users',
				Tools::def(
					'view',
					__( 'List users', 'flareo' ),
					'List the site\'s users: id, display name, roles, registration date, published posts. Filter by role and search (name). No email addresses or login names.',
					array(
						'role'   => self::text( 'Only this role, e.g. editor.', 50 ),
						'search' => self::text( 'Words in the display name.' ),
					) + self::paging(),
					array(),
					array( self::class, 'items' )
				)
			),
			'flareo/user-get'   => Tools::def(
				'view',
				__( 'Get a user', 'flareo' ),
				'One user: display name, roles, registration date, bio, website, published posts. You can always get yourself; others need the right to list users.',
				array( 'id' => self::id() ),
				array( 'id' ),
				array( self::class, 'get' )
			),
		);
	}

	/**
	 * A user, as the app reads it.
	 *
	 * @param \WP_User $u    User.
	 * @param bool     $full With bio and website.
	 * @return array<string, mixed>
	 */
	private static function item( \WP_User $u, bool $full = false ): array {
		$item = array(
			'id'         => $u->ID,
			'name'       => $u->display_name,
			'roles'      => array_values( $u->roles ),
			'registered' => mysql_to_rfc3339( $u->user_registered ),
			'posts'      => (int) count_user_posts( $u->ID, 'post', true ),
			'archive'    => (string) get_author_posts_url( $u->ID ),
		);
		if ( $full ) {
			$item += array(
				'bio'     => (string) $u->description,
				'website' => (string) $u->user_url,
			);
		}
		return $item;
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input = array() ) {
		$input = (array) $input;
		if ( ! current_user_can( 'list_users' ) ) {
			return self::forbidden( __( 'list users', 'flareo' ) );
		}
		list( $page, $per ) = self::page( $input );
		$search             = trim( (string) ( $input['search'] ?? '' ) );
		$query              = new \WP_User_Query(
			array(
				'role'           => sanitize_key( (string) ( $input['role'] ?? '' ) ),
				'search'         => '' !== $search ? '*' . $search . '*' : '',
				'search_columns' => array( 'display_name' ),
				'number'         => $per,
				'paged'          => $page,
				'orderby'        => 'display_name',
				'count_total'    => true,
			)
		);
		return self::listing( array_map( array( self::class, 'item' ), $query->get_results() ), (int) $query->get_total(), $page, $per );
	}

	/**
	 * Get.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$id = (int) ( (array) $input )['id'];
		if ( get_current_user_id() !== $id && ! current_user_can( 'list_users' ) ) {
			return self::forbidden( __( 'see other users', 'flareo' ) );
		}
		$user = get_userdata( $id );
		if ( ! $user instanceof \WP_User || ( is_multisite() && ! is_user_member_of_blog( $id ) ) ) {
			return self::not_found( __( 'user', 'flareo' ) );
		}
		return self::item( $user, true );
	}
}
