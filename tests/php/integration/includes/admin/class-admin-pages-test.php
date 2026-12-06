<?php
/**
 * The 1.1 menu (D10, D12): MCP Server, AI Chatbot (with Knowledge and Conversations as tabs), AI API
 * Provider; Setup and the 1.0 slugs hidden, redirecting; every admin address built by Admin_Page::url().
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Admin\Setup;
use P21\Flareo\Plugin;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Admin pages.
 *
 * @covers \P21\Flareo\Admin\Admin_Page
 */
final class Admin_Pages_Test extends Integration_Test_Case {

	/**
	 * The request's query, put back after each test.
	 *
	 * @var array<string, mixed>
	 */
	private array $get = array();

	public function set_up(): void {
		parent::set_up();
		$this->get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		global $menu, $submenu, $_registered_pages;
		$menu              = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh admin menu.
		$submenu           = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_registered_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Admin_Page::menu();
	}

	public function tear_down(): void {
		$_GET = $this->get;
		parent::tear_down();
	}

	public function test_url_and_path(): void {
		$this->assertSame( admin_url( 'admin.php?page=flareo' ), Admin_Page::url() );
		$this->assertSame( admin_url( 'admin.php?page=flareo-chatbot&tab=conversations' ), Admin_Page::url( Admin_Page::CHATBOT, 'conversations' ) );
		$this->assertSame( 'admin.php?page=flareo', Admin_Page::path(), 'Freemius first-path: the SDK page' );
		$this->assertSame(
			admin_url( 'admin.php?page=flareo-chatbot&tab=knowledge&edit=12&q=a%20b%26c' ),
			Admin_Page::url(
				Admin_Page::CHATBOT,
				'knowledge',
				array(
					'edit' => 12,
					'q'    => 'a b&c',
				)
			),
			'values encoded'
		);
	}

	public function test_the_menu(): void {
		global $submenu;
		// D19: Connections · Context · AI Chatbot · Settings (D15: Settings is always last).
		$this->assertSame( array( Admin_Page::SLUG, Admin_Page::CONTEXT, Admin_Page::CHATBOT, Admin_Page::SETTINGS ), array_column( (array) $submenu[ Admin_Page::SLUG ], 2 ) );
		$this->assertSame( array( 'Connections', 'Context', 'AI Chatbot', 'Settings' ), array_column( (array) $submenu[ Admin_Page::SLUG ], 0 ) );
		$this->assertSame( 'manage_options', $submenu[ Admin_Page::SLUG ][3][1] );
		$this->assertSame( admin_url( 'admin.php?page=flareo-settings' ), Admin_Page::url( Admin_Page::SETTINGS ) );
		$this->assertContains( Admin_Page::SETTINGS, Admin_Page::slugs(), 'notices, the opt-in guard and Turn on\'s way back know it' );
		$this->assertNotFalse( has_action( 'load-toplevel_page_' . Admin_Page::SLUG, array( Setup::class, 'maybe_redirect' ) ), 'D9: the one-time trip to Setup' );
		$this->assertFalse( has_action( 'load-' . get_plugin_page_hookname( Admin_Page::SETUP, '' ), array( Admin_Page::class, 'redirect_hidden' ) ), 'Setup is a page of its own now' );
		foreach ( array( Admin_Page::KNOWLEDGE, Admin_Page::CONVERSATIONS ) as $hidden ) {
			$hook = get_plugin_page_hookname( $hidden, '' );
			$this->assertNotFalse( has_action( 'load-' . $hook, array( Admin_Page::class, 'redirect_hidden' ) ), $hidden . ' redirects before any output' );
			$this->assertTrue( user_can( get_current_user_id(), 'manage_options' ) );
		}
	}

	public function test_hidden_pages_go_to_their_tab_with_the_query_kept(): void {
		$_GET = array(
			'page' => Admin_Page::KNOWLEDGE,
			'edit' => '42',
			'tab'  => 'conversations', // A stray tab never overrides the page's own.
		);
		$this->assertSame( admin_url( 'admin.php?page=flareo-chatbot&tab=knowledge&edit=42' ), Admin_Page::hidden_target() );
		$_GET = array( 'page' => Admin_Page::CONVERSATIONS );
		$this->assertSame( admin_url( 'admin.php?page=flareo-chatbot&tab=conversations' ), Admin_Page::hidden_target(), 'a mailed #/<uuid> stays in the browser' );
		$_GET = array(
			'page'  => Admin_Page::KNOWLEDGE,
			'evil'  => array( 'x' ),
			'x"><b' => 'y',
		);
		$this->assertStringNotContainsString( '<', Admin_Page::hidden_target() );
		$this->assertStringNotContainsString( 'evil', Admin_Page::hidden_target() );
	}

