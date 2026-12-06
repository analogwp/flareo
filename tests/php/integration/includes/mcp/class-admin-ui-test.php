<?php
/**
 * PR 4c: the waiting-requests notice and menu count, connected apps on the profile, the no-JS revoke,
 * the dismiss route, and where core-ui.js loads.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Mcp\Admin_Ui;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Context;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Schema;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Admin UI on core screens.
 *
 * @covers \P21\Flareo\Mcp\Admin_Ui
 */
final class Admin_Ui_Test extends Integration_Test_Case {

	private const GRANT = '0123456789abcdef';

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Editor.
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		global $wpdb, $plugin_page, $pagenow;
		$wpdb->query( 'DELETE FROM ' . Schema::changes() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$pagenow     = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		Admin_Ui::reset();
	}

	public function tear_down(): void {
		global $plugin_page, $pagenow;
		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$pagenow     = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		unset( $_GET['user'], $_GET['id'], $_GET['_wpnonce'], $_REQUEST['_wpnonce'], $_GET['p21_flareo_revoked'], $_GET['user_id'] );
		wp_dequeue_script( Admin_Ui::HANDLE );
		wp_deregister_script( Admin_Ui::HANDLE );
		Admin_Ui::reset();
		parent::tear_down();
	}

	/**
	 * A pending request from Claude, as the editor.
	 *
	 * @param string $summary Summary.
	 * @param int    $age     Seconds ago.
	 */
	private function waiting_request( string $summary = 'Delete “About” permanently', int $age = 0 ): int {
		$id = (int) Context::run_as(
			array(
				'id'   => self::GRANT,
				'name' => 'Claude',
			),
			static fn(): int => Changes::add(
				array(
					'ability'     => 'flareo/post-delete',
					'object_type' => 'page',
					'object_id'   => 1,
					'summary'     => $summary,
					'status'      => Changes::PENDING,
				)
			)
		);
		if ( $age ) {
			global $wpdb;
			$wpdb->update( Schema::changes(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $age ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		Admin_Ui::reset();
		return $id;
	}

	/**
	 * A connected app for a user.
	 *
	 * @param int $user_id User.
	 */
	private function grant( int $user_id ): void {
		update_user_meta(
			$user_id,
			OAuth::GRANT_META . self::GRANT,
			array(
				'client_name' => 'Claude <b>',
				'scope'       => array( 'flareo.read', 'flareo.write' ),
				'created'     => time() - DAY_IN_SECONDS,
				'last_used'   => 0,
				'refresh_x'   => time() + DAY_IN_SECONDS,
			)
		);
	}

	private function notice(): string {
		ob_start();
		Admin_Ui::notice();
		return (string) ob_get_clean();
	}

	/**
	 * The profile section for a user, as the current user.
	 *
	 * @param int $user_id User.
	 */
	private function profile( int $user_id ): string {
		ob_start();
		Admin_Ui::profile( get_userdata( $user_id ) );
		return (string) ob_get_clean();
	}

	public function test_hooks_are_on_with_the_module(): void {
		$this->assertNotFalse( has_action( 'admin_notices', array( Admin_Ui::class, 'notice' ) ) );
		$this->assertNotFalse( has_action( 'show_user_profile', array( Admin_Ui::class, 'profile' ) ) );
		$this->assertNotFalse( has_action( 'edit_user_profile', array( Admin_Ui::class, 'profile' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_' . Admin_Ui::REVOKE_ACTION, array( Admin_Ui::class, 'revoke' ) ) );
	}

	public function test_one_request_names_the_app_and_the_operation(): void {
		$id = $this->waiting_request();
		wp_set_current_user( $this->admin );
		$html = $this->notice();
		$this->assertStringContainsString( 'class="notice notice-warning is-dismissible" data-flareo-pending="' . $id . '"', $html );
		$this->assertStringContainsString( '<strong>Flareo AI:</strong> Claude is waiting for your approval to delete “About” permanently.', $html );
		$this->assertStringContainsString( 'href="' . esc_url( Admin_Page::url( Admin_Page::SLUG, 'approvals' ) ) . '">Review it</a>', $html );
	}

	public function test_more_requests_are_counted(): void {
		$this->waiting_request();
		$newest = $this->waiting_request( 'Delete “Contact” permanently' );
		wp_set_current_user( $this->admin );
		$html = $this->notice();
		$this->assertStringContainsString( 'data-flareo-pending="' . $newest . '"', $html, 'the newest ID, for the dismiss' );
		$this->assertStringContainsString( '2 requests from AI apps are waiting for your approval.', $html );
		$this->assertStringContainsString( '>Review them</a>', $html );
	}

	public function test_the_notice_is_only_for_approvers_and_never_on_flareo_screens(): void {
		$this->waiting_request();
		wp_set_current_user( $this->editor );
		$this->assertSame( '', $this->notice(), 'an editor cannot approve' );
		wp_set_current_user( $this->admin );
		foreach ( Admin_Page::slugs() as $slug ) {
			$GLOBALS['plugin_page'] = $slug; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$this->assertSame( '', $this->notice(), $slug . ': the Approvals count is the signal there' );
		}
		$GLOBALS['plugin_page'] = 'other-plugin'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertNotSame( '', $this->notice() );
	}

	public function test_expired_and_answered_requests_do_not_count(): void {
		$this->waiting_request( 'Old', Changes::PENDING_TTL + 60 );
		wp_set_current_user( $this->admin );
		$this->assertSame( 0, Admin_Ui::waiting()['count'], 'past the hour: nothing to answer' );
		$this->assertSame( '', $this->notice() );
	}

	public function test_dismiss_hides_it_until_a_newer_request(): void {
		$first = $this->waiting_request();
		wp_set_current_user( $this->admin );
		$response = $this->rest( 'POST', '/admin/mcp/notice/dismiss', array( 'id' => $first ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $first, (int) get_user_meta( $this->admin, Admin_Ui::DISMISSED_META, true ) );
		Admin_Ui::reset();
		$this->assertSame( '', $this->notice(), 'dismissed for this request' );
		$this->rest( 'POST', '/admin/mcp/notice/dismiss', array( 'id' => 1 ) );
		$this->assertSame( $first, (int) get_user_meta( $this->admin, Admin_Ui::DISMISSED_META, true ), 'never goes back' );
		$this->waiting_request( 'Delete “Contact” permanently' );
		$this->assertNotSame( '', $this->notice(), 'a new request brings it back' );

		wp_set_current_user( $this->editor );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/mcp/notice/dismiss', array( 'id' => $first ) )->get_status() );
		wp_set_current_user( $this->admin );
		$this->assertSame( 400, $this->rest( 'POST', '/admin/mcp/notice/dismiss', array( 'id' => 0 ) )->get_status() );
	}

	public function test_the_menu_count_bubble(): void {
		global $menu, $submenu;
		$menu    = array( array( 'Flareo AI', 'manage_options', Admin_Page::SLUG ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu = array( Admin_Page::SLUG => array( array( 'MCP Server', 'manage_options', Admin_Page::SLUG ), array( 'AI Chatbot', 'manage_options', Admin_Page::CHATBOT ) ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( $this->admin );
		Admin_Ui::menu_count();
		$this->assertSame( 'Flareo AI', $menu[0][0], 'nothing waiting: no bubble' );

		$this->waiting_request();
		$this->waiting_request();
		Admin_Ui::menu_count();
		$this->assertStringContainsString( '<span class="awaiting-mod count-2"><span class="pending-count" aria-hidden="true">2</span><span class="screen-reader-text">2 requests waiting for approval</span></span>', $menu[0][0] );
		$this->assertStringContainsString( 'awaiting-mod count-2', $submenu[ Admin_Page::SLUG ][0][0], 'MCP Server too' );
		$this->assertSame( 'AI Chatbot', $submenu[ Admin_Page::SLUG ][1][0] );

		$menu[0][0] = 'Flareo AI'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( $this->editor );
		Admin_Ui::menu_count();
		$this->assertSame( 'Flareo AI', $menu[0][0], 'not for users who cannot approve' );
	}

	public function test_profile_lists_the_users_own_apps_with_revoke(): void {
		$this->grant( $this->editor );
		wp_set_current_user( $this->editor );
		$html = $this->profile( $this->editor );
		$this->assertStringContainsString( '<h2 id="flareo-apps">Flareo AI: connected apps</h2>', $html );
		$this->assertStringContainsString( '<table class="form-table" role="presentation" data-flareo-apps>', $html );
		$this->assertStringContainsString( '<table class="widefat striped">', $html );
		$this->assertStringContainsString( '<tr data-app="' . self::GRANT . '"><td>Claude &lt;b&gt;</td><td>View, Edit</td>', $html, 'the name is escaped' );
		$this->assertStringContainsString( '<td>Never</td>', $html );
		$this->assertStringContainsString( 'data-flareo-revoke="' . self::GRANT . '" data-user="' . $this->editor . '" data-name="Claude &lt;b&gt;"', $html );
		$this->assertMatchesRegularExpression( '/href="[^"]*admin-post\.php\?action=' . Admin_Ui::REVOKE_ACTION . '&#038;user=' . $this->editor . '&#038;id=' . self::GRANT . '&#038;_wpnonce=[a-f0-9]{10}"/', $html );
		$this->assertStringContainsString( '<p data-flareo-apps-status role="status" aria-live="polite" tabindex="-1"></p>', $html );

		$this->assertSame( '', $this->profile( $this->admin ), 'another user\'s profile: the editor sees nothing' );
	}

	public function test_profile_with_no_apps_and_who_sees_it(): void {
		wp_set_current_user( $this->editor );
		$this->assertStringContainsString( '<tr><td colspan="5">No apps connected.</td></tr>', $this->profile( $this->editor ) );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );
		$this->assertSame( '', $this->profile( $subscriber ), 'cannot connect apps: no section' );
		$this->grant( $this->editor );
		wp_set_current_user( $this->admin );
		$this->assertStringContainsString( 'data-user="' . $this->editor . '"', $this->profile( $this->editor ), 'an administrator manages anyone\'s' );
	}

	public function test_rest_revoke_allows_the_user_and_administrators_only(): void {
		$this->grant( $this->editor );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $other );
		$this->assertSame( 403, $this->rest( 'DELETE', '/admin/mcp/apps/' . $this->editor . '/' . self::GRANT )->get_status() );
		wp_set_current_user( $this->editor );
		$this->assertSame( 200, $this->rest( 'DELETE', '/admin/mcp/apps/' . $this->editor . '/' . self::GRANT )->get_status() );
		$this->assertSame( array(), OAuth::grants( $this->editor ) );
	}

	public function test_no_js_revoke_needs_the_nonce_and_the_right_user(): void {
		$this->grant( $this->editor );
		$redirect = '';
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$redirect ) {
				$redirect = $location;
				throw new \RuntimeException( 'redirected' );
			}
		);
		$run = static function () {
			try {
				Admin_Ui::revoke();
			} catch ( \WPDieException $e ) {
				return 'died';
			} catch ( \RuntimeException $e ) {
				return 'redirected';
			}
			return 'returned';
		};
		$_GET['user'] = (string) $this->editor;
		$_GET['id']   = self::GRANT;

		wp_set_current_user( $this->editor );
		$_REQUEST['_wpnonce'] = 'nonsense';
		$this->assertSame( 'died', $run(), 'a bad nonce' );
		$this->assertCount( 1, OAuth::grants( $this->editor ) );

		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $other );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Admin_Ui::REVOKE_ACTION . '_' . $this->editor . '_' . self::GRANT );
		$this->assertSame( 'died', $run(), 'another editor, with their own valid nonce' );
		$this->assertCount( 1, OAuth::grants( $this->editor ) );

		wp_set_current_user( $this->editor );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Admin_Ui::REVOKE_ACTION . '_' . $this->editor . '_' . self::GRANT );
		$this->assertSame( 'redirected', $run() );
		$this->assertSame( array(), OAuth::grants( $this->editor ) );
		$this->assertStringContainsString( 'profile.php?p21_flareo_revoked=1#flareo-apps', $redirect );

		$GLOBALS['pagenow']           = 'profile.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_GET['p21_flareo_revoked']   = '1';
		ob_start();
		Admin_Ui::revoked_notice();
		$this->assertStringContainsString( 'notice-success', (string) ob_get_clean() );
	}

	public function test_core_ui_loads_only_where_its_markup_prints(): void {
		$file    = P21_FLAREO_DIR . '/build/admin-core/core-ui.js';
		$created = false;
		if ( ! is_readable( $file ) ) {
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, '/* test */' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$created = true;
		}
		try {
			wp_set_current_user( $this->editor );
			Admin_Ui::enqueue( 'index.php' );
			$this->assertFalse( wp_script_is( Admin_Ui::HANDLE, 'enqueued' ), 'nothing to enhance' );
			Admin_Ui::enqueue( 'profile.php' );
			$this->assertTrue( wp_script_is( Admin_Ui::HANDLE, 'enqueued' ), 'the profile section' );
			$this->assertSame( array( 'wp-api-fetch', 'wp-i18n' ), wp_scripts()->registered[ Admin_Ui::HANDLE ]->deps );
			wp_dequeue_script( Admin_Ui::HANDLE );

			$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			wp_set_current_user( $subscriber );
			Admin_Ui::enqueue( 'profile.php' );
			$this->assertFalse( wp_script_is( Admin_Ui::HANDLE, 'enqueued' ), 'no section, no script' );

			$this->waiting_request();
			wp_set_current_user( $this->admin );
			Admin_Ui::enqueue( 'edit.php' );
			$this->assertTrue( wp_script_is( Admin_Ui::HANDLE, 'enqueued' ), 'the notice' );
		} finally {
			if ( $created ) {
				wp_delete_file( $file );
			}
		}
	}
}
