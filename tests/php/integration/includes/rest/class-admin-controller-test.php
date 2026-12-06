<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Plugin;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Admin routes: who may call each one, and that keys never come back.
 *
 * @covers \P21\Flareo\Rest\Admin_Controller
 */
final class Admin_Controller_Test extends Integration_Test_Case {

	/**
	 * Route => capability it needs.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function routes(): array {
		return array(
			'GET settings'       => array( 'GET', '/admin/settings' ),
			'POST settings'      => array( 'POST', '/admin/settings' ),
			'GET index status'   => array( 'GET', '/admin/index/status' ),
			'POST index rebuild' => array( 'POST', '/admin/index/rebuild' ),
			'GET conversations'  => array( 'GET', '/admin/conversations' ),
		);
	}

	/**
	 * @dataProvider routes
	 */
	public function test_visitors_and_subscribers_are_refused( string $method, string $route ): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( $method, $route )->get_status(), 'logged out' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->rest( $method, $route )->get_status(), 'a subscriber' );
	}

	public function test_transcripts_need_manage_options_even_with_the_view_capability(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/conversations' )->get_status() );
		get_user_by( 'id', $editor )->add_cap( Plugin::CAP_VIEW );
		wp_set_current_user( 0 );
		wp_set_current_user( $editor ); // A new request reads the user again.
		$this->assertSame( 403, $this->rest( 'GET', '/admin/conversations' )->get_status(), 'audit L2: 1.0 is manage_options only (contract C2)' );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/settings' )->get_status() );
	}

	public function test_activation_gives_administrators_the_view_capability(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( Plugin::CAP_VIEW ) );
	}

	public function test_a_saved_key_never_comes_back(): void {
		// 1.1 (D8): keys are saved on AI API Provider; /admin/settings refuses them (400 moved_to_providers).
		$this->assertSame( 400, $this->rest( 'POST', '/admin/settings', array( 'anthropic_key' => 'sk-ant-secret-value-9876' ) )->get_status() );
		$response = $this->rest( 'POST', '/admin/providers/anthropic', array( 'key' => 'sk-ant-secret-value-9876' ) );
		$this->assertSame( 200, $response->get_status() );
		foreach ( array( $response->get_data(), $this->rest( 'GET', '/admin/settings' )->get_data() ) as $data ) {
			$json = (string) wp_json_encode( $data );
			$this->assertStringNotContainsString( 'sk-ant-secret', $json );
			$this->assertStringNotContainsString( 'anthropic_key_enc', $json );
		}
		$this->assertSame(
			array(
				'set'    => true,
				'source' => 'settings',
				'last4'  => '9876',
			),
			$this->rest( 'GET', '/admin/settings' )->get_data()['settings']['anthropic_key'],
			'the status stays readable on /admin/settings'
		);
		$stored = (string) get_option( \P21\Flareo\AI\Providers::OPTION )['items']['anthropic']['key_enc'];
		$this->assertNotSame( '', $stored, 'stored in the provider store (D8)' );
		$this->assertStringNotContainsString( 'sk-ant-secret', $stored, 'stored encrypted' );
		$this->assertArrayNotHasKey( 'anthropic_key_enc', (array) get_option( 'p21_flareo_settings' ), 'not in the settings (D8)' );
	}

	public function test_cloudflare_ranges_are_bundled_only_and_never_downloaded(): void {
		$requests = 0;
		$this->answer_http(
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'blocked', 'no outside requests' );
			}
		);
		$this->assertSame( 404, $this->rest( 'POST', '/admin/cloudflare-ranges/refresh' )->get_status(), 'no refresh route (wp.org: no offloading)' );
		$status = $this->rest( 'GET', '/admin/settings' )->get_data()['cloudflare'];
		$this->assertSame( array( 'count', 'fetched_at', 'behind' ), array_keys( $status ) );
		$this->assertSame( \P21\Flareo\Security\Cloudflare::BUNDLED_AT, $status['fetched_at'] );
		$this->assertSame( 0, $requests );
	}

	public function test_the_0_2_corpus_routes_and_key_are_gone_after_a7(): void {
		// Contract §3.1/§3.2: /admin/index/* replaced them; §12 logs the removal.
		$this->assertSame( 404, $this->rest( 'GET', '/admin/corpus' )->get_status() );
		$this->assertSame( 404, $this->rest( 'POST', '/admin/corpus/rebuild' )->get_status() );
		$data = $this->rest( 'GET', '/admin/settings' )->get_data();
		$this->assertArrayNotHasKey( 'corpus', $data );
		$this->assertArrayHasKey( 'index', $data );
		$this->assertSame( 200, $this->rest( 'GET', '/admin/index/status' )->get_status() );
	}

	public function test_the_client_ip_follows_the_setting_and_the_filter_has_the_last_word(): void {
		$_SERVER['REMOTE_ADDR']           = '172.70.1.5';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.1';
		$this->assertSame( '198.51.100.1', \P21\Flareo\Security\Rate_Limiter::client_ip(), 'default auto: the header, from a Cloudflare address (§10b)' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
		$this->assertSame( '203.0.113.50', \P21\Flareo\Security\Rate_Limiter::client_ip(), 'auto: a header from anywhere else is ignored' );
		$this->settings( array( 'ip_source' => 'remote_addr' ) );
		$_SERVER['REMOTE_ADDR'] = '172.70.1.5';
		$this->assertSame( '172.70.1.5', \P21\Flareo\Security\Rate_Limiter::client_ip(), 'remote_addr never reads the header' );
		$this->assertTrue( \P21\Flareo\Security\Cloudflare::behind(), 'and Settings warns: requests come from Cloudflare' );
		$this->settings( array( 'ip_source' => 'cloudflare' ) );
		$this->assertSame( '198.51.100.1', \P21\Flareo\Security\Rate_Limiter::client_ip() );
		add_filter( 'p21_flareo_client_ip', static fn() => '192.0.2.99' );
		$this->assertSame( '192.0.2.99', \P21\Flareo\Security\Rate_Limiter::client_ip() );
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
	}

	public function test_an_invalid_setting_is_a_400_naming_the_field(): void {
		$response = $this->rest( 'POST', '/admin/settings', array( 'color_dark' => 'blue' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'color_dark', $response->get_data()['data']['field'] );
	}

	public function test_a_transcript_reads_back_without_the_token_hash(): void {
		[ $uuid, $token ] = $this->conversation();
		$this->rest(
			'POST',
			"/conversations/{$uuid}/handoff",
			array(
				'name'  => 'Ann',
				'email' => 'ann@example.test',
				'text'  => 'Hello',
			),
			array( 'X-Flareo-Token' => $token )
		);
		$data = $this->rest( 'GET', "/admin/conversations/{$uuid}" )->get_data();
		$this->assertArrayNotHasKey( 'token_hash', $data['conversation'] );
		$this->assertSame( 'Hello', $data['messages'][0]['body'] );
		$list = $this->rest( 'GET', '/admin/conversations?search=ann%40example' )->get_data();
		$this->assertSame( 1, $list['total'] );
	}
}
