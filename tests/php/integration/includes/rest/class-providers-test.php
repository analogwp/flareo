<?php
/**
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Providers;
use P21\Flareo\AI\Registry;
use P21\Flareo\Connectors;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * W4 `/admin/providers` (contract §3.4), the Google and OpenAI-compatible settings, and the W5
 * Connectors bridge, with outbound HTTP answered by the test.
 *
 * @covers \P21\Flareo\Rest\Providers_Controller
 * @covers \P21\Flareo\Connectors
 */
final class Providers_Test extends Integration_Test_Case {

	public function tear_down(): void {
		putenv( 'ANTHROPIC_API_KEY' );
		putenv( 'GOOGLE_API_KEY' );
		delete_option( Registry::LIVE_OPTION );
		delete_option( \P21\Flareo\AI\Providers::TESTS_OPTION );
		parent::tear_down();
	}

	public function test_the_list_has_every_chat_provider_with_models_prices_and_key_state(): void {
		$data = $this->rest( 'GET', '/admin/providers' )->get_data();
		// D30: every OpenAI-compatible service is its own provider; `compatible` left the API.
		$this->assertSame( array( 'anthropic', 'openai', 'google', 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio' ), array_column( $data['providers'], 'id' ) );
		$by = array_column( $data['providers'], null, 'id' );
		$this->assertSame(
			array(
				'stream' => true,
				'embed'  => false,
			),
			$by['anthropic']['can']
		);
		$this->assertSame( array( 'set', 'source', 'last4' ), array_keys( $by['google']['key'] ) );
		$haiku = $by['anthropic']['models'][0];
		$this->assertSame( array( 'id', 'label', 'context', 'price', 'price_source' ), array_keys( $haiku ) );
		$this->assertSame( 'registry', $haiku['price_source'] );
		$this->assertSame( 'gemini-3.5-flash-lite', $by['google']['models'][0]['id'] );
		$this->assertSame( array( 'native', 'preset' ), array( $by['openai']['kind'], $by['openrouter']['kind'] ) );
		$this->assertSame(
			array(
				'base_url'          => 'https://openrouter.ai/api/v1',
				'base_url_editable' => false,
				'api_version'       => '',
				'deployment'        => '',
				'test_model'        => '',
			),
			$by['openrouter']['connection']
		);
		$this->assertTrue( $by['ollama']['connection']['base_url_editable'] );
		$this->assertFalse( $by['ollama']['needs_key'] );
		$this->assertFalse( $by['ollama']['configured'], 'an untouched keyless preset is not set up' );
		$this->assertFalse( $by['xai']['can']['embed'], 'no embeddings API (ARCH D30)' );
		$this->assertTrue( $by['openrouter']['can']['embed'] );
		$this->assertFalse( $by['openrouter']['ready'] );
		$this->assertArrayNotHasKey( 'presets', $by['openrouter'] );
		$this->assertSame( 404, $this->rest( 'POST', '/admin/providers/compatible/test' )->get_status(), 'compatible left the API' );

		$this->settings(
			array(
				'prices' => array(
					'claude-haiku-5-5' => array(
						'in'  => 2,
						'out' => 9,
					),
				),
			)
		);
		$haiku = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' )['anthropic']['models'][0];
		$this->assertSame( 'settings', $haiku['price_source'], 'an owner price wins' );
		$this->assertSame(
			array(
				'in'  => 2.0,
				'out' => 9.0,
			),
			$haiku['price']
		);
		$this->assertEqualsWithDelta( 2.0 * 1000 / 1000000, \P21\Flareo\Pricing::cost( 'claude-haiku-5-5', array( 'input' => 1000 ) ), 1e-12, 'and prices the usage' );
	}

	public function test_admins_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/providers' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/providers/google/test' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/providers/google/models/refresh' )->get_status() );
	}

	public function test_the_connection_test_sends_one_tiny_request(): void {
		$this->settings( array( 'google_key' => 'AIza-test-key-0000' ) );
		$this->answer_http(
			fn() => self::json(
				200,
				array(
					'candidates'    => array(
						array(
							'content'      => array( 'parts' => array( array( 'text' => 'OK' ) ) ),
							'finishReason' => 'STOP',
						),
					),
					'usageMetadata' => array(
						'promptTokenCount'     => 20,
						'candidatesTokenCount' => 1,
					),
				)
			)
		);
		$data = $this->rest( 'POST', '/admin/providers/google/test' )->get_data();
		$this->assertTrue( $data['ok'] );
		$this->assertSame( array( 'ok', 'code', 'message', 'latency_ms' ), array_keys( $data ) );
		$this->assertCount( 1, $this->http );
		$body = json_decode( (string) $this->http[0]['args']['body'], true );
		$this->assertSame( 16, $body['generationConfig']['maxOutputTokens'], '≤ 16 output tokens' );
		$this->assertStringContainsString( 'gemini-3.5-flash-lite:generateContent', $this->http[0]['url'] );

		$this->answer_http( fn() => self::json( 401, array( 'error' => array( 'status' => 'UNAUTHENTICATED' ) ) ) );
		$bad = $this->rest( 'POST', '/admin/providers/google/test' )->get_data();
		$this->assertFalse( $bad['ok'] );
		$this->assertSame( 'status_401', $bad['code'] );

		$before = count( $this->http );
		$this->assertFalse( $this->rest( 'POST', '/admin/providers/openai/test' )->get_data()['ok'] );
		$this->assertCount( $before, $this->http, 'no key: no request' );
	}

	/**
	 * D27: each provider carries its last test for the row badge ({ok, at, code} or null), and a new key or
	 * address makes it null again ("Saved · not tested").
	 */
	public function test_the_last_test_is_kept_per_provider_until_the_key_or_address_changes(): void {
		$test = static fn( array $data, string $id ) => array_column( $data['providers'], null, 'id' )[ $id ]['test'];
		$list = fn() => $this->rest( 'GET', '/admin/providers' )->get_data();
		$this->assertNull( $test( $list(), 'google' ), 'never tested' );

		$this->settings( array( 'google_key' => 'AIza-test-key-0000' ) );
		$this->answer_http(
			fn() => self::json(
				200,
				array(
					'candidates'    => array(
						array(
							'content'      => array( 'parts' => array( array( 'text' => 'OK' ) ) ),
							'finishReason' => 'STOP',
						),
					),
					'usageMetadata' => array(
						'promptTokenCount'     => 20,
						'candidatesTokenCount' => 1,
					),
				)
			)
		);
		$before = time();
		$this->assertTrue( $this->rest( 'POST', '/admin/providers/google/test' )->get_data()['ok'] );
		$last = $test( $list(), 'google' );
		$this->assertSame( array( 'ok', 'at', 'code' ), array_keys( $last ) );
		$this->assertTrue( $last['ok'] );
		$this->assertSame( 'ok', $last['code'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $last['at'], 'ISO 8601, UTC' );
		$this->assertGreaterThanOrEqual( $before, strtotime( $last['at'] ) );
		$this->assertNull( $test( $list(), 'openai' ), 'per provider' );
		$stored = (string) wp_json_encode( get_option( \P21\Flareo\AI\Providers::TESTS_OPTION ) );
		$this->assertStringNotContainsString( 'AIza-test-key-0000', $stored, 'never the key' );
		$this->assertStringNotContainsString( '0000', $stored );

		$this->answer_http( fn() => self::json( 401, array( 'error' => array( 'status' => 'UNAUTHENTICATED' ) ) ) );
		$this->rest( 'POST', '/admin/providers/google/test' );
		$failed = $test( $list(), 'google' );
		$this->assertFalse( $failed['ok'] );
		$this->assertSame( 'status_401', $failed['code'] );

		$this->settings( array( 'google_key' => 'AIza-other-key-1111' ) );
		$this->assertNull( $test( $list(), 'google' ), 'a new key: not tested' );

		// No request (no key): nothing recorded.
		$this->rest( 'POST', '/admin/providers/openai/test' );
		$this->assertNull( $test( $list(), 'openai' ) );
	}

	public function test_a_custom_provider_test_resets_when_its_address_changes(): void {
		$add = $this->rest(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Gateway',
				'base_url' => 'https://gw.example.com/v1',
				'key'      => 'sk-gw-test-0000',
			)
		);
		$this->assertSame( 201, $add->get_status() );
		$id = (string) $add->get_data()['id'];
		$this->assertSame( 'custom-1', $id );
		$this->answer_http( fn() => self::chat_ok( 'gw-mini' ) );
		$this->assertTrue( $this->rest( 'POST', "/admin/providers/{$id}/test", array( 'model' => 'gw-mini' ) )->get_data()['ok'] );
		$last = fn() => array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' )[ $id ]['test'];
		$this->assertTrue( $last()['ok'] );
		$this->rest( 'POST', "/admin/providers/{$id}", array( 'test_model' => 'gw-large' ) );
		Settings::flush();
		$this->assertTrue( $last()['ok'], 'another test model is the same connection' );
		$this->rest( 'POST', "/admin/providers/{$id}", array( 'base_url' => 'https://other.example.com/v1' ) );
		Settings::flush();
		$this->assertNull( $last(), 'a new address: not tested' );
		$item = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' )[ $id ];
		$this->assertFalse( $item['key']['set'], 'D13: a new host never gets the stored key' );
	}

	/**
	 * A Chat Completions answer.
	 *
	 * @param string $model Model.
	 */
	private static function chat_ok( string $model ): array {
		return self::json(
			200,
			array(
				'model'   => $model,
				'choices' => array(
					array(
						'message'       => array(
							'role'    => 'assistant',
							'content' => 'OK',
						),
						'finish_reason' => 'stop',
					),
				),
				'usage'   => array(
					'prompt_tokens'     => 20,
					'completion_tokens' => 1,
				),
			)
		);
	}

	public function test_an_unused_preset_tests_with_the_model_picked_for_the_test(): void {
		// D8 "add a key, test it": OpenRouter saved, no feature uses it, so no feature picked a model.
		$this->assertSame( 200, $this->rest( 'POST', '/admin/providers/openrouter', array( 'key' => 'sk-or-test-0000' ) )->get_status() );
		Settings::flush();
		$item = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' )['openrouter'];
		$this->assertSame( array(), $item['used_by'], 'not used by any feature' );
		$this->assertSame( '', $item['connection']['test_model'] );

		$this->answer_http( fn( string $url, array $args ) => self::chat_ok( (string) json_decode( (string) $args['body'], true )['model'] ) );
		$none = $this->rest( 'POST', '/admin/providers/openrouter/test' )->get_data();
		$this->assertFalse( $none['ok'] );
		$this->assertSame( 'needs_model', $none['code'] );
		$this->assertSame( 'Load models, then pick one to test with.', $none['message'] );
		$this->assertCount( 0, $this->http, 'no model: no request' );

		$ok = $this->rest( 'POST', '/admin/providers/openrouter/test', array( 'model' => 'openai/gpt-5-mini' ) )->get_data();
		$this->assertTrue( $ok['ok'], (string) $ok['message'] );
		$this->assertCount( 1, $this->http );
		$this->assertSame( 'https://openrouter.ai/api/v1/chat/completions', $this->http[0]['url'] );
		$body = json_decode( (string) $this->http[0]['args']['body'], true );
		$this->assertSame( 'openai/gpt-5-mini', $body['model'] );
		$this->assertLessThanOrEqual( 16, $body['max_tokens'] ?? $body['max_completion_tokens'], '≤ 16 output tokens' );

		Settings::flush();
		$item = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' )['openrouter'];
		$this->assertSame( 'openai/gpt-5-mini', $item['connection']['test_model'], 'kept as the test model' );
		$this->assertArrayNotHasKey( 'openrouter', (array) Settings::get( 'provider_models' ), 'not a feature\'s choice' );
		$this->assertSame( array(), $item['used_by'] );

		$again = $this->rest( 'POST', '/admin/providers/openrouter/test' )->get_data();
		$this->assertTrue( $again['ok'], 'the saved test model is used' );
		$this->assertSame( 'openai/gpt-5-mini', json_decode( (string) $this->http[1]['args']['body'], true )['model'] );

		$bad = $this->rest( 'POST', '/admin/providers/openrouter/test', array( 'model' => 'not a model!' ) )->get_data();
		$this->assertSame( 'bad_model', $bad['code'] );
		$this->assertCount( 2, $this->http );
	}

	public function test_a_preset_without_a_base_url_or_key_says_so(): void {
		$this->answer_http( fn() => self::chat_ok( 'x' ) );
		$empty = $this->rest( 'POST', '/admin/providers/azure/test' )->get_data();
		$this->assertSame( 'no_base_url', $empty['code'], 'Azure has no fixed address' );
		$this->assertSame( 'Fill in the base URL first.', $empty['message'] );

		$this->assertSame( 'no_key', $this->rest( 'POST', '/admin/providers/openrouter/test', array( 'model' => 'llama3.3' ) )->get_data()['code'], 'a hosted one needs its key' );

		$this->assertTrue( $this->rest( 'POST', '/admin/providers/ollama/test', array( 'model' => 'llama3.3' ) )->get_data()['ok'], 'Ollama needs none' );
		$this->assertCount( 1, $this->http );
		$this->assertSame( 'http://localhost:11434/v1/chat/completions', $this->http[0]['url'] );
	}

	public function test_a_fixed_address_preset_ignores_a_base_url(): void {
		$this->rest(
			'POST',
			'/admin/providers/mistral',
			array(
				'base_url' => 'https://evil.example.com/v1',
				'key'      => 'sk-mi-test-0000',
			)
		);
		Settings::flush();
		$item = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' )['mistral'];
		$this->assertSame( 'https://api.mistral.ai/v1', $item['connection']['base_url'] );
		$this->assertTrue( $item['configured'] );
	}

	public function test_the_built_in_providers_test_while_no_feature_uses_them(): void {
		$this->settings(
			array(
				'anthropic_key' => 'sk-ant-test-0000',
				'openai_key'    => 'sk-test-0000',
			)
		);
		$this->answer_http(
			static function ( string $url, array $args ): array {
				$model = (string) json_decode( (string) $args['body'], true )['model'];
				return str_contains( $url, 'anthropic' )
					? self::json(
						200,
						array(
							'model'       => $model,
							'content'     => array(
								array(
									'type' => 'text',
									'text' => 'OK',
								),
							),
							'stop_reason' => 'end_turn',
							'usage'       => array(
								'input_tokens'  => 20,
								'output_tokens' => 1,
							),
						)
					)
					: self::chat_ok( $model );
			}
		);
		foreach ( array( 'anthropic', 'openai' ) as $i => $id ) {
			$data = $this->rest( 'POST', '/admin/providers/' . $id . '/test' )->get_data();
			$this->assertTrue( $data['ok'], $id . ': ' . $data['message'] );
			$this->assertSame( Settings::model( $id ), json_decode( (string) $this->http[ $i ]['args']['body'], true )['model'], $id . ': its default model' );
		}
	}

	public function test_refresh_keeps_the_live_list_and_settings_accept_its_models(): void {
		$this->settings( array( 'google_key' => 'AIza-test-key-0000' ) );
		$this->answer_http(
			fn() => self::json(
				200,
				array(
					'models' => array(
						array(
							'name'                       => 'models/gemini-9-test',
							'displayName'                => 'Gemini 9 Test',
							'inputTokenLimit'            => 2000000,
							'supportedGenerationMethods' => array( 'generateContent', 'countTokens' ),
						),
						array(
							'name'                       => 'models/gemini-embedding-2',
							'supportedGenerationMethods' => array( 'embedContent' ),
						),
					),
				)
			)
		);
		$models = $this->rest( 'POST', '/admin/providers/google/models/refresh' )->get_data()['models'];
		$this->assertSame( 'x-goog-api-key', array_keys( $this->http[0]['args']['headers'] )[0] );
		$live = array_column( $models, null, 'id' )['gemini-9-test'];
		$this->assertSame( 2000000, $live['context'] );
		$this->assertSame( 'unknown', $live['price_source'] );
		$this->assertArrayNotHasKey( 'gemini-embedding-2', array_column( $models, null, 'id' ), 'chat models only' );
		$this->assertSame( 200, $this->rest( 'POST', '/admin/settings', array( 'google_model' => 'gemini-9-test' ) )->get_status() );
		$this->assertSame( 'gemini-9-test', Settings::get( 'google_model' ) );
		$this->assertSame( 400, $this->rest( 'POST', '/admin/settings', array( 'google_model' => 'gemini-not-listed' ) )->get_status() );
	}

	public function test_a_preset_connection_is_checked_and_completes_the_provider(): void {
		// D30: the connection is saved on AI API Provider; the chatbot picks the provider and its model.
		$bad = $this->rest( 'POST', '/admin/providers/custom', array( 'name' => 'Plain', 'base_url' => 'http://example.com/v1' ) );
		$this->assertSame( 400, $bad->get_status(), 'http only to this server' );
		$this->assertSame( 404, $this->rest( 'POST', '/admin/providers/nope', array( 'key' => 'x' ) )->get_status() );

		$this->assertSame( 200, $this->rest( 'POST', '/admin/providers/ollama', array( 'test_model' => 'llama3.3' ) )->get_status() );
		$this->assertSame(
			200,
			$this->rest(
				'POST',
				'/admin/settings',
				array(
					'provider'        => 'ollama',
					'provider_models' => array( 'ollama' => 'llama3.3' ),
				)
			)->get_status()
		);
		Settings::flush();
		$this->assertSame( 'ollama', Settings::get( 'provider' ), 'the view maps the 1.1 choice' );
		$this->assertSame( 'llama3.3', Settings::model( 'ollama' ) );
		$raw = get_option( Settings::OPTION );
		$this->assertSame( 'ollama', $raw['chat_provider'] );
		$this->assertNotSame( 'ollama', $raw['provider'] ?? null, 'a 1.0.1 rollback never sees an id it doesn\'t know' );
		$this->assertSame( 'http://localhost:11434/v1', Providers::profile( 'ollama' )['base_url'], 'the preset fills its URL' );
		$this->assertTrue( Providers::ready( 'ollama' ), 'Ollama needs no key' );

		$this->assertFalse( Providers::ready( 'mistral' ), 'a hosted preset needs a key' );
		$this->rest( 'POST', '/admin/providers/mistral', array( 'key' => 'mistral-key-0000' ) );
		Settings::flush();
		$this->assertTrue( Providers::ready( 'mistral' ) );
		$this->assertSame( 'settings', Providers::status( 'mistral' )['source'] );
	}

	public function test_a_new_server_never_gets_a_custom_providers_stored_key(): void {
		$id = (string) $this->rest(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => 'Mine',
				'base_url' => 'https://api.mistral.ai/v1',
				'key'      => 'mistral-key-0000',
			)
		)->get_data()['id'];
		Settings::flush();
		$this->assertSame( 'mistral-key-0000', Providers::key( $id ) );

		// Same host, other path: the key stays.
		$this->rest( 'POST', "/admin/providers/{$id}", array( 'base_url' => 'https://API.mistral.ai/v2' ) );
		Settings::flush();
		$this->assertSame( 'mistral-key-0000', Providers::key( $id ) );

		// D13 (audit M1): another host without a new key in the same save clears the stored one.
		$this->rest( 'POST', "/admin/providers/{$id}", array( 'base_url' => 'https://attacker.example/v1' ) );
		Settings::flush();
		$this->assertSame( '', Providers::key( $id ) );
		$this->assertFalse( Providers::status( $id )['set'] );

		// A key that comes with the change is kept.
		$this->rest(
			'POST',
			"/admin/providers/{$id}",
			array(
				'base_url' => 'https://api.groq.com/openai/v1',
				'key'      => 'groq-key-1111',
			)
		);
		Settings::flush();
		$this->assertSame( 'groq-key-1111', Providers::key( $id ) );
	}

