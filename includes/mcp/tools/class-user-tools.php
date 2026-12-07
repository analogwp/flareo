<?php
/**
 * User abilities: list and get (Read; no email, login name or password data), and (D31) create, update and
 * delete with wp-admin's own rules: WordPress capabilities decide, and the guards of the Users screen apply
 * (not yourself, not the last administrator, only roles you can assign). A password is never returned or
 * logged.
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
			'flareo/users-list'  => self::needs(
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
			'flareo/user-get'    => Tools::def(
				'view',
				__( 'Get a user', 'flareo' ),
				'One user: display name, roles, registration date, bio, website, published posts. You can always get yourself; others need the right to list users.',
				array( 'id' => self::id() ),
				array( 'id' ),
				array( self::class, 'get' )
			),
			'flareo/user-create' => self::needs(
				'create_users',
				Tools::def(
					'edit',
					__( 'Create a user', 'flareo' ),
					'Creates a user: login and email (required), role (the site\'s default role if not sent), display, first and last name, website and bio. WordPress sends its standard new-user email unless `notify` is false. `password` is optional; without one, WordPress makes one and the user sets their own from the email link (with `notify` false and no password, they can\'t sign in until a password is set or a reset link is sent). The password is never returned or logged. A role other than the default needs the right to promote users, and only roles you can assign are allowed. Returns the new user\'s id, display name and roles. Undo deletes the user and gives any posts they wrote to you.',
					array(
						'login'    => self::text( 'Login name: letters, numbers, spaces and . - _ @ only. Can\'t be changed later.', 60 ),
						'email'    => self::text( 'Email address.', 100 ),
						'role'     => self::text( 'Role, e.g. editor. The site\'s default role when left out.', 50 ),
						'password' => self::text( 'A password. Never returned or logged.', 255 ),
						'notify'   => array(
							'type'        => 'boolean',
							'description' => 'Send WordPress\'s new-user email (default true).',
						),
					) + self::profile_props(),
					array( 'login', 'email' ),
					array( self::class, 'create' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/user-update' => Tools::def(
				'edit',
				__( 'Update a user', 'flareo' ),
				'Changes a user\'s display, first or last name, nickname, email, website, bio or role (send only what changes). Can set a new `password` (never returned or logged) or send a reset email with `send_reset_link: true`. You can\'t change your own email, password or role, give a role you can\'t assign, or demote the last administrator. Undo puts back the earlier fields and role; a password change can\'t be undone.',
				array(
					'id'              => self::id( 'The user ID.' ),
					'nickname'        => self::text( 'Nickname.', 250 ),
					'email'           => self::text( 'Email address.', 100 ),
					'role'            => self::text( 'New role, e.g. editor.', 50 ),
					'password'        => self::text( 'A new password. Never returned or logged; can\'t be undone.', 255 ),
					'send_reset_link' => array(
						'type'        => 'boolean',
						'description' => 'Email the user a password reset link.',
					),
				) + self::profile_props(),
				array( 'id' ),
				array( self::class, 'update' ),
				self::undoer( 'undo' )
			),
			'flareo/user-delete' => Tools::def(
				'permanent',
				__( 'Delete a user', 'flareo' ),
				'Deletes a user for good. If they have posts or other content, `reassign_to` (a user id) is required, and their content moves to that user, as in wp-admin. You can\'t delete yourself or the last administrator. On multisite, it removes the user from this site only. Can\'t be undone.',
				array(
					'id'          => self::id( 'The user ID.' ),
					'reassign_to' => self::id( 'The user who gets their posts and links.' ),
				),
				array( 'id' ),
				array( self::class, 'delete' )
			),
		);
	}

	/** The profile fields create and update share, as the app sends them => WP_User field. */
	private const PROFILE = array(
		'display_name' => 'display_name',
		'first_name'   => 'first_name',
		'last_name'    => 'last_name',
		'website'      => 'user_url',
		'bio'          => 'description',
	);

	/**
	 * The profile properties.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function profile_props(): array {
		return array(
			'display_name' => self::text( 'The name shown on the site.', 250 ),
			'first_name'   => self::text( 'First name.', 250 ),
			'last_name'    => self::text( 'Last name.', 250 ),
			'website'      => self::text( 'Website URL.', 200 ),
			'bio'          => self::text( 'Biographical info.', 5000 ),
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
			'registered' => Tools::utc( (string) $u->user_registered ),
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

	/**
	 * What a change is checked and undone against: the editable fields and roles (no password data).
	 *
	 * @param \WP_User $u User.
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_User $u ): array {
		$roles = array_values( $u->roles );
		sort( $roles );
		return array(
			'display_name' => (string) $u->display_name,
			'first_name'   => (string) $u->first_name,
			'last_name'    => (string) $u->last_name,
			'nickname'     => (string) $u->nickname,
			'email'        => (string) $u->user_email,
			'website'      => (string) $u->user_url,
			'bio'          => (string) $u->description,
			'roles'        => $roles,
		);
	}

	/**
	 * A fresh user (the object cache keeps the one before an update).
	 *
	 * @param int $id User.
	 */
	private static function fresh( int $id ): ?\WP_User {
		clean_user_cache( $id );
		$user = get_userdata( $id );
		return $user instanceof \WP_User && ( ! is_multisite() || is_user_member_of_blog( $id ) ) ? $user : null;
	}

	/**
	 * A role the current user may give (wp-admin's role list), or the error.
	 *
	 * @param string $role Role.
	 * @return string|\WP_Error
	 */
	private static function assignable( string $role ) {
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		if ( ! isset( get_editable_roles()[ $role ] ) ) {
			/* translators: %s: a role name. */
			return new \WP_Error( 'bad_role', sprintf( __( 'You can\'t give the role %s.', 'flareo' ), $role ), array( 'status' => 403 ) );
		}
		return $role;
	}

	/**
	 * Whether this user is the site's only administrator.
	 *
	 * @param \WP_User $u User.
	 */
	private static function last_admin( \WP_User $u ): bool {
		if ( ! in_array( 'administrator', $u->roles, true ) ) {
			return false;
		}
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
				'number' => 2,
			)
		);
		return count( $admins ) < 2;
	}

	/**
	 * The profile fields of an input, checked, as wp_insert_user()/wp_update_user() take them.
	 *
	 * @param array<string, mixed> $input Input.
	 * @param int                  $id    The user being updated (0 for a new one).
	 * @return array<string, string>|\WP_Error
	 */
	private static function fields( array $input, int $id ) {
		$out = array();
		foreach ( self::PROFILE as $in => $field ) {
			if ( array_key_exists( $in, $input ) ) {
				$value         = (string) $input[ $in ];
				$out[ $field ] = 'bio' === $in ? wp_kses_post( $value ) : ( 'website' === $in ? esc_url_raw( $value ) : sanitize_text_field( $value ) );
			}
		}
		if ( array_key_exists( 'nickname', $input ) ) {
			$out['nickname'] = sanitize_text_field( (string) $input['nickname'] );
			if ( '' === $out['nickname'] ) {
				return new \WP_Error( 'bad_value', __( 'The nickname can\'t be empty.', 'flareo' ), array( 'status' => 400 ) );
			}
		}
		if ( array_key_exists( 'email', $input ) ) {
			$email = sanitize_email( (string) $input['email'] );
			if ( ! is_email( $email ) ) {
				return new \WP_Error( 'bad_value', __( 'That isn\'t a valid email address.', 'flareo' ), array( 'status' => 400 ) );
			}
			$owner = email_exists( $email );
			if ( $owner && (int) $owner !== $id ) {
				return new \WP_Error( 'bad_value', __( 'That email address is already used by another user.', 'flareo' ), array( 'status' => 400 ) );
			}
			$out['user_email'] = $email;
		}
		return $out;
	}

	/**
	 * Create.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input ) {
		$input = (array) $input;
		if ( ! current_user_can( 'create_users' ) ) {
			return self::forbidden( __( 'create users', 'flareo' ) );
		}
		$login = (string) $input['login'];
		if ( sanitize_user( $login, true ) !== $login || '' === trim( $login ) || ! validate_username( $login ) ) {
			return new \WP_Error( 'bad_value', __( 'That login name has characters WordPress doesn\'t allow.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( username_exists( $login ) ) {
			return new \WP_Error( 'bad_value', __( 'That login name is already taken.', 'flareo' ), array( 'status' => 400 ) );
		}
		$fields = self::fields( $input, 0 );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( is_multisite() ) {
			// The network's own rules for names and addresses (banned names, limited domains), as user-new.php.
			$check = wpmu_validate_user_signup( $login, (string) ( $fields['user_email'] ?? '' ) );
			if ( $check['errors'] instanceof \WP_Error && $check['errors']->has_errors() ) {
				return new \WP_Error( 'bad_value', $check['errors']->get_error_message(), array( 'status' => 400 ) );
			}
		}
		$default = (string) get_option( 'default_role', 'subscriber' );
		$role    = sanitize_key( (string) ( $input['role'] ?? $default ) );
		if ( $role !== $default && ! current_user_can( 'promote_users' ) ) {
			return self::forbidden( __( 'give users a role other than the default', 'flareo' ) );
		}
		$role = self::assignable( $role );
		if ( is_wp_error( $role ) ) {
			return $role;
		}
		$password = (string) ( $input['password'] ?? '' );
		$id       = wp_insert_user(
			wp_slash(
				$fields + array(
					'user_login' => $login,
					'user_pass'  => '' !== $password ? $password : wp_generate_password( 24 ),
					'role'       => $role,
				)
			)
		);
		if ( is_wp_error( $id ) ) {
			return new \WP_Error( 'bad_value', $id->get_error_message(), array( 'status' => 400 ) );
		}
		if ( false !== ( $input['notify'] ?? true ) ) {
			wp_new_user_notification( $id, null, 'both' ); // wp-admin's "Send the new user an email about their account".
		}
		$user = self::fresh( $id );
		if ( null === $user ) {
			return self::not_found( __( 'user', 'flareo' ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/user-create',
				'object_type' => 'user',
				'object_id'   => $id,
				/* translators: %s: a user's display name. */
				'summary'     => sprintf( __( 'Create user: %s', 'flareo' ), $user->display_name ),
				'after'       => self::snapshot( $user ),
			)
		);
		return self::item( $user );
	}

	/**
	 * Update.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input = (array) $input;
		$id    = (int) $input['id'];
		if ( ! current_user_can( 'edit_user', $id ) ) {
			return self::forbidden( __( 'edit this user', 'flareo' ) );
		}
		$user = self::fresh( $id );
		if ( null === $user ) {
			return self::not_found( __( 'user', 'flareo' ) );
		}
		$own_email = array_key_exists( 'email', $input ) && 0 !== strcasecmp( trim( (string) $input['email'] ), (string) wp_get_current_user()->user_email );
		if ( get_current_user_id() === $id && ( $own_email || '' !== (string) ( $input['password'] ?? '' ) ) ) {
			// ARCH D31: an app never changes the connected account's own sign-in details.
			return new \WP_Error( 'own_account', __( 'Change your own email or password in your profile.', 'flareo' ), array( 'status' => 403 ) );
		}
		$fields = self::fields( $input, $id );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$role = null;
		if ( array_key_exists( 'role', $input ) ) {
			$role = sanitize_key( (string) $input['role'] );
			if ( array( $role ) !== array_values( $user->roles ) ) {
				if ( get_current_user_id() === $id ) {
					return new \WP_Error( 'own_role', __( 'You can\'t change your own role.', 'flareo' ), array( 'status' => 403 ) );
				}
				if ( ! current_user_can( 'promote_user', $id ) ) {
					return self::forbidden( __( 'change this user\'s role', 'flareo' ) );
				}
				$ok = self::assignable( $role );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				if ( 'administrator' !== $role && self::last_admin( $user ) ) {
					return new \WP_Error( 'last_admin', __( 'This is the site\'s only administrator, so their role can\'t change.', 'flareo' ), array( 'status' => 403 ) );
				}
			} else {
				$role = null; // Already that role.
			}
		}
		$password = (string) ( $input['password'] ?? '' );
		$reset    = true === ( $input['send_reset_link'] ?? false );
		if ( array() === $fields && null === $role && '' === $password && ! $reset ) {
			return new \WP_Error( 'bad_value', __( 'Send at least one field to change.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( $reset ) {
			// First: when the mail fails, nothing has changed.
			$sent = retrieve_password( $user->user_login );
			if ( is_wp_error( $sent ) ) {
				return new \WP_Error( 'mail_failed', $sent->get_error_message(), array( 'status' => 500 ) );
			}
		}
		$before = self::snapshot( $user );
		if ( array() !== $fields || '' !== $password ) {
			$data = $fields + array( 'ID' => $id );
			if ( '' !== $password ) {
				$data['user_pass'] = $password;
			}
			$done = wp_update_user( wp_slash( $data ) );
			if ( is_wp_error( $done ) ) {
				return new \WP_Error( 'bad_value', $done->get_error_message(), array( 'status' => 400 ) );
			}
		}
		if ( null !== $role ) {
			$user->set_role( $role );
		}
		$user  = self::fresh( $id );
		$after = self::snapshot( $user );
		$notes = array();
		if ( '' !== $password ) {
			$notes[] = __( 'The password was changed; that part can\'t be undone.', 'flareo' );
		}
		if ( $reset ) {
			$notes[] = __( 'A password reset link was sent.', 'flareo' );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/user-update',
				'object_type' => 'user',
				'object_id'   => $id,
				/* translators: %s: a user's display name. */
				'summary'     => sprintf( __( 'Update user: %s', 'flareo' ), $user->display_name ),
				'before'      => $before,
				'after'       => $after,
				'note'        => implode( ' ', $notes ),
			)
		);
		return self::item( $user, true ) + array( 'password_changed' => '' !== $password );
	}

	/**
	 * Whether a user has content wp-admin would ask about (posts of any type, or links).
	 *
	 * @param int $id User.
	 */
	private static function has_content( int $id ): bool {
		global $wpdb;
		$post = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_author = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- users.php's own check, one row.
		$link = $wpdb->get_var( $wpdb->prepare( "SELECT link_id FROM {$wpdb->links} WHERE link_owner = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $post || null !== $link;
	}

	/**
	 * Delete (multisite: remove from this site only; a network delete is never done).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input ) {
		$input = (array) $input;
		$id    = (int) $input['id'];
		$cap   = is_multisite() ? 'remove_user' : 'delete_user';
		// Core lets a site admin remove a super admin from their site (remove_user → remove_users); an AI app may not.
		if ( ! current_user_can( $cap, $id ) || ( is_multisite() && is_super_admin( $id ) && ! is_super_admin() ) ) {
			return self::forbidden( __( 'delete this user', 'flareo' ) );
		}
		$user = self::fresh( $id );
		if ( null === $user ) {
			return self::not_found( __( 'user', 'flareo' ) );
		}
		if ( get_current_user_id() === $id ) {
			return new \WP_Error( 'self', __( 'You can\'t delete yourself.', 'flareo' ), array( 'status' => 403 ) );
		}
		if ( self::last_admin( $user ) ) {
			return new \WP_Error( 'last_admin', __( 'This is the site\'s only administrator, so they can\'t be deleted.', 'flareo' ), array( 'status' => 403 ) );
		}
		$to = (int) ( $input['reassign_to'] ?? 0 );
		if ( 0 !== $to && ( $to === $id || null === self::fresh( $to ) ) ) {
			return new \WP_Error( 'bad_value', __( 'reassign_to must be another user of this site.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( 0 === $to && self::has_content( $id ) ) {
			return new \WP_Error( 'reassign_required', __( 'This user has content. Send reassign_to: the user who gets it.', 'flareo' ), array( 'status' => 400 ) );
		}
		$before = self::snapshot( $user );
		if ( ! function_exists( 'wp_delete_user' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$done = is_multisite() ? remove_user_from_blog( $id, get_current_blog_id(), $to ) : wp_delete_user( $id, 0 !== $to ? $to : null );
		if ( true !== $done ) {
			return new \WP_Error( 'failed', __( 'WordPress couldn\'t delete that user.', 'flareo' ), array( 'status' => 500 ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/user-delete',
				'object_type' => 'user',
				'object_id'   => $id,
				/* translators: %s: a user's display name. */
				'summary'     => sprintf( __( 'Delete user: %s', 'flareo' ), $before['display_name'] ),
				'before'      => $before + array( 'reassign_to' => $to ),
			)
		);
		return array(
			'deleted'     => $id,
			'reassign_to' => $to,
		);
	}

	/**
	 * Undo a create (delete the user; their content goes to the one undoing) or an update (the earlier
	 * fields and roles).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$id   = (int) $row['object_id'];
		$user = self::fresh( $id );
		if ( null === $user ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the user was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		$ok = self::unchanged( self::snapshot( $user ), (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( 'flareo/user-create' === $row['ability'] ) {
			$cap = is_multisite() ? 'remove_user' : 'delete_user';
			if ( ! current_user_can( $cap, $id ) || get_current_user_id() === $id ) {
				return self::forbidden( __( 'delete this user', 'flareo' ) );
			}
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			$to   = self::has_content( $id ) ? get_current_user_id() : null;
			$done = is_multisite() ? remove_user_from_blog( $id, get_current_blog_id(), (int) $to ) : wp_delete_user( $id, $to );
			return true === $done ? true : new \WP_Error( 'failed', __( 'WordPress couldn\'t delete that user.', 'flareo' ), array( 'status' => 500 ) );
		}
		if ( ! current_user_can( 'edit_user', $id ) ) {
			return self::forbidden( __( 'edit this user', 'flareo' ) );
		}
		$before  = (array) $row['before_data'];
		$roles   = array_values( (array) ( $before['roles'] ?? array() ) );
		$current = self::snapshot( $user )['roles'];
		if ( $roles !== $current ) {
			if ( ! current_user_can( 'promote_user', $id ) || get_current_user_id() === $id ) {
				return self::forbidden( __( 'change this user\'s role', 'flareo' ) );
			}
			foreach ( $roles as $r ) {
				$ok = self::assignable( (string) $r );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
			}
			if ( ! in_array( 'administrator', $roles, true ) && self::last_admin( $user ) ) {
				return new \WP_Error( 'last_admin', __( 'This is the site\'s only administrator, so their role can\'t change.', 'flareo' ), array( 'status' => 403 ) );
			}
		}
		$data = array( 'ID' => $id );
		foreach ( array_merge(
			self::PROFILE,
			array(
				'nickname' => 'nickname',
				'email'    => 'user_email',
			)
		) as $in => $field ) {
			if ( array_key_exists( $in, $before ) ) {
				$data[ $field ] = (string) $before[ $in ];
			}
		}
		$done = wp_update_user( wp_slash( $data ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( $roles !== $current ) {
			$user->set_role( '' );
			foreach ( $roles as $r ) {
				$user->add_role( (string) $r );
			}
		}
		return true;
	}
}
