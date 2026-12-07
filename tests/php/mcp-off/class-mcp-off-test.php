<?php
/**
 * D11, the MCP Server off, with the real MCP Adapter active: none of the module's code runs, no endpoint,
 * no OAuth, and the adapter's own default server stays off. This process loaded the plugin with
 * P21_FLAREO_DISABLE_MODULES=mcp (npm run test:int:off), so nothing here may touch an includes/mcp class.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\McpOff;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Features;
use P21\Flareo\Mcp\Mcp_Adapter;
use P21\Flareo\Plugin;

/**
 * MCP off.
 */
final class Mcp_Off_Test extends \WP_UnitTestCase {

	/**
	 * As an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * The switch reads off, this process never loaded the module, and the adapter is there.
	 */
	public function test_mcp_is_off_with_the_adapter_active(): void {
		$this->assertSame( 'mcp', getenv( 'FLAREO_TESTS_MODULES_OFF' ), 'Run with npm run test:int:off.' );
		$this->assertFalse( Features::enabled( 'mcp' ) );
		$this->assertFalse( Features::loaded( 'mcp' ) );
		$this->assertTrue( Features::loaded( 'chatbot' ) );
		$this->assertTrue( Mcp_Adapter::ready(), 'the real adapter is loaded (npm run test:adapter:fetch)' );
	}

