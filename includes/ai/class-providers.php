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
 * D30: one item per provider. The natives (anthropic, openai, google) have their own drivers; every
 * OpenAI-compatible service is a provider of its own (openrouter, mistral, xai, perplexity, azure, ollama,
 * lmstudio, and any number of `custom-<n>`), sharing the OpenAI-compatible driver. Each feature keeps its own
 * provider and model choice in its settings (the chatbot's: Settings `provider`, `{native}_model`,
 * `provider_models`, `embed_provider`, `embed_models`).
 *
 * The 1.0 slot `compatible` (one service for the whole site) is kept untouched in the store and in
 * p21_flareo_settings after the D30 migration, so a rollback to 1.0.1 still works; 1.2 deletes it.
 */
final class Providers {

	/**
	 * The store: `{ rev, items: { id: { key_enc, key_last4, [base_url, api_version, deployment, test_model,
	 * name] } }, custom: [ids], next_custom, migrated: { from, to } }`.
	 */
	public const OPTION = 'p21_flareo_providers';

	/** The store's shape version: 1 (D8), 2 (D30: a provider per OpenAI-compatible service). */
	public const REV = 2;

	/** The 1.0 key slots kept in Settings (natives, and the frozen `compatible`). */
	public const TYPES = array( 'anthropic', 'openai', 'google', 'compatible' );

	/** The providers with their own driver. */
	public const NATIVE = array( 'anthropic', 'openai', 'google' );

	/** D30: OpenAI-compatible services that are providers of their own (models.json presets, without custom). */
	public const PRESETS = array( 'openrouter', 'mistral', 'xai', 'perplexity', 'azure', 'ollama', 'lmstudio' );

	/** D30: the 1.0 slot that held the site's one OpenAI-compatible service; frozen for rollback. */
	public const LEGACY = 'compatible';

	/** D30: an OpenAI-compatible provider's own fields (besides its key). */
	public const FIELDS = array( 'base_url', 'api_version', 'deployment', 'test_model', 'name' );

	/** D30: wp-config constants for the presets with a key (P21_FLAREO_OPENROUTER_KEY …). */
	public const KEY_CONSTANTS = array(
		'openrouter' => 'OPENROUTER_KEY',
		'mistral'    => 'MISTRAL_KEY',
		'xai'        => 'XAI_KEY',
		'perplexity' => 'PERPLEXITY_KEY',
		'azure'      => 'AZURE_KEY',
	);

	/** D30: the longest name of a custom provider. */
	public const NAME_MAX = 60;

	/** The compatible item's connection fields (the model stays the feature's). */
	public const CONNECTION = array( 'preset', 'base_url', 'api_version', 'deployment', 'test_model' ); // test_model: what Test sends while no feature uses it (D8).

