<?php
/**
 * The model registry (W4): providers, their models and prices, and the OpenAI-compatible presets,
 * from `includes/ai/models.json`.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only. Settings offers the models, Pricing prices them, `/admin/providers` lists both. A live
 * model list fetched by an admin click (§9a row 7) is kept apart, in LIVE_OPTION.
 */
final class Registry {

	/** Option with the last live model list per provider: { provider: { at, models[] } }. */
	public const LIVE_OPTION = 'p21_flareo_models_live';

	/** Chat providers, in the order Settings shows them. */
	public const CHAT = array( 'anthropic', 'openai', 'google', 'compatible' );

	/**
	 * Parsed models.json, per request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $data = null;

	/**
	 * The whole registry.
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		if ( null === self::$data ) {
			$raw        = file_get_contents( __DIR__ . '/models.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file in the plugin.
			$data       = json_decode( false === $raw ? '' : $raw, true );
			self::$data = is_array( $data ) ? $data : array();
		}
		return self::$data;
	}

	/**
	 * One provider's entry (label, can, models), or an empty one.
	 *
	 * @param string $provider Provider id.
	 * @return array{label: string, can: array{stream: bool, embed: bool}, models: array<int, array<string, mixed>>}
	 */
	public static function provider( string $provider ): array {
		$p = (array) ( self::data()['providers'][ $provider ] ?? array() );
		return array(
			'label'  => (string) ( $p['label'] ?? $provider ),
			'can'    => array(
				'stream' => (bool) ( $p['can']['stream'] ?? false ),
				'embed'  => (bool) ( $p['can']['embed'] ?? false ),
			),
			'models' => array_values( (array) ( $p['models'] ?? array() ) ),
		);
	}

	/**
	 * Every price in the registry: chat models and embedding models.
	 *
	 * @return array<string, array{input: float, cache_write: float, cache_read: float, output: float}>
	 */
	public static function prices(): array {
		$out = array();
		foreach ( (array) ( self::data()['providers'] ?? array() ) as $provider ) {
			foreach ( (array) ( $provider['models'] ?? array() ) as $model ) {
				$p                            = (array) ( $model['price'] ?? array() );
				$out[ (string) $model['id'] ] = array(
					'input'       => (float) ( $p['input'] ?? 0 ),
					'cache_write' => (float) ( $p['cache_write'] ?? $p['input'] ?? 0 ),
					'cache_read'  => (float) ( $p['cache_read'] ?? $p['input'] ?? 0 ),
					'output'      => (float) ( $p['output'] ?? 0 ),
				);
			}
		}
		foreach ( (array) ( self::data()['embeddings'] ?? array() ) as $id => $p ) {
			$in                  = (float) ( $p['input'] ?? 0 );
			$out[ (string) $id ] = array(
				'input'       => $in,
				'cache_write' => $in,
				'cache_read'  => $in,
				'output'      => 0.0,
			);
		}
		return $out;
	}

	/**
	 * The thinking level a model uses by default (D4): the lowest it allows, from the registry
	 * (`thinking`, Gemini's generationConfig.thinkingConfig.thinkingLevel), or '' to leave the
	 * provider's default.
	 *
	 * @param string $provider Provider id.
	 * @param string $model    Model id.
	 */
	public static function thinking( string $provider, string $model ): string {
		foreach ( (array) ( self::data()['providers'][ $provider ]['models'] ?? array() ) as $m ) {
			if ( (string) ( $m['id'] ?? '' ) === $model ) {
				return (string) ( $m['thinking'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * The OpenAI-compatible presets.
	 *
	 * @return array<int, array{id: string, label: string, base_url: string, needs_key: bool, stream_usage: bool, embed: bool}>
	 */
	public static function presets(): array {
		$out = array();
		foreach ( (array) ( self::data()['presets'] ?? array() ) as $p ) {
			$out[] = array(
				'id'           => (string) $p['id'],
				'label'        => (string) $p['label'],
				'base_url'     => (string) $p['base_url'],
				'needs_key'    => (bool) $p['needs_key'],
				'stream_usage' => (bool) $p['stream_usage'],
				'embed'        => (bool) ( $p['embed'] ?? true ), // D30: false where the service has no embeddings API.
			);
		}
		return $out;
	}

	/**
	 * One preset, or null.
	 *
	 * @param string $id Preset id.
	 * @return array{id: string, label: string, base_url: string, needs_key: bool, stream_usage: bool, embed: bool}|null
	 */
	public static function preset( string $id ): ?array {
		foreach ( self::presets() as $p ) {
			if ( $id === $p['id'] ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * The live model list an admin fetched for a provider, or [].
	 *
	 * @param string $provider Provider id.
	 * @return array<int, array{id: string, label: string, context: int}>
	 */
	public static function live( string $provider ): array {
		$stored = get_option( self::LIVE_OPTION, array() );
		return is_array( $stored ) ? array_values( (array) ( $stored[ $provider ]['models'] ?? array() ) ) : array();
	}

	/**
	 * Keep a fetched model list.
	 *
	 * @param string                                                     $provider Provider id.
	 * @param array<int, array{id: string, label: string, context: int}> $models  Models.
	 */
	public static function store_live( string $provider, array $models ): void {
		$stored              = get_option( self::LIVE_OPTION, array() );
		$stored              = is_array( $stored ) ? $stored : array();
		$stored[ $provider ] = array(
			'at'     => gmdate( 'c' ),
			'models' => array_slice( $models, 0, 500 ),
		);
		update_option( self::LIVE_OPTION, $stored, false );
	}

	/**
	 * Forget the parsed file (tests).
	 */
	public static function flush(): void {
		self::$data = null;
	}
}
