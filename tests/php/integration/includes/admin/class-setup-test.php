<?php
/**
 * D9, PLAN-MCP §18: the Setup page, its route, and the one-time trip to it after a new activation, with the
 * real Freemius SDK in each opt-in state (open, Allow, Skip).
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Admin\Setup;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Setup.
 *
 * @covers \P21\Flareo\Admin\Setup
 * @covers \P21\Flareo\Rest\Setup_Controller
 */
final class Setup_Test extends Integration_Test_Case {

	/**
	 * Freemius's "is on" flag before the test.
	 *
	 * @var mixed
	 */
	private $was_on;

	/**
	 * The request before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $request = array();

	public function set_up(): void {
		parent::set_up();
		$this->request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		delete_option( Setup::OPTION );
		delete_option( Setup::REDIRECT_OPTION );
		$on = new \ReflectionProperty( \Freemius::class, '_is_on' );
		$on->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$this->was_on = $on->isInitialized( p21_flareo_fs() ) ? $on->getValue( p21_flareo_fs() ) : null;
		$on->setValue( p21_flareo_fs(), true );
	}

	public function tear_down(): void {
		$fs   = p21_flareo_fs();
		$user = new \ReflectionProperty( \Freemius::class, '_user' );
		$user->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$user->setValue( $fs, false );
		$reset = new \ReflectionMethod( \Freemius::class, 'reset_anonymous_mode' );
		$reset->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$reset->invoke( $fs );
		$anonymous = new \ReflectionProperty( \Freemius::class, '_is_anonymous' );
		$anonymous->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$anonymous->setValue( $fs, null );
		$on = new \ReflectionProperty( \Freemius::class, '_is_on' );
		$on->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$on->setValue( $fs, $this->was_on );
		$_REQUEST = $this->request; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		parent::tear_down();
	}

	/**
	 * A single activation by hand, as wp-admin's Plugins screen does it.
	 */
	private function activate_by_hand(): void {
		$_REQUEST = array( 'action' => 'activate' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		do_action( 'activated_plugin', plugin_basename( P21_FLAREO_FILE ), false );
	}

	/**
	 * Where the first visit to page=flareo goes ('' when it stays).
	 */
	private function visit(): string {
		$to    = '';
		$catch = static function ( string $location ) use ( &$to ): string {
			$to = $location;
			throw new \RuntimeException( 'redirected' );
		};
		add_filter( 'wp_redirect', $catch );
		try {
			Setup::maybe_redirect();
		} catch ( \RuntimeException $e ) {
			unset( $e ); // The redirect, stopped before exit.
		} finally {
			remove_filter( 'wp_redirect', $catch );
		}
		return $to;
	}

	public function test_the_opt_in_screen_keeps_the_flag_then_allow_goes_to_setup_once(): void {
		$this->activate_by_hand();
		$this->assertSame( get_current_user_id(), (int) get_option( Setup::REDIRECT_OPTION ) );
		$this->assertTrue( p21_flareo_fs()->is_activation_mode(), 'the opt-in is on screen' );
		$this->assertSame( '', $this->visit(), 'never away from the open opt-in' );
		$this->assertNotFalse( get_option( Setup::REDIRECT_OPTION ), 'the flag waits for the answer' );

		// Allow: the SDK now has its user.
		$user = new \ReflectionProperty( \Freemius::class, '_user' );
		$user->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$user->setValue( p21_flareo_fs(), new \FS_User() );
		$this->assertFalse( p21_flareo_fs()->is_activation_mode() );
		$this->assertSame( Admin_Page::url( Admin_Page::SETUP ), $this->visit() );
		$this->assertFalse( get_option( Setup::REDIRECT_OPTION ), 'one time' );
		$this->assertSame( '', $this->visit(), 'the second visit stays' );
	}

	public function test_skip_goes_to_setup(): void {
		$this->activate_by_hand();
		p21_flareo_fs()->skip_connection();
		$this->assertFalse( p21_flareo_fs()->is_activation_mode() );
		$this->assertSame( Admin_Page::url( Admin_Page::SETUP ), $this->visit() );
		$this->assertSame( '', $this->visit() );
	}

	public function test_no_trip_after_a_bulk_network_or_cli_activation_or_for_another_user(): void {
		$_REQUEST = array( 'action' => 'activate-selected' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		do_action( 'activated_plugin', plugin_basename( P21_FLAREO_FILE ), false );
		$this->assertFalse( get_option( Setup::REDIRECT_OPTION ), 'bulk' );
		$_REQUEST = array( 'action' => 'activate' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		do_action( 'activated_plugin', plugin_basename( P21_FLAREO_FILE ), true );
		$this->assertFalse( get_option( Setup::REDIRECT_OPTION ), 'network' );
		do_action( 'activated_plugin', 'hello-dolly/hello.php', false );
		$this->assertFalse( get_option( Setup::REDIRECT_OPTION ), 'another plugin' );

		$this->activate_by_hand();
		p21_flareo_fs()->skip_connection();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->visit(), 'only the person who activated' );
		$this->assertNotFalse( get_option( Setup::REDIRECT_OPTION ) );
	}

	public function test_no_trip_when_setup_is_done_or_1_0_was_set_up(): void {
		Setup::update( array( 'done' => true ) );
		$this->activate_by_hand();
		$this->assertFalse( get_option( Setup::REDIRECT_OPTION ), 'done' );

		Setup::update( array( 'done' => false ) );
		$this->rest( 'POST', '/admin/providers/openai', array( 'key' => 'sk-test-1234567890' ) );
		$this->assertTrue( Setup::configured_1_0() );
		$this->activate_by_hand();
		$this->assertFalse( get_option( Setup::REDIRECT_OPTION ), 'a 1.0 site with a provider' );
	}

	public function test_the_route(): void {
		$get = $this->rest( 'GET', '/admin/setup' );
		$this->assertSame( 200, $get->get_status() );
		$data = $get->get_data();
		$this->assertSame( array( 'modules', 'progress', 'done', 'configured_1_0', 'user', 'post_types', 'home_url' ), array_keys( $data ) );
		$this->assertSame( array( 'step' => 'features', 'skipped' => array() ), $data['progress'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( wp_get_current_user()->user_login, $data['user']['login'] );
		$this->assertContains( 'post', array_column( $data['post_types'], 'name' ) );
		$this->assertNotContains( 'attachment', array_column( $data['post_types'], 'name' ) );

		$exit = $this->rest(
			'POST',
			'/admin/setup',
			array(
				'progress' => array(
					'step'    => 'provider',
					'skipped' => array( 'mcp' ),
				),
			)
		);
		$this->assertSame( 200, $exit->get_status() );
		$this->assertSame( 'provider', $exit->get_data()['progress']['step'], 'Exit setup keeps the progress' );
		$this->assertFalse( $exit->get_data()['done'] );
		$this->assertTrue( $this->rest( 'POST', '/admin/setup', array( 'done' => true ) )->get_data()['done'] );

		$this->assertSame( 400, $this->rest( 'POST', '/admin/setup', array( 'progress' => array( 'step' => 'nope' ) ) )->get_status() );
		$this->assertSame( 400, $this->rest( 'POST', '/admin/setup', array( 'done' => 'yes' ) )->get_status() );
		$this->assertSame( 400, $this->rest( 'POST', '/admin/setup', array() )->get_status() );
		$this->assertSame( 400, $this->rest( 'POST', '/admin/setup', array( 'progress' => array( 'skipped' => array( array( 'mcp' ), 1 ) ) ) )->get_status(), 'non-strings: a clean 400, no warning' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/setup' )->get_status() );
	}

	public function test_the_page(): void {
		$_GET['step'] = 'chatbot';
		ob_start();
		Admin_Page::render_setup();
		$html = (string) ob_get_clean();
		unset( $_GET['step'] );
		$this->assertStringContainsString( 'data-screen="setup" data-step="chatbot"', $html );
		$this->assertStringContainsString( '<div class="wrap"><hr class="wp-header-end">', $html );
		$this->assertSame( 'features', Admin_Page::setup_step() );
		$this->assertSame( array( '/p21-flareo/v1/admin/setup', '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/mcp' ), Admin_Page::preload_paths( 'setup' ) );
		$this->assertStringNotContainsString( 'plugin__pagenav', Admin_Page::skeleton( 'setup' ) );
		$this->assertStringContainsString( "'p21_flareo_setup'", (string) file_get_contents( P21_FLAREO_DIR . '/uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
