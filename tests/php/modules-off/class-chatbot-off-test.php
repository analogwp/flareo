<?php
/**
 * D11, the AI Chatbot off: none of its code runs. This process loaded the plugin with
 * P21_FLAREO_DISABLE_MODULES=chatbot (npm run test:int:off), so nothing here may touch a chatbot class.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\ModulesOff;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Admin\Notices;
use P21\Flareo\Features;
use P21\Flareo\Plugin;
use P21\Flareo\Settings;

/**
 * Chatbot off.
 */
final class Chatbot_Off_Test extends \WP_UnitTestCase {

	/**
	 * As an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * The switch reads off, and this process never loaded the module.
	 */
	public function test_the_chatbot_is_off(): void {
		$this->assertSame( 'chatbot', getenv( 'FLAREO_TESTS_MODULES_OFF' ), 'Run with npm run test:int:off.' );
		$this->assertFalse( Features::enabled( 'chatbot' ) );
		$this->assertFalse( Features::loaded( 'chatbot' ) );
		$this->assertTrue( Features::loaded( 'mcp' ) );
	}

	/**
	 * None of its files are included, after a front-end and an admin request's hooks ran.
	 */
	public function test_none_of_its_files_are_included(): void {
		do_action( 'init' );
		do_action( 'wp_enqueue_scripts' );
		do_action( 'admin_menu' );
		$included = array_map( 'wp_normalize_path', get_included_files() );
		foreach ( Features::FILES['chatbot'] as $file ) {
			$this->assertNotContains( wp_normalize_path( P21_FLAREO_DIR . '/' . $file ), $included, $file . ' was included.' );
		}
		foreach ( $included as $file ) {
			$this->assertStringNotContainsString( '/vendor/woocommerce/action-scheduler/', $file, 'Action Scheduler is the chatbot\'s; it loads only with it.' );
		}
		$this->assertFalse( class_exists( \P21\Flareo\Modules\Chatbot::class, false ) );
	}

	/**
	 * None of its REST routes; Core's are there.
	 */
	public function test_routes(): void {
		$routes = array_keys( rest_get_server()->get_routes( Plugin::REST_NS ) );
		foreach ( array( '/config', '/ask', '/handoff', '/admin/settings', '/admin/knowledge', '/admin/conversations', '/admin/index/status' ) as $chatbot ) {
			foreach ( $routes as $route ) {
				$this->assertStringStartsNotWith( '/' . Plugin::REST_NS . $chatbot, $route );
			}
		}
		foreach ( array( '/admin/providers', '/features' ) as $core ) {
			$this->assertContains( '/' . Plugin::REST_NS . $core, $routes );
		}
	}

	/**
	 * No assets on the front end or on the plugin's screens; no block, no shortcode.
	 */
	public function test_no_assets_blocks_or_shortcode(): void {
		do_action( 'init' );
		do_action( 'wp_enqueue_scripts' );
		set_current_screen( 'toplevel_page_' . Admin_Page::SLUG );
		do_action( 'admin_menu' );
		do_action( 'admin_enqueue_scripts', 'toplevel_page_' . Admin_Page::SLUG );
		foreach ( array( wp_scripts(), wp_styles() ) as $deps ) {
			foreach ( array_keys( $deps->registered ) as $handle ) {
				$this->assertStringNotContainsString( 'flareo', $handle, $handle . ' is registered.' );
			}
		}
		foreach ( array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $block ) {
			$this->assertStringNotContainsString( 'flareo', $block );
		}
		$this->assertFalse( shortcode_exists( 'p21_flareo_chat' ) );
		$this->assertFalse( post_type_exists( 'p21_flareo_entry' ) );
	}

	/**
	 * No chatbot cron events; Core's retention purge stays.
	 */
	public function test_crons(): void {
		// Left from when the chatbot was on, then turned off without its stop() (the constant here).
		wp_schedule_event( time() + 60, 'daily', 'p21_flareo_refresh_avatars' );
		wp_schedule_single_event( time() + 60, 'p21_flareo_refresh_avatars_soon' );
		Plugin::activate();
		do_action( 'init' );
		$hooks = array();
		foreach ( (array) _get_cron_array() as $events ) {
			$hooks = array_merge( $hooks, array_keys( (array) $events ) );
		}
		foreach ( array( 'p21_flareo_refresh_avatars', 'p21_flareo_refresh_avatars_soon', 'p21_flareo_rebuild_corpus', 'p21_flareo_index_rebuild', 'action_scheduler_run_queue' ) as $hook ) {
			$this->assertNotContains( $hook, $hooks );
		}
		$this->assertContains( Plugin::CRON_PURGE, $hooks );
	}

	/**
	 * Its screens show the off-state page with "Turn on"; Knowledge and Conversations leave the menu.
	 */
	public function test_off_page_and_menu(): void {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh menu for this test.
		Admin_Page::menu();
		$slugs = array_column( (array) ( $submenu[ Admin_Page::SLUG ] ?? array() ), 2 );
		$this->assertContains( Admin_Page::SLUG, $slugs );
		$this->assertNotContains( Admin_Page::KNOWLEDGE, $slugs );
		$this->assertNotContains( Admin_Page::CONVERSATIONS, $slugs );

		foreach ( array( Admin_Page::SLUG, Admin_Page::KNOWLEDGE, Admin_Page::CONVERSATIONS ) as $page ) {
			$_GET['page'] = $page;
			ob_start();
			Admin_Page::render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'AI Chatbot is turned off', $html, $page );
			$this->assertStringContainsString( 'name="module" value="chatbot"', $html );
			$this->assertStringNotContainsString( 'flareo-admin', $html, 'No app root: the app is not loaded.' );
		}
		unset( $_GET['page'] );
	}

	/**
	 * Core still works: providers, notices, privacy, the switch.
	 */
	public function test_core_still_works(): void {
		Settings::update( array( 'compatible' => array( 'base_url' => '' ) ) );
		$request = new \WP_REST_Request( 'POST', '/' . Plugin::REST_NS . '/admin/providers/compatible/test' );
		$test    = rest_get_server()->dispatch( $request );
		$this->assertSame( 'not_configured', $test->get_data()['code'] );
		$this->assertSame( 200, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/' . Plugin::REST_NS . '/admin/providers' ) )->get_status() );

		Notices::flush();
		$ids = array_column( Notices::collect(), 'id' );
		$this->assertNotContains( 'mail-failing', $ids );
		$this->assertNotContains( 'turnstile-outage', $ids );

		$this->assertArrayHasKey( 'flareo', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'flareo', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );

		$this->assertTrue( Features::set( 'chatbot', true ) );
		$this->assertTrue( (bool) get_option( Features::OPTION )['chatbot'] );
		$this->assertFalse( Features::loaded( 'chatbot' ), 'It loads on the next request, not this one.' );
		delete_option( Features::OPTION );
	}
}
