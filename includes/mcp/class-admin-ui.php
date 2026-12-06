<?php
/**
 * PR 4c: the MCP pieces on wp-admin's own screens (mcp-spec §1 "User profile", §3 "Admin notice"):
 * the waiting-requests notice and menu count, and connected apps on the user profile with Revoke.
 * Core markup only; build/admin-core/core-ui.js enhances it, and both work without it.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Plugin;
use P21\Flareo\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Notice, menu count, profile section, the no-JS revoke and the notice's dismiss route.
 */
final class Admin_Ui {

	/** User meta: the newest pending request ID the user dismissed the notice for. */
	public const DISMISSED_META = 'p21_flareo_mcp_notice_dismissed';

	/** The admin-post.php action of the profile's Revoke link (without JS). */
	public const REVOKE_ACTION = 'p21_flareo_mcp_revoke';

	/** The script handle. */
	public const HANDLE = 'flareo-core-ui';

	/**
	 * The waiting requests, once per request.
	 *
	 * @var array{count: int, newest: array<string, mixed>|null}|null
	 */
	private static ?array $waiting = null;

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_menu', array( self::class, 'menu_count' ), 20 ); // After Admin_Page::menu().
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_notices', array( self::class, 'revoked_notice' ) );
		add_action( 'show_user_profile', array( self::class, 'profile' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile' ) );
		add_action( 'admin_post_' . self::REVOKE_ACTION, array( self::class, 'revoke' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Pending requests still answerable (not past PENDING_TTL; read only, the daily job expires them).
	 *
	 * @return array{count: int, newest: array<string, mixed>|null}
	 */
	public static function waiting(): array {
		if ( null !== self::$waiting ) {
			return self::$waiting;
		}
		global $wpdb;
		$table  = Schema::changes();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - Changes::PENDING_TTL );
		// One indexed query (status_created): the count and the newest row's fields.
		$rows          = $wpdb->get_results( $wpdb->prepare( "SELECT id, client_name, summary, (SELECT COUNT(*) FROM {$table} WHERE status = %s AND created_at >= %s) n FROM {$table} WHERE status = %s AND created_at >= %s ORDER BY id DESC LIMIT 1", Changes::PENDING, $cutoff, Changes::PENDING, $cutoff ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table, read on admin screens only.
		$row           = is_array( $rows ) && isset( $rows[0] ) ? $rows[0] : null;
		self::$waiting = array(
			'count'  => $row ? (int) $row['n'] : 0,
			'newest' => $row ? array(
				'id'          => (int) $row['id'],
				'client_name' => (string) $row['client_name'],
				'summary'     => (string) $row['summary'],
			) : null,
		);
		return self::$waiting;
	}

	/**
	 * Forget the cached count (tests, or after a change in the same request).
	 */
	public static function reset(): void {
		self::$waiting = null;
	}

	/**
	 * The awaiting-mod bubble on "Flareo AI" and "MCP Server", like Comments.
	 */
	public static function menu_count(): void {
		global $menu, $submenu;
		if ( ! current_user_can( Caps::APPROVE ) ) {
			return;
		}
		$n = self::waiting()['count'];
		if ( $n < 1 ) {
			return;
		}
		$bubble = sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$n,
			esc_html( number_format_i18n( $n ) ),
			/* translators: %s: number of requests. */
			esc_html( sprintf( _n( '%s request waiting for approval', '%s requests waiting for approval', $n, 'flareo' ), number_format_i18n( $n ) ) )
		);
		foreach ( (array) $menu as $i => $item ) {
			if ( isset( $item[2] ) && Admin_Page::SLUG === $item[2] ) {
				$menu[ $i ][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The documented way to add a count, as core does for Comments.
			}
		}
		foreach ( (array) ( $submenu[ Admin_Page::SLUG ] ?? array() ) as $i => $item ) {
			if ( isset( $item[2] ) && Admin_Page::SLUG === $item[2] ) {
				$submenu[ Admin_Page::SLUG ][ $i ][0] .= $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
			}
		}
	}

	/**
	 * Whether the notice prints on this screen for this user.
	 */
	public static function shows_notice(): bool {
		global $plugin_page;
		if ( ! current_user_can( Caps::APPROVE ) ) {
			return false;
		}
		// Not on Flareo AI's own screens: there the Approvals count is the signal.
		if ( is_string( $plugin_page ) && in_array( $plugin_page, Admin_Page::slugs(), true ) ) {
			return false;
		}
		$waiting = self::waiting();
		if ( null === $waiting['newest'] ) {
			return false;
		}
		return (int) get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) < $waiting['newest']['id'];
	}

	/**
	 * The notice (mcp-spec §3), core markup, dismissible until the next new request.
	 */
	public static function notice(): void {
		if ( ! self::shows_notice() ) {
			return;
		}
		$waiting = self::waiting();
		$newest  = (array) $waiting['newest'];
		$url     = Admin_Page::url( Admin_Page::SLUG, 'approvals' );
		if ( 1 === $waiting['count'] ) {
			$summary = (string) $newest['summary'];
			$text    = sprintf(
				/* translators: 1: an AI app's name, 2: what it asks to do, e.g. "delete “About” permanently". */
				esc_html__( '%1$s is waiting for your approval to %2$s.', 'flareo' ),
				esc_html( '' !== $newest['client_name'] ? (string) $newest['client_name'] : __( 'An AI app', 'flareo' ) ),
				esc_html( function_exists( 'mb_strtolower' ) ? mb_strtolower( mb_substr( $summary, 0, 1 ) ) . mb_substr( $summary, 1 ) : lcfirst( $summary ) )
			);
			$link = __( 'Review it', 'flareo' );
		} else {
			$text = esc_html(
				sprintf(
					/* translators: %s: number of requests. */
					_n( '%s request from AI apps is waiting for your approval.', '%s requests from AI apps are waiting for your approval.', $waiting['count'], 'flareo' ),
					number_format_i18n( $waiting['count'] )
				)
			);
			$link = __( 'Review them', 'flareo' );
		}
		printf(
			'<div class="notice notice-warning is-dismissible" data-flareo-pending="%1$d"><p><strong>%2$s</strong> %3$s <a href="%4$s">%5$s</a></p></div>',
			(int) $newest['id'],
			esc_html__( 'Flareo AI:', 'flareo' ),
			$text, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			esc_url( $url ),
			esc_html( $link )
		);
	}

	/**
	 * Routes.
	 */
	public static function routes(): void {
		register_rest_route(
			Plugin::REST_NS,
			'/admin/mcp/notice/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'dismiss' ),
				'permission_callback' => static fn(): bool => current_user_can( Caps::APPROVE ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * POST /admin/mcp/notice/dismiss {id}: hide the notice until a request newer than id.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function dismiss( \WP_REST_Request $request ): \WP_REST_Response {
		$user = get_current_user_id();
		$id   = max( (int) $request['id'], (int) get_user_meta( $user, self::DISMISSED_META, true ) );
		update_user_meta( $user, self::DISMISSED_META, $id );
		return new \WP_REST_Response( array( 'dismissed' => $id ) );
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
		return current_user_can( Caps::APPROVE ) && current_user_can( 'edit_user', $user->ID );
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
	 * The script core-ui.js only where its markup prints: the notice, or the profile section.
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
		$needed = $needed || self::shows_notice();
		$file   = P21_FLAREO_DIR . '/build/admin-core/core-ui.js';
		if ( ! $needed || ! is_readable( $file ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'build/admin-core/core-ui.js', P21_FLAREO_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), (string) filemtime( $file ), true );
		wp_set_script_translations( self::HANDLE, 'flareo', P21_FLAREO_DIR . '/languages' );
	}
}