	/**
	 * None of its files are included after a front-end, a REST and an admin request's hooks ran; its
	 * classes don't exist; no hook calls into them.
	 */
	public function test_none_of_its_files_are_included(): void {
		do_action( 'init' );
		rest_get_server();
		do_action( 'parse_request', $GLOBALS['wp'] ?? new \WP() );
		do_action( 'admin_menu' );
		$included = array_map( 'wp_normalize_path', get_included_files() );
		foreach ( Features::FILES['mcp'] as $file ) {
			$this->assertNotContains( wp_normalize_path( P21_FLAREO_DIR . '/' . $file ), $included, $file . ' was included.' );
		}
		foreach ( array( 'Modules\\Mcp', 'Mcp\\Server', 'Mcp\\OAuth', 'Mcp\\Consent', 'Mcp\\Tools', 'Mcp\\Changes' ) as $class ) {
			$this->assertFalse( class_exists( 'P21\\Flareo\\' . $class, false ), $class );
		}
		foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
			foreach ( $filter->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'];
					if ( is_array( $fn ) && is_string( $fn[0] ) && str_starts_with( $fn[0], 'P21\\Flareo\\Mcp\\' ) ) {
						$this->assertSame( array( Mcp_Adapter::class, 'default_server' ), $fn, $hook . ': only Core\'s default-server filter' );
					}
				}
			}
		}
	}

	/**
	 * No /flareo/v1/mcp, no OAuth routes, no admin MCP routes, and no adapter default server.
	 */
	public function test_no_endpoint_and_no_default_server(): void {
		$routes = array_keys( rest_get_server()->get_routes() );
		foreach ( $routes as $route ) {
			$this->assertStringStartsNotWith( '/flareo/v1', $route, 'no MCP endpoint, no OAuth register/token/revoke' );
			$this->assertStringStartsNotWith( '/' . Plugin::REST_NS . '/admin/mcp', $route );
			$this->assertStringNotContainsString( 'mcp-adapter-default-server', $route, 'the adapter\'s default server stays off' );
		}
		$this->assertContains( '/' . Plugin::REST_NS . '/admin/providers', $routes, 'Core\'s routes are there' );
	}

	/**
	 * Core keeps its filter with the module off (ARCH, D1): present, and it answers false.
	 */
	public function test_the_default_server_filter_is_present_and_false(): void {
		$this->assertNotFalse( has_filter( 'mcp_adapter_create_default_server', array( Mcp_Adapter::class, 'default_server' ) ) );
		$this->assertFalse( apply_filters( 'mcp_adapter_create_default_server', true ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The adapter's filter.
	}

	/**
	 * No .well-known answer: WordPress's own 404 path, not Flareo's metadata.
	 */
	public function test_no_well_known(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/.well-known/oauth-protected-resource/wp-json/flareo/v1/mcp' ) );
		$this->assertTrue( is_404() );
		$this->go_to( home_url( '/.well-known/oauth-authorization-server' ) );
		$this->assertTrue( is_404() );
		$this->go_to( home_url( '/flareo-oauth/authorize' ) );
		$this->assertTrue( is_404(), 'no consent page' );
	}

	/**
	 * No MCP cron events, even those left from when it was on (turned off without its stop()).
	 */
	public function test_no_crons(): void {
		wp_schedule_event( time() + 60, 'daily', 'p21_flareo_mcp_changes_daily' );
		wp_schedule_event( time() + 60, 'daily', 'p21_flareo_mcp_grants_daily' );
		Plugin::activate();
		do_action( 'init' );
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			$hooks = array_merge( $hooks, array_keys( (array) $events ) );
		}
		foreach ( Features::CRONS['mcp'] as $hook ) {
			$this->assertNotContains( $hook, $hooks );
		}
		$this->assertContains( Plugin::CRON_PURGE, $hooks );
	}

	/**
	 * D19: Connections (Core) opens on API Providers; the MCP tabs mount the app, which draws their off state
	 * from FlareoAdmin.modules. Context lists no abilities (they're MCP code in 1.1). The menu keeps every page.
	 */
	public function test_off_tabs_and_menu(): void {
		global $submenu;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh menu for this test.
		Admin_Page::menu();
		$this->assertSame( array( Admin_Page::SLUG, Admin_Page::CONTEXT, Admin_Page::CHATBOT, Admin_Page::SETTINGS ), array_column( (array) ( $submenu[ Admin_Page::SLUG ] ?? array() ), 2 ) );
		try {
			unset( $_GET['tab'] );
			$this->assertSame( 'providers', Admin_Page::mcp_tab(), 'no tab: API Providers' );
			ob_start();
			Admin_Page::render_mcp();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'data-screen="mcp" data-tab="providers"', $html );
			$this->assertStringNotContainsString( 'is turned off', $html, 'no PHP off page: API Providers works' );
			foreach ( array( 'mcp', 'changes', 'connect' ) as $tab ) {
				$_GET['tab'] = $tab;
				$this->assertSame( 'connect' === $tab ? 'mcp' : $tab, Admin_Page::mcp_tab(), 'an explicit MCP tab still opens: the app draws its off state' );
				$this->assertSame( array(), Admin_Page::preload_paths( 'mcp', Admin_Page::mcp_tab() ), 'none of MCP\'s routes exist' );
			}
			$this->assertSame( array( '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/plugin' ), Admin_Page::preload_paths( 'mcp', 'providers' ) );
			$this->assertSame( array( '/p21-flareo/v1/admin/context/abilities' ), Admin_Page::preload_paths( 'context' ) );
		} finally {
			unset( $_GET['tab'] );
		}

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/p21-flareo/v1/admin/context/abilities' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'items'     => array(),
				'mcp'       => false,
				'assistant' => false,
			),
			$response->get_data()
		);

		if ( is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh registry.
			try {
				Admin_Page::enqueue( 'toplevel_page_' . Admin_Page::SLUG );
				$this->assertTrue( wp_script_is( 'flareo-admin', 'enqueued' ), 'Connections loads the app with MCP off' );
				$boot = (string) wp_scripts()->get_data( 'flareo-admin', 'before' )[1];
				$this->assertStringContainsString( '"modules":{"mcp":false,', $boot );
				$this->assertStringContainsString( '"forcedOff":{"mcp":true,', $boot, 'this suite keeps MCP off in code: no Turn on' );
			} finally {
				$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	/**
	 * PR 5: with the chatbot on and MCP off, none of the chatbot's abilities is registered.
	 */
	public function test_no_chatbot_abilities(): void {
		$this->assertTrue( Features::loaded( 'chatbot' ) );
		$this->assertFalse( class_exists( 'P21\\Flareo\\Mcp\\Tools\\Chatbot_Tools', false ) );
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'No abilities API.' );
		}
		$this->assertEmpty( preg_grep( '#^flareo/#', array_map( static fn( $a ) => $a->get_name(), wp_get_abilities() ) ) );
	}

	/**
	 * The 1.0.x upgrade notice never shows while MCP Server isn't loaded, even on a flagged site.
	 */
	public function test_no_upgrade_notice(): void {
		update_option( \P21\Flareo\Admin\Mcp_Intro::OPTION, '1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array(), \P21\Flareo\Admin\Mcp_Intro::notices() );
		$this->assertNotContains( 'mcp-intro', array_column( \P21\Flareo\Admin\Notices::for_screen( 'mcp' ), 'id' ) );
		delete_option( \P21\Flareo\Admin\Mcp_Intro::OPTION );
	}

	/**
	 * D25 with MCP Server off: the MCP tabs' frames keep their heading (the app draws it above the off card), and
	 * Abilities keeps its heading over the one off card.
	 */
	public function test_off_tab_frames_keep_their_heading(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( array( 'mcp', 'mcp', 'MCP Server' ), array( 'mcp', 'changes', 'Change log' ), array( 'context', 'abilities', 'Abilities' ) ) as list( $screen, $tab, $title ) ) {
			$html = Admin_Page::skeleton( $screen, $tab );
			$this->assertSame( 1, preg_match_all( '#<h2[ >]#', $html ), "$screen/$tab: one h2" );
			$this->assertStringContainsString( '<h2 class="page-header__title">' . $title . '</h2>', $html, "$screen/$tab" );
		}
	}
	/**
	 * D36: skills and rules are Core: their post types and admin routes work with the MCP Server off.
	 */
	public function test_skills_and_rules_work_with_mcp_off(): void {
		$this->assertTrue( post_type_exists( \P21\Flareo\Skills\Skills::POST_TYPE ) );
		$this->assertTrue( post_type_exists( \P21\Flareo\Skills\Rules::POST_TYPE ) );
		$request = new \WP_REST_Request( 'POST', '/p21-flareo/v1/admin/rules' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( '{"text":"Be brief."}' );
		$this->assertSame( 201, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( array( 'Be brief.' ), \P21\Flareo\Skills\Rules::enabled() );
		$this->assertSame( 200, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/p21-flareo/v1/admin/skills' ) )->get_status() );
	}
}
