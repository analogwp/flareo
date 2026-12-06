<?php
/**
 * The provider store (D8): every API key and connection detail in one place; features only point at it.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\AI;

use P21\Flareo\Config;
use P21\Flareo\Connectors;
use P21\Flareo\Features;
use P21\Flareo\Hooks;
use P21\Flareo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One item per provider type in 1.1 (the item ID is the type, so the wp-config constants, Connectors and the
 * D13 host pin map 1:1). Each feature keeps its own provider and model choice in its settings:
 * the chatbot's are `provider`, `{provider}_model`, `compatible.model` and `embed_provider` in
 * p21_flareo_settings, as in 1.0.
 */
final class Providers {

	/** The store: `{ rev, items: { id: { key_enc, key_last4, [preset, base_url, api_version, deployment] } } }`. */
	public const OPTION = 'p21_flareo_providers';

	/** The store's shape version. */
	public const REV = 1;

	/** The provider types with a key. */
	public const TYPES = array( 'anthropic', 'openai', 'google', 'compatible' );

	/** The compatible item's connection fields (the model stays the feature's). */
	public const CONNECTION = array( 'preset', 'base_url', 'api_version', 'deployment', 'test_model' );

	/** D27: each provider's last connection test, {id: {at, ok, code, fp}} (not autoloaded). */
	public const TESTS_OPTION = 'p21_flareo_provider_tests'; // test_model: what Test sends while no feature uses it (D8).

	/** The features that use a provider, in the order "Used by" lists them. */
	public const FEATURES = array( 'chatbot', 'assistant' );

	/**
	 * Request memo of the store.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $memo = null;

	/**
	 * The store, or null before the 1.0 → 1.1 migration (Settings rev 2) wrote it.
	 *
	 * @return array{rev: int, items: array<string, array<string, string>>}|null
	 */
	public static function store(): ?array {
		if ( null === self::$memo ) {
			$stored = get_option( self::OPTION, null );
			if ( ! is_array( $stored ) || ! is_array( $stored['items'] ?? null ) ) {
				return null;
			}
			self::$memo = $stored;
		}
		return self::$memo;
	}

	/**
	 * Forget the request memo (Settings::flush() calls it too).
	 */
	public static function flush_store(): void {
		self::$memo = null;
	}

	/**
	 * One item, with every field present ('' when unset).
	 *
	 * @param string $id Provider type.
	 * @return array<string, string>
	 */
	public static function item( string $id ): array {
		$empty = array(
			'key_enc'   => '',
			'key_last4' => '',
		);
		if ( 'compatible' === $id ) {
			$empty += array_fill_keys( self::CONNECTION, '' );
		}
		$stored = (array) ( self::store()['items'][ $id ] ?? array() );
		return array_map( 'strval', array_intersect_key( $stored, $empty ) + $empty );
	}

	/**
	 * Write items (only the fields an item has). Not autoloaded: features read it only when they call out.
	 *
	 * @param array<string, array<string, string>> $items Items by id, partial.
	 */
	public static function write( array $items ): void {
		$store = self::store() ?? array(
			'rev'   => self::REV,
			'items' => array(),
		);
		foreach ( $items as $id => $fields ) {
			if ( ! in_array( $id, self::TYPES, true ) ) {
				continue;
			}
			$store['items'][ $id ] = array_intersect_key( array_map( 'strval', $fields ), self::item( $id ) ) + self::item( $id );
		}
		update_option( self::OPTION, $store, false );
		Settings::flush();
	}

	/* -------------------------------------------------------------- migration */

	/**
	 * 1.0.x → 1.1 (Settings migration 2): copy each stored key's ciphertext as is (same key derivation, same
	 * bytes: a migration bug can't lose a key) and the compatible connection into the store. The old
	 * fields stay in p21_flareo_settings for 1.1.x, so a rollback to 1.0.1 still finds its keys; 1.2 deletes
	 * them. add_option(): when two requests race, the first write wins and both wrote the same bytes.
	 *
	 * @param array<string, mixed> $settings The stored p21_flareo_settings.
	 */
	public static function migrate( array $settings ): void {
		if ( null !== self::store() ) {
			return;
		}
		$items = array();
		foreach ( self::TYPES as $id ) {
			$items[ $id ] = array(
				'key_enc'   => (string) ( $settings[ $id . '_key_enc' ] ?? '' ),
				'key_last4' => (string) ( $settings[ $id . '_key_last4' ] ?? '' ),
			);
		}
		$profile = (array) ( $settings['compatible'] ?? array() );
		foreach ( self::CONNECTION as $field ) {
			$items['compatible'][ $field ] = (string) ( $profile[ $field ] ?? '' );
		}
		add_option(
			self::OPTION,
			array(
				'rev'   => self::REV,
				'items' => $items,
			),
			'',
			false
		);
		self::flush_store();
	}

