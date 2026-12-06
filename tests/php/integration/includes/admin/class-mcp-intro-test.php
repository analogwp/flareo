<?php
/**
 * The 1.0.x upgrade notice (D9/D11, ARCH 2026-12-06; copy SMM 18 §4).
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Mcp_Intro;
use P21\Flareo\Admin\Notices;
use P21\Flareo\Features;
use P21\Flareo\Mcp\Mcp_Adapter;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Upgrade shows it; dismiss hides it (per user); a new install never shows it; MCP off hides it.
 *
 * @covers \P21\Flareo\Admin\Mcp_Intro
 * @covers \P21\Flareo\Admin\Notices
 * @covers \P21\Flareo\Settings
 */
final class Mcp_Intro_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		delete_option( Mcp_Intro::OPTION );
		Mcp_Adapter::simulate( Mcp_Adapter::TESTED );
	}

	public function tear_down(): void {
		Mcp_Adapter::simulate( null );
		delete_option( Features::OPTION );
		parent::tear_down();
	}

	/**
	 * The migration as it runs on a site: settings stored (a 1.0.x site) or not (a new install), rev 1 or 0.
	 *
	 * @param bool $from_1_0 A 1.0.x site with saved settings.
	 */
	private function migrate( bool $from_1_0 ): void {
		if ( $from_1_0 ) {
			update_option( Settings::OPTION, array_merge( Settings::defaults(), array( 'bot_name' => 'Old Bot' ) ) );
			update_option( Settings::REV_OPTION, 1 );
		} else {
			delete_option( Settings::OPTION );
			delete_option( Settings::REV_OPTION );
		}
		Settings::flush();
		Settings::maybe_migrate();
	}

	/**
	 * The notice ids a screen shows the current user.
	 *
	 * @return list<string>
	 */
	private function ids(): array {
		return array_values( array_diff( array_column( Notices::for_screen( 'mcp' ), 'id' ), array( 'build-stale' ) ) ); // That one depends on the local build.
	}

	private function admin(): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $id );
		return $id;
	}

	public function test_an_upgrade_shows_it_with_smms_copy_and_same_tab_links(): void {
		$this->migrate( true );
		$this->assertSame( '1', get_option( Mcp_Intro::OPTION ) );
		$this->admin();
		$notice = array_values( array_filter( Notices::for_screen( 'mcp' ), static fn( $n ) => Mcp_Intro::ID === $n['id'] ) );
		$this->assertCount( 1, $notice );
		$n = $notice[0];
		$this->assertSame( 'New in Flareo AI 1.1: MCP Server', $n['title'] );
		$this->assertSame( 'Let Claude, ChatGPT, Grok Build and other AI apps work on this site, with undo, once you approve them; your chatbot works as before.', $n['text'] );
		$this->assertTrue( $n['dismissible'] );
		$this->assertSame( array( 'Connect your AI app', 'Turn off MCP' ), array_column( $n['choices'], 'label' ) );
		foreach ( $n['choices'] as $choice ) {
			$this->assertTrue( $choice['same'] );
			$this->assertStringNotContainsString( '&amp;', $choice['url'], 'data for the app, not HTML' );
		}
		$this->assertStringContainsString( 'admin-post.php?action=p21_flareo_mcp_intro&choice=connect&_wpnonce=', $n['choices'][0]['url'] );
		$this->assertStringContainsString( 'choice=off&_wpnonce=', $n['choices'][1]['url'] );

		// Without the MCP Adapter: Install MCP Adapter in Connect's place, to the MCP Server tab (its card installs it).
		Mcp_Adapter::simulate( '' );
		$n = array_values( array_filter( Notices::for_screen( 'mcp' ), static fn( $x ) => Mcp_Intro::ID === $x['id'] ) )[0];
		$this->assertSame( array( 'Install MCP Adapter', 'Turn off MCP' ), array_column( $n['choices'], 'label' ) );
		$this->assertStringEndsWith( 'admin.php?page=flareo&tab=mcp', $n['choices'][0]['url'] );
	}

	public function test_only_for_administrators(): void {
		$this->migrate( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNotContains( Mcp_Intro::ID, $this->ids() );
	}

	public function test_dismiss_hides_it_for_that_user_only(): void {
		$this->migrate( true );
		$first = $this->admin();
		$this->assertContains( Mcp_Intro::ID, $this->ids() );
		$this->assertSame( 200, $this->rest( 'POST', '/admin/notices/' . Mcp_Intro::ID . '/dismiss' )->get_status() );
		$this->assertNotContains( Mcp_Intro::ID, $this->ids() );
		$this->assertSame( '1', get_user_meta( $first, Mcp_Intro::META, true ) );
		$this->admin();
		$this->assertContains( Mcp_Intro::ID, $this->ids(), 'per user: another administrator still sees it' );
	}

	public function test_a_new_install_never_shows_it(): void {
		$this->migrate( false );
		$this->assertFalse( get_option( Mcp_Intro::OPTION ) );
		$this->admin();
		$this->assertNotContains( Mcp_Intro::ID, $this->ids() );
		// The migration runs once: a later save doesn't flag a new install.
		update_option( Settings::OPTION, Settings::defaults() );
		Settings::maybe_migrate();
		$this->assertFalse( get_option( Mcp_Intro::OPTION ) );
	}

	public function test_mcp_off_hides_it(): void {
		$this->migrate( true );
		$this->admin();
		$this->assertContains( Mcp_Intro::ID, $this->ids() );
		Features::set( 'mcp', false );
		$this->assertNotContains( Mcp_Intro::ID, $this->ids() );
		Features::set( 'mcp', true );
		$this->assertContains( Mcp_Intro::ID, $this->ids(), 'on again: it was never dismissed' );
	}

	public function test_turn_off_from_the_notice_turns_mcp_off_dismisses_and_says_so_once(): void {
		$this->migrate( true );
		$user                    = $this->admin();
		$_GET['choice']          = 'off';
		$_REQUEST['_wpnonce']    = wp_create_nonce( Mcp_Intro::ACTION . '_off' );
		$_SERVER['HTTP_REFERER'] = admin_url( 'admin.php?page=flareo-context&tab=abilities' );
		$to                      = '';
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$to ) {
				$to = $location;
				throw new \RuntimeException( 'redirected' );
			}
		);
		try {
			Mcp_Intro::admin_post();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
		unset( $_GET['choice'], $_REQUEST['_wpnonce'], $_SERVER['HTTP_REFERER'] );
		$this->assertStringEndsWith( 'admin.php?page=flareo-context&tab=abilities', $to, 'back to the screen it came from' );
		$this->assertFalse( Features::enabled( 'mcp' ) );
		$this->assertSame( '1', get_user_meta( $user, Mcp_Intro::META, true ) );
		$shown = array_values( array_filter( Notices::for_screen( 'mcp' ), static fn( $n ) => 'build-stale' !== $n['id'] ) );
		$this->assertSame( array( Mcp_Intro::ID . '-off' ), array_column( $shown, 'id' ) );
		$this->assertSame( 'MCP is off. Turn it on again in Flareo AI → Settings.', $shown[0]['text'] );
		$this->assertNotContains( Mcp_Intro::ID . '-off', $this->ids(), 'once' );
	}

	public function test_a_choice_needs_its_nonce_and_manage_options(): void {
		$this->migrate( true );
		$this->admin();
		$_GET['choice']       = 'off';
		$_REQUEST['_wpnonce'] = wp_create_nonce( Mcp_Intro::ACTION . '_connect' ); // Another choice's nonce.
		try {
			Mcp_Intro::admin_post();
			$this->fail( 'A wrong nonce must stop it.' );
		} catch ( \WPDieException $e ) {
			$this->assertTrue( Features::enabled( 'mcp' ) );
		} finally {
			unset( $_GET['choice'], $_REQUEST['_wpnonce'] );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_GET['choice']       = 'off';
		$_REQUEST['_wpnonce'] = wp_create_nonce( Mcp_Intro::ACTION . '_off' );
		try {
			Mcp_Intro::admin_post();
			$this->fail( 'An editor must be refused.' );
		} catch ( \WPDieException $e ) {
			$this->assertTrue( Features::enabled( 'mcp' ) );
		} finally {
			unset( $_GET['choice'], $_REQUEST['_wpnonce'] );
		}
	}

	public function test_connect_dismisses_and_opens_the_mcp_server_tab(): void {
		$this->migrate( true );
		$user                 = $this->admin();
		$_GET['choice']       = 'connect';
		$_REQUEST['_wpnonce'] = wp_create_nonce( Mcp_Intro::ACTION . '_connect' );
		$to                   = '';
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( &$to ) {
				$to = $location;
				throw new \RuntimeException( 'redirected' );
			}
		);
		try {
			Mcp_Intro::admin_post();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		unset( $_GET['choice'], $_REQUEST['_wpnonce'] );
		$this->assertStringEndsWith( 'admin.php?page=flareo&tab=mcp', $to );
		$this->assertTrue( Features::enabled( 'mcp' ) );
		$this->assertSame( '1', get_user_meta( $user, Mcp_Intro::META, true ) );
		$this->assertNotContains( Mcp_Intro::ID, $this->ids() );
	}
}
