<?php
/**
 * The opt-in return through the real Freemius SDK, with its API answered here.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Admin\Optin;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * ARCH, after WAD's re-audit 2:
 * - the return link from Freemius is the guarded opt-in address, and a valid first use reaches the SDK's
 *   install step (note 2);
 * - the guard uses up a state only on a request the SDK acts on;
 * - a Freemius API failure during the install goes back to the opt-in with a notice, not the SDK's
 *   fatal error (note 1).
 * No request leaves the machine: api.freemius.com is answered by the test.
 *
 * @covers \P21\Flareo\Admin\Optin
 */
final class Optin_Sdk_Test extends Integration_Test_Case {

	/**
	 * Whether the plans call fails (the outage of note 1).
	 *
	 * @var bool
	 */
	private bool $plans_fail = false;

	/**
	 * Whether the plans call answers with no plans (a free product may have none; 1.0.1, L2).
	 *
	 * @var bool
	 */
	private bool $plans_empty = false;

	/**
	 * The HTTP code of the user call: 200, 401 (keys refused) or 503 (an outage).
	 *
	 * @var int
	 */
	private int $user_code = 200;

	/**
	 * Freemius's "is on" flag before the test.
	 *
	 * @var mixed
	 */
	private $was_on;

	/**
	 * Globals the test changes.
	 *
	 * @var array<int, mixed>
	 */
	private array $saved = array();