	/* -------------------------------------------------------------------- keys */

	/**
	 * A provider key from wp-config, or ''. The compatible key (D13, audit M1) goes only to the host named
	 * by P21_FLAREO_COMPATIBLE_HOST when that is defined; without it the key is used and the admin is
	 * warned with the host it goes to (status()).
	 *
	 * @param string $id Provider type.
	 */
	public static function key_constant( string $id ): string {
		$constant = Settings::KEY_CONSTANTS[ $id ] ?? '';
		if ( '' === $constant ) {
			return '';
		}
		if ( 'compatible' === $id && ! Settings::constant_key_applies( Settings::compatible_host(), Config::has( 'COMPATIBLE_HOST' ) ? Config::string( 'COMPATIBLE_HOST' ) : null ) ) {
			return '';
		}
		return Config::string( $constant );
	}

	/**
	 * The API key of a provider: the constant, else the stored encrypted key, else WordPress Connectors,
	 * then the `p21_flareo_api_key` filter (a test runner or a secrets manager hands a key in at runtime).
	 *
	 * @param string $id Provider type.
	 */
	public static function key( string $id ): string {
		$key = self::key_constant( $id );
		$enc = (string) Settings::get( $id . '_key_enc' );
		if ( '' === $key ) {
			$key = Settings::decrypt( $enc );
		}
		if ( '' === $key && '' === $enc ) {
			$key = Connectors::key( $id ); // W5: WordPress 7.x Connectors, read at request time, never stored here.
		}
		/**
		 * Filters the provider API key.
		 *
		 * @param string $key      Key, or ''.
		 * @param string $provider anthropic|openai|google|compatible.
		 */
		return (string) Hooks::filter( 'api_key', $key, $id );
	}

	/**
	 * What the admin screens may know about a key: set, where from, the last 4 characters.
	 *
	 * @param string $id Provider type.
	 * @return array{set: bool, source: string, last4: string, host?: string, host_pinned?: bool}
	 */
	public static function status( string $id ): array {
		$constant = self::key_constant( $id );
		if ( '' !== $constant ) {
			$status = array(
				'set'    => true,
				'source' => 'constant',
				'last4'  => substr( $constant, -4 ),
			);
			if ( 'compatible' === $id ) {
				// D13: where the wp-config key goes; unpinned (no P21_FLAREO_COMPATIBLE_HOST) means a warning.
				$status['host']        = Settings::compatible_host();
				$status['host_pinned'] = Config::has( 'COMPATIBLE_HOST' );
			}
			return $status;
		}
		$enc = (string) Settings::get( $id . '_key_enc' );
		if ( '' !== $enc && '' === Settings::decrypt( $enc ) ) {
			// Stored but not readable (the site's keys changed): never treated as set (§10b).
			return array(
				'set'    => false,
				'source' => 'unreadable',
				'last4'  => (string) Settings::get( $id . '_key_last4' ),
			);
		}
		if ( '' === $enc ) {
			$shared = Connectors::key( $id );
			if ( '' !== $shared ) {
				return array(
					'set'    => true,
					'source' => 'connectors',
					'last4'  => substr( $shared, -4 ),
				);
			}
		}
		return array(
			'set'    => '' !== $enc,
			'source' => '' !== $enc ? 'settings' : 'none',
			'last4'  => '' !== $enc ? (string) Settings::get( $id . '_key_last4' ) : '',
		);
	}

