<?php
/**
 * PR 3's server side: /admin/plugin (Core), /admin/settings refusing keys and unready providers, and the
 * AI API Provider screen's frame.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * AI API Provider server side.
 *
 * @covers \P21\Flareo\Rest\Plugin_Controller
 */
final class Plugin_Controller_Test extends Integration_Test_Case {

	public function test_get_and_save(): void {
		$get = $this->rest( 'GET', '/admin/plugin' );
		$this->assertSame( 200, $get->get_status() );
		$this->assertSame(
			array( 'delete_on_uninstall', 'budget_month_usd', 'spent_month_usd', 'modules', 'usage_data' ),
			array_keys( $get->get_data() )
		);
		$this->assertSame( array( 'chatbot' => true, 'mcp' => true ), $get->get_data()['modules'] );
		// D15 Settings → Usage data: the SDK's state and where its own opt in/out is.
		$usage = $get->get_data()['usage_data'];
		$this->assertSame( array( 'status', 'action', 'url' ), array_keys( $usage ) );
		$this->assertContains( $usage['status'], array( 'on', 'off', 'pending', 'unavailable' ) );
		if ( 'off' === $usage['status'] ) {
			$this->assertSame( 'opt_in', $usage['action'] );
			$this->assertStringStartsWith( admin_url(), $usage['url'], 'the SDK\'s own screen, on this site' );
		}

		$saved = $this->rest(
			'POST',
			'/admin/plugin',
			array(
				'delete_on_uninstall' => true,
				'budget_month_usd'    => 12.345,
			)
		);
		$this->assertSame( 200, $saved->get_status() );
		$this->assertTrue( $saved->get_data()['delete_on_uninstall'] );
		$this->assertSame( 12.35, $saved->get_data()['budget_month_usd'] );
		$this->assertTrue( (bool) Settings::get( 'delete_on_uninstall' ), 'stored where 1.0 keeps it' );

		$bad = $this->rest( 'POST', '/admin/plugin', array( 'budget_month_usd' => -1 ) );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 400, $this->rest( 'POST', '/admin/plugin', array( 'bot_name' => 'x' ) )->get_status(), 'only its two fields' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/plugin' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/plugin', array( 'delete_on_uninstall' => false ) )->get_status() );
	}

	public function test_settings_refuse_keys_and_connections(): void {
		foreach ( array(
			array( 'openai_key' => 'sk-test' ),
			array( 'anthropic_key' => '' ),
			array( 'compatible_key' => 'x' ),
			array( 'compatible' => array( 'base_url' => 'https://api.example.com/v1' ) ),
			array( 'compatible' => array( 'preset' => 'openrouter' ) ),
		) as $body ) {
			$r = $this->rest( 'POST', '/admin/settings', $body );
			$this->assertSame( 400, $r->get_status(), (string) wp_json_encode( $body ) );
			$this->assertSame( 'moved_to_providers', $r->get_data()['code'] );
		}
		$ok = $this->rest( 'POST', '/admin/settings', array( 'compatible' => array( 'model' => 'my-model' ) ) );
		$this->assertSame( 200, $ok->get_status(), 'the chatbot\'s model choice still saves here' );
		$this->assertArrayHasKey( 'openai_key', $this->rest( 'GET', '/admin/settings' )->get_data()['settings'], 'the key status stays readable' );
	}

	public function test_settings_refuse_a_provider_that_is_not_ready(): void {
		$r = $this->rest( 'POST', '/admin/settings', array( 'provider' => 'openai' ) );
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'provider_not_ready', $r->get_data()['code'] );
		$this->assertSame( 'provider', $r->get_data()['data']['field'] );
		$this->assertSame( 'provider_not_ready', $this->rest( 'POST', '/admin/settings', array( 'embed_provider' => 'google' ) )->get_data()['code'] );
		$this->assertSame( 200, $this->rest( 'POST', '/admin/settings', array( 'provider' => 'mock' ) )->get_status(), 'saving the current value again is never refused' );
		$this->assertSame( 200, $this->rest( 'POST', '/admin/settings', array( 'embed_provider' => 'none' ) )->get_status() );
	}

	public function test_compatible_is_configured_without_a_model(): void {
		$item = static function ( array $list ): array {
			foreach ( $list['providers'] as $p ) {
				if ( 'compatible' === $p['id'] ) {
					return $p;
				}
			}
			return array();
		};
		$this->assertFalse( $item( $this->rest( 'GET', '/admin/providers' )->get_data() )['configured'] );
		$saved = $this->rest(
			'POST',
			'/admin/providers/compatible',
			array(
				'preset'   => 'ollama',
				'base_url' => 'http://127.0.0.1:11434/v1',
			)
		);
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$c = $item( $this->rest( 'GET', '/admin/providers' )->get_data() );
		$this->assertTrue( $c['configured'], 'a keyless preset with its address: configured, no model needed' );
		$this->assertFalse( $c['ready'], 'not ready until a model is picked' );
		$this->assertSame( 'http://127.0.0.1:11434/v1', $c['connection']['base_url'] );
		$this->assertArrayNotHasKey( 'key', $c['connection'] );
		$both = $this->rest(
			'POST',
			'/admin/settings',
			array(
				'provider'   => 'compatible',
				'compatible' => array( 'model' => 'llama3' ),
			)
		);
		$this->assertSame( 200, $both->get_status(), 'the provider and its model in one save' );
	}

	public function test_the_providers_screen_frame(): void {
		$html = Admin_Page::skeleton( 'providers' );
		$this->assertStringContainsString( 'AI API Provider', $html );
		$this->assertStringNotContainsString( 'plugin__pagenav', $html, 'no AI Chatbot tabs' );
		$this->assertStringContainsString( 'columns__aside', $html, 'the side panel the screen draws' );
		$this->assertSame( array( '/p21-flareo/v1/admin/providers', '/p21-flareo/v1/admin/plugin' ), Admin_Page::preload_paths( 'providers' ) );
		ob_start();
		Admin_Page::render_providers();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-screen="providers"', $out );
	}
}
