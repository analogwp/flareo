<?php
/**
 * PR 4c: the MCP piece on wp-admin's own screens (mcp-spec §1 "User profile"): connected apps on the
 * user profile, with Revoke.
 * Core markup only; build/admin-core/core-ui.js enhances it, and both work without it.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Admin\Admin_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Profile section and the no-JS revoke.
 */
final class Admin_Ui {

	/** The admin-post.php action of the profile's Revoke link (without JS). */
	public const REVOKE_ACTION = 'p21_flareo_mcp_revoke';

	/** The script handle. */
	public const HANDLE = 'flareo-core-ui';

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_notices', array( self::class, 'revoked_notice' ) );
		add_action( 'show_user_profile', array( self::class, 'profile' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile' ) );
		add_action( 'admin_post_' . self::REVOKE_ACTION, array( self::class, 'revoke' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Whether the current user sees (and may revoke) this user's apps on the profile.
	 *
	 * @param \WP_User $user The profile's user.
	 */
	public static function can_manage( \WP_User $user ): bool {
		if ( get_current_user_id() === $user->ID ) {
			return current_user_can( Caps::CONNECT );
		}
		return current_user_can( Caps::MANAGE ) && current_user_can( 'edit_user', $user->ID );
	}

	/**
	 * Access, as the consent screen names it.
	 *
	 * @param string[] $scope Scopes.
	 */
	private static function access( array $scope ): string {
		$labels = array(
			'flareo.read'        => __( 'View', 'flareo' ),
			'flareo.write'       => __( 'Edit', 'flareo' ),
			'flareo.destructive' => __( 'Permanent', 'flareo' ),
		);
		return implode( ', ', array_values( array_intersect_key( $labels, array_flip( $scope ) ) ) );
	}

	/**
	 * The profile section "Flareo AI: connected apps" (core form-table, no Flareo CSS).
	 *
	 * @param \WP_User $user The profile's user.
	 */
	public static function profile( $user ): void {
		if ( ! $user instanceof \WP_User || ! self::can_manage( $user ) ) {
			return;
		}
		$apps = OAuth::grants( $user->ID );
		echo '<h2 id="flareo-apps">' . esc_html__( 'Flareo AI: connected apps', 'flareo' ) . '</h2>';
		echo '<table class="form-table" role="presentation" data-flareo-apps><tr><th scope="row">' . esc_html__( 'AI apps', 'flareo' ) . '</th><td>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'App', 'flareo' ), __( 'Access', 'flareo' ), __( 'Connected', 'flareo' ), __( 'Last used', 'flareo' ) ) as $col ) {
			echo '<th scope="col">' . esc_html( $col ) . '</th>';
		}
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'flareo' ) . '</span></th></tr></thead><tbody>';
		if ( array() === $apps ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No apps connected.', 'flareo' ) . '</td></tr>';
		}
		foreach ( $apps as $app ) {
			$name = '' !== $app['client_name'] ? (string) $app['client_name'] : __( 'Unnamed app', 'flareo' );
			$href = wp_nonce_url(
				add_query_arg(
					array(
						'action' => self::REVOKE_ACTION,
						'user'   => $user->ID,
						'id'     => $app['id'],
					),
					admin_url( 'admin-post.php' )
				),
				self::REVOKE_ACTION . '_' . $user->ID . '_' . $app['id']
			);
			printf(
				'<tr data-app="%1$s"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td><a class="button" data-flareo-revoke="%1$s" data-user="%6$d" data-name="%7$s" href="%8$s">%9$s</a></td></tr>',
				esc_attr( (string) $app['id'] ),
				esc_html( $name ),
				esc_html( self::access( (array) $app['scope'] ) ),
				esc_html( $app['created'] ? (string) wp_date( (string) get_option( 'date_format' ), (int) $app['created'] ) : '—' ),
				esc_html(
					$app['last_used']
						/* translators: %s: a time span, e.g. "5 mins". */
						? sprintf( __( '%s ago', 'flareo' ), human_time_diff( (int) $app['last_used'] ) )
						: __( 'Never', 'flareo' )
				),
				(int) $user->ID,
				esc_attr( $name ),
				esc_url( $href ),
				esc_html__( 'Revoke', 'flareo' )
			);
		}
		echo '</tbody></table>';
		echo '<p data-flareo-apps-status role="status" aria-live="polite" tabindex="-1"></p>';
		echo '<p class="description">' . esc_html__( 'AI apps you approved to act as you on this site. Revoking ends the connection now; its past changes stay in the change log.', 'flareo' ) . '</p>';
		echo '</td></tr></table>';
	}

	/**
	 * Revoke without JS (admin-post.php, nonce), then back to the profile with a notice.
	 */
	public static function revoke(): void {
		$user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below, with these values in the action.
		$id      = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		check_admin_referer( self::REVOKE_ACTION . '_' . $user_id . '_' . $id );
		$user = get_userdata( $user_id );
		if ( ! $user || ! self::can_manage( $user ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'flareo' ), 403 );
		}
		$ok   = OAuth::revoke_grant( $user_id, $id );
		$back = get_current_user_id() === $user_id ? admin_url( 'profile.php' ) : add_query_arg( 'user_id', $user_id, admin_url( 'user-edit.php' ) );
		wp_safe_redirect( add_query_arg( 'p21_flareo_revoked', $ok ? '1' : '0', $back ) . '#flareo-apps' );
		exit;
	}

	/**
	 * The result of a no-JS revoke, on the profile.
	 */
	public static function revoked_notice(): void {
		global $pagenow;
		if ( ! in_array( $pagenow, array( 'profile.php', 'user-edit.php' ), true ) || ! isset( $_GET['p21_flareo_revoked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			return;
		}
		$ok = '1' === sanitize_key( wp_unslash( $_GET['p21_flareo_revoked'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			$ok ? 'success' : 'error',
			esc_html( $ok ? __( 'The app is disconnected.', 'flareo' ) : __( 'That app is not connected.', 'flareo' ) )
		);
	}

	/**
	 * The script core-ui.js only where its markup prints: the profile section.
	 *
	 * @param string $hook The screen's hook.
	 */
	public static function enqueue( $hook ): void {
		$needed = false;
		if ( in_array( $hook, array( 'profile.php', 'user-edit.php' ), true ) ) {
			$user_id = 'profile.php' === $hook ? get_current_user_id() : ( isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which screen, no write.
			$user    = get_userdata( $user_id );
			$needed  = $user && self::can_manage( $user );
		}
		$file = P21_FLAREO_DIR . '/build/admin-core/core-ui.js';
		if ( ! $needed || ! is_readable( $file ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'build/admin-core/core-ui.js', P21_FLAREO_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), (string) filemtime( $file ), true );
		wp_set_script_translations( self::HANDLE, 'flareo', P21_FLAREO_DIR . '/languages' );
	}
}
