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
		$ns = \P21\Flareo\Plugin::REST_NS;
		// D30: every provider has its own routes (custom-<n> too); an id this site doesn't have answers 404.
		$ids = '(?P<id>anthropic|openai|google|openrouter|mistral|xai|perplexity|azure|ollama|lmstudio|custom-[1-9][0-9]{0,5})';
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
					'base_url'    => array( 'type' => 'string' ),
					'api_version' => array( 'type' => 'string' ),
					'deployment'  => array( 'type' => 'string' ),
					'test_model'  => array( 'type' => 'string' ),
					'name'        => array(
						'type'      => 'string',
						'maxLength' => 200,
					),
				),
			)
		);
		// D30: add a custom (OpenAI-compatible) provider, and delete one.
		register_rest_route(
			$ns,
			'/admin/providers/custom',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'add_custom' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'name'     => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 200,
					),
					'base_url' => array(
						'type'     => 'string',
						'required' => true,
					),
					'key'      => array(
						'type'      => array( 'string', 'null' ),
						'maxLength' => 300,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			'/admin/providers/(?P<id>custom-[1-9][0-9]{0,5})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete_custom' ),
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
	 * GET /admin/providers (D30): one item per provider: the natives, the presets, then the custom ones.
	 */
	public function list(): \WP_REST_Response {
		$out = array();
		foreach ( Providers::ids() as $id ) {
			$out[] = self::describe( $id );
		}
		return new \WP_REST_Response( array( 'providers' => $out ) );
	}

	/**
	 * One provider as the screens see it (never its key).
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>
	 */
	private static function describe( string $id ): array {
		$item = array(
			'id'         => $id,
			'kind'       => Providers::kind( $id ),
			'label'      => Providers::label( $id ),
			'can'        => Providers::can( $id ),
			'key'        => Providers::status( $id ),
			'needs_key'  => Providers::needs_key( $id ),
			'models'     => self::models( $id ),
			'used_by'    => Providers::used_by( $id ), // D8 §7.
			'ready'      => Providers::ready( $id ), // Callable now (the Test button).
			'configured' => Providers::configured( $id ), // What a ProviderPicker offers: the model is the feature's choice.
			'test'       => Providers::last_test( $id ), // D27: {ok, at (ISO 8601 UTC), code} or null (never, or the key/address changed).
		);
		if ( Providers::is_compat( $id ) ) {
			$profile            = Providers::profile( $id );
			$item['connection'] = array(
				'base_url'          => $profile['base_url'],
				'base_url_editable' => Providers::base_url_editable( $id ),
				'api_version'       => $profile['api_version'],
				'deployment'        => $profile['deployment'],
				'test_model'        => $profile['test_model'],
			);
			if ( 'custom' === $profile['preset'] ) {
				$item['connection']['name'] = $profile['name'];
			}
		}
		return $item;
	}

	/**
	 * POST /admin/providers/{id}: a new key (replacing one is always allowed) and, for an OpenAI-compatible
	 * provider, its connection (base_url where editable, Azure's api_version and deployment, test_model; a
	 * custom one's name). An empty key is a removal: DELETE's rules.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( \WP_REST_Request $request ) {
		$id = (string) $request['id'];
		if ( ! Providers::exists( $id ) ) {
			return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'flareo' ), array( 'status' => 404 ) );
		}
		$key = $request->get_param( 'key' );
		if ( is_string( $key ) && '' === trim( $key ) ) {
			$removed = Providers::remove_key( $id, (bool) $request->get_param( 'confirm' ) );
			if ( is_wp_error( $removed ) ) {
				return $removed;
			}
			$key = null;
		}
		if ( Providers::is_compat( $id ) ) {
			$fields = array();
			foreach ( array( 'base_url', 'api_version', 'deployment', 'test_model', 'name' ) as $field ) {
				if ( $request->has_param( $field ) ) {
					$fields[ $field ] = (string) $request->get_param( $field );
				}
			}
			if ( is_string( $key ) ) {
				$fields['key'] = $key;
			}
			if ( $fields ) {
				$saved = Providers::save( $id, $fields );
				if ( is_wp_error( $saved ) ) {
					return $saved;
				}
			}
		} elseif ( is_string( $key ) ) {
			$saved = Settings::update( array( $id . '_key' => trim( $key ) ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return new \WP_REST_Response( self::describe( $id ) );
	}

	/**
	 * POST /admin/providers/custom (D30): a new custom provider, 201 with its item.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_custom( \WP_REST_Request $request ) {
		$id = Providers::add_custom( (string) $request['name'], (string) $request['base_url'], (string) ( $request['key'] ?? '' ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return new \WP_REST_Response( self::describe( $id ), 201 );
	}

	/**
	 * DELETE /admin/providers/custom-<n> (D30): remove a custom provider, with the in-use rules of a key.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_custom( \WP_REST_Request $request ) {
		$result = Providers::delete_custom( (string) $request['id'], (bool) $request['confirm'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( $result );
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
		return new \WP_REST_Response( $result + array( 'provider' => self::describe( (string) $request['id'] ) ) );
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
		if ( ! Providers::exists( $id ) ) {
			return self::result( false, 'unknown_provider', __( 'There is no such provider.', 'flareo' ), 0 );
		}
		if ( Providers::is_compat( $id ) ) {
			$model = self::compatible_test_model( $id, $request );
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
	 * @param string           $id      Provider id.
	 * @param \WP_REST_Request $request Request.
	 * @return string|\WP_REST_Response
	 */
	private static function compatible_test_model( string $id, \WP_REST_Request $request ) {
		$profile = Providers::profile( $id );
		if ( '' === $profile['base_url'] ) {
			return self::result( false, 'no_base_url', __( 'Fill in the base URL first.', 'flareo' ), 0 );
		}
		if ( Providers::needs_key( $id ) && '' === Providers::key( $id ) ) {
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
			$saved = Providers::save( $id, array( 'test_model' => $asked ) );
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
		$id = (string) $request['id'];
		if ( ! Providers::exists( $id ) ) {
			return new \WP_Error( 'unknown_provider', __( 'There is no such provider.', 'flareo' ), array( 'status' => 404 ) );
		}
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
		$key = Providers::key( $id );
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
				$profile = Providers::profile( $id );
				if ( 'azure' === $profile['preset'] ) {
					return new \WP_Error( 'not_supported', __( 'Azure OpenAI lists deployments in the Azure portal, not through this API. Type the deployment name.', 'flareo' ), array( 'status' => 400 ) );
				}
				$base = $profile['base_url'];
				if ( '' === $base ) {
					return new \WP_Error( 'not_configured', __( 'Set the base URL first.', 'flareo' ), array( 'status' => 400 ) );
				}
				$url     = untrailingslashit( $base ) . '/models';
				$headers = '' !== $key ? array( 'authorization' => 'Bearer ' . $key ) : array();
		}
		if ( '' === $key && Providers::needs_key( $id ) ) {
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
		if ( Providers::is_compat( $id ) ) {
			return OpenAI_Provider::compatible( Providers::profile( $id ), Providers::key( $id ) ); // D30.
		}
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
