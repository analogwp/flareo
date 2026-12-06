<?php
/**
 * D8: the provider store. The 1.0 → 1.1 migration, "Used by", the delete rules and its REST routes.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Providers;
use P21\Flareo\Features;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;
use P21\Flareo\Usage;

/**
 * Providers.
 */
final class Providers_Store_Test extends Integration_Test_Case {

	/** Fixture keys: never in any response. */
	private const KEYS = array(
		'anthropic'  => 'sk-ant-fixture-key-AAAA1111',
		'openai'     => 'sk-openai-fixture-key-BBBB2222',
		'compatible' => 'azure-fixture-key-CCCC3333',
	);

	/**
	 * A 1.0.1 site: the keys and the compatible profile in p21_flareo_settings, settings rev 1, no store.
	 *
	 * @return array<string, mixed> The stored 1.0 settings.
	 */
	private function a_1_0_site(): array {
		$settings = array(
			'provider'             => 'compatible',
			'anthropic_model'      => 'claude-haiku-5-5',
			'anthropic_key_enc'    => Settings::encrypt( self::KEYS['anthropic'] ),
			'anthropic_key_last4'  => '1111',
			'openai_key_enc'       => Settings::encrypt( self::KEYS['openai'] ),
			'openai_key_last4'     => '2222',
			'google_key_enc'       => base64_encode( random_bytes( 40 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A corrupt key.
			'google_key_last4'     => 'ZZZZ',
			'compatible_key_enc'   => Settings::encrypt( self::KEYS['compatible'] ),
			'compatible_key_last4' => '3333',
			'compatible'           => array(
				'preset'      => 'azure',
				'base_url'    => 'https://example-res.openai.azure.com',
				'model'       => '',
				'embed_model' => 'text-embedding-3-small',
				'api_version' => '2026-10-01',
				'deployment'  => 'chat-deploy',
			),
			'embed_provider'       => 'openai',
			'budget_month_usd'     => 25,
			'support_email'        => 'support@example.org',
		);
		update_option( Settings::OPTION, $settings );
		update_option( Settings::REV_OPTION, 1 );
		delete_option( Providers::OPTION );
		Settings::flush();
		return $settings;
	}

	/**
	 * The migration copies each ciphertext byte for byte, keeps the 1.0 fields, and changes no behaviour.
	 */
	public function test_migration_from_1_0(): void {
		$old    = $this->a_1_0_site();
		$before = array();
		foreach ( Providers::TYPES as $id ) {
			$before[ $id ] = array( Settings::api_key( $id ), Settings::key_status( $id ) );
		}
		$chat_before = array( Settings::get( 'provider' ), Settings::model( 'compatible' ), Settings::get( 'compatible' ), Settings::get( 'budget_month_usd' ) );

		Settings::maybe_migrate();

		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );
		$store = get_option( Providers::OPTION );
		$this->assertFalse( wp_load_alloptions()[ Providers::OPTION ] ?? false, 'Not autoloaded.' );
		foreach ( Providers::TYPES as $id ) {
			$this->assertSame( $old[ $id . '_key_enc' ], $store['items'][ $id ]['key_enc'], $id . ': byte-identical ciphertext' );
			$this->assertSame( $before[ $id ], array( Settings::api_key( $id ), Settings::key_status( $id ) ), $id . ': same key and status' );
		}
		$this->assertSame( 'unreadable', Settings::key_status( 'google' )['source'], 'A corrupt key stays unreadable, never set.' );
		$this->assertSame( 'https://example-res.openai.azure.com', $store['items']['compatible']['base_url'] );
		$this->assertSame( 'chat-deploy', $store['items']['compatible']['deployment'] );
		// D30: the slot became Azure, with the same key bytes and connection; the chatbot follows it.
		$this->assertSame( $old['compatible_key_enc'], $store['items']['azure']['key_enc'] );
		$this->assertSame( 'chat-deploy', $store['items']['azure']['deployment'] );
		$this->assertSame(
			array(
				'from' => 'compatible',
				'to'   => 'azure',
			),
			$store['migrated']
		);
		$this->assertSame( self::KEYS['compatible'], Providers::key( 'azure' ) );
		$chat_before[0]  = 'azure';
		$chat_before[2] += array( 'test_model' => '' ); // 1.1 adds the provider's test model, empty.
		$this->assertSame( $chat_before, array( Settings::get( 'provider' ), Settings::model( 'compatible' ), Settings::get( 'compatible' ), Settings::get( 'budget_month_usd' ) ) );
		$raw = get_option( Settings::OPTION );
		$this->assertSame( $old, array_intersect_key( $raw, $old ), 'every 1.0 field byte-identical' );

		// Rollback to 1.0.1: it reads p21_flareo_settings, which still has every 1.0 field.
		$raw = get_option( Settings::OPTION );
		foreach ( array( 'anthropic', 'openai', 'compatible' ) as $id ) {
			$this->assertSame( self::KEYS[ $id ], Settings::decrypt( (string) $raw[ $id . '_key_enc' ] ), $id . ': 1.0.1 still finds the key' );
		}

		// Idempotent: again, and a racing second request, change nothing.
		Settings::maybe_migrate();
		update_option( Settings::REV_OPTION, 1 );
		Settings::maybe_migrate();
		Providers::migrate( array( 'anthropic_key_enc' => 'other' ) );
		$this->assertSame( $store, get_option( Providers::OPTION ) );
	}

	/**
	 * A fresh 1.1 site gets an empty store; a site with no key at all migrates to empty items.
	 */
	public function test_migration_with_no_keys(): void {
		delete_option( Settings::OPTION );
		delete_option( Settings::REV_OPTION );
		delete_option( Providers::OPTION );
		Settings::flush();
		Settings::maybe_migrate();
		$store = get_option( Providers::OPTION );
		$this->assertSame( Providers::REV, $store['rev'] );
		foreach ( Providers::TYPES as $id ) {
			$this->assertSame( '', $store['items'][ $id ]['key_enc'] );
			$this->assertSame( 'none', Settings::key_status( $id )['source'] );
		}
	}

	/**
	 * After the migration, saving goes to the store; p21_flareo_settings keeps its 1.0 copy untouched, and a
	 * new compatible host still drops the stored key (D13).
	 */
	public function test_saving_after_the_migration(): void {
		$old = $this->a_1_0_site();
		Settings::maybe_migrate();
		$this->assertNotWPError( Settings::update( array( 'anthropic_key' => 'sk-ant-new-key-value-9999' ) ) );
		$this->assertSame( 'sk-ant-new-key-value-9999', Settings::api_key( 'anthropic' ) );
		$this->assertSame( '9999', Providers::item( 'anthropic' )['key_last4'] );
		$this->assertSame( $old['anthropic_key_enc'], get_option( Settings::OPTION )['anthropic_key_enc'], 'The 1.0 copy is not touched.' );

		// D30: the 1.0 slot is frozen (a rollback reads it); its successor saves on AI API Provider.
		$frozen = Providers::item( 'compatible' );
		$this->assertNotWPError( Settings::update( array( 'compatible' => array( 'base_url' => 'https://other-host.example.com' ) ) ) );
		$this->assertSame( $frozen, Providers::item( 'compatible' ) );
		$this->assertNotWPError( Providers::save( 'azure', array( 'base_url' => 'https://other-host.example.com' ) ) );
		$this->assertSame( '', Providers::item( 'azure' )['key_enc'], 'D13: a new host never gets the stored key.' );
		$this->assertSame( 'https://other-host.example.com', Providers::item( 'azure' )['base_url'] );
		$this->assertSame( $frozen, Providers::item( 'compatible' ) );
		$this->assertSame( 'https://example-res.openai.azure.com', get_option( Settings::OPTION )['compatible']['base_url'], 'The 1.0 copy is not touched.' );
		$this->assertSame( 'text-embedding-3-small', Settings::get( 'compatible' )['embed_model'], 'The 1.0 view is unchanged.' );
	}

	/**
	 * "Used by": answers and search, with the chatbot's on state.
	 */
	public function test_used_by(): void {
		$this->settings(
			array(
				'provider'       => 'anthropic',
				'anthropic_key'  => self::KEYS['anthropic'],
				'openai_key'     => self::KEYS['openai'],
				'embed_provider' => 'openai',
			)
		);
		$this->assertSame(
			array(
				array(
					'feature' => 'chatbot',
					'use'     => 'answers',
					'model'   => Settings::model( 'anthropic' ),
					'on'      => true,
				),
			),
			Providers::used_by( 'anthropic' )
		);
		$this->assertSame( 'search', Providers::used_by( 'openai' )[0]['use'] );
		$this->assertSame( \P21\Flareo\AI\Embeddings::OPENAI_MODEL, Providers::used_by( 'openai' )[0]['model'] );
		$this->assertSame( array(), Providers::used_by( 'google' ) );
		update_option( Features::OPTION, array( 'chatbot' => false ) );
		$this->assertFalse( Providers::used_by( 'anthropic' )[0]['on'] );
		delete_option( Features::OPTION );
	}

	/**
	 * A feature's provider and model, or no_provider.
	 */
	public function test_for_feature(): void {
		$this->settings( array( 'provider' => 'anthropic' ) );
		$this->assertSame( 'no_provider', Providers::for_feature( 'chatbot' )->get_error_code() );
		$this->settings( array( 'anthropic_key' => self::KEYS['anthropic'] ) );
		$this->assertSame(
			array(
				'provider' => 'anthropic',
				'model'    => Settings::model( 'anthropic' ),
			),
			Providers::for_feature( 'chatbot' )
		);
		$this->assertSame( 'no_provider', Providers::for_feature( 'assistant' )->get_error_code() );
	}

	/**
	 * Removing a key (PLAN §18 #9): blocked for an on feature, confirm-and-clear for an off one; replacing
	 * is always allowed. Through REST; no response ever carries a key.
	 */
	public function test_remove_and_replace_rules(): void {
		$this->settings(
			array(
				'provider'      => 'anthropic',
				'anthropic_key' => self::KEYS['anthropic'],
			)
		);
		$responses = array();

		$blocked     = $this->rest( 'DELETE', '/admin/providers/anthropic/key' );
		$responses[] = $blocked;
		$this->assertSame( 409, $blocked->get_status() );
		$this->assertSame( 'provider_in_use', $blocked->get_data()['code'] );
		$this->assertSame( 'chatbot', $blocked->get_data()['data']['used_by'][0]['feature'] );
		$emptied     = $this->rest( 'POST', '/admin/providers/anthropic', array( 'key' => '' ) );
		$responses[] = $emptied;
		$this->assertSame( 409, $emptied->get_status(), 'Emptying is removing.' );
		$this->assertSame( self::KEYS['anthropic'], Settings::api_key( 'anthropic' ) );

		$replaced    = $this->rest( 'POST', '/admin/providers/anthropic', array( 'key' => 'sk-ant-replaced-key-DDDD4444' ) );
		$responses[] = $replaced;
		$this->assertSame( 200, $replaced->get_status(), 'Replacing is always allowed.' );
		$this->assertSame( '4444', $replaced->get_data()['key']['last4'] );

		update_option( Features::OPTION, array( 'chatbot' => false ) );
		$ask         = $this->rest( 'DELETE', '/admin/providers/anthropic/key' );
		$responses[] = $ask;
		$this->assertSame( 409, $ask->get_status() );
		$this->assertSame( 'confirm_clear', $ask->get_data()['code'] );
		$done        = $this->rest( 'DELETE', '/admin/providers/anthropic/key?confirm=1' );
		$responses[] = $done;
		$this->assertSame( 200, $done->get_status() );
		$this->assertSame( array( 'chatbot:answers' ), $done->get_data()['cleared'] );
		$this->assertSame( '', Settings::api_key( 'anthropic' ) );
		$this->assertSame( '', (string) Settings::get( 'provider' ), 'The off feature\'s choice is cleared.' );
		delete_option( Features::OPTION );

		$this->settings( array( 'openai_key' => self::KEYS['openai'] ) );
		$unused      = $this->rest( 'DELETE', '/admin/providers/openai/key' );
		$responses[] = $unused;
		$this->assertSame( 200, $unused->get_status(), 'Used by nothing: removed without a question.' );
		$this->assertTrue( $unused->get_data()['removed'] );

		$responses[] = $this->rest( 'GET', '/admin/providers' );
		foreach ( $responses as $response ) {
			$json = (string) wp_json_encode( $response->get_data() );
			foreach ( self::KEYS as $key ) {
				$this->assertStringNotContainsString( $key, $json );
			}
			$this->assertStringNotContainsString( 'sk-ant-replaced', $json );
			$this->assertStringNotContainsString( 'key_enc', $json );
		}
	}

	/**
	 * The list carries "Used by" and "ready"; the save route types its input (WAD's review); the routes are
	 * manage_options only.
	 */
	public function test_rest_list_input_and_capability(): void {
		$this->settings( array( 'provider' => 'mock' ) );
		$list = array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], null, 'id' );
		$this->assertArrayHasKey( 'used_by', $list['openai'] );
		$this->assertFalse( $list['openai']['ready'] );
		$this->assertFalse( $list['azure']['ready'], 'No base URL: not ready, whatever the key.' );
		$this->assertArrayNotHasKey( 'compatible', $list );