	/**
	 * Whether a provider is set up on AI API Provider, without a model (the model is each feature's
	 * choice, D8 §2): what a ProviderPicker offers. For compatible: the address, Azure's deployment and
	 * API version, and a key unless the preset needs none. For the others the same as ready().
	 *
	 * @param string $id Provider id.
	 */
	public static function configured( string $id ): bool {
		if ( 'compatible' !== $id ) {
			return self::ready( $id );
		}
		$profile = (array) Settings::get( 'compatible' );
		if ( '' === (string) ( $profile['base_url'] ?? '' ) ) {
			return false;
		}
		if ( 'azure' === ( $profile['preset'] ?? '' ) && ( '' === (string) ( $profile['deployment'] ?? '' ) || '' === (string) ( $profile['api_version'] ?? '' ) ) ) {
			return false;
		}
		$preset = Registry::preset( (string) ( $profile['preset'] ?? '' ) );
		return ! ( ( $preset['needs_key'] ?? true ) && '' === self::key( 'compatible' ) );
	}

	/**
	 * Whether a provider can be called now (a key, and for compatible a complete connection with a model).
	 *
	 * @param string $id Provider ID.
	 */
	public static function ready( string $id ): bool {
		if ( 'mock' === $id ) {
			return Settings::provider_allowed( 'mock' );
		}
		if ( 'compatible' === $id ) {
			return Settings::compatible_ready();
		}
		return in_array( $id, self::TYPES, true ) && '' !== self::key( $id );
	}

	/* ---------------------------------------------------------------- features */

	/**
	 * A feature's provider and model.
	 *
	 * @param string $feature chatbot|assistant.
	 * @return array{provider: string, model: string}|\WP_Error `no_provider` when none is chosen or it has no key.
	 */
	public static function for_feature( string $feature ) {
		$choice = self::choice( $feature );
		if ( null === $choice || '' === $choice['provider'] || ! self::ready( $choice['provider'] ) ) {
			return new \WP_Error( 'no_provider', __( 'Choose a provider in AI API Provider.', 'flareo' ), array( 'status' => 409 ) );
		}
		return $choice;
	}

	/**
	 * What a feature chose (whether or not it's ready), or null for a feature with no choice yet.
	 *
	 * @param string $feature Feature.
	 * @return array{provider: string, model: string}|null
	 */
	public static function choice( string $feature ): ?array {
		if ( 'chatbot' === $feature ) {
			$provider = (string) Settings::get( 'provider' );
			return array(
				'provider' => $provider,
				'model'    => Settings::model( $provider ),
			);
		}
		return null; // The assistant's choice arrives with it (1.2).
	}

	/**
	 * "Used by" (D8 §7): the features that point at a provider item, from their own settings (no reverse
	 * index, so it can't drift). An off module's choice is listed too, marked `on: false`.
	 *
	 * @param string $id Provider type.
	 * @return list<array{feature: string, use: string, model: string, on: bool}>
	 */
	public static function used_by( string $id ): array {
		$out = array();
		foreach ( self::FEATURES as $feature ) {
			$choice = self::choice( $feature );
			if ( null === $choice ) {
				continue;
			}
			$on = Features::enabled( $feature );
			if ( $choice['provider'] === $id ) {
				$out[] = array(
					'feature' => $feature,
					'use'     => 'answers',
					'model'   => $choice['model'],
					'on'      => $on,
				);
			}
			if ( 'chatbot' === $feature && self::embed_provider() === $id ) {
				$out[] = array(
					'feature' => $feature,
					'use'     => 'search',
					'model'   => match ( $id ) {
						'openai' => Embeddings::OPENAI_MODEL,
						'google' => Embeddings::GOOGLE_MODEL,
						default  => (string) ( ( (array) Settings::get( 'compatible' ) )['embed_model'] ?? '' ),
					},
					'on'      => $on,
				);
			}
		}
		return $out;
	}

	/**
	 * The provider the chatbot's search index embeds with: the setting, else the chat provider ('' = none).
	 */
	public static function embed_provider(): string {
		$choice = (string) Settings::get( 'embed_provider' );
		$choice = '' === $choice ? (string) Settings::get( 'provider' ) : $choice;
		return in_array( $choice, array( 'openai', 'google', 'compatible' ), true ) ? $choice : '';
	}

