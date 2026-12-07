<?php
/**
 * The module switches (D11), with every module loaded: defaults, REST, and on → off → on keeping data.
 * The "off means not loaded" side runs in its own process: tests/php/modules-off (npm run test:int:off).
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Conversations\Repository;
use P21\Flareo\Features;
use P21\Flareo\Knowledge\Index;
use P21\Flareo\Knowledge\Knowledge_Base;
use P21\Flareo\Plugin;
use P21\Flareo\Settings;
use P21\Flareo\Team\Avatars;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Features.
 */
final class Features_Test extends Integration_Test_Case {

	/**
	 * Start from no stored switches.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( Features::OPTION );
	}

	/**
	 * Defaults: MCP and the chatbot on, the assistant off (and never on before its code ships).
	 */
	public function test_defaults_and_stored_values(): void {
		$this->assertSame(
			array(
				'mcp'       => true,
				'chatbot'   => true,
				'assistant' => false,
			),
			Features::all()
		);
		update_option(
			Features::OPTION,
			array(
				'chatbot'   => false,
				'assistant' => true,
				'unknown'   => true,
			)
		);
		$all = Features::all();
		$this->assertFalse( $all['chatbot'] );
		$this->assertFalse( $all['assistant'], 'No assistant code in this version: it stays off.' );
		$this->assertArrayNotHasKey( 'unknown', $all );
		$this->assertTrue( Features::loaded( 'chatbot' ), 'This request loaded it before the switch changed.' );
	}

	/**
	 * The filter can turn a module off; the switch can't turn on a module with no code.
	 */
	public function test_filter_and_unavailable_module(): void {
		$off = static fn( array $f ): array => array( 'mcp' => false ) + $f;
		add_filter( 'p21_flareo_features', $off );
		$this->assertFalse( Features::enabled( 'mcp' ) );
		remove_filter( 'p21_flareo_features', $off );
		$result = Features::set( 'assistant', true );
		$this->assertWPError( $result );
		$this->assertSame( 'not_available', $result->get_error_code() );
		$this->assertSame( 'unknown_module', Features::set( 'nope', true )->get_error_code() );
	}

