<?php
/**
 * PR 4c: connected apps on the profile, the no-JS revoke, and where core-ui.js loads. D18: no
 * waiting-requests notice, menu count or dismiss route.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Admin_Ui;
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
		$plugin_page  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$pagenow      = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	public function tear_down(): void {
		global $plugin_page, $pagenow;
		$plugin_page = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$pagenow     = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		unset( $_GET['user'], $_GET['id'], $_GET['_wpnonce'], $_REQUEST['_wpnonce'], $_GET['p21_flareo_revoked'], $_GET['user_id'] );
		wp_dequeue_script( Admin_Ui::HANDLE );
		wp_deregister_script( Admin_Ui::HANDLE );
		parent::tear_down();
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
				'scope'       => array( 'flareo.read', 'flareo.edit' ),
				'created'     => time() - DAY_IN_SECONDS,
				'last_used'   => 0,
				'refresh_x'   => time() + DAY_IN_SECONDS,
			)
		);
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
		$this->assertFalse( has_action( 'admin_notices', array( Admin_Ui::class, 'notice' ) ), 'D18: no waiting-requests notice' );
		$this->assertFalse( has_action( 'admin_menu', array( Admin_Ui::class, 'menu_count' ) ), 'D18: no menu count' );
		$this->assertFalse( method_exists( Admin_Ui::class, 'notice' ) || method_exists( Admin_Ui::class, 'menu_count' ) );
		$this->assertArrayNotHasKey( '/' . \P21\Flareo\Plugin::REST_NS . '/admin/mcp/notice/dismiss', rest_get_server()->get_routes() );
		$this->assertNotFalse( has_action( 'show_user_profile', array( Admin_Ui::class, 'profile' ) ) );
		$this->assertNotFalse( has_action( 'edit_user_profile', array( Admin_Ui::class, 'profile' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_' . Admin_Ui::REVOKE_ACTION, array( Admin_Ui::class, 'revoke' ) ) );
	}

	public function test_profile_lists_the_users_own_apps_with_revoke(): void {
		$this->grant( $this->editor );
		wp_set_current_user( $this->editor );
		$html = $this->profile( $this->editor );
		$this->assertStringContainsString( '<h2 id="flareo-apps">Flareo AI: connected apps</h2>', $html );
		$this->assertStringContainsString( '<table class="form-table" role="presentation" data-flareo-apps>', $html );
		$this->assertStringContainsString( '<table class="widefat striped">', $html );
		$this->assertStringContainsString( '<tr data-app="' . self::GRANT . '"><td>Claude &lt;b&gt;</td><td>Read + Edit</td>', $html, 'the name is escaped' );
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

	/**
	 * D22: change an app's access (Read, Edit or both) without reconnecting; same rights as revoke.
	 */
	public function test_rest_change_access(): void {
		$this->grant( $this->editor );
		$path  = '/admin/mcp/apps/' . $this->editor . '/' . self::GRANT;
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $other );
		$this->assertSame( 403, $this->rest( 'POST', $path, array( 'scope' => array( 'read' ) ) )->get_status(), 'not their app' );
		wp_set_current_user( $this->editor );
		$this->assertSame( array( 'read', 'edit' ), $this->rest( 'GET', '/admin/mcp/apps' )->get_data()[0]['scope'], 'listed as read, edit' );
		$this->assertSame( 400, $this->rest( 'POST', $path, array( 'scope' => array() ) )->get_status(), 'at least one' );
		$this->assertSame( 400, $this->rest( 'POST', $path, array( 'scope' => array( 'permanent' ) ) )->get_status(), 'no other tiers' );
		$changed = $this->rest( 'POST', $path, array( 'scope' => array( 'edit' ) ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertSame( array( 'edit' ), $changed->get_data()['scope'] );
		$this->assertSame( array( 'flareo.edit' ), get_user_meta( $this->editor, OAuth::GRANT_META . self::GRANT, true )['scope'], 'stored on the grant: the next call reads it' );
		wp_set_current_user( $this->admin );
		$this->assertSame( array( 'read' ), $this->rest( 'POST', $path, array( 'scope' => array( 'read' ) ) )->get_data()['scope'], 'an administrator may change anyone\'s' );
		$this->assertSame( 404, $this->rest( 'POST', '/admin/mcp/apps/' . $this->editor . '/fedcba9876543210', array( 'scope' => array( 'read' ) ) )->get_status() );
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
		$run          = static function () {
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

		$GLOBALS['pagenow']         = 'profile.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_GET['p21_flareo_revoked'] = '1';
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

			wp_set_current_user( $this->admin );
			Admin_Ui::enqueue( 'edit.php' );
			$this->assertFalse( wp_script_is( Admin_Ui::HANDLE, 'enqueued' ), 'D18: no notice to enhance' );
		} finally {
			if ( $created ) {
				wp_delete_file( $file );
			}
		}
	}
}