	public function test_the_wp_config_compatible_key_goes_only_to_the_pinned_host(): void {
		// D13: with P21_FLAREO_COMPATIBLE_HOST, only to that host; without it, used (the admin is warned).
		$this->assertTrue( Settings::constant_key_applies( 'api.mistral.ai', null ) );
		$this->assertTrue( Settings::constant_key_applies( 'api.mistral.ai', ' API.Mistral.ai ' ) );
		$this->assertFalse( Settings::constant_key_applies( 'attacker.example', 'api.mistral.ai' ) );
		$this->assertFalse( Settings::constant_key_applies( '', 'api.mistral.ai' ) );
		$this->assertSame( 'api.mistral.ai', Settings::host( 'https://API.mistral.ai:8443/v1' ) );
		$this->assertSame( '', Settings::host( 'not a url' ) );
	}

	public function test_keyed_requests_never_follow_redirects(): void {
		$this->settings(
			array(
				'anthropic_key' => 'sk-ant-test-0000',
				'openai_key'    => 'sk-test-0000',
				'google_key'    => 'AIza-test-key-0000',
			)
		);
		$this->answer_http( fn() => self::json( 500, array() ) );
		foreach ( array( 'anthropic', 'openai', 'google' ) as $provider ) {
			$this->rest( 'POST', '/admin/providers/' . $provider . '/test' );
			$this->rest( 'POST', '/admin/providers/' . $provider . '/models/refresh' );
		}
		$this->assertGreaterThanOrEqual( 4, count( $this->http ) );
		foreach ( $this->http as $call ) {
			$this->assertSame( 0, $call['args']['redirection'] ?? null, 'audit M2: a redirect never gets the key: ' . $call['url'] );
		}
	}

