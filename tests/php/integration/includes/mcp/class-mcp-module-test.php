<?php
/**
 * The MCP module around the tools: the adapter (absent, old, ok, newer), its default server, the switch
 * stopping the jobs, the admin REST routes and their permissions.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Features;
use P21\Flareo\Mcp\Mcp_Adapter;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * MCP module.
 *
 * @covers \P21\Flareo\Mcp\Mcp_Adapter
 * @covers \P21\Flareo\Modules\Mcp
 * @covers \P21\Flareo\Mcp\Rest_Controller
 */
final class Mcp_Module_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		delete_option( Mcp_Options::OPTION );
		delete_option( Features::OPTION );
	}

	public function tear_down(): void {
		Mcp_Adapter::simulate( null );
		OAuth::set_grant( null );
		parent::tear_down();
	}

	public function test_adapter_states(): void {
		Mcp_Adapter::simulate( '' );
		$this->assertFalse( Mcp_Adapter::ready() );
		$this->assertSame( 'absent', Mcp_Adapter::state()['status'], 'not installed: the Install card' );
		Mcp_Adapter::simulate( '0.6.0' );
		$this->assertFalse( Mcp_Adapter::ready(), 'too old: the endpoint stays off' );
		$this->assertSame( 'old', Mcp_Adapter::state()['status'] );
		$this->assertSame( self_admin_url( 'update-core.php' ), Mcp_Adapter::state()['update_url'], 'Update is a link to WordPress\'s updates screen' );
		Mcp_Adapter::simulate( Mcp_Adapter::TESTED );
		$this->assertTrue( Mcp_Adapter::ready() );
		$this->assertSame( 'ok', Mcp_Adapter::state()['status'] );
		Mcp_Adapter::simulate( '9.0.0' );
		$this->assertTrue( Mcp_Adapter::ready(), 'newer: works, with a soft note' );
		$this->assertSame( 'newer', Mcp_Adapter::state()['status'] );
		$this->assertTrue( Mcp_Adapter::state()['can_install'], 'an administrator may click Install' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertFalse( Mcp_Adapter::state()['can_install'], 'others see the no-permission state' );
	}

	public function test_the_adapter_default_server_is_off_unless_allowed(): void {
		$this->assertFalse( apply_filters( 'mcp_adapter_create_default_server', true ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The adapter's filter.
		Mcp_Options::update( array( 'default_server' => true ) );
		$this->assertTrue( apply_filters( 'mcp_adapter_create_default_server', true ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		$this->assertFalse( apply_filters( 'mcp_adapter_create_default_server', false ), 'never turns it on against another plugin' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
	}

	public function test_core_keeps_the_default_server_off_with_mcp_off(): void {
		$this->assertNotFalse( has_filter( 'mcp_adapter_create_default_server', array( Mcp_Adapter::class, 'default_server' ) ) );
		$this->assertNotContains( 'includes/mcp/class-adapter.php', Features::FILES['mcp'], 'Core, not the module' );
		$this->assertNotContains( 'includes/mcp/class-options.php', Features::FILES['mcp'] );
	}

	public function test_turning_mcp_off_stops_the_jobs_and_keeps_the_log(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Tools::post_create(
			array(
				'title'   => 'Kept',
				'content' => 'x',
			)
		);
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		wp_schedule_event( time() + 60, 'daily', Changes::CRON );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( Features::set( 'mcp', false ) );
		$this->assertFalse( wp_next_scheduled( Changes::CRON ) );
		$this->assertSame( Changes::APPLIED, Changes::get( $row['id'] )['status'], 'the change log is kept' );
		$this->assertTrue( Features::set( 'mcp', true ) );
	}

	public function test_core_knows_the_mcp_crons(): void {
		$this->assertSame( \P21\Flareo\Modules\Mcp::crons(), Features::CRONS['mcp'] );
	}

	public function test_rest_permissions(): void {
		Mcp_Adapter::simulate( Mcp_Adapter::TESTED );
		$state = $this->rest( 'GET', '/admin/mcp' );
		$this->assertSame( 200, $state->get_status() );
		$this->assertSame( rest_url( 'flareo/v1/mcp' ), $state->get_data()['url'] );
		$this->assertSame( 'ok', $state->get_data()['adapter']['status'] );
		$this->assertFalse( $state->get_data()['settings']['default_server'] );
		$this->assertTrue( $state->get_data()['can']['manage'] );
		$this->assertArrayNotHasKey( 'pending', $state->get_data(), 'D18: no approvals' );
		$this->assertArrayNotHasKey( 'bypass_approvals', $state->get_data()['settings'] );
		$this->assertArrayNotHasKey( '/' . \P21\Flareo\Plugin::REST_NS . '/admin/mcp/approvals', rest_get_server()->get_routes() );

		$this->assertSame( 400, $this->rest( 'POST', '/admin/mcp/settings', array( 'retention_days' => 7 ) )->get_status() );
		$saved = $this->rest(
			'POST',
			'/admin/mcp/settings',
			array(
				'bypass_approvals' => true,
				'rate_per_minute'  => 30,
			)
		)->get_data();
		$this->assertSame( 30, $saved['rate_per_minute'] );
		$this->assertArrayNotHasKey( 'bypass_approvals', $saved, 'an old setting is ignored' );

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertNull( $this->rest( 'GET', '/admin/mcp' )->get_data()['settings'], 'settings are for administrators' );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/mcp/settings', array( 'rate_per_minute' => 30 ) )->get_status() );
		$this->assertFalse( $this->rest( 'GET', '/admin/mcp' )->get_data()['can']['manage'] );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/mcp/apps/revoke-all' )->get_status() );
		$this->assertSame( 403, $this->rest( 'DELETE', '/admin/mcp/apps/1/0123456789abcdef' )->get_status(), 'not their app' );
		$this->assertSame( 200, $this->rest( 'GET', '/admin/mcp/changes' )->get_status(), 'their own changes' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/mcp' )->get_status() );
	}

	public function test_others_never_see_each_other_s_changes(): void {
		$a = self::factory()->user->create( array( 'role' => 'editor' ) );
		$b = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $a );
		Tools::post_create(
			array(
				'title'   => 'A',
				'content' => 'x',
			)
		);
		$id = Changes::query( array( 'per_page' => 1 ) )['items'][0]['id'];
		wp_set_current_user( $b );
		$this->assertSame( 0, $this->rest( 'GET', '/admin/mcp/changes?user=' . $a )->get_data()['total'] );
		$this->assertSame( 404, $this->rest( 'POST', '/admin/mcp/changes/' . $id . '/undo' )->get_status() );
		wp_set_current_user( $a );
		$this->assertSame( 200, $this->rest( 'POST', '/admin/mcp/changes/' . $id . '/undo' )->get_status() );
	}

	public function test_the_mcp_screen_mounts_the_app_with_its_tab(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'changes';
		ob_start();
		\P21\Flareo\Admin\Admin_Page::render_mcp();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'data-screen="mcp" data-tab="changes"', $html );
		$this->assertStringContainsString( '<div class="wrap"><hr class="wp-header-end">', $html );
		$this->assertStringContainsString( 'flareo-legacy-hash', $html, 'the 1.0 hashes still forward' );
		$this->assertStringContainsString( 'tabs__tab tabs__tab--current">Change log<', \P21\Flareo\Admin\Admin_Page::skeleton( 'mcp', 'changes' ) );
		$this->assertStringNotContainsString( 'Approvals', \P21\Flareo\Admin\Admin_Page::skeleton( 'mcp', 'mcp' ), 'D18: no Approvals tab' );
		$this->assertStringContainsString( 'tabs__tab tabs__tab--current">MCP Server<', \P21\Flareo\Admin\Admin_Page::skeleton( 'mcp', 'approvals' ), 'an old link opens MCP Server' );
		$this->assertStringContainsString( 'tabs__tab tabs__tab--current">MCP Server<', \P21\Flareo\Admin\Admin_Page::skeleton( 'mcp', 'nope' ) );
		$this->assertSame( 'mcp', \P21\Flareo\Admin\Admin_Page::mcp_tab(), 'D19: MCP on, no tab: MCP Server' );
		$this->assertSame( array( '/p21-flareo/v1/admin/mcp', '/p21-flareo/v1/admin/mcp/apps' ), \P21\Flareo\Admin\Admin_Page::preload_paths( 'mcp', 'mcp' ), 'D19: the others block moved to Context' );
		$this->assertSame( array( '/p21-flareo/v1/admin/mcp', '/p21-flareo/v1/admin/mcp/changes?page=1&per_page=20&status=' ), \P21\Flareo\Admin\Admin_Page::preload_paths( 'mcp', 'changes' ) );

		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh menu for this test.
		\P21\Flareo\Admin\Admin_Page::menu();
		\P21\Flareo\Admin\Admin_Page::enqueue( 'toplevel_page_' . \P21\Flareo\Admin\Admin_Page::SLUG );
		$this->assertTrue( wp_script_is( 'flareo-admin', 'enqueued' ) );
		wp_dequeue_script( 'flareo-admin' );
	}

	public function test_change_rows_carry_user_title_and_edit_link(): void {
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Ed Itor',
			)
		);
		wp_set_current_user( $editor );
		Tools::post_create(
			array(
				'title'   => 'Hello & bye',
				'content' => 'x',
			)
		);
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( 'Ed Itor', $row['user'] );
		$this->assertSame( 'Hello & bye', $row['object_title'] );
		$this->assertStringContainsString( 'post.php?post=' . $row['object_id'], $row['object_url'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', Changes::get( $row['id'] )['object_url'], 'no edit link for who can\'t edit it' );
		wp_delete_post( $row['object_id'], true );
		$this->assertSame( 'Hello & bye', Changes::get( $row['id'] )['object_title'], 'a deleted post keeps its title' );
		wp_delete_user( $editor );
		$this->assertSame( '', Changes::get( $row['id'] )['user'] );
		$this->assertTrue( Mcp_Adapter::state()['file_mods'] );
	}

	public function test_uninstall_removes_the_mcp_data(): void {
		$uninstall = (string) file_get_contents( P21_FLAREO_DIR . '/uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( "'" . Mcp_Options::OPTION . "'", $uninstall );
		$this->assertStringNotContainsString( 'mcp-adapter', $uninstall, 'never removes the adapter' );
		$this->assertStringContainsString( 'Flareo AI MCP', $uninstall, 'removes its own .htaccess lines' );
	}
}
