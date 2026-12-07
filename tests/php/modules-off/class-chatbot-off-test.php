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
		// D37: drawing the styled off page, and its stylesheet, loads none of the module either.
		set_current_screen( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		do_action( 'admin_enqueue_scripts', get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		foreach ( array( '', 'knowledge', 'conversations' ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			Admin_Page::render();
			ob_end_clean();
		}
		unset( $_GET['tab'] );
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
		// The AI Chatbot page only: MCP Server (on here) and AI API Provider load the app for their own screens.
		set_current_screen( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		do_action( 'admin_menu' );
		do_action( 'admin_enqueue_scripts', get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		foreach ( array_keys( wp_scripts()->registered ) as $handle ) {
			$this->assertStringNotContainsString( 'flareo', $handle, $handle . ' is registered.' );
		}
		// D37: the off page is styled with admin.css alone (when built), and nothing else.
		$styles = array_values( array_filter( array_keys( wp_styles()->registered ), static fn( string $h ): bool => str_contains( $h, 'flareo' ) ) );
		$this->assertSame( is_readable( P21_FLAREO_DIR . '/build/admin/admin.css' ) ? array( 'flareo-admin' ) : array(), $styles );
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
	 * Pending chatbot jobs left in Action Scheduler's table are deleted once per change (another plugin's
	 * Action Scheduler would run them with no callback); other plugins' jobs stay.
	 */
	public function test_pending_jobs_are_cleared_once(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'actionscheduler_actions';
		$made  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) ); // A real table: SHOW TABLES doesn't list temporary ones.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		if ( $made ) {
			$wpdb->query( "CREATE TABLE {$table} ( action_id bigint(20) unsigned NOT NULL AUTO_INCREMENT, hook varchar(191) NOT NULL, status varchar(20) NOT NULL, PRIMARY KEY (action_id) )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$add   = static fn( string $hook ): bool => (bool) $wpdb->insert(
			$table,
			array(
				'hook'   => $hook,
				'status' => 'pending',
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = static fn( string $hook ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE hook = %s AND status = 'pending'", $hook ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		try {
			delete_option( Features::JOBS_CLEARED );
			$add( 'p21_flareo_index_rebuild' );
			$add( 'woocommerce_cleanup_draft_orders' );
			Features::clear_off_crons();
			$this->assertSame( 0, $count( 'p21_flareo_index_rebuild' ) );
			$this->assertSame( 1, $count( 'woocommerce_cleanup_draft_orders' ) );
			$this->assertSame( '1', get_option( Features::JOBS_CLEARED ) );
			$add( 'p21_flareo_index_rebuild' );
			Features::clear_off_crons();
			$this->assertSame( 1, $count( 'p21_flareo_index_rebuild' ), 'Once per change, not on every request.' );
		} finally {
			if ( $made ) {
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			} else {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE hook IN (%s, %s)", 'p21_flareo_index_rebuild', 'woocommerce_cleanup_draft_orders' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			delete_option( Features::JOBS_CLEARED );
		}
	}

	/**
	 * Its page and tabs show the off-state page; AI Chatbot stays in the menu (the way to turn it on).
	 */
	public function test_off_page_and_menu(): void {
		global $submenu;
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh menu for this test.
		Admin_Page::menu();
		$slugs = array_column( (array) ( $submenu[ Admin_Page::SLUG ] ?? array() ), 2 );
		$this->assertSame( array( Admin_Page::SLUG, Admin_Page::CONTEXT, Admin_Page::CHATBOT, Admin_Page::SETTINGS ), $slugs ); // D19: Connections and Context are Core. D15: Settings, Core, stays with every module off.

		foreach ( array( '', 'knowledge', 'conversations' ) as $page ) {
			$_GET['tab'] = $page;
			ob_start();
			Admin_Page::render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'AI Chatbot is turned off', $html, $page );
			// Off by the constant here: the page says so and offers no "Turn on" that can't work.
			$this->assertStringContainsString( 'This site&#039;s setup keeps AI Chatbot off. Ask your developer or host.', $html );
			$this->assertStringNotContainsString( '<form', $html );
			$this->assertStringNotContainsString( '<button', $html );
			$this->assertStringContainsString( 'data-screen="off"', $html, 'D37: the off template, not the app root' );
			$this->assertStringNotContainsString( 'admin.js', $html, 'the app is not loaded' );
		}
		unset( $_GET['tab'] );
	}

	/**
	 * Core still works: providers, notices, privacy, the switch.
	 */
	public function test_core_still_works(): void {
		$request = new \WP_REST_Request( 'POST', '/' . Plugin::REST_NS . '/admin/providers/azure/test' );
		$test    = rest_get_server()->dispatch( $request );
		$this->assertSame( 'no_base_url', $test->get_data()['code'] ); // 1.1 (D8, D30): Azure has no fixed address.
		$this->assertSame( 200, rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/' . Plugin::REST_NS . '/admin/providers' ) )->get_status() );

		Notices::flush();
		$ids = array_column( Notices::collect(), 'id' );
		$this->assertNotContains( 'mail-failing', $ids );
		$this->assertNotContains( 'turnstile-outage', $ids );

		$this->assertArrayHasKey( 'flareo', apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		$this->assertArrayHasKey( 'flareo', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );

		$this->assertTrue( Features::forced_off( 'chatbot' ) );
		$this->assertSame( 'forced_off', Features::set( 'chatbot', true )->get_error_code() );
		$this->assertFalse( get_option( Features::OPTION ) );
	}

	/**
	 * PR 5: the MCP Server runs, but the chatbot's abilities don't exist (they need both modules); the rest do.
	 */
	public function test_the_mcp_server_has_no_chatbot_abilities(): void {
		$this->assertTrue( Features::loaded( 'mcp' ) );
		$this->assertFalse( \P21\Flareo\Mcp\Tools\Chatbot_Tools::available() );
		\P21\Flareo\Mcp\Tools::reset();
		$names = array_keys( \P21\Flareo\Mcp\Tools::defs() );
		$this->assertContains( 'flareo/post-create', $names );
		$this->assertContains( 'flareo/skill-get', $names, 'D36: skills and rules don\'t need the chatbot' );
		$this->assertContains( 'flareo/rule-create', $names );
		foreach ( array( 'flareo/knowledge-list', 'flareo/knowledge-reindex', 'flareo/bot-settings-update', 'flareo/conversations-list' ) as $name ) {
			$this->assertNotContains( $name, $names );
		}
		$this->assertEmpty( preg_grep( '#^flareo/(knowledge|bot-settings|conversation)#', $names ) );
	}
}