	public function test_hidden_pages_redirect_before_the_header_with_no_php_notices(): void {
		// The load-{hook} redirect runs before admin-header.php, so a hidden page never draws a header. Its title
		// lookup still runs on PHP 8.2-8.4 with no notice (a null title warned in strip_tags on 8.1+).
		global $plugin_page, $pagenow, $title;
		$saved = array( $plugin_page, $pagenow, $title );
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Turns notices into failures.
			static function ( int $no, string $message ): bool {
				throw new \ErrorException( $message, 0, $no ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test only.
			}
		);
		try {
			foreach ( array( Admin_Page::KNOWLEDGE, Admin_Page::CONVERSATIONS ) as $hidden ) {
				$plugin_page = $hidden; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$pagenow     = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$title       = ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$_GET        = array( 'page' => $hidden );
				$this->assertIsString( get_admin_page_title(), $hidden );
				$to    = '';
				$catch = static function ( string $location ) use ( &$to ): string {
					$to = $location;
					throw new \RuntimeException( 'redirected' );
				};
				add_filter( 'wp_redirect', $catch );
				try {
					do_action( 'load-' . get_plugin_page_hookname( $hidden, '' ) );
				} catch ( \RuntimeException $e ) {
					$this->assertSame( 'redirected', $e->getMessage() );
				} finally {
					remove_filter( 'wp_redirect', $catch );
				}
				$this->assertStringStartsWith( admin_url( 'admin.php?page=flareo-chatbot' ), $to, $hidden );
				$this->assertSame( 0, did_action( 'admin_head' ), 'no header drawn' );
			}
		} finally {
			restore_error_handler();
			[ $plugin_page, $pagenow, $title ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	public function test_the_chatbot_screen_comes_from_its_tab(): void {
		$_GET = array( 'page' => Admin_Page::CHATBOT );
		$this->assertSame( 'settings', Admin_Page::screen() );
		$_GET['tab'] = 'knowledge';
		$this->assertSame( 'knowledge', Admin_Page::screen() );
		$_GET['tab'] = 'conversations';
		$this->assertSame( 'conversations', Admin_Page::screen() );
		$_GET['tab'] = 'nope';
		$this->assertSame( 'settings', Admin_Page::screen() );
		$_GET['tab'] = array( 'knowledge' );
		$this->assertSame( 'settings', Admin_Page::screen() );
	}

	public function test_mcp_page_forwards_the_10_hashes(): void {
		ob_start();
		Admin_Page::render_mcp();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="flareo-legacy-hash"', $html );
		foreach ( array( '"#chat-box"', '"#agent"', '"#human"', '"#setup"' ) as $hash ) {
			$this->assertStringContainsString( $hash, $html );
		}
		$this->assertStringContainsString( (string) wp_json_encode( Admin_Page::url( Admin_Page::CHATBOT ), Plugin::INLINE_JSON ), $html );
		$this->assertStringContainsString( (string) wp_json_encode( Admin_Page::url( Admin_Page::SETUP ), Plugin::INLINE_JSON ), $html );
		$this->assertStringContainsString( 'MCP Server', $html );
	}

	/**
	 * D19: Connections' tabs, the 1.0 AI API Provider page and 1.1 development builds' ?tab=connect.
	 */
	public function test_connections_tabs_and_old_links(): void {
		try {
			foreach ( array(
				''          => 'mcp',
				'connect'   => 'mcp',
				'mcp'       => 'mcp',
				'providers' => 'providers',
				'changes'   => 'changes',
				'nope'      => 'mcp',
			) as $asked => $tab ) {
				$_GET['tab'] = $asked;
				$this->assertSame( $tab, Admin_Page::mcp_tab(), "tab={$asked}" );
			}
			$_GET['tab'] = array( 'providers' );
			$this->assertSame( 'mcp', Admin_Page::mcp_tab() );
			$_GET['tab'] = 'providers';
			ob_start();
			Admin_Page::render_mcp();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'data-screen="mcp" data-tab="providers"', $html );
			if ( is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
				foreach ( array( 'MCP Server', 'API Providers', 'Change log' ) as $label ) {
					$this->assertStringContainsString( '>' . $label . '</span>', $html, 'the skeleton\'s tab row' );
				}
			}
			$this->assertSame( array( '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/plugin' ), Admin_Page::preload_paths( 'mcp', 'providers' ) );

			$_GET = array(
				'page'  => Admin_Page::PROVIDERS,
				'extra' => 'x',
			);
			$this->assertSame( admin_url( 'admin.php?page=flareo&tab=providers&extra=x' ), Admin_Page::hidden_target(), 'the 1.0 page goes to its tab' );
			$this->assertNotFalse( has_action( 'load-' . get_plugin_page_hookname( Admin_Page::PROVIDERS, '' ), array( Admin_Page::class, 'redirect_hidden' ) ), 'a hidden redirect, no menu item' );
		} finally {
			$_GET = array();
		}
	}

	public function test_context_page_and_its_tabs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		try {
			foreach ( array(
				''          => 'abilities',
				'abilities' => 'abilities',
				'skills'    => 'skills',
				'rules'     => 'rules',
				'nope'      => 'abilities',
			) as $asked => $tab ) {
				$_GET['tab'] = $asked;
				$this->assertSame( $tab, Admin_Page::context_tab(), "tab={$asked}" );
			}
			$_GET['tab'] = 'skills';
			ob_start();
			Admin_Page::render_context();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'data-screen="context" data-tab="skills"', $html );
			if ( is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
				$this->assertStringContainsString( 'tabs__tab tabs__tab--current">Skills<', $html, 'D19 (owner): Abilities · Skills · Rules' );
				$this->assertStringContainsString( '>Abilities<', $html );
				$this->assertStringContainsString( '>Rules<', $html );
			}
		} finally {
			unset( $_GET['tab'] );
		}
		$this->assertSame( array( '/p21-flareo/v1/admin/context/abilities', '/p21-flareo/v1/admin/mcp/others' ), Admin_Page::preload_paths( 'context' ) );
		$this->assertSame( Admin_Page::preload_paths( 'context' ), Admin_Page::preload_paths( 'context', 'abilities' ) );
		$this->assertSame( array(), Admin_Page::preload_paths( 'context', 'skills' ), 'Coming soon: no data, no routes' );
		$this->assertSame( array(), Admin_Page::preload_paths( 'context', 'rules' ) );
		$this->assertSame( admin_url( 'admin.php?page=flareo-context&tab=rules' ), Admin_Page::url( Admin_Page::CONTEXT, 'rules' ) );
	}

