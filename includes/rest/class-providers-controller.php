<?php
/**
 * `/admin/providers` (W4, contract §3.4): the providers, a connection test, the live model list.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Rest;

use P21\Flareo\AI\Anthropic_Provider;
use P21\Flareo\AI\Answer;
use P21\Flareo\AI\Google_Provider;
use P21\Flareo\AI\OpenAI_Provider;
use P21\Flareo\AI\Prompt;
use P21\Flareo\AI\Provider;
use P21\Flareo\AI\Providers;
use P21\Flareo\AI\Registry;
use P21\Flareo\Pricing;
use P21\Flareo\Settings;
use P21\Flareo\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Admin only (manage_options, C2). The test and the model refresh each send one request to the
 * provider, only on an admin's click (§9a row 7); nothing here runs on its own.
 */
final class Providers_Controller {

	/** Most output tokens a connection test asks for. */
	public const TEST_TOKENS = 16;

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		$ns  = \P21\Flareo\Plugin::REST_NS;
		$ids = '(?P<id>anthropic|openai|google|compatible)';
		register_rest_route(
			$ns,
			'/admin/providers',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		// D8: save a provider's key or connection, and remove its key (ARCH, PLAN §18 #9).
		register_rest_route(
			$ns,
			'/admin/providers/' . $ids,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'key'         => array(
						'type'      => array( 'string', 'null' ),
						'maxLength' => 300,
					),
					'confirm'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'preset'      => array( 'type' => 'string' ),
					'base_url'    => array( 'type' => 'string' ),
					'api_version' => array( 'type' => 'string' ),
					'deployment'  => array( 'type' => 'string' ),
					'test_model'  => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . $ids . '/key',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'remove_key' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'confirm' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . $ids . '/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					// OpenAI-compatible only: the model to test with (saved as the provider's test_model).
					'model' => array(
						'type'      => 'string',
						'maxLength' => 150,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/' . $ids . '/models/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'refresh' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Only admins.
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /admin/providers.
	 */
	public function list(): \WP_REST_Response {
		$out = array();
		foreach ( Registry::CHAT as $id ) {
			$entry = Registry::provider( $id );
			$item  = array(
				'id'         => $id,
				'label'      => $entry['label'],
				'can'        => $entry['can'],
				'key'        => Settings::key_status( $id ),
				'models'     => self::models( $id ),
				'used_by'    => Providers::used_by( $id ), // D8 §7.
				'ready'      => Providers::ready( $id ), // Callable now (the Test button).
				'configured' => Providers::configured( $id ), // What a ProviderPicker offers: the model is the feature's choice.
				'test'       => Providers::last_test( $id ), // D27: {ok, at (ISO 8601 UTC), code} or null (never, or the key/address changed).
			);
			if ( 'compatible' === $id ) {
				$item['connection'] = array_intersect_key( array_map( 'strval', (array) Settings::get( 'compatible' ) ), array_flip( Providers::CONNECTION ) ); // Never the key.
				$item['presets']    = array_map(
					static fn( array $p ): array => array_diff_key( $p, array( 'stream_usage' => true ) ),
					Registry::presets()
				);
			}
			$out[] = $item;
		}
		return new \WP_REST_Response( array( 'providers' => $out ) );
	}

	/**
	 * POST /admin/providers/{id}: a new key (replacing one is always allowed) and, for compatible, the
	 * connection (preset, base_url, api_version, deployment). An empty key is a removal: DELETE's rules.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( \WP_REST_Request $request ) {
		$id    = (string) $request['id'];
		$input = array();
		if ( 'compatible' === $id ) {
			$connection = array();
			foreach ( Providers::CONNECTION as $field ) {
				if ( $request->has_param( $field ) ) {
					$connection[ $field ] = (string) $request->get_param( $field );
				}
			}
			if ( $connection ) {
				$input['compatible'] = $connection;
			}
		}
		$key = $request->get_param( 'key' );
		if ( is_string( $key ) ) { // Typed by the args schema: a string, or null for "unchanged".
			$key = trim( $key );
			if ( '' === $key ) {
				$removed = Providers::remove_key( $id, (bool) $request->get_param( 'confirm' ) );
				if ( is_wp_error( $removed ) ) {
					return $removed;
				}
			} else {
				$input[ $id . '_key' ] = $key;
			}
		}
		if ( $input ) {
			$saved = Settings::update( $input );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return $this->item( $id );
	}

	/**
	 * DELETE /admin/providers/{id}/key: blocked (409 provider_in_use) while a feature that is on uses it;
	 * 409 confirm_clear when only turned-off features do, until sent again with confirm=true.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_key( \WP_REST_Request $request ) {
		$result = Providers::remove_key( (string) $request['id'], (bool) $request['confirm'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( $result + array( 'provider' => $this->item( (string) $request['id'] )->get_data() ) );
	}

	/**
	 * One provider as the list shows it.
	 *
	 * @param string $id Provider id.
	 */
	private function item( string $id ): \WP_REST_Response {
		foreach ( (array) $this->list()->get_data()['providers'] as $item ) {
			if ( $item['id'] === $id ) {
				return new \WP_REST_Response( $item );
			}
		}
		return new \WP_REST_Response( null, 404 );
	}

	/**
	 * A provider's models with their prices: the registry's, then the live list an admin fetched.
	 *
	 * @param string $id Provider id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function models( string $id ): array {
		$registry  = Registry::prices();
		$overrides = (array) Settings::get( 'prices' );
		$table     = Pricing::table();
		$seen      = array();
		$out       = array();
		$add       = static function ( string $model, string $label, int $context ) use ( $registry, $overrides, $table, &$seen, &$out ): void {
			if ( isset( $seen[ $model ] ) ) {
				return;
			}
			$seen[ $model ] = true;
			$source         = isset( $overrides[ $model ] ) ? 'settings' : ( isset( $registry[ $model ] ) ? 'registry' : 'unknown' );
			$price          = 'unknown' === $source ? null : array(
				'in'  => (float) $table[ $model ]['input'],
				'out' => (float) $table[ $model ]['output'],
			);
			$out[]          = array(
				'id'           => $model,
				'label'        => $label,
				'context'      => $context,
				'price'        => $price,
				'price_source' => $source,
			);
		};
		foreach ( Registry::provider( $id )['models'] as $m ) {
			$add( (string) $m['id'], (string) $m['label'], (int) ( $m['context'] ?? 0 ) );
		}
		foreach ( Registry::live( $id ) as $m ) {
			$add( (string) $m['id'], (string) ( $m['label'] ?? $m['id'] ), (int) ( $m['context'] ?? 0 ) );
		}
		return $out;
	}

	/**
	 * POST /admin/providers/{id}/test: one tiny request (≤ 16 output tokens) with the saved key and
	 * model. A reply with no text because the model spent the 16 tokens thinking still proves the key
	 * and the endpoint work.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function test( \WP_REST_Request $request ): \WP_REST_Response {
		$id = (string) $request['id'];
		if ( 'compatible' === $id ) {
			$model = self::compatible_test_model( $request );
			if ( $model instanceof \WP_REST_Response ) {
				return $model;
			}
		} else {
			$model = Settings::model( $id ); // The built-in default when no feature picked one.
			if ( '' === Settings::api_key( $id ) ) {
				return self::result( false, 'no_key', __( 'No API key is set for this provider.', 'flareo' ), 0 );
			}
		}
		$provider = self::provider( $id );
		$started  = microtime( true );
		$result   = $provider->answer(
			new Prompt( 'This is a connection test. Reply with the single word OK.', '' ),
			array(
				array(
					'role'    => 'user',
					'content' => 'Connection test: reply OK.',
				),
			),
			array(
				'model'      => $model,
				'max_tokens' => self::TEST_TOKENS,
			)
		);
		$latency  = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( $result instanceof Answer ) {
			Usage::record( $result->usage, Pricing::cost( $result->model, $result->usage ), $result->model );
			Providers::record_test( $id, true, 'ok' );
			return self::result( true, 'ok', __( 'Connected.', 'flareo' ), $latency );
		}
		$data   = (array) $result->get_error_data();
		$reason = (string) ( $data['reason'] ?? $result->get_error_code() );
		if ( ! empty( $data['usage'] ) ) {
			Usage::record( (array) $data['usage'], Pricing::cost( (string) ( $data['usage_model'] ?? $model ), (array) $data['usage'] ), (string) ( $data['usage_model'] ?? $model ) );
		}
		if ( in_array( $reason, array( 'length', 'empty' ), true ) || 'ai_refused' === $result->get_error_code() ) {
			Providers::record_test( $id, true, 'ok' );
			return self::result( true, 'ok', __( 'Connected (the model answered, without text, inside the 16-token test).', 'flareo' ), $latency );
		}
		Providers::record_test( $id, false, $reason ); // Only a request that was made: "fill in the URL first" isn't a failed test.
		return self::result( false, $reason, self::explain( $reason ), $latency );
	}

	/**
	 * The model an OpenAI-compatible provider is tested with, whether or not a feature uses it (D8: "add a
	 * key, test it"): the request's model (then saved as test_model), else the saved test_model; Azure tests
	 * its deployment. Or the result that says what is missing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string|\WP_REST_Response
	 */
	private static function compatible_test_model( \WP_REST_Request $request ) {
		$profile = (array) Settings::get( 'compatible' );
		if ( '' === (string) ( $profile['base_url'] ?? '' ) ) {
			return self::result( false, 'no_base_url', __( 'Fill in the base URL first.', 'flareo' ), 0 );
		}
		$preset = Registry::preset( (string) ( $profile['preset'] ?? '' ) );
		if ( ( $preset['needs_key'] ?? true ) && '' === Settings::api_key( 'compatible' ) ) {
			return self::result( false, 'no_key', __( 'No API key is set for this provider.', 'flareo' ), 0 );
		}
		if ( 'azure' === ( $profile['preset'] ?? '' ) ) {
			if ( '' === (string) ( $profile['deployment'] ?? '' ) || '' === (string) ( $profile['api_version'] ?? '' ) ) {
				return self::result( false, 'not_configured', __( 'Fill in the Azure deployment and API version first.', 'flareo' ), 0 );
			}
			return (string) $profile['deployment'];
		}
		$asked = trim( (string) $request->get_param( 'model' ) );
		if ( '' !== $asked ) {
			$saved = Settings::update( array( 'compatible' => array( 'test_model' => $asked ) ) );
			if ( is_wp_error( $saved ) ) {
				return self::result( false, 'bad_model', $saved->get_error_message(), 0 );
			}
			return $asked;
		}
		$model = (string) ( $profile['test_model'] ?? '' );
		return '' !== $model ? $model : self::result( false, 'needs_model', __( 'Load models, then pick one to test with.', 'flareo' ), 0 );
	}

	/**
	 * POST /admin/providers/{id}/models/refresh: the provider's live model list, kept in an option.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh( \WP_REST_Request $request ) {
		$id      = (string) $request['id'];
		$fetched = self::fetch_models( $id );
		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}
		Registry::store_live( $id, $fetched );
		return new \WP_REST_Response( array( 'models' => self::models( $id ) ) );
	}

	/**
	 * Fetch a provider's model list.
	 *
	 * @param string $id Provider id.
	 * @return array<int, array{id: string, label: string, context: int}>|\WP_Error
	 */
	public static function fetch_models( string $id ) {
		$key = Settings::api_key( $id );
		switch ( $id ) {
			case 'anthropic':
				$url     = 'https://api.anthropic.com/v1/models?limit=1000';
				$headers = array(
					'x-api-key'         => $key,
					'anthropic-version' => Anthropic_Provider::API_VERSION,
				);
				break;
			case 'openai':
				$url     = 'https://api.openai.com/v1/models';
				$headers = array( 'authorization' => 'Bearer ' . $key );
				break;
			case 'google':
				$url     = 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000';
				$headers = array( 'x-goog-api-key' => $key );
				break;
			default:
				$profile = (array) Settings::get( 'compatible' );
				if ( 'azure' === ( $profile['preset'] ?? '' ) ) {
					return new \WP_Error( 'not_supported', __( 'Azure OpenAI lists deployments in the Azure portal, not through this API. Type the deployment name.', 'flareo' ), array( 'status' => 400 ) );
				}
				$base = (string) ( $profile['base_url'] ?? '' );
				if ( '' === $base ) {
					return new \WP_Error( 'not_configured', __( 'Set the base URL first.', 'flareo' ), array( 'status' => 400 ) );
				}
				$url     = untrailingslashit( $base ) . '/models';
				$headers = '' !== $key ? array( 'authorization' => 'Bearer ' . $key ) : array();
		}
		if ( '' === $key && 'compatible' !== $id ) {
			return new \WP_Error( 'no_key', __( 'No API key is set for this provider.', 'flareo' ), array( 'status' => 400 ) );
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 0, // Audit M2: never replay the key to another host.
				'headers'     => $headers,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'provider_unreachable', __( 'The provider could not be reached.', 'flareo' ), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			return new \WP_Error( 'provider_error', self::explain( 'status_' . $code ), array( 'status' => 502 ) );
		}
		$out = array();
		if ( 'google' === $id ) {
			foreach ( (array) ( $data['models'] ?? array() ) as $m ) {
				if ( ! is_array( $m ) || ! in_array( 'generateContent', (array) ( $m['supportedGenerationMethods'] ?? array() ), true ) ) {
					continue;
				}
				$out[] = self::model_row( (string) preg_replace( '#^models/#', '', (string) ( $m['name'] ?? '' ) ), (string) ( $m['displayName'] ?? '' ), (int) ( $m['inputTokenLimit'] ?? 0 ) );
			}
		} else {
			foreach ( (array) ( $data['data'] ?? array() ) as $m ) {
				if ( is_array( $m ) ) {
					$out[] = self::model_row( (string) ( $m['id'] ?? '' ), (string) ( $m['display_name'] ?? $m['name'] ?? '' ), (int) ( $m['context_length'] ?? 0 ) );
				}
			}
		}
		return array_values( array_filter( $out ) );
	}

	/**
	 * One cleaned model row, or null for an id Settings would refuse.
	 *
	 * @param string $id      Id.
	 * @param string $label   Label.
	 * @param int    $context Context window.
	 * @return array{id: string, label: string, context: int}|null
	 */
	private static function model_row( string $id, string $label, int $context ): ?array {
		if ( ! preg_match( '/^[A-Za-z0-9._:\/\-@]{1,100}$/', $id ) ) {
			return null;
		}
		$label = trim( wp_strip_all_tags( $label ) );
		return array(
			'id'      => $id,
			'label'   => '' !== $label ? mb_substr( $label, 0, 100 ) : $id,
			'context' => max( 0, $context ),
		);
	}

	/**
	 * The provider object for an id, with the saved key.
	 *
	 * @param string $id Provider id.
	 */
	private static function provider( string $id ): Provider {
		return match ( $id ) {
			'openai'     => new OpenAI_Provider( Settings::api_key( 'openai' ) ),
			'google'     => new Google_Provider( Settings::api_key( 'google' ) ),
			'compatible' => OpenAI_Provider::compatible( (array) Settings::get( 'compatible' ), Settings::api_key( 'compatible' ) ),
			default      => new Anthropic_Provider( Settings::api_key( 'anthropic' ) ),
		};
	}

	/**
	 * A test result (contract §3.4).
	 *
	 * @param bool   $ok         Worked.
	 * @param string $code       Short code.
	 * @param string $message    For the admin.
	 * @param int    $latency_ms Round trip.
	 */
	private static function result( bool $ok, string $code, string $message, int $latency_ms ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'ok'         => $ok,
				'code'       => $code,
				'message'    => $message,
				'latency_ms' => $latency_ms,
			)
		);
	}

	/**
	 * A failure reason in words.
	 *
	 * @param string $reason A reason such as status_401 or http_error.
	 */
	private static function explain( string $reason ): string {
		return match ( true ) {
			in_array( $reason, array( 'status_401', 'status_403' ), true ) => __( 'The provider refused the key.', 'flareo' ),
			'status_404' === $reason => __( 'The provider does not know this model or address.', 'flareo' ),
			'status_429' === $reason => __( 'The provider is rate limiting this key, or its quota is used up.', 'flareo' ),
			1 === preg_match( '/^status_3\d\d$/', $reason ) => __( 'The provider answered with a redirect. Flareo AI never follows one with your key; check the base URL.', 'flareo' ),
			'http_error' === $reason || str_starts_with( $reason, 'stream_' ) => __( 'The provider could not be reached from this server.', 'flareo' ),
			default => __( 'The provider answered with an error.', 'flareo' ),
		};
	}
}