	/** D27: each provider's last connection test, {id: {at, ok, code, fp}} (not autoloaded). */
	public const TESTS_OPTION = 'p21_flareo_provider_tests';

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
		if ( self::LEGACY === $id ) {
			$empty += array_fill_keys( self::CONNECTION, '' );
		} elseif ( self::is_compat( $id ) ) {
			$empty += array_fill_keys( self::FIELDS, '' );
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
			$id = (string) $id;
			if ( self::LEGACY === $id && (int) ( $store['rev'] ?? 1 ) >= 2 ) {
				continue; // D30: frozen for rollback.
			}
			if ( ! in_array( $id, self::TYPES, true ) && ! self::exists( $id ) ) {
				continue;
			}
			$store['items'][ $id ] = array_intersect_key( array_map( 'strval', $fields ), self::item( $id ) ) + self::item( $id );
		}
		self::put( $store );
	}

	/**
	 * Save the whole store (not autoloaded: features read it only when they call out).
	 *
	 * @param array<string, mixed> $store Store.
	 */
	private static function put( array $store ): void {
		update_option( self::OPTION, $store, false );
		Settings::flush();
	}

	/* ------------------------------------------------------------- D30 ids */

	/**
	 * Every provider id a feature may pick, in the order the screens list them: the natives, the presets,
	 * then the custom ones in the order they were added.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_merge( self::NATIVE, self::PRESETS, self::custom_ids() );
	}

	/**
	 * The custom providers, in the order they were added.
	 *
	 * @return list<string>
	 */
	public static function custom_ids(): array {
		$ids = (array) ( self::store()['custom'] ?? array() );
		return array_values( array_filter( array_map( 'strval', $ids ), static fn( string $id ): bool => 1 === preg_match( '/^custom-[1-9]\d{0,5}$/', $id ) ) );
	}

	/**
	 * Whether an id is a provider of this site.
	 *
	 * @param string $id Id.
	 */
	public static function exists( string $id ): bool {
		return in_array( $id, self::ids(), true );
	}

	/**
	 * Whether a provider runs on the OpenAI-compatible driver (a preset or a custom one).
	 *
	 * @param string $id Id.
	 */
	public static function is_compat( string $id ): bool {
		return in_array( $id, self::PRESETS, true ) || in_array( $id, self::custom_ids(), true );
	}

	/**
	 * The models.json preset a provider follows ('custom' for a custom one), or ''.
	 *
	 * @param string $id Id.
	 */
	public static function preset_of( string $id ): string {
		if ( in_array( $id, self::PRESETS, true ) ) {
			return $id;
		}
		return in_array( $id, self::custom_ids(), true ) ? 'custom' : '';
	}

	/**
	 * The kind of provider: native, preset or custom.
	 *
	 * @param string $id Id.
	 */
	public static function kind( string $id ): string {
		return in_array( $id, self::NATIVE, true ) ? 'native' : ( 'custom' === self::preset_of( $id ) ? 'custom' : 'preset' );
	}

	/**
	 * Whether the owner may change the base URL: Azure (its resource), local servers (their port) and custom.
	 *
	 * @param string $id Id.
	 */
	public static function base_url_editable( string $id ): bool {
		return in_array( self::preset_of( $id ), array( 'azure', 'ollama', 'lmstudio', 'custom' ), true );
	}

	/**
	 * A provider's name: the registry's, the preset's, or the owner's for a custom one.
	 *
	 * @param string $id Id.
	 */
	public static function label( string $id ): string {
		if ( in_array( $id, self::NATIVE, true ) ) {
			return Registry::provider( $id )['label'];
		}
		if ( 'custom' === self::preset_of( $id ) ) {
			$name = self::item( $id )['name'];
			return '' !== $name ? $name : $id;
		}
		return (string) ( Registry::preset( $id )['label'] ?? $id );
	}

	/**
	 * What a provider can do: the natives from models.json; an OpenAI-compatible one streams, and embeds
	 * unless its service has no embeddings API (models.json `embed`).
	 *
	 * @param string $id Id.
	 * @return array{stream: bool, embed: bool}
	 */
	public static function can( string $id ): array {
		if ( in_array( $id, self::NATIVE, true ) ) {
			return Registry::provider( $id )['can'];
		}
		return array(
			'stream' => true,
			'embed'  => (bool) ( Registry::preset( self::preset_of( $id ) )['embed'] ?? true ),
		);
	}

	/**
	 * Whether a provider needs a key (Ollama, LM Studio and custom servers may run without one).
	 *
	 * @param string $id Id.
	 */
	public static function needs_key( string $id ): bool {
		if ( in_array( $id, self::NATIVE, true ) ) {
			return true;
		}
		return (bool) ( Registry::preset( self::preset_of( $id ) )['needs_key'] ?? true );
	}

	/**
	 * An OpenAI-compatible provider's connection as the driver takes it: the preset, its base URL (the
	 * preset's fixed one, or the saved one), Azure's fields, the test model and the name.
	 *
	 * @param string $id Id.
	 * @return array<string, string>
	 */
	public static function profile( string $id ): array {
		$item   = self::item( $id );
		$preset = self::preset_of( $id );
		$fixed  = (string) ( Registry::preset( $preset )['base_url'] ?? '' );
		$base   = self::base_url_editable( $id ) ? ( '' !== $item['base_url'] ? $item['base_url'] : $fixed ) : $fixed;
		return array(
			'preset'      => $preset,
			'base_url'    => $base,
			'api_version' => $item['api_version'],
			'deployment'  => $item['deployment'],
			'test_model'  => $item['test_model'],
			'name'        => $item['name'],
		);
	}

	/**
	 * The host a provider's key goes to (lowercase, '' for none).
	 *
	 * @param string $id Id.
	 */
	public static function host( string $id ): string {
		if ( self::LEGACY === $id ) {
			return Settings::compatible_host();
		}
		return self::is_compat( $id ) ? Settings::host( self::profile( $id )['base_url'] ) : '';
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
		// The D8 shape (rev 1); migrate_d30() then splits the compatible slot (rev 2).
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
				'rev'   => 1,
				'items' => $items,
			),
			'',
			false
		);
		self::flush_store();
	}

	/**
	 * D30 (Settings migration 3), once: the 1.0/D8 `compatible` slot becomes the provider of its service
	 * (its preset id, or custom-1), with its key (same bytes), connection, fetched models and last test; the
	 * chatbot's choices that pointed at it now point at the new id. Nothing of the old slot changes, in the
	 * store or in p21_flareo_settings (a rollback to 1.0.1 reads it). Idempotent: rev 2 stops a second run.
	 *
	 * @return string The new id ('' when the site had no OpenAI-compatible service).
	 */
	public static function migrate_d30(): string {
		$store = self::store();
		if ( null === $store || (int) ( $store['rev'] ?? 1 ) >= 2 ) {
			return (string) ( $store['migrated']['to'] ?? '' );
		}
		$legacy = (array) ( $store['items'][ self::LEGACY ] ?? array() );
		$preset = (string) ( $legacy['preset'] ?? '' );
		$base   = (string) ( $legacy['base_url'] ?? '' );
		$target = in_array( $preset, self::PRESETS, true ) ? $preset : ( ( 'custom' === $preset || '' !== $base ) ? 'custom-1' : '' );

		$store['rev']         = 2;
		$store['custom']      = 'custom-1' === $target ? array( 'custom-1' ) : array();
		$store['next_custom'] = 'custom-1' === $target ? 2 : 1;
		$store['migrated']    = array(
			'from' => self::LEGACY,
			'to'   => $target,
		);
		$test                 = '' !== $target ? self::legacy_test() : null; // Read before anything changes.
		if ( '' !== $target ) {
			$store['items'][ $target ] = array(
				'key_enc'     => (string) ( $legacy['key_enc'] ?? '' ),
				'key_last4'   => (string) ( $legacy['key_last4'] ?? '' ),
				'base_url'    => $base,
				'api_version' => (string) ( $legacy['api_version'] ?? '' ),
				'deployment'  => (string) ( $legacy['deployment'] ?? '' ),
				'test_model'  => (string) ( $legacy['test_model'] ?? '' ),
				'name'        => 'custom-1' === $target ? self::name_from_url( $base ) : '',
			);
		}
		self::put( $store );

		if ( '' !== $target ) {
			$live = Registry::live( self::LEGACY );
			if ( $live && ! Registry::live( $target ) ) {
				Registry::store_live( $target, $live );
			}
			if ( null !== $test ) {
				self::record_test( $target, $test['ok'], $test['code'], $test['at'] );
			}
		}
		Settings::migrate_d30_choices( $target, '' !== $target && self::can( $target )['embed'] );
		return $target;
	}

	/**
	 * A custom provider's first name: its address's host ("api.example.com"), or "Custom".
	 *
	 * @param string $url Base URL.
	 */
	private static function name_from_url( string $url ): string {
		$host = Settings::host( $url );
		return '' !== $host ? mb_substr( $host, 0, self::NAME_MAX ) : __( 'Custom', 'flareo' );
	}

	/**
	 * The legacy slot's last test while it is still valid, or null.
	 *
	 * @return array{ok: bool, at: int, code: string}|null
	 */
	private static function legacy_test(): ?array {
		$tests = get_option( self::TESTS_OPTION, array() );
		$test  = is_array( $tests ) && is_array( $tests[ self::LEGACY ] ?? null ) ? $tests[ self::LEGACY ] : null;
		if ( null === $test || ! hash_equals( (string) ( $test['fp'] ?? '' ), self::fingerprint( self::LEGACY ) ) ) {
			return null;
		}
		return array(
			'ok'   => (bool) $test['ok'],
			'at'   => (int) $test['at'],
			'code' => (string) $test['code'],
		);
	}

	/* ------------------------------------------------- D30 custom providers */

	/**
	 * Add a custom (OpenAI-compatible) provider. Its id is never reused, even after a delete.
	 *
	 * @param string $name     The owner's name for it (unique, case-insensitive).
	 * @param string $base_url Its base URL.
	 * @param string $key      Its key, or ''.
	 * @return string|\WP_Error The new id.
	 */
	public static function add_custom( string $name, string $base_url, string $key = '' ) {
		$name = self::clean_name( $name, '' );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$url = Settings::clean_compatible( array( 'base_url' => $base_url ), array(), true );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		if ( '' === $url['base_url'] ) {
			return new \WP_Error(
				'invalid_setting',
				__( 'Enter the service\'s base URL.', 'flareo' ),
				array(
					'status' => 400,
					'field'  => 'base_url',
				)
			);
		}
		$enc = self::encrypt_key( $key );
		if ( is_wp_error( $enc ) ) {
			return $enc;
		}
		$store                 = self::store() ?? array(
			'rev'   => self::REV,
			'items' => array(),
		);
		$n                     = max( 1, (int) ( $store['next_custom'] ?? 1 ) );
		$id                    = 'custom-' . $n;
		$store['next_custom']  = $n + 1;
		$store['custom']       = array_merge( self::custom_ids(), array( $id ) );
		$store['items'][ $id ] = array(
			'key_enc'     => $enc[0],
			'key_last4'   => $enc[1],
			'base_url'    => $url['base_url'],
			'api_version' => '',
			'deployment'  => '',
			'test_model'  => '',
			'name'        => $name,
		);
		self::put( $store );
		return $id;
	}

	/**
	 * Delete a custom provider: blocked while a feature that is on uses it; turned-off features' choices
	 * are cleared after a confirm (remove_key()'s rules).
	 *
	 * @param string $id      custom-<n>.
	 * @param bool   $confirm The admin confirmed clearing turned-off features' choices.
	 * @return array{removed: bool, cleared: list<string>}|\WP_Error
	 */
	public static function delete_custom( string $id, bool $confirm ) {
		if ( 'custom' !== self::preset_of( $id ) ) {
			return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'flareo' ), array( 'status' => 404 ) );
		}
		$cleared = self::release( $id, $confirm );
		if ( is_wp_error( $cleared ) ) {
			return $cleared;
		}
		$store = (array) self::store();
		unset( $store['items'][ $id ] );
		$store['custom'] = array_values( array_diff( self::custom_ids(), array( $id ) ) );
		self::put( $store );
		$tests = get_option( self::TESTS_OPTION, array() );
		if ( is_array( $tests ) && isset( $tests[ $id ] ) ) {
			unset( $tests[ $id ] );
			update_option( self::TESTS_OPTION, $tests, false );
		}
		$live = get_option( Registry::LIVE_OPTION, array() );
		if ( is_array( $live ) && isset( $live[ $id ] ) ) {
			unset( $live[ $id ] );
			update_option( Registry::LIVE_OPTION, $live, false );
		}
		Settings::forget_models( $id );
		return array(
			'removed' => true,
			'cleared' => $cleared,
		);
	}

	/**
	 * Save an OpenAI-compatible provider's connection and/or key (D13: a new host never gets the stored key;
	 * a key for it must come with the change).
	 *
	 * @param string               $id     Id.
	 * @param array<string, mixed> $fields base_url, api_version, deployment, test_model, name; key (string: new, null: unchanged).
	 * @return true|\WP_Error
	 */
	public static function save( string $id, array $fields ) {
		if ( ! self::is_compat( $id ) ) {
			return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'flareo' ), array( 'status' => 404 ) );
		}
		$item  = self::item( $id );
		$input = array_intersect_key( $fields, array_flip( array( 'base_url', 'api_version', 'deployment', 'test_model' ) ) );
		if ( ! self::base_url_editable( $id ) ) {
			unset( $input['base_url'] );
		}
		if ( 'azure' !== self::preset_of( $id ) ) {
			unset( $input['api_version'], $input['deployment'] );
		}
		$clean = Settings::clean_compatible( array_map( 'strval', $input ), array_intersect_key( $item, array_flip( array( 'base_url', 'api_version', 'deployment', 'test_model' ) ) ), true );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$was = self::host( $id );
		foreach ( array( 'base_url', 'api_version', 'deployment', 'test_model' ) as $field ) {
			$item[ $field ] = (string) ( $clean[ $field ] ?? $item[ $field ] );
		}
		if ( array_key_exists( 'name', $fields ) && 'custom' === self::preset_of( $id ) ) {
			$name = self::clean_name( (string) $fields['name'], $id );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
			$item['name'] = $name;
		}
		$key = $fields['key'] ?? null;
		if ( is_string( $key ) && '' !== trim( $key ) ) {
			$enc = self::encrypt_key( $key );
			if ( is_wp_error( $enc ) ) {
				return $enc;
			}
			$item['key_enc']   = $enc[0];
			$item['key_last4'] = $enc[1];
		} elseif ( Settings::host( self::profile_with( $id, $item )['base_url'] ) !== $was ) {
			$item['key_enc']   = '';
			$item['key_last4'] = '';
		}
		self::write( array( $id => $item ) );
		return true;
	}

	/**
	 * The base URL profile() would give with unsaved fields.
	 *
	 * @param string                $id   Id.
	 * @param array<string, string> $item Fields.
	 * @return array<string, string>
	 */
	private static function profile_with( string $id, array $item ): array {
		$fixed = (string) ( Registry::preset( self::preset_of( $id ) )['base_url'] ?? '' );
		return array( 'base_url' => self::base_url_editable( $id ) && '' !== $item['base_url'] ? $item['base_url'] : $fixed );
	}

	/**
	 * A custom provider's name: plain text, 1 to NAME_MAX characters, unique among the custom ones
	 * (case-insensitive).
	 *
	 * @param string $name Name.
	 * @param string $renamed The id being renamed ('' for a new one).
	 * @return string|\WP_Error
	 */
	private static function clean_name( string $name, string $renamed ) {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			return new \WP_Error(
				'invalid_setting',
				/* translators: %d: most characters. */
				sprintf( __( 'Give the provider a name of up to %d characters.', 'flareo' ), self::NAME_MAX ),
				array(
					'status' => 400,
					'field'  => 'name',
				)
			);
		}
		$taken = array();
		foreach ( array_merge( self::NATIVE, self::PRESETS ) as $id ) {
			$taken[] = mb_strtolower( self::label( $id ) ); // "OpenAI", "Mistral": a custom one can't pose as a built-in one.
			$taken[] = $id;
		}
		if ( in_array( mb_strtolower( $name ), $taken, true ) ) {
			return new \WP_Error(
				'duplicate_name',
				__( 'A built-in provider has this name.', 'flareo' ),
				array(
					'status' => 400,
					'field'  => 'name',
				)
			);
		}
		foreach ( self::custom_ids() as $id ) {
			if ( $id !== $renamed && 0 === strcasecmp( mb_strtolower( self::item( $id )['name'] ), mb_strtolower( $name ) ) ) {
				return new \WP_Error(
					'duplicate_name',
					__( 'Another custom provider has this name.', 'flareo' ),
					array(
						'status' => 400,
						'field'  => 'name',
					)
				);
			}
		}
		return $name;
	}

	/**
	 * A key, encrypted, with its last 4 characters ('' when none).
	 *
	 * @param string $key Key.
	 * @return array{0: string, 1: string}|\WP_Error
	 */
	private static function encrypt_key( string $key ) {
		$key = trim( $key );
		if ( '' === $key ) {
			return array( '', '' );
		}
		if ( ! preg_match( '/^[\x21-\x7e]{8,300}$/', $key ) ) {
			return new \WP_Error(
				'invalid_setting',
				__( 'That does not look like an API key.', 'flareo' ),
				array(
					'status' => 400,
					'field'  => 'key',
				)
			);
		}
		return array( Settings::encrypt( $key ), substr( $key, -4 ) );
	}

	/* -------------------------------------------------------------------- keys */

	/**
	 * A provider key from wp-config, or ''. A key whose address the owner types (the legacy slot, Azure, and
	 * the provider P21_FLAREO_COMPATIBLE_KEY now belongs to) goes only to the host its *_HOST constant names
	 * when that is defined (D13, audit M1); without it the key is used and the admin is warned (status()).
	 *
	 * @param string $id Provider id.
	 */
	public static function key_constant( string $id ): string {
		[ $constant, $pin ] = self::constant_names( $id );
		if ( '' === $constant || ! Config::has( $constant ) ) {
			return '';
		}
		if ( '' !== $pin && ! Settings::constant_key_applies( self::host( $id ), Config::has( $pin ) ? Config::string( $pin ) : null ) ) {
			return '';
		}
		return Config::string( $constant );
	}

	/**
	 * The wp-config constant of a provider's key and of its host pin ('' when it has none).
	 * P21_FLAREO_COMPATIBLE_KEY (1.0) keeps working for the provider the D30 migration moved it to.
	 *
	 * @param string $id Provider id.
	 * @return array{0: string, 1: string}
	 */
	private static function constant_names( string $id ): array {
		if ( self::LEGACY === $id ) {
			return array( 'COMPATIBLE_KEY', 'COMPATIBLE_HOST' );
		}
		if ( isset( Settings::KEY_CONSTANTS[ $id ] ) ) {
			return array( Settings::KEY_CONSTANTS[ $id ], '' );
		}
		if ( isset( self::KEY_CONSTANTS[ $id ] ) && Config::has( self::KEY_CONSTANTS[ $id ] ) ) {
			return array( self::KEY_CONSTANTS[ $id ], 'azure' === $id ? 'AZURE_HOST' : '' );
		}
		if ( '' !== $id && (string) ( self::store()['migrated']['to'] ?? '' ) === $id && Config::has( 'COMPATIBLE_KEY' ) ) {
			return array( 'COMPATIBLE_KEY', 'COMPATIBLE_HOST' );
		}
		return array( '', '' );
	}

	/**
	 * The stored encrypted key of a provider ('' when none).
	 *
	 * @param string $id Provider id.
	 */
	private static function stored_key( string $id ): string {
		return in_array( $id, self::TYPES, true ) ? (string) Settings::get( $id . '_key_enc' ) : self::item( $id )['key_enc'];
	}

	/**
	 * The API key of a provider: the constant, else the stored encrypted key, else WordPress Connectors
	 * (natives), then the `p21_flareo_api_key` filter (a test runner or a secrets manager hands a key in).
	 *
	 * @param string $id Provider id.
	 */
	public static function key( string $id ): string {
		$key = self::key_constant( $id );
		$enc = self::stored_key( $id );
		if ( '' === $key ) {
			$key = Settings::decrypt( $enc );
		}
		if ( '' === $key && '' === $enc && in_array( $id, self::TYPES, true ) ) {
			$key = Connectors::key( $id ); // W5: WordPress 7.x Connectors, read at request time, never stored here.
		}
		/**
		 * Filters the provider API key.
		 *
		 * @param string $key      Key, or ''.
		 * @param string $provider Provider id (anthropic, openai, google, openrouter, …, custom-<n>).
		 */
		return (string) Hooks::filter( 'api_key', $key, $id );
	}

	/**
	 * What the admin screens may know about a key: set, where from, the last 4 characters.
	 *
	 * @param string $id Provider id.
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
			$pin    = self::constant_names( $id )[1];
			if ( '' !== $pin ) {
				// D13: where the wp-config key goes; unpinned (no *_HOST constant) means a warning.
				$status['host']        = self::host( $id );
				$status['host_pinned'] = Config::has( $pin );
			}
			return $status;
		}
		$enc   = self::stored_key( $id );
		$last4 = in_array( $id, self::TYPES, true ) ? (string) Settings::get( $id . '_key_last4' ) : self::item( $id )['key_last4'];
		if ( '' !== $enc && '' === Settings::decrypt( $enc ) ) {
			// Stored but not readable (the site's keys changed): never treated as set (§10b).
			return array(
				'set'    => false,
				'source' => 'unreadable',
				'last4'  => $last4,
			);
		}
		if ( '' === $enc && in_array( $id, self::TYPES, true ) ) {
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
			'last4'  => '' !== $enc ? $last4 : '',
		);
	}

	/**
	 * Whether a provider is set up, without a model (the model is each feature's choice, D8 §2): what a
	 * ProviderPicker offers. OpenAI-compatible: the address, Azure's deployment and API version, and a key
	 * unless the service needs none. A preset with nothing saved (no key, no address of its own) is not set up.
	 *
	 * @param string $id Provider id.
	 */
	public static function configured( string $id ): bool {
		if ( self::LEGACY === $id ) {
			return Settings::compatible_ready();
		}
		if ( ! self::is_compat( $id ) ) {
			return self::ready( $id );
		}
		$profile = self::profile( $id );
		if ( '' === $profile['base_url'] ) {
			return false;
		}
		if ( 'azure' === $profile['preset'] && ( '' === $profile['deployment'] || '' === $profile['api_version'] ) ) {
			return false;
		}
		if ( self::needs_key( $id ) ) {
			return '' !== self::key( $id );
		}
		// Keyless (local servers, custom): set up once saved, so an untouched preset isn't listed as set up.
		return 'custom' === $profile['preset'] || isset( self::store()['items'][ $id ] );
	}

	/**
	 * Whether a provider can be called now: a key (natives), or a complete connection (OpenAI-compatible).
	 *
	 * @param string $id Provider ID.
	 */
	public static function ready( string $id ): bool {
		if ( 'mock' === $id ) {
			return Settings::provider_allowed( 'mock' );
		}
		if ( self::is_compat( $id ) || self::LEGACY === $id ) {
			return self::configured( $id );
		}
		return in_array( $id, self::NATIVE, true ) && '' !== self::key( $id );
	}

	/* ---------------------------------------------------------------- features */

	/**
	 * A feature's provider and model.
	 *
	 * @param string $feature chatbot|assistant.
	 * @return array{provider: string, model: string}|\WP_Error `no_provider` when none is chosen, it isn't set up, or it has no model.
	 */
	public static function for_feature( string $feature ) {
		$choice = self::choice( $feature );
		$ok     = null !== $choice && '' !== $choice['provider'] && self::ready( $choice['provider'] );
		if ( $ok && self::is_compat( $choice['provider'] ) && 'azure' !== self::preset_of( $choice['provider'] ) && '' === $choice['model'] ) {
			$ok = false; // An OpenAI-compatible provider has no default model: the feature must pick one.
		}
		if ( ! $ok ) {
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
	 * @param string $id Provider id.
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
					'model'   => self::embed_model( $id ),
					'on'      => $on,
				);
			}
		}
		return $out;
	}

	/**
	 * The provider the chatbot's search index embeds with: the setting, else the chat provider ('' = none,
	 * also when the provider has no embeddings API).
	 */
	public static function embed_provider(): string {
		$choice = (string) Settings::get( 'embed_provider' );
		$choice = '' === $choice ? (string) Settings::get( 'provider' ) : $choice;
		if ( in_array( $choice, array( 'openai', 'google' ), true ) ) {
			return $choice;
		}
		return self::is_compat( $choice ) && self::can( $choice )['embed'] ? $choice : '';
	}

	/**
	 * The embedding model the chatbot uses with a provider.
	 *
	 * @param string $id Provider id.
	 */
	public static function embed_model( string $id ): string {
		return match ( $id ) {
			'openai' => Embeddings::OPENAI_MODEL,
			'google' => Embeddings::GOOGLE_MODEL,
			default  => (string) ( ( (array) Settings::get( 'embed_models' ) )[ $id ] ?? '' ),
		};
	}

	/**
	 * Remove a provider's stored key (ARCH, PLAN §18 #9). Blocked while a feature that is on uses it; when
	 * only turned-off features use it, allowed after a confirm, and their choices are cleared.
	 *
	 * @param string $id      Provider id.
	 * @param bool   $confirm The admin confirmed clearing turned-off features' choices.
	 * @return array{removed: bool, cleared: list<string>}|\WP_Error
	 */
	public static function remove_key( string $id, bool $confirm ) {
		if ( ! self::exists( $id ) ) {
			return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'flareo' ), array( 'status' => 404 ) );
		}
		if ( '' === self::stored_key( $id ) ) {
			// Nothing stored (a keyless service, or the key comes from wp-config or Connectors): nothing to remove.
			return array(
				'removed' => false,
				'cleared' => array(),
			);
		}
		$cleared = self::release( $id, $confirm );
		if ( is_wp_error( $cleared ) ) {
			return $cleared;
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
			'cleared' => $cleared,
		);
	}

	/**
	 * Before a key or a provider goes: refuse while a feature that is on uses it; ask before clearing the
	 * choices of turned-off features; then clear them.
	 *
	 * @param string $id      Provider id.
	 * @param bool   $confirm Confirmed.
	 * @return list<string>|\WP_Error The cleared uses (feature:use).
	 */
	private static function release( string $id, bool $confirm ) {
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
				Settings::clear_choice( 'search' === $use['use'] ? 'embed_provider' : 'provider', 'search' === $use['use'] ? 'none' : '' );
				$cleared[] = $use['feature'] . ':' . $use['use'];
			}
		}
		return array_values( array_unique( $cleared ) );
	}

	/**
	 * D27: remember a provider's connection test, with a fingerprint of what it ran with (the key and, for
	 * an OpenAI-compatible provider, the address), so a later key or address change makes it "not tested" again.
	 *
	 * @param string   $id   Provider id.
	 * @param bool     $ok   Whether it connected.
	 * @param string   $code The result code (ok, status_401, http_error…).
	 * @param int|null $at   When (Unix time; the D30 migration keeps the old time), else now.
	 */
	public static function record_test( string $id, bool $ok, string $code, ?int $at = null ): void {
		$tests        = get_option( self::TESTS_OPTION, array() );
		$tests        = is_array( $tests ) ? $tests : array();
		$tests[ $id ] = array(
			'at'   => $at ?? time(),
			'ok'   => $ok,
			'code' => sanitize_key( $code ),
			'fp'   => self::fingerprint( $id ),
		);
		$known        = array_merge( self::TYPES, self::ids() );
		update_option( self::TESTS_OPTION, array_intersect_key( $tests, array_flip( $known ) ), false );
	}

	/**
	 * D27: the last test of a provider as it is set up now, or null (never tested, or the key or address
	 * changed since).
	 *
	 * @param string $id Provider id.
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
	 * What a test depends on, hashed with the site's salt (never the key itself): the key in use and, for an
	 * OpenAI-compatible provider, the connection (not test_model or name: those don't change the connection).
	 *
	 * @param string $id Provider id.
	 */
	private static function fingerprint( string $id ): string {
		if ( self::LEGACY === $id ) {
			$connection = array_intersect_key( array_map( 'strval', (array) Settings::get( self::LEGACY ) ), array_flip( array( 'preset', 'base_url', 'api_version', 'deployment' ) ) );
		} elseif ( self::is_compat( $id ) ) {
			$connection = array_intersect_key( self::profile( $id ), array_flip( array( 'preset', 'base_url', 'api_version', 'deployment' ) ) );
		} else {
			$connection = array();
		}
		ksort( $connection );
		return wp_hash( $id . "\n" . self::key( $id ) . "\n" . (string) wp_json_encode( $connection ), 'auth' );
	}
}