	/**
	 * Forced off by the filter: "Turn on" is refused with 409 and the page says why, with no button.
	 */
	public function test_forced_off(): void {
		$off = static fn( array $f ): array => array( 'chatbot' => false ) + $f;
		add_filter( 'p21_flareo_features', $off );
		$this->assertTrue( Features::forced_off( 'chatbot' ) );
		$this->assertFalse( Features::forced_off( 'mcp' ) );
		$this->assertSame( 'forced_off', Features::set( 'chatbot', true )->get_error_code() );
		$post = $this->rest(
			'POST',
			'/features',
			array(
				'module' => 'chatbot',
				'on'     => true,
			)
		);
		$this->assertSame( 409, $post->get_status() );
		$this->assertFalse( get_option( Features::OPTION ) );
		ob_start();
		Admin_Page::render_off( 'chatbot', 'AI Chatbot', 'flareo' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div class="notice notice--warning" role="note"><p>This site&#039;s setup keeps AI Chatbot off. Ask your developer or host.</p></div>', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( '<button', $html, 'no button that cannot work' );

		// The site's own reason, as plain text (D37).
		$why = static fn(): string => 'We use <b>another</b> chat tool.';
		add_filter( 'p21_flareo_feature_off_reason', $why );
		$this->assertSame( 'We use another chat tool.', Features::forced_reason( 'chatbot' ) );
		ob_start();
		Admin_Page::render_off( 'chatbot', 'AI Chatbot', 'flareo' );
		$this->assertStringContainsString( 'This site&#039;s setup keeps AI Chatbot off: We use another chat tool.</p>', (string) ob_get_clean() );
		remove_filter( 'p21_flareo_feature_off_reason', $why );

		$this->assertTrue( Features::set( 'chatbot', false ), 'Turning it off is still allowed.' );
		remove_filter( 'p21_flareo_features', $off );
	}

	/**
	 * On → off → on: the jobs stop when it goes off and come back on the next load; the data is untouched.
	 */
	public function test_off_and_on_keeps_the_data_and_restarts_the_jobs(): void {
		global $wpdb;
		$this->settings( array( 'bot_name' => 'Nova' ) );
		$conversation = ( new Repository() )->create( str_repeat( 'a', 64 ), 'https://example.org/', 'en_US' );
		( new Repository() )->add_message( (int) $conversation['id'], 'visitor', 'Hello' );
		$entry = self::factory()->post->create(
			array(
				'post_type'   => Knowledge_Base::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Refunds',
			)
		);
		wp_schedule_event( time() + 60, 'daily', Avatars::CRON );
		wp_schedule_single_event( time() + 60, Avatars::CRON_SOON );
		wp_schedule_single_event( time() + 60, 'p21_flareo_rebuild_corpus' );
		as_enqueue_async_action( Index::ACTION_REBUILD, array(), Index::GROUP );
		$this->assertNotEmpty( $this->pending( Index::ACTION_REBUILD ) );

		$snapshot = static fn(): array => array(
			'settings' => get_option( Settings::OPTION ),
			'rows'     => $wpdb->get_results( 'SELECT * FROM ' . \P21\Flareo\Schema::messages() . ' ORDER BY id', ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- A table name, no input.
			'entry'    => get_post( $entry, ARRAY_A ),
		);
		$before   = $snapshot();

		$this->assertTrue( Features::set( 'chatbot', false ) );
		$this->assertFalse( Features::enabled( 'chatbot' ) );
		$this->assertFalse( wp_next_scheduled( Avatars::CRON ) );
		$this->assertFalse( wp_next_scheduled( Avatars::CRON_SOON ) );
		$this->assertFalse( wp_next_scheduled( 'p21_flareo_rebuild_corpus' ) );
		$this->assertSame( array(), $this->pending( Index::ACTION_REBUILD ) );
		$this->assertNotFalse( wp_next_scheduled( Plugin::CRON_PURGE ), 'The retention purge is Core: it keeps running.' );
		$this->assertSame( $before, $snapshot() );

		$this->assertTrue( Features::set( 'chatbot', true ) );
		$this->assertTrue( Features::enabled( 'chatbot' ) );
		Avatars::schedule(); // What the module's init hook does on the next request.
		$this->assertNotFalse( wp_next_scheduled( Avatars::CRON ) );
		$this->assertSame( $before, $snapshot() );
		$this->assertSame(
			array(
				'mcp'       => true,
				'chatbot'   => true,
				'assistant' => false,
			),
			get_option( Features::OPTION )
		);
	}

	/**
	 * GET and POST /features: manage_options only; bad modules refused.
	 */
	public function test_rest(): void {
		$get = $this->rest( 'GET', '/features' );
		$this->assertSame( 200, $get->get_status() );
		$this->assertTrue( $get->get_data()['chatbot'] );

		$post = $this->rest(
			'POST',
			'/features',
			array(
				'module' => 'mcp',
				'on'     => false,
			)
		);
		$this->assertSame( 200, $post->get_status() );
		$this->assertFalse( $post->get_data()['mcp'] );
		$this->assertFalse( Features::enabled( 'mcp' ) );

		$this->assertSame(
			400,
			$this->rest(
				'POST',
				'/features',
				array(
					'module' => 'assistant',
					'on'     => true,
				)
			)->get_status()
		);
		$this->assertSame(
			400,
			$this->rest(
				'POST',
				'/features',
				array(
					'module' => 'nope',
					'on'     => true,
				)
			)->get_status()
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/features' )->get_status() );
		$this->assertSame(
			403,
			$this->rest(
				'POST',
				'/features',
				array(
					'module' => 'chatbot',
					'on'     => false,
				)
			)->get_status()
		);
		$this->assertTrue( Features::enabled( 'chatbot' ) );
	}

	/**
	 * The off-state page: a nonce-checked "Turn on" form for those who may, none for others.
	 */
	public function test_off_page(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'knowledge';
		ob_start();
		Admin_Page::render_off( 'chatbot', 'AI Chatbot', Admin_Page::CHATBOT );
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		// D37: the plugin's frame (header, the module's tabs marked Off, the tab's heading) and one gate card.
		$this->assertStringContainsString( '<div id="flareo-admin" data-screen="off" data-module="chatbot"><div class="flareo-admin"><header class="plugin__topbar">', $html );
		$this->assertStringNotContainsString( 'plugin__theme-toggle', $html, 'no switcher without the app' );
		$this->assertSame( 3, substr_count( $html, '<span class="tabs__off">Off</span>' ) );
		$this->assertStringContainsString( 'href="' . esc_url( Admin_Page::url( Admin_Page::CHATBOT, 'knowledge' ) ) . '" aria-current="page">Knowledge', $html );
		$this->assertStringContainsString( '<h2 class="page-header__title">Knowledge</h2>', $html );
		$this->assertStringContainsString( '<h3 class="gate__title" id="flareo-off-title">AI Chatbot is turned off</h3>', $html );
		$this->assertStringContainsString( 'Your settings, knowledge and conversations are kept, so it comes back as it was.', $html );
		$this->assertStringContainsString( '<button type="submit" form="flareo-turn-on" class="button button--primary">Turn on AI Chatbot</button></div><form id="flareo-turn-on"', $html, 'the button is the gate\'s child; the form follows it' );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'value="' . Features::ACTION . '"', $html );
		$this->assertStringContainsString( 'name="back" value="flareo-chatbot"', $html );
		$this->assertStringContainsString( 'name="tab" value="knowledge"', $html );
		$this->assertStringContainsString( 'localStorage.getItem("flareo-admin-theme")', $html, 'the saved light/dark choice' );
		$this->assertStringNotContainsString( 'role="alert"', $html );

		// Can't manage: no form, the note, and only the tabs this user may open.
		$no = static fn( array $caps ): array => array( 'manage_options' => false ) + $caps;
		add_filter( 'user_has_cap', $no );
		ob_start();
		Admin_Page::render_off( 'chatbot', 'AI Chatbot', Admin_Page::CHATBOT );
		$html = (string) ob_get_clean();
		remove_filter( 'user_has_cap', $no );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( '<button', $html );
		$this->assertStringContainsString( '<p class="setting__note">Ask an administrator to turn it on.</p>', $html );
		$this->assertSame( 1, substr_count( $html, 'tabs__off' ), 'Conversations only' );
	}

	/**
	 * Capture admin_post()'s redirect.
	 *
	 * @param array<string, string> $post The form.
	 */
	private static function post_turn_on( array $post ): string {
		$_POST = $post;
		$to    = '';
		$stop  = static function ( $location ) use ( &$to ) {
			$to = (string) $location;
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			Features::admin_post();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			remove_filter( 'wp_redirect', $stop );
			$_POST = array();
		}
		return $to;
	}

	/**
	 * D37: "Turn on" goes back to the page and tab; a failure is a danger notice there, never a bare wp_die() page.
	 */
	public function test_turn_on_redirects_back_and_a_failure_is_a_notice_on_the_off_page(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		Features::set( 'chatbot', false );
		$form = array(
			'module'   => 'chatbot',
			'back'     => Admin_Page::CHATBOT,
			'tab'      => 'knowledge',
			'_wpnonce' => wp_create_nonce( Features::ACTION . '_chatbot' ),
		);
		$this->assertSame( Admin_Page::url( Admin_Page::CHATBOT, 'knowledge', array( 'flareo_on' => 'chatbot' ) ), self::post_turn_on( $form ) );
		$this->assertTrue( Features::enabled( 'chatbot' ) );

		// A wrong nonce: back, still off, and the message once.
		Features::set( 'chatbot', false );
		$to = self::post_turn_on( array( '_wpnonce' => 'nope' ) + $form );
		$this->assertSame( Admin_Page::url( Admin_Page::CHATBOT, 'knowledge', array( 'flareo_off_error' => 'chatbot' ) ), $to );
		$this->assertFalse( Features::enabled( 'chatbot' ) );
		$_GET = array(
			'tab'              => 'knowledge',
			'flareo_off_error' => 'chatbot',
		);
		ob_start();
		Admin_Page::render_off( 'chatbot', 'AI Chatbot', Admin_Page::CHATBOT );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div class="notice notice--danger" role="alert"><p>Couldn&#039;t turn on AI Chatbot. It&#039;s still off. Try again. The link you followed has expired.</p></div>', $html );
		$this->assertStringContainsString( 'Turn on AI Chatbot</button>', $html, 'the button stays' );
		ob_start();
		Admin_Page::render_off( 'chatbot', 'AI Chatbot', Admin_Page::CHATBOT );
		$this->assertStringNotContainsString( 'role="alert"', (string) ob_get_clean(), 'shown once' );
		$_GET = array();

		// Not allowed: refused the same way. A bad page or tab goes to Connections, without the tab.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$to = self::post_turn_on(
			array(
				'_wpnonce' => wp_create_nonce( Features::ACTION . '_chatbot' ),
				'back'     => 'elsewhere',
				'tab'      => 'nope',
			) + $form
		);
		$this->assertSame( Admin_Page::url( Admin_Page::SLUG, '', array( 'flareo_off_error' => 'chatbot' ) ), $to );
		$this->assertFalse( Features::enabled( 'chatbot' ) );
		$this->assertSame( 'Sorry, you are not allowed to change Flareo AI features.', Features::take_off_error() );

		// Forced off: the server's reason comes back as the notice's second sentence.
		wp_set_current_user( $admin );
		$off = static fn( array $f ): array => array( 'chatbot' => false ) + $f;
		add_filter( 'p21_flareo_features', $off );
		self::post_turn_on( $form );
		remove_filter( 'p21_flareo_features', $off );
		$this->assertFalse( Features::enabled( 'chatbot' ) );
		$this->assertStringContainsString( 'configuration keeps this feature off', Features::take_off_error() );
		Features::set( 'chatbot', true );
	}

	/**
	 * Every PHP file in includes/ is either Core (required by flareo.php) or in exactly one module.
	 */
	public function test_every_file_has_one_owner(): void {
		$main  = (string) file_get_contents( P21_FLAREO_FILE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$owned = array();
		foreach ( Features::FILES as $module => $files ) {
			foreach ( $files as $file ) {
				$this->assertArrayNotHasKey( $file, $owned, $file . ' is in two modules.' );
				$this->assertStringNotContainsString( "'/" . $file . "'", $main, $file . ' is both Core and ' . $module . '.' );
				$owned[ $file ] = $module;
			}
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( P21_FLAREO_DIR . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$rel = ltrim( str_replace( wp_normalize_path( P21_FLAREO_DIR ), '', wp_normalize_path( $file->getPathname() ) ), '/' );
			$this->assertTrue( isset( $owned[ $rel ] ) || str_contains( $main, "'/" . $rel . "'" ), $rel . ' belongs to neither Core nor a module.' );
		}
	}

	/**
	 * ARCH's guard (D11): a file added to a chatbot folder must be in Features::FILES['chatbot'], or the
	 * module would run with it missing (or Core would load it). The chatbot's folders and its files elsewhere.
	 */
	public function test_chatbot_folders_are_all_in_the_module(): void {
		$owned = Features::FILES['chatbot'];
		foreach ( array( 'knowledge', 'mail', 'team', 'security' ) as $folder ) {
			foreach ( (array) glob( P21_FLAREO_DIR . '/includes/' . $folder . '/*.php' ) as $file ) {
				$this->assertContains( 'includes/' . $folder . '/' . basename( (string) $file ), $owned, basename( (string) $file ) . ' is in a chatbot folder but not in Features::FILES[\'chatbot\'].' );
			}
		}
		foreach ( array( 'includes/class-widget.php', 'includes/class-widget-strings.php', 'includes/ai/class-answerer.php', 'includes/rest/class-visitor-controller.php', 'includes/rest/class-admin-controller.php', 'includes/rest/class-knowledge-controller.php', 'includes/modules/class-chatbot.php' ) as $file ) {
			$this->assertContains( $file, $owned );
		}
	}

	/**
	 * The same guard for the MCP Server (D11, PR 4a): every file in includes/mcp/ is in
	 * Features::FILES['mcp']; its two Core files (the settings, the default-server filter) are not.
	 */
	public function test_mcp_folders_are_all_in_the_module(): void {
		$owned = Features::FILES['mcp'];
		$found = array_merge( (array) glob( P21_FLAREO_DIR . '/includes/mcp/*.php' ), (array) glob( P21_FLAREO_DIR . '/includes/mcp/*/*.php' ) );
		$this->assertNotEmpty( $found );
		foreach ( $found as $file ) {
			$rel = substr( (string) $file, strlen( P21_FLAREO_DIR ) + 1 );
			$this->assertContains( $rel, $owned, $rel . ' is in includes/mcp but not in Features::FILES[\'mcp\'].' );
		}
		$this->assertSame( 'includes/modules/class-mcp.php', end( $owned ), 'The module class loads last.' );
		$main = (string) file_get_contents( P21_FLAREO_FILE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'includes/class-mcp-options.php', 'includes/class-mcp-adapter.php' ) as $core ) {
			$this->assertNotContains( $core, $owned );
			$this->assertStringContainsString( "'/" . $core . "'", $main, $core . ' is Core.' );
		}
		$this->assertStringNotContainsString( "'/includes/mcp/", $main, 'Core loads nothing from includes/mcp/.' );
	}

	/**
	 * Core's list of the chatbot's cron hooks matches the module's own.
	 */
	public function test_core_knows_the_chatbot_crons(): void {
		$this->assertSame( \P21\Flareo\Modules\Chatbot::crons(), Features::CRONS['chatbot'] );
	}

	/**
	 * Uninstall removes the switches too.
	 */
	public function test_uninstall_removes_the_switches(): void {
		$this->assertStringContainsString( "'" . Features::OPTION . "'", (string) file_get_contents( P21_FLAREO_DIR . '/uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