	public function test_connectors_are_read_through_when_flareo_has_no_key(): void {
		if ( ! function_exists( 'wp_get_connector' ) ) {
			$this->assertSame( '', Connectors::key( 'anthropic' ), 'WordPress 6.9: silently off' );
			return;
		}
		$auth = wp_get_connector( 'anthropic' )['authentication'];
		// The shape Flareo relies on (WordPress 7.0+): pinned so a core change shows up here.
		$this->assertSame( 'api_key', $auth['method'] );
		$this->assertSame( 'connectors_ai_anthropic_api_key', $auth['setting_name'] );
		$this->assertSame( 'ANTHROPIC_API_KEY', $auth['constant_name'] );
		$this->assertSame( 'ANTHROPIC_API_KEY', $auth['env_var_name'] );

		$this->assertSame( '', Settings::api_key( 'anthropic' ) );
		update_option( 'connectors_ai_anthropic_api_key', 'sk-ant-from-connectors-db' );
		$this->assertSame( 'sk-ant-from-connectors-db', Settings::api_key( 'anthropic' ) );
		putenv( 'ANTHROPIC_API_KEY=sk-ant-from-env-1234' );
		$this->assertSame( 'sk-ant-from-env-1234', Settings::api_key( 'anthropic' ), 'core order: env first' );
		$this->assertSame(
			array(
				'set'    => true,
				'source' => 'connectors',
				'last4'  => '1234',
			),
			Settings::key_status( 'anthropic' )
		);
		$this->assertStringNotContainsString( 'sk-ant-from', (string) wp_json_encode( get_option( Settings::OPTION ) ), 'nothing copied' );
		$this->assertStringNotContainsString( 'sk-ant-from', (string) wp_json_encode( get_option( \P21\Flareo\AI\Providers::OPTION ) ), 'nothing copied to the store' );

		$this->settings( array( 'anthropic_key' => 'sk-ant-flareo-own-9999' ) );
		$this->assertSame( 'sk-ant-flareo-own-9999', Settings::api_key( 'anthropic' ), "Flareo's own key wins" );

		add_filter( 'p21_flareo_use_connectors', '__return_false' );
		$this->settings( array( 'anthropic_key' => '' ) );
		$this->assertSame( '', Settings::api_key( 'anthropic' ), 'the filter switches the bridge off' );
		delete_option( 'connectors_ai_anthropic_api_key' );
	}
}
