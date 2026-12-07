<?php
/**
 * D30: every OpenAI-compatible service is its own provider. The upgrade from a 1.0.1 site and from the
 * D8 store, rollback safety, custom providers and the per-preset key constants.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Notices;
use P21\Flareo\AI\Providers;
use P21\Flareo\AI\Registry;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Providers, D30.
 */
final class Providers_D30_Test extends Integration_Test_Case {

	private const OR_KEY = 'sk-or-fixture-key-DDDD4444';

	/**
	 * A 1.0.1 site: no store, settings rev 1, the compatible slot in p21_flareo_settings.
	 *
	 * @param array<string, string> $profile The compatible profile.
	 * @param array<string, mixed>  $extra   Other settings.
	 * @return array<string, mixed> The stored settings.
	 */
	private function a_1_0_site( array $profile, array $extra = array() ): array {
		$settings = $extra + array(
			'provider'             => 'compatible',
			'compatible_key_enc'   => Settings::encrypt( self::OR_KEY ),
			'compatible_key_last4' => '4444',
			'compatible'           => $profile + array(
				'preset'      => '',
				'base_url'    => '',
				'model'       => '',
				'embed_model' => '',
				'api_version' => '',
				'deployment'  => '',
			),
			'embed_provider'       => '',
			'support_email'        => 'support@example.org',
		);
		update_option( Settings::OPTION, $settings );
		update_option( Settings::REV_OPTION, 1 );
		delete_option( Providers::OPTION );
		delete_option( Providers::TESTS_OPTION );
		delete_option( Registry::LIVE_OPTION );
		delete_option( Settings::D30_EMBED_NOTICE );
		Settings::flush();
		Providers::flush_store();
		return $settings;
	}

	/**
	 * The ARCH D30 case: a 1.0.1 site that answers with OpenRouter.
	 *
	 * @return array<string, mixed>
	 */
	private function an_openrouter_site(): array {
		return $this->a_1_0_site(
			array(
				'preset'      => 'openrouter',
				'base_url'    => 'https://openrouter.ai/api/v1',
				'model'       => 'openai/gpt-5-mini',
				'embed_model' => 'openai/text-embedding-3-small',
			)
		);
	}

	public function test_a_1_0_1_site_with_openrouter_upgrades(): void {
		$old  = $this->an_openrouter_site();
		$live = array(
			array(
				'id'      => 'openai/gpt-5-mini',
				'label'   => 'GPT-5 mini',
				'context' => 400000,
			),
		);
		Registry::store_live( 'compatible', $live );

		Settings::maybe_migrate();
		Settings::flush();

		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );
		$store = get_option( Providers::OPTION );
		$this->assertSame( Providers::REV, $store['rev'] );
		$this->assertSame(
			array(
				'from' => 'compatible',
				'to'   => 'openrouter',
			),
			$store['migrated']
		);
		$this->assertSame( $old['compatible_key_enc'], $store['items']['openrouter']['key_enc'], 'the same key bytes' );
		$this->assertSame( $old['compatible_key_enc'], $store['items']['compatible']['key_enc'], 'the 1.0 slot is kept' );
		$this->assertSame( self::OR_KEY, Providers::key( 'openrouter' ) );
		$this->assertSame( array(), $store['custom'] );

		// The chatbot answers and searches with OpenRouter, with the same models.
		$this->assertSame( 'openrouter', Settings::get( 'provider' ) );
		$this->assertSame( 'openai/gpt-5-mini', Settings::model( 'openrouter' ) );
		$this->assertSame(
			array(
				'provider' => 'openrouter',
				'model'    => 'openai/gpt-5-mini',
			),
			Providers::for_feature( 'chatbot' )
		);
		$this->assertSame( 'openrouter', Providers::embed_provider() );
		$this->assertSame( array( 'openrouter' => 'openai/text-embedding-3-small' ), Settings::get( 'embed_models' ) );
		$this->assertSame( $live, Registry::live( 'openrouter' ), 'the fetched models came along' );
		$this->assertFalse( get_option( Settings::D30_EMBED_NOTICE ), 'OpenRouter embeds: no notice' );

		// Rollback to 1.0.1: every 1.0 field is byte-identical.
		$raw = get_option( Settings::OPTION );
		$this->assertSame( $old, array_intersect_key( $raw, $old ) );
		$this->assertSame( 'compatible', $raw['provider'] );