	/**
	 * An administrator, the SDK in activation mode (the state after activating, before a choice), and the
	 * Freemius API answered here.
	 */
	public function set_up(): void {
		parent::set_up();
		global $menu, $submenu, $_registered_pages;
		$this->saved = array( $_GET, $_REQUEST, $_SERVER['REQUEST_URI'] ?? '', $menu, $submenu, $_registered_pages ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$on = new \ReflectionProperty( \Freemius::class, '_is_on' );
		$on->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions -- Needed before PHP 8.1 semantics; harmless after.
		$fs           = p21_flareo_fs();
		$this->was_on = $on->isInitialized( $fs ) ? $on->getValue( $fs ) : null;
		$on->setValue( $fs, true );
		$this->assertFalse( $fs->is_registered() );
		$this->assertTrue( $fs->is_activation_mode() );
		\FS_Api::clear_cache(); // The SDK falls back to a cached answer when the API fails.
		$this->answer_http( fn( string $url ) => $this->freemius( $url ) );
		add_filter( 'wp_redirect', array( self::class, 'stop' ) );
	}

	/**
	 * Undo the SDK's account (as a deactivation would) and the globals.
	 */
	public function tear_down(): void {
		global $menu, $submenu, $_registered_pages;
		$fs = p21_flareo_fs();
		self::forget_account();
		\FS_Api::clear_cache();
		// The SDK's notices from this test (pending, opt-in complete): stored and in memory, where they would
		// keep the notice manager from hooking admin_notices again once WordPress restores the hooks.
		$notices = \FS_Admin_Notices::instance( 'flareo', 'Flareo AI', $fs->get_unique_affix() );
		$notices->clear_all_sticky( null, false );
		$notices->clear_all_sticky( null, true );
		$_REQUEST = array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		Optin::guard(); // Ends this request's install.
		$on = new \ReflectionProperty( \Freemius::class, '_is_on' );
		$on->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$on->setValue( $fs, $this->was_on );
		remove_filter( 'wp_redirect', array( self::class, 'stop' ) );
		[ $_GET, $_REQUEST, $_SERVER['REQUEST_URI'], $menu, $submenu, $_registered_pages ] = $this->saved; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.GlobalVariablesOverride.Prohibited
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Undo an opt-in: the SDK's own account deletion, then its in-memory account (a request would end
	 * here and the next one would load nothing; a test goes on in the same process).
	 */
	private static function forget_account(): void {
		$fs = p21_flareo_fs();
		if ( self::stored() ) {
			$fs->delete_account_event( false );
		}
		foreach ( array( '_user', '_site', '_plans', '_licenses' ) as $name ) {
			$property = new \ReflectionProperty( \Freemius::class, $name );
			$property->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
			$property->setValue( $fs, false );
		}
		if ( $fs->is_pending_activation() ) {
			$clear = new \ReflectionMethod( \Freemius::class, 'clear_pending_activation_mode' );
			$clear->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
			$clear->invoke( $fs );
		}
	}

	/**
	 * Whether this site's Freemius account is stored (what the next request would load).
	 */
	private static function stored(): bool {
		$accounts = get_option( 'fs_accounts' );
		return is_array( $accounts ) && isset( $accounts['sites']['flareo'] ) && is_object( $accounts['sites']['flareo'] );
	}

	/**
	 * Throw instead of the redirect's exit.
	 *
	 * @param string $to Where to.
	 * @throws \RuntimeException Always.
	 */
	public static function stop( string $to ): string {
		throw new \RuntimeException( $to ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test only.
	}

	/**
	 * Freemius's API, made up: the user, the install, the plans (or an outage for the plans).
	 *
	 * @param string $url The request.
	 * @return array|\WP_Error
	 */
	private function freemius( string $url ) {
		if ( ! preg_match( '#^https://api\.freemius\.com(/[^?]*)#', $url, $m ) ) {
			return new \WP_Error( 'http_request_failed', 'Not Freemius.' );
		}
		$now  = gmdate( 'Y-m-d H:i:s' );
		$code = 200;
		$body = array();
		if ( preg_match( '#/users/(\d+)\.json$#', $m[1] ) && 200 !== $this->user_code ) {
			$code = $this->user_code;
			$body = array(
				'error' => array(
					'type'    => 401 === $code ? 'Unauthorized' : 'ServiceUnavailable',
					'message' => 'No.',
					'code'    => 401 === $code ? 'unauthorized' : 'service_unavailable',
					'http'    => $code,
				),
			);
		} elseif ( preg_match( '#/users/(\d+)\.json$#', $m[1], $u ) ) {
			$body = array(
				'id'          => (int) $u[1],
				'public_key'  => 'pk_user',
				'secret_key'  => 'sk_user',
				'email'       => 'admin@example.org',
				'is_verified' => true,
				'created'     => $now,
			);
		} elseif ( preg_match( '#/installs/(\d+)\.json$#', $m[1], $i ) ) {
			$body = array(
				'id'         => (int) $i[1],
				'site_id'    => 7,
				'plugin_id'  => 22563,
				'user_id'    => 1,
				'url'        => home_url(),
				// A product with no plans has installs on no plan (an install on a plan missing from the list
				// makes the SDK itself warn in _get_plan_by_id(), SDK 2.13.5; not ours to change).
				'plan_id'    => $this->plans_empty ? null : 9001,
				'is_active'  => true,
				'public_key' => 'pk_install',
				'secret_key' => 'sk_install',
				'created'    => $now,
			);
		} elseif ( preg_match( '#/plans\.json$#', $m[1] ) && $this->plans_fail ) {
			$code = 503;
			$body = array(
				'error' => array(
					'type'    => 'ServiceUnavailable',
					'message' => 'Down.',
					'code'    => 'service_unavailable',
					'http'    => 503,
				),
			);
		} elseif ( preg_match( '#/plans\.json$#', $m[1] ) && $this->plans_empty ) {
			$body = array( 'plans' => array() );
		} elseif ( preg_match( '#/plans\.json$#', $m[1] ) ) {
			$body = array(
				'plans' => array(
					array(
						'id'        => 9001,
						'plugin_id' => 22563,
						'name'      => 'free',
						'title'     => 'Free',
						'created'   => $now,
					),
				),
			);
		} elseif ( preg_match( '#/licenses\.json$#', $m[1] ) ) {
			$body = array( 'licenses' => array() );
		} elseif ( preg_match( '#/ping\.json$#', $m[1] ) ) {
			$body = array( 'api' => 'pong' );
		}
		return array(
			'headers'  => array(
				'content-type' => 'application/json',
				'x-api-server' => 'test', // Without it the SDK treats the answer as blocked.
			),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The paths the SDK asked the API for.
	 *
	 * @return list<string>
	 */
	private function asked(): array {
		$out = array();
		foreach ( $this->http as $call ) {
			$out[] = strtoupper( (string) ( $call['args']['method'] ?? 'GET' ) ) . ' ' . (string) wp_parse_url( $call['url'], PHP_URL_PATH );
		}
		return $out;
	}

	/**
	 * The return link as Freemius sends the browser back: the form's return_url with the state the opt-in
	 * screen added, plus the keys Freemius appends.
	 */
	private function return_link(): string {
		return $this->keyed( $this->form_return() );
	}

	/**
	 * The form's return link with the state the opt-in screen added (what Freemius sends back to).
	 */
	private function form_return(): string {
		ob_start();
		Optin::print_state();
		preg_match( '/"([0-9a-f]{32})"/', (string) ob_get_clean(), $m );
		$this->assertNotEmpty( $m[1] ?? '' );
		return add_query_arg( Optin::STATE_PARAM, $m[1], (string) p21_flareo_fs()->get_opt_in_params()['return_url'] );
	}

	/**
	 * Freemius's return with the new user's and install's keys.
	 *
	 * @param string $link The form's return link.
	 */
	private function keyed( string $link ): string {
		return add_query_arg(
			array(
				'user_id'            => '1',
				'user_public_key'    => 'pk_user',
				'user_secret_key'    => 'sk_user',
				'install_id'         => '2',
				'install_public_key' => 'pk_install',
				'install_secret_key' => 'sk_install',
			),
			$link
		);
	}

	/**
	 * Freemius's return when the admin must first confirm their email: no keys.
	 *
	 * @param string $link  The form's return link.
	 * @param string $email The email Freemius sent the confirmation to (the made-up API's user has
	 *                      admin@example.org).
	 */
	private static function pending_return( string $link, string $email = 'admin@example.org' ): string {
		return add_query_arg(
			array(
				'pending_activation' => 'true',
				'user_email'         => rawurlencode( $email ),
			),
			$link
		);
	}

	/**
	 * Whether the SDK's API cache has an answer whose key matches.
	 *
	 * @param string $pattern A regular expression on the cache keys.
	 */
	private static function cached( string $pattern ): bool {
		$cache = get_option( 'fs_api_cache' );
		$keys  = is_array( $cache ) ? array_keys( $cache ) : ( is_object( $cache ) ? array_keys( get_object_vars( $cache ) ) : array() );
		return array() !== preg_grep( $pattern, $keys );
	}

	/**
	 * Another Freemius product's cached answers on the same site, and another user's.
	 */
	private static function cache_other_products(): void {
		$cache = \FS_Cache_Manager::get_manager( WP_FS__API_CACHE_OPTION_NAME );
		$cache->set( 'get:/v1/plugins/99999/plans.json', (object) array( 'plans' => array() ), HOUR_IN_SECONDS );
		$cache->set( 'get:/v1/users/12.json', (object) array( 'id' => 12 ), HOUR_IN_SECONDS );
		$cache->set( 'get:/v1/installs/20.json', (object) array( 'id' => 20 ), HOUR_IN_SECONDS );
	}

	/**
	 * Move this user's stored states' expiry.
	 *
	 * @param int $by Seconds (negative: earlier).
	 */
	private static function age_states( int $by ): void {
		$user = get_current_user_id();
		$rows = (array) get_user_meta( $user, Optin::STATE_META, true );
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['exp'] = (int) $row['exp'] + $by;
		}
		update_user_meta( $user, Optin::STATE_META, $rows );
	}

	/**
	 * This user's stored states.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function states(): array {
		return array_values( array_filter( (array) get_user_meta( get_current_user_id(), Optin::STATE_META, true ), 'is_array' ) );
	}

	/**
	 * Run what wp-admin runs on admin_menu for this address: Flareo's menu, the guard, then the SDK.
	 *
	 * @param string $link The address.
	 * @return string Where the request was sent ('' when it was not).
	 */
	private function open( string $link ): string {
		global $menu, $submenu, $_registered_pages;
		$query = array();
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		// Slashed, as WordPress hands every request over (1.0.1, T1).
		$_GET                   = wp_slash( $query ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_REQUEST               = wp_slash( $query ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $link, PHP_URL_PATH ) . '?' . (string) wp_parse_url( $link, PHP_URL_QUERY );
		$menu                   = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu                = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_registered_pages      = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		try {
			Admin_Page::menu();
			Optin::guard();
			p21_flareo_fs()->_prepare_admin_menu();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_the_return_link_is_the_guarded_opt_in_address_and_a_valid_first_use_installs(): void {
		$fs = p21_flareo_fs();
		$this->assertSame( 999999998, has_action( 'admin_menu', array( Optin::class, 'guard' ) ), 'just before the SDK (admin_menu, its lowest priority)' );
		$link = $this->return_link();

		// The form's return link carries every argument of the guarded opt-in address, so the SDK acts on it.
		$need = array();
		$have = array();
		parse_str( (string) wp_parse_url( $fs->get_activation_url(), PHP_URL_QUERY ), $need );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $have );
		$this->assertSame(
			array(
				'page'         => 'flareo',
				'flareo-optin' => '1',
			),
			$need
		);
		$this->assertSame( $need, array_intersect_key( $have, $need ) );
		$this->assertSame( wp_parse_url( $fs->get_activation_url(), PHP_URL_PATH ), wp_parse_url( $link, PHP_URL_PATH ) );

		$this->assertSame( '', $this->open( $link ), 'not refused' );
		$asked = $this->asked();
		$this->assertContains( 'GET /v1/installs/2.json', $asked, 'the SDK\'s install step ran with the keys from the link' );
		$this->assertContains( 'GET /v1/users/1/plugins/22563/plans.json', $asked );
		$this->assertTrue( $fs->is_registered(), 'the opt-in finished' );
		$this->assertTrue( self::stored(), 'and the account is stored' );
		$this->assertSame( 2, (int) $fs->get_site()->id );

		self::forget_account();
		$this->http = array();
		$to         = $this->open( $link );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $to, 'the same link again is refused' );
		$this->assertSame( array(), $this->asked(), 'no SDK call' );
	}

	public function test_a_request_the_sdk_ignores_does_not_use_up_the_state(): void {
		$link = $this->return_link();
		// Freemius's link without the opt-in address (as before the fix of note 2): the SDK ignores it in
		// activation mode, so the guard lets it be and keeps the state.
		$elsewhere = remove_query_arg( 'flareo-optin', $link );
		$this->assertSame( '', $this->open( $elsewhere ) );
		$this->assertSame( array(), $this->asked(), 'the SDK did nothing' );
		$this->assertFalse( p21_flareo_fs()->is_registered() );
		$this->assertFalse( self::stored() );

		// The SDK compares loosely ("01" == "1"); so does the guard.
		$this->assertSame( '', $this->open( add_query_arg( 'flareo-optin', '01', $link ) ) );
		$this->assertTrue( self::stored(), 'the state was still good, and the SDK installed' );
	}

	public function test_an_api_failure_during_the_install_returns_to_the_opt_in_with_a_notice_not_a_fatal(): void {
		$this->plans_fail = true;
		self::cache_other_products();
		$to = $this->open( $this->return_link() );
		$this->assertStringContainsString( 'page=flareo&flareo-optin=1&flareo-optin-failed=1', $to, 'stopped before the SDK stores the account' );
		$this->assertContains( 'GET /v1/users/1/plugins/22563/plans.json', $this->asked() );
		$this->assertFalse( self::stored(), 'nothing stored' );
		$this->assertFalse( self::cached( '~/(users/1|installs/2|plugins/22563)([/.?#]|$)~' ), 'the API answers (with the new keys) are not kept' );
		// 1.0.1, N-c: only Flareo's; another product's answers, another user's and install's stay.
		$this->assertTrue( self::cached( '~^get:/v1/plugins/99999/plans\.json$~' ), 'another product' );
		$this->assertTrue( self::cached( '~^get:/v1/users/12\.json$~' ), 'another user (and /users/1 did not match /users/12)' );
		$this->assertTrue( self::cached( '~^get:/v1/installs/20\.json$~' ), 'another install' );
		self::forget_account(); // The request ended at the redirect; the user object lived only in memory.

		$_GET = array( 'flareo-optin-failed' => '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		ob_start();
		p21_flareo_fs()->do_action( 'connect/before_message', 'activation' );
		$this->assertStringContainsString( 'could not be reached', (string) ob_get_clean(), 'inside the opt-in screen' );
		$this->assertContains( 'optin-failed', array_column( \P21\Flareo\Admin\Notices::for_screen( 'settings' ), 'id' ) );
	}

	public function test_after_an_email_confirmation_the_link_from_the_email_installs_once_within_7_days(): void {
		$fs   = p21_flareo_fs();
		$link = $this->form_return();

		// Freemius asks the admin to confirm their email: the pending return, with no keys.
		$this->assertSame( '', $this->open( self::pending_return( $link ) ), 'the pending return is let through' );
		$this->assertTrue( $fs->is_pending_activation(), 'the SDK waits for the confirmation' );
		$this->assertSame( array(), $this->asked() );
		$held = self::states();
		$this->assertCount( 1, $held, 'the state is kept for the email\'s link' );
		$this->assertTrue( $held[0]['pending'] );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, $held[0]['exp'], 5, 'now good for 7 days' );
		$this->assertSame( '', $this->open( self::pending_return( $link ) ), 'the same pending return again' );
		$this->assertEqualsWithDelta( $held[0]['exp'], self::states()[0]['exp'], 0, 'does not extend it again' );

		// Six days later the admin clicks the email's button: the same link, now with the keys. The SDK's
		// nonce has expired by then; the held state decides.
		self::age_states( -6 * DAY_IN_SECONDS );
		$keyed = add_query_arg( '_wpnonce', 'expired', $this->keyed( $link ) );
		$this->assertSame( '', $this->open( $keyed ), 'the confirmation return installs' );
		$this->assertContains( 'GET /v1/installs/2.json', $this->asked() );
		$this->assertTrue( self::stored(), 'the account is stored' );
		$this->assertSame( array(), self::states(), 'no state is left once the site is registered' );

		self::forget_account();
		$this->http = array();
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $keyed ), 'the email\'s link used again' );
		$this->assertSame( array(), $this->asked() );
	}

	public function test_the_email_link_is_refused_after_7_days_for_another_user_or_without_a_pending_state(): void {
		$fs   = p21_flareo_fs();
		$link = $this->form_return();
		$this->open( self::pending_return( $link ) );
		$this->assertTrue( $fs->is_pending_activation() );
		$keyed = $this->keyed( $link );

		// Another administrator's session.
		$admin = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $keyed ), 'another user\'s session' );
		wp_set_current_user( $admin );

		// After 7 days.
		self::age_states( -7 * DAY_IN_SECONDS - 1 );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $keyed ), 'after 7 days' );

		// A forged keyed link while the site waits for a confirmation: no state, or a made-up one.
		$forged = $this->keyed( remove_query_arg( Optin::STATE_PARAM, $link ) );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $forged ), 'no state' );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( add_query_arg( Optin::STATE_PARAM, str_repeat( 'b', 32 ), $forged ) ), 'a made-up state' );
		// A fresh 15-minute state is not a pending one, and its nonce is required as before.
		$fresh = add_query_arg( '_wpnonce', 'expired', $this->keyed( $this->form_return() ) );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $fresh ), 'a fresh state without a valid nonce' );
		$this->assertSame( array(), $this->asked(), 'no SDK call' );
		$this->assertFalse( self::stored() );
	}

	public function test_a_pending_state_only_counts_while_the_site_waits_for_the_confirmation(): void {
		$link = $this->form_return();
		$this->open( self::pending_return( $link ) );
		self::forget_account(); // The wait ended another way (for example the admin opted in again elsewhere).
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $this->keyed( $link ) ) );
		$this->assertSame( array(), $this->asked() );
	}

	public function test_states_are_cleared_on_a_skip_an_opt_in_and_deactivation_and_by_uninstall(): void {
		$fs = p21_flareo_fs();
		foreach ( array(
			'skip'         => static fn() => $fs->apply_filters( 'after_skip_url', 'x' ),
			'opt-in'       => static fn() => $fs->do_action( 'after_account_connection', null, null ),
			'deactivation' => static fn() => \P21\Flareo\Plugin::deactivate(),
		) as $when => $event ) {
			Optin::mint_state();
			$this->assertNotSame( array(), self::states() );
			$event();
			$this->assertSame( array(), self::states(), $when );
		}
		$this->assertStringContainsString( "'p21_flareo_optin_state'", (string) file_get_contents( P21_FLAREO_DIR . '/uninstall.php' ), 'uninstall' );
	}

	public function test_a_forged_link_is_refused_even_where_admin_menu_fires_outside_wp_admin(): void {
		// WAD re-audit 3, L3: the SDK installs on admin_menu without checking is_admin().
		set_current_screen( 'front' );
		$this->assertFalse( is_admin() );
		$forged = $this->keyed( remove_query_arg( array( Optin::STATE_PARAM, '_wpnonce' ), $this->form_return() ) );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $forged ) );
		$this->assertSame( array(), $this->asked(), 'no SDK call' );
		$this->assertFalse( self::stored() );
	}

	public function test_the_opt_in_has_its_own_address(): void {
		// WAD re-audit 3, L1: the guard leaves alone what the SDK ignores, which relies on override_exact.
		$menu = new \ReflectionProperty( \Freemius::class, '_menu' );
		$menu->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions
		$this->assertTrue( $menu->getValue( p21_flareo_fs() )->is_override_exact() );
		$this->assertStringContainsString( 'flareo-optin=1', p21_flareo_fs()->get_activation_url() );
	}

	public function test_a_product_with_no_plans_installs(): void {
		// 1.0.1, L2: an empty plans list is an answer, not a failure.
		$this->plans_empty = true;
		$this->assertSame( '', $this->open( $this->return_link() ), 'not sent back' );
		$this->assertContains( 'GET /v1/users/1/plugins/22563/plans.json', $this->asked() );
		$this->assertTrue( p21_flareo_fs()->is_registered() );
		$this->assertTrue( self::stored() );
	}

	public function test_the_email_link_is_refused_when_its_freemius_user_has_another_email(): void {
		// 1.0.1, L4: Freemius emailed hello@example.org; the keys in the link belong to admin@example.org.
		$fs   = p21_flareo_fs();
		$link = $this->form_return();
		$this->open( self::pending_return( $link, 'hello@example.org' ) );
		$this->assertTrue( $fs->is_pending_activation() );
		$this->assertSame( 'hello@example.org', self::states()[0]['email'], 'the email is recorded with the state' );
		self::cache_other_products();

		$to = $this->open( $this->keyed( $link ) );
		$this->assertStringContainsString( 'flareo-optin-refused=1', $to );
		$this->assertSame( array( 'GET /v1/users/1.json' ), $this->asked(), 'only the check: no SDK install call' );
		$this->assertNotContains( 'GET /v1/installs/2.json', $this->asked() );
		$this->assertFalse( $fs->is_registered() );
		$this->assertFalse( self::stored() );
		$this->assertSame( array(), self::states(), 'the state is used up' );
		$this->assertFalse( self::cached( '~/users/1\.json$~' ), 'the other user\'s answer (with its secret key) is not kept' );
		$this->assertTrue( self::cached( '~^get:/v1/plugins/99999/plans\.json$~' ), 'another product\'s answers stay' );
	}

	public function test_the_email_link_installs_when_the_email_matches_in_any_case(): void {
		$link = $this->form_return();
		$this->open( self::pending_return( $link, 'Admin@Example.ORG' ) );
		$this->assertSame( '', $this->open( $this->keyed( $link ) ) );
		$this->assertContains( 'GET /v1/installs/2.json', $this->asked(), 'the SDK installs' );
		$this->assertTrue( self::stored() );
	}

	public function test_a_state_held_without_an_email_is_refused(): void {
		// A state held by 1.0.0 (no email recorded) when the site updated within the 7 days: fail closed.
		$link = $this->form_return();
		$this->open( self::pending_return( $link ) );
		$rows = (array) get_user_meta( get_current_user_id(), Optin::STATE_META, true );
		unset( $rows[0]['email'] );
		update_user_meta( get_current_user_id(), Optin::STATE_META, $rows );

		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $this->keyed( $link ) ) );
		$this->assertSame( array(), $this->asked(), 'not even the check' );
		$this->assertFalse( self::stored() );
	}

	public function test_the_email_link_with_keys_freemius_refuses_is_refused(): void {
		$link = $this->form_return();
		$this->open( self::pending_return( $link ) );
		$this->user_code = 401;
		$this->assertStringContainsString( 'flareo-optin-refused=1', $this->open( $this->keyed( $link ) ) );
		$this->assertSame( array( 'GET /v1/users/1.json' ), $this->asked() );
		$this->assertFalse( self::stored() );
		$this->assertSame( array(), self::states() );
	}

	public function test_the_email_link_during_an_outage_comes_back_with_a_notice_and_works_later(): void {
		$link = $this->form_return();
		$this->open( self::pending_return( $link ) );
		$this->user_code = 503;
		$keyed           = $this->keyed( $link );
		$this->assertStringContainsString( 'flareo-optin-failed=1', $this->open( $keyed ), 'not checked: the failed notice' );
		$this->assertNotContains( 'GET /v1/installs/2.json', $this->asked() );
		$this->assertFalse( self::stored() );
		$this->assertCount( 1, self::states(), 'the state is put back' );

		$this->user_code = 200;
		$this->http      = array();
		$this->assertSame( '', $this->open( $keyed ), 'the same email link, once Freemius answers' );
		$this->assertContains( 'GET /v1/installs/2.json', $this->asked() );
		$this->assertTrue( self::stored() );
	}

	public function test_a_plans_sync_outside_an_opt_in_is_left_alone(): void {
		$_REQUEST = array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		Optin::guard(); // A request that is not an opt-in return.
		Optin::plans_synced( false ); // The SDK's daily sync with the API down: the stored plans stay.
		$this->assertTrue( true, 'no redirect' );
	}
}
