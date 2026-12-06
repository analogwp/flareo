<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Loading (0.2.5, owner feedback): each screen's first requests are preloaded into the page (WordPress's
 * rest_preload_api_request + apiFetch's preloading middleware), and the frame is an Alpha skeleton with a
 * fallback when the app doesn't start, never a bare "Loading…".
 *
 * @covers \P21\Flareo\Admin\Admin_Page
 */
final class Admin_Loading_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		if ( ! is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
			$this->markTestSkipped( 'Needs the built admin app (npm run build:admin).' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Admin_Page::menu();
		// A fresh script registry, as on a page load: WordPress registers its packages (wp-api-fetch) again. Other
		// tests empty the registry.
		$GLOBALS['wp_scripts'] = null;
		wp_scripts();
	}

	public function tear_down(): void {
		$GLOBALS['wp_scripts'] = null;
		parent::tear_down();
	}

	/**
	 * The inline script after wp-api-fetch on a screen, decoded to path => response.
	 *
	 * @param string $screen settings|knowledge|conversations.
	 * @return array<string, mixed>
	 */
	private function preloaded( string $screen ): array {
		$scripts = wp_scripts();
		$this->assertTrue( $scripts->query( 'wp-api-fetch', 'registered' ) !== false, 'WordPress registers wp-api-fetch' );
		$scripts->registered['wp-api-fetch']->extra['after'] = array(); // only this screen's addition
		if ( 'settings' !== $screen ) {
			$_GET['tab'] = $screen; // D10: one page, the screen is its tab.
		}
		Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		unset( $_GET['tab'] );
		$after = implode( "\n", (array) $scripts->get_data( 'wp-api-fetch', 'after' ) );
		$this->assertMatchesRegularExpression( '/wp\.apiFetch\.use\( wp\.apiFetch\.createPreloadingMiddleware\( (\{.*\}) \) \);/s', $after );
		preg_match( '/createPreloadingMiddleware\( (\{.*\}) \) \);/s', $after, $m );
		return (array) json_decode( $m[1], true );
	}

	public function test_settings_preloads_admin_settings_with_its_real_answer(): void {
		$data = $this->preloaded( 'settings' );
		$this->assertArrayHasKey( '/p21-flareo/v1/admin/settings', $data );
		$body = $data['/p21-flareo/v1/admin/settings']['body'];
		$this->assertArrayHasKey( 'settings', $body );
		$this->assertArrayHasKey( 'instructions_default', $body );
		$this->assertArrayNotHasKey( 'anthropic_key_enc', $body['settings'], 'never a secret in the page' );
		$this->assertArrayHasKey( 'providers', $data['/p21-flareo/v1/admin/providers']['body'], 'Connection loads with no request' );
		$this->assertArrayHasKey( '/p21-flareo/v1/admin/usage', $data, 'the 30-day usage report too' );
	}

	public function test_inline_json_cannot_close_the_script_tag(): void {
		$id = \P21\Flareo\Knowledge\Knowledge_Base::create( 'Script test', 'Before <!-- <script> after </script> & "quotes" \'apos\'', true );
		$this->assertIsInt( $id );
		$_GET['edit'] = (string) $id;
		$_GET['tab']  = 'knowledge';
		$scripts      = wp_scripts();
		$scripts->registered['wp-api-fetch']->extra['after'] = array();
		Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		unset( $_GET['edit'], $_GET['tab'] );
		$after = implode( "\n", (array) $scripts->get_data( 'wp-api-fetch', 'after' ) );
		$this->assertStringContainsString( '\u003C!-- \u003Cscript\u003E', $after, 'audit L1: hex-escaped' );
		foreach ( array( '<!--', '<script', '</script', '"quotes"' ) as $raw ) {
			$this->assertStringNotContainsString( $raw, $after );
		}
		$before = implode( "\n", (array) $scripts->get_data( 'flareo-admin', 'before' ) );
		$this->assertStringContainsString( 'window.FlareoAdmin={', $before );
		$this->assertStringNotContainsString( "'", $before, 'HEX flags on the boot data too' );
	}

	public function test_knowledge_and_conversations_preload_their_first_list_page(): void {
		$knowledge = $this->preloaded( 'knowledge' );
		$this->assertArrayHasKey( '/p21-flareo/v1/admin/knowledge?page=1&per_page=20&search=&status=all', $knowledge );
		$this->assertArrayHasKey( 'items', $knowledge['/p21-flareo/v1/admin/knowledge?page=1&per_page=20&search=&status=all']['body'] );
		$this->assertArrayHasKey( 'kb_left_out', $knowledge['/p21-flareo/v1/admin/index/status']['body'], 'the index panel and D11 warning load with no request' );

		$conversations = $this->preloaded( 'conversations' );
		$this->assertArrayHasKey( '/p21-flareo/v1/admin/conversations?page=1&per_page=20&search=&status=', $conversations );
		$this->assertArrayHasKey( 'items', $conversations['/p21-flareo/v1/admin/conversations?page=1&per_page=20&search=&status=']['body'] );
	}

	public function test_the_paths_match_what_the_app_asks_for(): void {
		$this->assertSame( array( '/p21-flareo/v1/admin/settings', '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/usage' ), Admin_Page::preload_paths( 'settings' ) );
		$this->assertSame( array( '/p21-flareo/v1/admin/knowledge?page=1&per_page=20&search=&status=all', '/p21-flareo/v1/admin/index/status' ), Admin_Page::preload_paths( 'knowledge' ) );
		$this->assertSame( array( '/p21-flareo/v1/features', '/p21-flareo/v1/admin/plugin' ), Admin_Page::preload_paths( 'plugin-settings' ), 'D15 Settings' );
		$this->assertSame( array(), Admin_Page::preload_paths( 'unknown' ) );
	}

	public function test_the_frame_is_a_skeleton_with_a_fallback_never_a_bare_loading_text(): void {
		$_GET['page'] = Admin_Page::CHATBOT;
		ob_start();
		Admin_Page::render();
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );

		$this->assertStringNotContainsString( 'Loading…', $html );
		$this->assertStringContainsString( 'class="flareo-admin"', $html );
		$this->assertStringContainsString( 'class="plugin__topbar"', $html, 'the header with the icon and name' );
		$this->assertStringContainsString( '<span class="tabs__tab">Chatbot</span>', $html, 'the tab bar' );
		$this->assertMatchesRegularExpression( '/<div class="skeleton" role="status" aria-label="Loading settings">(<span class="skeleton__line[^"]*"><\/span>){8}<\/div>/', $html );
		$this->assertStringContainsString( 'id="flareo-admin-frame"', $html, 'the fallback script' );
		$this->assertStringContainsString( ',' . Admin_Page::APP_START_TIMEOUT . ');', $html );
		$this->assertStringContainsString( 'npm run build', $html );
		$this->assertStringContainsString( 'r.dataset.mounted', $html, 'main.tsx marks the app as started' );
		$this->assertStringContainsString( 'theme-toggle__icon--moon', $html, 'the switcher, as the app draws it' );
		$this->assertStringContainsString( 'theme-toggle__icon--sun', $html );
		$this->assertStringContainsString( 'localStorage.getItem("flareo-admin-theme")', $html, 'data-theme set before the first paint picks the icon' );
	}

	public function test_a_stale_build_prints_its_notice_in_the_frame_outside_the_app_root(): void {
		$stamp  = P21_FLAREO_DIR . '/build/version.txt';
		$before = is_readable( $stamp ) ? (string) file_get_contents( $stamp ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.
		$mtime  = null === $before ? 0 : (int) filemtime( $stamp ); // Put back too: a fresh mtime would make a stale checkout look built for the rest of the run.
		file_put_contents( $stamp, "0.0.1 test\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		try {
			$_GET['page'] = Admin_Page::CHATBOT;
			ob_start();
			Admin_Page::render();
			$html = (string) ob_get_clean();
			unset( $_GET['page'] );
		} finally {
			if ( null === $before ) {
				unlink( $stamp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture.
			} else {
				file_put_contents( $stamp, $before ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
				touch( $stamp, $mtime ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Test fixture.
				clearstatcache( true, $stamp );
			}
		}
		$notice = strpos( $html, 'id="flareo-build-notice"' );
		$root   = strpos( $html, 'id="flareo-admin"' );
		$this->assertNotFalse( $notice, 'printed by PHP, whatever the app' );
		$this->assertLessThan( $root, $notice, 'before the app root, so an old app cannot wipe it' );
		$this->assertStringContainsString( 'notice notice--danger notice-error inline', $html, 'Alpha markup; wp-admin styling if Flareo AI\'s CSS is missing; common.js leaves it' );
		$this->assertStringContainsString( 'built from 0.0.1 test', $html );
		$this->assertStringContainsString( '<code>npm run build</code>', $html );
		$this->assertStringContainsString( 'getElementById("flareo-build-notice")', $html, 'the frame script moves it into the content column' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', Admin_Page::build_notice(), 'admins only' );
	}

	public function test_knowledge_and_conversations_frames(): void {
		foreach ( array( 'settings', 'knowledge', 'conversations' ) as $screen ) {
			$html = Admin_Page::skeleton( $screen );
			$this->assertStringContainsString( '<nav class="tabs tabs--nav plugin__pagenav" aria-hidden="true">', $html, 'the page tabs, as ChatbotNav draws them' );
			$this->assertSame( 3, substr_count( (string) strstr( (string) strstr( $html, 'plugin__pagenav' ), '</nav>', true ), 'class="tabs__tab' ) );
			$this->assertSame( 1, substr_count( $html, 'tabs__tab--current' ), $screen );
		}
		$this->assertStringContainsString( 'tabs__tab--current">Knowledge<', Admin_Page::skeleton( 'knowledge' ) );
		$this->assertStringContainsString( 'aria-label="Loading entries"', Admin_Page::skeleton( 'knowledge' ) );
		$this->assertStringContainsString( 'aria-label="Loading conversations"', Admin_Page::skeleton( 'conversations' ) );
		$this->assertStringContainsString( 'aria-label="Loading settings"', Admin_Page::skeleton( 'plugin-settings' ) );
		$this->assertStringNotContainsString( 'plugin__pagenav', Admin_Page::skeleton( 'plugin-settings' ), 'D15 Settings has no page tabs' );
		$this->assertStringContainsString( 'This screen couldn&#039;t load.', Admin_Page::failed_notice() );
	}

	/**
	 * D24: Context → Abilities loads in the app's layout (nav · table · aside); no stale access copy.
	 */
	public function test_the_abilities_frame_has_the_nav_table_and_aside(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$html = Admin_Page::skeleton( 'context', 'abilities' );
		$this->assertStringContainsString( '<div class="ab-layout"><div class="ab-nav" aria-hidden="true">', $html );
		$this->assertStringContainsString( '<section class="card ab-main">', $html );
		$this->assertStringContainsString( '<aside class="ab-aside" aria-hidden="true">', $html );
		$this->assertStringContainsString( 'aria-label="Loading abilities"', $html );
		$this->assertStringContainsString( 'tabs__tab--current">Abilities<', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'access each ability', $html, 'D21: no access per ability' );
		$this->assertStringNotContainsString( 'ab-layout', Admin_Page::skeleton( 'context', 'skills' ) );

		// Without manage_options the app draws no aside (ab-layout--solo), so neither does the frame.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$solo = Admin_Page::skeleton( 'context', 'abilities' );
		$this->assertStringContainsString( '<div class="ab-layout ab-layout--solo"><div class="ab-nav" aria-hidden="true">', $solo );
		$this->assertStringContainsString( '<section class="card ab-main">', $solo );
		$this->assertStringNotContainsString( 'ab-aside', $solo );
	}

	/**
	 * D25: each Connections and Context tab's frame has one h2, the tab's own heading (as the app draws it).
	 */
	public function test_each_tab_frame_has_its_own_heading(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$want = array(
			array( 'mcp', 'mcp', 'MCP Server', 'Approve the AI apps that can work on this site' ),
			array( 'mcp', 'changes', 'Change log', 'Every change your AI apps made on this site' ),
			array( 'mcp', 'providers', 'API Providers', 'Your AI keys, in one place.' ),
			array( 'context', 'abilities', 'Abilities', 'Everything AI apps can do on this site' ),
			array( 'context', 'skills', 'Skills', 'Coming soon: show your AI how a job is done' ),
			array( 'context', 'rules', 'Rules', 'Coming soon: house rules every AI app follows' ),
		);
		foreach ( $want as list( $screen, $tab, $title, $lead ) ) {
			$html = Admin_Page::skeleton( $screen, $tab );
			$this->assertSame( 1, preg_match_all( '#<h2[ >]#', $html ), "$screen/$tab: one h2" );
			$this->assertStringContainsString( '<h2 class="page-header__title">' . $title . '</h2>', $html, "$screen/$tab" );
			$this->assertStringContainsString( '<p class="page-header__lead">' . esc_html( $lead ), $html, "$screen/$tab" );
			$this->assertStringNotContainsString( '>Connections</h2>', $html );
			$this->assertStringNotContainsString( '>Context</h2>', $html );
		}
	}
}