	public function test_the_app_loads_on_the_plugin_pages_only(): void {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh registry.
		try {
			foreach ( array( 'index.php', 'edit.php', 'options-general.php', 'admin_page_' . Admin_Page::KNOWLEDGE ) as $other ) {
				Admin_Page::enqueue( $other );
				$this->assertFalse( wp_script_is( 'flareo-admin', 'registered' ), $other );
			}
			if ( is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
				Admin_Page::enqueue( 'toplevel_page_' . Admin_Page::SLUG );
				$this->assertTrue( wp_script_is( 'flareo-admin', 'enqueued' ), 'Connections (D19, Core)' );
				$boot = (string) wp_scripts()->get_data( 'flareo-admin', 'before' )[1];
				$this->assertStringContainsString( '"modules":{"mcp":true,"chatbot":true,"assistant":false}', $boot, 'D19: the tabs\' off states' );
				$this->assertStringContainsString( '"forcedOff":{"mcp":false,"chatbot":false,"assistant":false}', $boot );
				$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::SETUP, '' ) );
				$this->assertTrue( wp_script_is( 'flareo-admin', 'enqueued' ), 'Setup (D9, Core)' );
				$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CONTEXT, Admin_Page::SLUG ) );
				$this->assertTrue( wp_script_is( 'flareo-admin', 'enqueued' ), 'Context (D19, Core)' );
				$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
				$this->assertTrue( wp_script_is( 'flareo-admin', 'enqueued' ) );
			}
		} finally {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * D10: no PHP file builds a Flareo admin address by hand; Admin_Page::url() is the one place.
	 */
	/**
	 * Other plugins' notices (Freemius's opt-in) land above the app: wp-admin's common.js moves them after
	 * .wp-header-end, else after the first h1, which is the brand inside the top bar (WAD, 390 px).
	 */
	public function test_notices_go_above_the_app_not_into_the_top_bar(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		Admin_Page::render_context();
		$_GET['tab'] = '';
		Admin_Page::render();
		unset( $_GET['tab'] );
		$html = (string) ob_get_clean();
		$this->assertSame( 2, substr_count( $html, '<div class="wrap"><hr class="wp-header-end"><' ), 'the marker first in each wrap, before any h1' );
	}

	public function test_no_page_address_outside_admin_page(): void {
		$files = array( P21_FLAREO_FILE, P21_FLAREO_DIR . '/uninstall.php' );
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( P21_FLAREO_DIR . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' === $file->getExtension() && 'class-admin-page.php' !== $file->getFilename() ) {
				$files[] = $file->getPathname();
			}
		}
		foreach ( $files as $file ) {
			$code = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$this->assertDoesNotMatchRegularExpression( '/page=flareo|admin\.php\?page=/', $code, basename( $file ) . ' builds an admin address: use Admin_Page::url().' );
		}
	}
}