		$array = $this->rest( 'POST', '/admin/providers/openai', array( 'key' => array( 'x' ) ) );
		$this->assertSame( 400, $array->get_status(), 'An array is not a key.' );
		$this->assertSame( '', Settings::api_key( 'openai' ) );

		$request = new \WP_REST_Request( 'POST', '/p21-flareo/v1/admin/providers/openai' );
		$request->set_body_params( array( 'key' => self::KEYS['openai'] ) );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status(), 'Form-encoded works too.' );
		$this->assertSame( self::KEYS['openai'], Settings::api_key( 'openai' ) );
		$this->assertTrue( array_column( $this->rest( 'GET', '/admin/providers' )->get_data()['providers'], 'ready', 'id' )['openai'] );

		$none = $this->rest( 'DELETE', '/admin/providers/google/key' );
		$this->assertSame( 200, $none->get_status() );
		$this->assertFalse( $none->get_data()['removed'], 'Nothing stored: nothing removed, no question.' );

		// A key the site can't decrypt any more (its salts changed) can still be removed.
		Providers::write(
			array(
				'google' => array(
					'key_enc'   => base64_encode( random_bytes( 40 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'key_last4' => 'ZZZZ',
				),
			)
		);
		$this->assertSame( 'unreadable', Settings::key_status( 'google' )['source'] );
		$this->assertTrue( $this->rest( 'DELETE', '/admin/providers/google/key' )->get_data()['removed'] );
		$this->assertSame( 'none', Settings::key_status( 'google' )['source'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'POST', '/admin/providers/openai', array( 'key' => self::KEYS['openai'] ) )->get_status() );
		$this->assertSame( 403, $this->rest( 'DELETE', '/admin/providers/openai/key' )->get_status() );
	}

	/**
	 * Usage records which feature spent it (the rollup's surface column).
	 */
	public function test_usage_feature(): void {
		global $wpdb;
		Usage::record( array( 'input' => 10 ), 0.001, 'claude-haiku-5-5', false, 'assistant' );
		$surface = $wpdb->get_var( $wpdb->prepare( 'SELECT surface FROM ' . \P21\Flareo\Schema::usage() . ' WHERE model = %s ORDER BY day DESC LIMIT 1', 'claude-haiku-5-5' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- A table name.
		$this->assertSame( 'assistant', $surface );
	}

	/**
	 * Uninstall removes the store, and strips its keys even when the data is kept.
	 */
	public function test_uninstall_knows_the_store(): void {
		$uninstall = (string) file_get_contents( P21_FLAREO_DIR . '/uninstall.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( "'p21_flareo_providers'", $uninstall );
		$this->assertLessThan( strpos( $uninstall, "empty( \$p21_flareo_settings['delete_on_uninstall'] )" ), strpos( $uninstall, "unset( \$p21_flareo_providers['items']" ), 'Keys go before the keep-data return.' );
	}
}