	/**
	 * Remove a provider's stored key (ARCH, PLAN §18 #9). Blocked while a feature that is on uses it; when
	 * only turned-off features use it, allowed after a confirm, and their choices are cleared.
	 *
	 * @param string $id      Provider type.
	 * @param bool   $confirm The admin confirmed clearing turned-off features' choices.
	 * @return array{removed: bool, cleared: list<string>}|\WP_Error
	 */
	public static function remove_key( string $id, bool $confirm ) {
		if ( ! in_array( $id, self::TYPES, true ) ) {
			return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'flareo' ), array( 'status' => 404 ) );
		}
		if ( '' === self::item( $id )['key_enc'] ) {
			// Nothing stored (a keyless preset, or the key comes from wp-config or Connectors): nothing to remove.
			return array(
				'removed' => false,
				'cleared' => array(),
			);
		}
		$users = self::used_by( $id );
		$on    = array_values( array_filter( $users, static fn( array $u ): bool => $u['on'] ) );
		if ( $on ) {
			return new \WP_Error(
				'provider_in_use',
				__( 'A feature that is on uses this provider. Choose another provider there first.', 'flareo' ),
				array(
					'status'  => 409,
					'used_by' => $on,
				)
			);
		}
		if ( $users && ! $confirm ) {
			return new \WP_Error(
				'confirm_clear',
				__( 'Turned-off features use this provider. Their provider choice will be cleared.', 'flareo' ),
				array(
					'status'  => 409,
					'used_by' => $users,
				)
			);
		}
		$cleared = array();
		foreach ( $users as $use ) {
			if ( 'chatbot' === $use['feature'] ) {
				$change = 'search' === $use['use'] ? array( 'embed_provider' => 'none' ) : array( 'provider' => '' );
				self::clear_choice( $change );
				$cleared[] = $use['feature'] . ':' . $use['use'];
			}
		}
		self::write(
			array(
				$id => array(
					'key_enc'   => '',
					'key_last4' => '',
				),
			)
		);
		return array(
			'removed' => true,
			'cleared' => array_values( array_unique( $cleared ) ),
		);
	}

	/**
	 * Clear a feature's provider choice straight in its stored settings (Settings::sanitize() refuses an
	 * empty provider, which only this path may write).
	 *
	 * @param array<string, string> $change Fields.
	 */
	private static function clear_choice( array $change ): void {
		$stored = get_option( Settings::OPTION, array() );
		update_option( Settings::OPTION, array_merge( is_array( $stored ) ? $stored : array(), $change ), true );
		Settings::flush();
	}

	/**
	 * D27: remember a provider's connection test, with a fingerprint of what it ran with (the key and, for
	 * compatible, the address), so a later key or address change makes it "not tested" again by itself.
	 *
	 * @param string $id   Provider type.
	 * @param bool   $ok   Whether it connected.
	 * @param string $code The result code (ok, status_401, http_error…).
	 */
	public static function record_test( string $id, bool $ok, string $code ): void {
		$tests        = get_option( self::TESTS_OPTION, array() );
		$tests        = is_array( $tests ) ? $tests : array();
		$tests[ $id ] = array(
			'at'   => time(),
			'ok'   => $ok,
			'code' => sanitize_key( $code ),
			'fp'   => self::fingerprint( $id ),
		);
		update_option( self::TESTS_OPTION, array_intersect_key( $tests, array_flip( self::TYPES ) ), false );
	}

	/**
	 * D27: the last test of a provider as it is set up now, or null (never tested, or the key or address
	 * changed since).
	 *
	 * @param string $id Provider type.
	 * @return array{ok: bool, at: string, code: string}|null at: ISO 8601, UTC.
	 */
	public static function last_test( string $id ): ?array {
		$tests = get_option( self::TESTS_OPTION, array() );
		$test  = is_array( $tests ) && isset( $tests[ $id ] ) && is_array( $tests[ $id ] ) ? $tests[ $id ] : null;
		if ( null === $test || ! hash_equals( (string) ( $test['fp'] ?? '' ), self::fingerprint( $id ) ) ) {
			return null;
		}
		return array(
			'ok'   => (bool) $test['ok'],
			'at'   => gmdate( 'c', (int) $test['at'] ),
			'code' => (string) $test['code'],
		);
	}

	/**
	 * What a test depends on, hashed with the site's salt (never the key itself): the key in use and, for
	 * compatible, the connection (not test_model: a different test model is the same connection).
	 *
	 * @param string $id Provider type.
	 */
	private static function fingerprint( string $id ): string {
		$connection = 'compatible' === $id ? array_intersect_key( array_map( 'strval', (array) Settings::get( 'compatible' ) ), array_flip( array( 'preset', 'base_url', 'api_version', 'deployment' ) ) ) : array();
		ksort( $connection );
		return wp_hash( $id . "\n" . self::key( $id ) . "\n" . (string) wp_json_encode( $connection ), 'auth' );
	}
}