		// The REST list: no compatible; OpenRouter is set up and used.
		$list = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' );
		$this->assertArrayNotHasKey( 'compatible', $list );
		$this->assertTrue( $list['openrouter']['configured'] );
		$this->assertSame( '4444', $list['openrouter']['key']['last4'] );
		$this->assertNotEmpty( $list['openrouter']['used_by'] );

		// A second run changes nothing.
		$before = array( get_option( Providers::OPTION ), get_option( Settings::OPTION ), get_option( Providers::TESTS_OPTION ) );
		update_option( Settings::REV_OPTION, 2 );
		Settings::maybe_migrate();
		$this->assertSame( 'openrouter', Providers::migrate_d30() );
		$this->assertSame( $before, array( get_option( Providers::OPTION ), get_option( Settings::OPTION ), get_option( Providers::TESTS_OPTION ) ) );
	}

	public function test_the_d8_store_from_develop_upgrades_with_its_test(): void {
		$this->an_openrouter_site();
		update_option( Settings::REV_OPTION, 2 );
		Providers::migrate( get_option( Settings::OPTION ) ); // The D8 store (rev 1) a develop build wrote.
		Settings::flush();
		$this->assertSame( 1, get_option( Providers::OPTION )['rev'] );
		$at = time() - 3600;
		Providers::record_test( 'compatible', true, 'ok', $at );

		Settings::maybe_migrate();
		Settings::flush();

		$this->assertSame( 2, get_option( Providers::OPTION )['rev'] );
		$test = Providers::last_test( 'openrouter' );
		$this->assertNotNull( $test, 'the last test still holds: same key and address' );
		$this->assertSame( gmdate( 'c', $at ), $test['at'], 'with its own time' );
		$this->assertTrue( $test['ok'] );
	}

	public function test_a_custom_service_becomes_custom_1_named_by_its_host(): void {
		$this->a_1_0_site(
			array(
				'preset'   => 'custom',
				'base_url' => 'https://llm.example.net/v1',
				'model'    => 'm-large',
			)
		);
		Settings::maybe_migrate();
		Settings::flush();
		$store = get_option( Providers::OPTION );
		$this->assertSame( array( 'custom-1' ), $store['custom'] );
		$this->assertSame( 2, $store['next_custom'] );
		$this->assertSame( 'llm.example.net', $store['items']['custom-1']['name'] );
		$this->assertSame( 'custom-1', Settings::get( 'provider' ) );
		$this->assertSame( 'm-large', Settings::model( 'custom-1' ) );
		$this->assertSame( self::OR_KEY, Providers::key( 'custom-1' ) );
	}

	public function test_a_site_without_a_compatible_service_moves_nothing(): void {
		$this->a_1_0_site(
			array(),
			array(
				'provider'             => 'openai',
				'compatible_key_enc'   => '',
				'compatible_key_last4' => '',
			)
		);
		Settings::maybe_migrate();
		Settings::flush();
		$store = get_option( Providers::OPTION );
		$this->assertSame( '', $store['migrated']['to'] );
		$this->assertSame( array(), $store['custom'] );
		$this->assertSame( 1, $store['next_custom'] );
		$this->assertSame( 'openai', Settings::get( 'provider' ) );
	}

	public function test_a_service_without_embeddings_loses_the_search_index_and_says_so(): void {
		$this->a_1_0_site(
			array(
				'preset'   => 'xai',
				'base_url' => 'https://api.x.ai/v1',
				'model'    => 'grok-5-mini',
			)
		);
		Settings::maybe_migrate();
		Settings::flush();
		Notices::flush();
		$this->assertSame( 'xai', Settings::get( 'provider' ) );
		$this->assertSame( '', Providers::embed_provider(), 'xAI has no embeddings API' );
		$this->assertSame( '1', get_option( Settings::D30_EMBED_NOTICE ) );
		$this->assertContains( 'search-provider', array_column( Notices::collect(), 'id' ) );
		$this->assertSame( '', get_option( Settings::OPTION )['embed_provider'], 'the 1.0 field is untouched' );

		// Choosing "none" (or a provider) ends the notice.
		$this->settings( array( 'embed_provider' => 'none' ) );
		Notices::flush();
		$this->assertNotContains( 'search-provider', array_column( Notices::collect(), 'id' ) );
	}

	public function test_an_explicit_compatible_search_index_is_cleared_when_it_cannot_follow(): void {
		$this->a_1_0_site(
			array(
				'preset'   => 'perplexity',
				'base_url' => 'https://api.perplexity.ai',
			),
			array(
				'provider'       => 'openai',
				'embed_provider' => 'compatible',
			)
		);
		Settings::maybe_migrate();
		Settings::flush();
		$this->assertSame( '', (string) get_option( Settings::OPTION )['chat_embed_provider'] );
		$this->assertSame( '1', get_option( Settings::D30_EMBED_NOTICE ) );
		$this->assertSame( 'compatible', get_option( Settings::OPTION )['embed_provider'], 'rollback keeps its own choice' );
	}

	public function test_choices_mirror_only_1_0_values_for_a_rollback(): void {
		$this->an_openrouter_site();
		Settings::maybe_migrate();
		Settings::flush();
		Providers::save( 'mistral', array( 'key' => 'mistral-key-0000' ) );

		$this->settings(
			array(
				'provider'        => 'mistral',
				'provider_models' => array( 'mistral' => 'mistral-small-latest' ),
			)
		);
		$raw = get_option( Settings::OPTION );
		$this->assertSame( 'mistral', $raw['chat_provider'] );
		$this->assertSame( 'compatible', $raw['provider'], 'a 1.1 id never reaches the 1.0 field' );

		$this->settings( array( 'provider' => 'mock' ) );
		$this->assertSame( 'mock', get_option( Settings::OPTION )['provider'], 'a 1.0 value is mirrored' );
		$this->assertSame( 'mock', Settings::get( 'provider' ) );

		$this->assertNotWPError( Settings::update( array( 'compatible' => array( 'base_url' => 'https://evil.example.com/v1' ) ) ) );
		$this->assertSame( 'https://openrouter.ai/api/v1', get_option( Settings::OPTION )['compatible']['base_url'], 'the 1.0 slot is frozen' );
		$this->assertSame( 'https://openrouter.ai/api/v1', Providers::item( 'compatible' )['base_url'] );
	}

	public function test_custom_providers_crud_never_reuse_an_id(): void {
		$add = fn( string $name, string $url = 'https://gw.example.com/v1' ) => $this->rest(
			'POST',
			'/admin/providers/custom',
			array(
				'name'     => $name,
				'base_url' => $url,
			)
		);
		$one = $add( 'Gateway' );
		$this->assertSame( 201, $one->get_status() );
		$this->assertSame( 'custom-1', $one->get_data()['id'] );
		$this->assertSame( 'Gateway', $one->get_data()['connection']['name'] );
		$this->assertSame( 'custom-2', $add( 'Second' )->get_data()['id'] );

		$dup = $add( '  gateway ' );
		$this->assertSame( 400, $dup->get_status() );
		$this->assertSame( 'duplicate_name', $dup->get_data()['code'] );
		$this->assertSame( 400, $add( str_repeat( 'n', 61 ) )->get_status(), '60 characters at most' );
		$this->assertSame( 400, $add( '' )->get_status() );
		$this->assertSame( 400, $add( 'No URL', '' )->get_status() );

		$this->assertSame( 400, $this->rest( 'POST', '/admin/providers/custom-2', array( 'name' => 'GATEWAY' ) )->get_status(), 'a rename can\'t duplicate either' );
		$this->assertSame( 200, $this->rest( 'POST', '/admin/providers/custom-2', array( 'name' => 'Renamed' ) )->get_status() );

		$this->assertSame( 200, $this->rest( 'DELETE', '/admin/providers/custom-2' )->get_status() );
		$this->assertNotContains( 'custom-2', Providers::ids() );
		$this->assertSame( 'custom-3', $add( 'Third' )->get_data()['id'], 'a deleted id is never reused' );
		$this->assertSame( 404, $this->rest( 'DELETE', '/admin/providers/custom-2' )->get_status() );
		$this->assertSame( 404, $this->rest( 'DELETE', '/admin/providers/openrouter' )->get_status(), 'a preset is never deleted' );

		// In use by the chatbot: blocked.
		$this->settings(
			array(
				'provider'        => 'custom-1',
				'provider_models' => array( 'custom-1' => 'm1' ),
			)
		);
		$this->assertSame( 409, $this->rest( 'DELETE', '/admin/providers/custom-1' )->get_status() );
		$this->assertContains( 'custom-1', Providers::ids() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $add( 'Editor' )->get_status() );
		$this->assertSame( 403, $this->rest( 'DELETE', '/admin/providers/custom-3' )->get_status() );
	}

	/**
	 * Constants can't be undefined: a process of its own, so no other test sees them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_preset_key_constants_and_the_azure_host_pin(): void {
		if ( ! defined( 'P21_FLAREO_PERPLEXITY_KEY' ) ) {
			define( 'P21_FLAREO_PERPLEXITY_KEY', 'pplx-from-wp-config-5555' );
		}
		$this->assertSame( 'pplx-from-wp-config-5555', Providers::key( 'perplexity' ) );
		$status = Providers::status( 'perplexity' );
		$this->assertSame( 'constant', $status['source'] );
		$this->assertSame( '5555', $status['last4'] );
		$this->assertTrue( Providers::configured( 'perplexity' ) );
		$this->assertSame( '', Providers::key( 'xai' ), 'one preset\'s constant is not another\'s' );

		if ( ! defined( 'P21_FLAREO_AZURE_KEY' ) ) {
			define( 'P21_FLAREO_AZURE_KEY', 'azure-from-wp-config-6666' );
			define( 'P21_FLAREO_AZURE_HOST', 'pinned-res.openai.azure.com' );
		}
		Providers::save( 'azure', array( 'base_url' => 'https://other-res.openai.azure.com' ) );
		$this->assertSame( '', Providers::key( 'azure' ), 'D13: the wp-config key goes only to the pinned host' );
		Providers::save( 'azure', array( 'base_url' => 'https://pinned-res.openai.azure.com' ) );
		$this->assertSame( 'azure-from-wp-config-6666', Providers::key( 'azure' ) );
		$this->assertTrue( Providers::status( 'azure' )['host_pinned'] );
	}

	public function test_the_search_index_embeds_with_the_model_picked_for_a_preset(): void {
		$this->assertTrue( Providers::save( 'mistral', array( 'key' => 'mistral-key-0000' ) ) );
		foreach ( array(
			array( 'mistral' => str_repeat( 'm', 201 ) ),
			array( 'mistral' => array( 'x' ) ),
			array( 'mistral' => 'not a model!' ),
			array( 'compatible' => 'mistral-embed' ),
			array( 'nope' => 'mistral-embed' ),
			'mistral-embed',
		) as $bad ) {
			$this->assertWPError( Settings::update( array( 'embed_models' => $bad ) ), (string) wp_json_encode( $bad ) );
		}
		$this->assertIsArray( Settings::update( array( 'embed_models' => array( 'mistral' => str_repeat( 'm', 200 ) ) ) ), '200 characters are fine' );

		$this->settings(
			array(
				'sources'        => array( 'post' ),
				'embed_provider' => 'mistral',
				'embed_models'   => array( 'mistral' => 'mistral-embed' ),
			)
		);
		$this->assertSame( array( 'mistral' => 'mistral-embed' ), Settings::get( 'embed_models' ) );
		$this->assertSame( 'mistral', Providers::embed_provider() );
		self::factory()->post->create(
			array(
				'post_title'   => 'Opening hours',
				'post_content' => 'We open at nine and close at five on weekdays.',
				'post_status'  => 'publish',
			)
		);
		$this->answer_http(
			static function ( string $url, array $args ): array {
				$input = (array) json_decode( (string) $args['body'], true )['input'];
				$data  = array();
				foreach ( array_keys( $input ) as $i ) {
					$data[] = array(
						'index'     => $i,
						'embedding' => array_fill( 0, \P21\Flareo\AI\Embeddings::DIMS, 0.5 ),
					);
				}
				return self::json(
					200,
					array(
						'data'  => $data,
						'usage' => array( 'prompt_tokens' => 12 ),
					)
				);
			}
		);
		\P21\Flareo\Knowledge\Index::rebuild_now();
		while ( \P21\Flareo\Knowledge\Index::embed_step() > 0 ) {
			// Embed every chunk.
		}

		$calls = array_values( array_filter( $this->http, static fn( array $c ): bool => str_ends_with( $c['url'], '/embeddings' ) ) );
		$this->assertNotEmpty( $calls, 'the index embedded' );
		$this->assertSame( 'https://api.mistral.ai/v1/embeddings', $calls[0]['url'] );
		$this->assertSame( 'mistral-embed', json_decode( (string) $calls[0]['args']['body'], true )['model'] );
		$this->assertSame( 'Bearer mistral-key-0000', $calls[0]['args']['headers']['authorization'] );
		$this->assertSame( array(), \P21\Flareo\Knowledge\Chunks::unembedded( 'mistral-embed', \P21\Flareo\AI\Embeddings::DIMS, 10 ), 'every chunk has a mistral-embed vector' );

		// No model picked: no embedder, so keyword search only (nothing is sent).
		$this->settings( array( 'embed_models' => array( 'mistral' => '' ) ) );
		$this->assertNull( \P21\Flareo\AI\Embeddings::current() );
	}

	public function test_a_choice_saved_by_1_0_1_after_a_rollback_wins(): void {
		$this->an_openrouter_site();
		Settings::maybe_migrate();
		Settings::flush();
		$this->assertSame( 'openrouter', Settings::get( 'provider' ) );

		// 1.0.1 keeps unknown keys (sanitize() merges the stored array) and saves its own field.
		$raw             = get_option( Settings::OPTION );
		$raw['provider'] = 'openai';
		update_option( Settings::OPTION, $raw );
		Settings::flush();
		$this->assertSame( 'openai', Settings::get( 'provider' ), 'the owner\'s choice made on 1.0.1' );

		// Back to compatible on 1.0.1: the migrated provider.
		$raw['provider']     = 'compatible';
		$raw['v10_provider'] = 'mock';
		update_option( Settings::OPTION, $raw );
		Settings::flush();
		$this->assertSame( 'openrouter', Settings::get( 'provider' ) );

		// A 1.1 save records what the 1.0 field holds again.
		$this->settings( array( 'provider' => 'mock' ) );
		$this->assertSame( 'mock', Settings::get( 'provider' ) );
		$this->assertSame( 'mock', get_option( Settings::OPTION )['v10_provider'] );
	}

	public function test_settings_without_the_1_1_choices_are_pointed_again(): void {
		$this->an_openrouter_site();
		Settings::maybe_migrate();
		$raw = get_option( Settings::OPTION );
		unset( $raw['choice_rev'], $raw['chat_provider'], $raw['chat_embed_provider'], $raw['provider_models'], $raw['embed_models'], $raw['v10_provider'], $raw['v10_embed_provider'] );
		update_option( Settings::OPTION, $raw );
		Settings::flush();
		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );

		Settings::maybe_migrate();
		Settings::flush();
		$this->assertSame( 'openrouter', Settings::get( 'provider' ) );
		$this->assertSame( 'openai/gpt-5-mini', Settings::model( 'openrouter' ) );
	}

	public function test_review_guards_embeddings_names_and_addresses(): void {
		$this->assertFalse( Providers::can( 'azure' )['embed'], 'Azure embeddings need another request shape: off in 1.1' );
		$this->assertWPError( Settings::update( array( 'embed_models' => array( 'xai' => 'grok-embed' ) ) ), 'xAI has no embeddings API' );
		$this->assertIsArray( Settings::update( array( 'embed_models' => array( 'xai' => '' ) ) ), 'clearing is always fine' );

		foreach ( array( 'OpenAI', 'openrouter', 'Mistral' ) as $name ) {
			$this->assertSame( 'duplicate_name', Providers::add_custom( $name, 'https://gw.example.com/v1' )->get_error_code(), $name );
		}
		$meta = Providers::add_custom( 'Meta', 'https://169.254.169.254/v1' );
		$this->assertSame( 'base_url', $meta->get_error_data()['field'], 'the field the screen highlights' );
		$plain = Providers::add_custom( 'Plain', 'http://example.com/v1' );
		$this->assertSame( 'base_url', $plain->get_error_data()['field'] );
		$this->assertSame( 'custom-1', Providers::add_custom( 'LAN box', 'https://192.168.1.50/v1' ), 'a self-hosted model on the LAN is fine' );

		$this->settings(
			array(
				'provider_models' => array( 'custom-1' => 'm1' ),
				'embed_models'    => array( 'custom-1' => 'e1' ),
			)
		);
		$this->assertTrue( Providers::delete_custom( 'custom-1', true )['removed'] );
		Settings::flush();
		$this->assertArrayNotHasKey( 'custom-1', (array) Settings::get( 'provider_models' ) );
		$this->assertArrayNotHasKey( 'custom-1', (array) Settings::get( 'embed_models' ) );
	}
}
