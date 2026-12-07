<?php
/**
 * OAuth 2.1 for MCP clients (S-M2, productised): RFC 9728 / RFC 8414 metadata, dynamic registration with
 * signed stateless client IDs, Client ID Metadata Documents, PKCE S256, RFC 8707 resource binding,
 * RFC 9207 `iss`, refresh rotation with reuse detection, revocation, and the approve screen (design §2).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Grants live in user meta (one row per connected app per user); tokens are stored only as HMACs.
 */
final class OAuth {

	/**
	 * D22: two independent scopes, ticked on the approve screen (both by default): Read runs the read abilities,
	 * Edit every other one. No other tiers (D20, D21).
	 */
	public const SCOPES = array( 'flareo.read', 'flareo.edit' );

	/** A scope as a grant stores it => its access word. flareo.write: 1.1 development grants. */
	private const ACCESS = array(
		'flareo.read'  => 'read',
		'flareo.edit'  => 'edit',
		'flareo.write' => 'edit',
	);

	public const ACCESS_TTL  = HOUR_IN_SECONDS;
	public const REFRESH_TTL = 30 * DAY_IN_SECONDS;
	public const CODE_TTL    = 60;

	/** Connected apps per user; the least recently used is dropped past this (each needs a meta row). */
	public const GRANT_CAP = 25;

	/** User meta key prefix, then the grant ID. Uninstall removes every p21_flareo_* user meta row. */
	public const GRANT_META = 'p21_flareo_oauth_grant_';

	/** The approve screen's address, under the site root (it is not part of wp-admin, design §2). */
	public const AUTHORIZE_PATH = 'flareo-oauth/authorize';

	/** The daily cron: delete grants whose refresh token expired. */
	public const CRON = 'p21_flareo_mcp_grants_daily';

	private const CODE_PREFIX = 'p21_flareo_oauth_code_';

	/** When each app was last used: its own user meta, so this write never races a token refresh. */
	public const USED_META     = 'p21_flareo_oauth_used_';
	private const NONCE_ACTION = 'flareo-mcp-consent';

	/**
	 * The grant the current request authenticated with.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $grant = null;

	/**
	 * A bearer token was sent but refused (error="invalid_token" on the 401).
	 *
	 * @var bool
	 */
	private static bool $bad_token = false;

	/**
	 * Hooks (only while the adapter is ready: Server::boot()).
	 */
	public static function hooks(): void {
		// The adapter's own OAuth (upstream #437/#448, unreleased) gives unscoped tokens. Flareo stands aside
		// only when ARCH decides so (a flag, off): until then Flareo's OAuth runs.
		if ( apply_filters( 'p21_flareo_mcp_stand_aside', false ) && did_action( 'mcp_adapter_oauth_init' ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Prefixed.
			return;
		}
		add_action( 'parse_request', array( self::class, 'well_known' ), 0 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'determine_current_user', array( self::class, 'bearer_user' ), 30 );
		add_filter( 'rest_pre_dispatch', array( self::class, 'rate_limit' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'challenge' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ URLs */

	/**
	 * The MCP endpoint (the protected resource).
	 */
	public static function resource(): string {
		return rest_url( Server::NS . '/' . Server::ROUTE );
	}

	/**
	 * The issuer: the site's origin, where clients look for the metadata.
	 */
	public static function issuer(): string {
		$parts = wp_parse_url( home_url( '/' ) );
		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * Whether OAuth can work here: WordPress at the origin (a site in a subdirectory never receives
	 * /.well-known/ requests). Such sites connect with an Application Password (self-test says so).
	 */
	public static function at_origin(): bool {
		return '' === trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	}

	/**
	 * The protected-resource metadata address (RFC 9728 §3.1).
	 */
	public static function resource_metadata_url(): string {
		return self::issuer() . '/.well-known/oauth-protected-resource' . untrailingslashit( (string) wp_parse_url( self::resource(), PHP_URL_PATH ) );
	}

	/**
	 * The approve screen.
	 */
	public static function authorize_url(): string {
		return self::issuer() . '/' . self::AUTHORIZE_PATH;
	}

	/* ----------------------------------------------------------- discovery */

	/**
	 * Serve the metadata and the approve screen. WordPress gets these requests because they are not files.
	 *
	 * @param \WP $wp The request.
	 */
	public static function well_known( \WP $wp ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The hook passes it.
		if ( ! self::at_origin() ) {
			return;
		}
		$path = trim( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH ), '/' );
		if ( self::AUTHORIZE_PATH === $path ) {
			Consent::handle();
		}
		if ( ! str_starts_with( $path, '.well-known/oauth-' ) && '.well-known/openid-configuration' !== $path ) {
			return;
		}
		$resource_path = trim( (string) wp_parse_url( self::resource(), PHP_URL_PATH ), '/' );
		if ( '.well-known/oauth-protected-resource' === $path || '.well-known/oauth-protected-resource/' . $resource_path === $path ) {
			self::json( self::resource_metadata() );
		}
		if ( '.well-known/oauth-authorization-server' === $path || '.well-known/openid-configuration' === $path ) {
			self::json( self::server_metadata() );
		}
		self::json( array( 'error' => 'not_found' ), 404 );
	}

	/**
	 * RFC 9728 metadata.
	 *
	 * @return array<string, mixed>
	 */
	public static function resource_metadata(): array {
		return array(
			'resource'                 => self::resource(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => self::SCOPES,
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => get_bloginfo( 'name' ) . ' (Flareo AI)',
		);
	}

	/**
	 * RFC 8414 metadata.
	 *
	 * @return array<string, mixed>
	 */
	public static function server_metadata(): array {
		return array(
			'issuer'                                     => self::issuer(),
			'authorization_endpoint'                     => self::authorize_url(),
			'token_endpoint'                             => rest_url( Server::NS . '/oauth/token' ),
			'registration_endpoint'                      => rest_url( Server::NS . '/oauth/register' ),
			'revocation_endpoint'                        => rest_url( Server::NS . '/oauth/revoke' ),
			'scopes_supported'                           => self::SCOPES,
			'response_types_supported'                   => array( 'code' ),
			'response_modes_supported'                   => array( 'query' ),
			'grant_types_supported'                      => array( 'authorization_code', 'refresh_token' ),
			'token_endpoint_auth_methods_supported'      => array( 'none' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none' ),
			'code_challenge_methods_supported'           => array( 'S256' ),
			'client_id_metadata_document_supported'      => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}

	/**
	 * Send JSON and stop. The metadata is public and read by browser-based clients.
	 *
	 * @param array<string, mixed> $data   Body.
	 * @param int                  $status HTTP status.
	 */
	private static function json( array $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: no-store' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		exit;
	}

	/* --------------------------------------------------------------- REST */

	/**
	 * Registration, token and revocation. Open: they authenticate by PKCE, codes and tokens, not a user.
	 */
	public static function routes(): void {
		foreach ( array(
			'/oauth/register' => 'register',
			'/oauth/token'    => 'token',
			'/oauth/revoke'   => 'revoke',
		) as $route => $callback ) {
			register_rest_route(
				Server::NS,
				$route,
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, $callback ),
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * RFC 7591 dynamic registration. Stores nothing: the client ID is the signed registration.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function register( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! self::within_limit( 'register', 20 ) ) {
			return self::oauth_error( 'slow_down', 'Too many registrations from this address. Try again in 10 minutes.', 429 );
		}
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$uris = isset( $body['redirect_uris'] ) && is_array( $body['redirect_uris'] ) ? array_values( $body['redirect_uris'] ) : array();
		if ( array() === $uris || count( $uris ) > 5 ) {
			return self::oauth_error( 'invalid_redirect_uri', 'Send 1 to 5 redirect_uris.' );
		}
		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || ! self::redirect_allowed( $uri ) ) {
				return self::oauth_error( 'invalid_redirect_uri', 'Each redirect URI must be https, or http on localhost.' );
			}
		}
		if ( 'none' !== (string) ( $body['token_endpoint_auth_method'] ?? 'none' ) ) {
			return self::oauth_error( 'invalid_client_metadata', 'Only public clients (token_endpoint_auth_method "none") are supported.' );
		}
		$name    = mb_substr( sanitize_text_field( (string) ( $body['client_name'] ?? '' ) ), 0, 80 );
		$payload = array(
			'n' => '' === $name ? 'Unnamed app' : $name,
			'r' => $uris,
			't' => time(),
		);
		return self::no_store(
			new \WP_REST_Response(
				array(
					'client_id'                  => self::sign( 'client', $payload ),
					'client_id_issued_at'        => $payload['t'],
					'client_name'                => $payload['n'],
					'redirect_uris'              => $uris,
					'grant_types'                => array( 'authorization_code', 'refresh_token' ),
					'response_types'             => array( 'code' ),
					'token_endpoint_auth_method' => 'none',
				),
				201
			)
		);
	}

	/**
	 * A client ID: a signed DCR registration, or an https URL to a Client ID Metadata Document.
	 *
	 * @param string $client_id Client ID.
	 * @return array{name: string, redirect_uris: string[], verified_host: ?string}|null
	 */
	public static function client( string $client_id ): ?array {
		$dcr = self::verify( 'client', $client_id );
		if ( is_array( $dcr ) ) {
			return array(
				'name'          => (string) $dcr['n'],
				'redirect_uris' => array_map( 'strval', (array) $dcr['r'] ),
				'verified_host' => null,
			);
		}
		if ( ! str_starts_with( $client_id, 'https://' ) || strlen( $client_id ) > 512 ) {
			return null;
		}
		$cache = 'p21_flareo_cimd_' . md5( $client_id );
		$doc   = get_transient( $cache );
		if ( ! is_array( $doc ) ) {
			if ( ! self::within_limit( 'cimd', 20 ) ) {
				return null;
			}
			// wp_safe_remote_get refuses private and local addresses (SSRF guard). The only outside request
			// OAuth makes, to the address the app itself names (readme: External services).
			$response = wp_safe_remote_get(
				$client_id,
				array(
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => 10240,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				return null;
			}
			$doc = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $doc ) || ( $doc['client_id'] ?? '' ) !== $client_id || ! is_array( $doc['redirect_uris'] ?? null ) ) {
				return null;
			}
			set_transient( $cache, $doc, HOUR_IN_SECONDS );
		}
		return array(
			'name'          => mb_substr( sanitize_text_field( (string) ( $doc['client_name'] ?? '' ) ), 0, 80 ),
			'redirect_uris' => array_values( array_filter( array_map( 'strval', $doc['redirect_uris'] ), array( self::class, 'redirect_allowed' ) ) ),
			'verified_host' => (string) wp_parse_url( $client_id, PHP_URL_HOST ),
		);
	}

	/**
	 * A per-address budget for the public endpoints that cost work (20 per 10 minutes).
	 *
	 * @param string $bucket Bucket name.
	 * @param int    $max    Requests per 10 minutes.
	 */
	private static function within_limit( string $bucket, int $max ): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Hashed only.
		/**
		 * The visitor address the registration budget counts by. Behind a proxy or CDN every request has the
		 * proxy's address; a site that trusts its proxy can return the forwarded one here.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip  = (string) apply_filters( 'p21_flareo_mcp_client_ip', $ip );
		$key = 'p21_flareo_rl_' . $bucket . '_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Redirect URIs: https, or http on a loopback host (desktop clients).
	 *
	 * @param string $uri URI.
	 */
	public static function redirect_allowed( string $uri ): bool {
		$p = wp_parse_url( $uri );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['fragment'] ) ) {
			return false;
		}
		return 'https' === $p['scheme'] || ( 'http' === $p['scheme'] && self::loopback( (string) $p['host'] ) );
	}

	/**
	 * A loopback host.
	 *
	 * @param string $host Host.
	 */
	public static function loopback( string $host ): bool {
		return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/**
	 * Exact match, except a loopback redirect may use any port (RFC 8252 §7.3).
	 *
	 * @param string   $uri        Requested.
	 * @param string[] $registered Registered.
	 */
	public static function redirect_matches( string $uri, array $registered ): bool {
		if ( in_array( $uri, $registered, true ) ) {
			return true;
		}
		$p = wp_parse_url( $uri );
		if ( ! is_array( $p ) || 'http' !== ( $p['scheme'] ?? '' ) || ! self::loopback( (string) ( $p['host'] ?? '' ) ) ) {
			return false;
		}
		$strip = static fn( string $u ): string => (string) preg_replace( '~^(http://[^/:]+)(:\d+)?~', '$1', $u );
		foreach ( $registered as $r ) {
			if ( $strip( $r ) === $strip( $uri ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A one-time authorization code for an approved request.
	 *
	 * @param array<string, mixed> $row client_id, client_name, redirect_uri, code_challenge, resource, scope, user_id.
	 */
	public static function issue_code( array $row ): string {
		$code = 'fc_' . bin2hex( random_bytes( 32 ) );
		set_transient( self::CODE_PREFIX . hash( 'sha256', $code ), $row, self::CODE_TTL );
		return $code;
	}

	/* --------------------------------------------------------------- token */

	/**
	 * The token endpoint: authorization_code (PKCE) and refresh_token (rotated; reuse revokes the grant).
	 *
	 * @param \WP_REST_Request $request Request (form-encoded or JSON).
	 */
	public static function token( \WP_REST_Request $request ): \WP_REST_Response {
		$p     = $request->get_body_params();
		$p     = array() !== $p ? $p : (array) $request->get_json_params();
		$grant = (string) ( $p['grant_type'] ?? '' );
		if ( 'authorization_code' === $grant ) {
			$key = self::CODE_PREFIX . hash( 'sha256', (string) ( $p['code'] ?? '' ) );
			$row = get_transient( $key );
			if ( ! delete_transient( $key ) ) { // Single use: only the request that deletes it goes on, also when the rest fails.
				$row = null;
			}
			if ( ! is_array( $row ) ) {
				return self::oauth_error( 'invalid_grant', 'The code is unknown, used or expired.' );
			}
			$verifier = (string) ( $p['code_verifier'] ?? '' );
			$expected = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url for PKCE.
			if ( 1 !== preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier ) || ! hash_equals( (string) $row['code_challenge'], $expected ) ) {
				return self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
			}
			if ( ( $p['client_id'] ?? '' ) !== $row['client_id'] || ( $p['redirect_uri'] ?? '' ) !== $row['redirect_uri'] ) {
				return self::oauth_error( 'invalid_grant', 'client_id or redirect_uri does not match the code.' );
			}
			if ( isset( $p['resource'] ) && untrailingslashit( (string) $p['resource'] ) !== untrailingslashit( (string) $row['resource'] ) ) {
				return self::oauth_error( 'invalid_target', 'The resource does not match the code.' );
			}
			$user = get_userdata( (int) $row['user_id'] );
			if ( ! $user || ! user_can( $user, Caps::CONNECT ) ) {
				return self::oauth_error( 'invalid_grant', 'The approving user can no longer connect apps.' );
			}
			$grant_id = bin2hex( random_bytes( 8 ) );
			self::make_room( (int) $row['user_id'] );
			return self::issue(
				(int) $row['user_id'],
				$grant_id,
				array(
					'id'          => $grant_id,
					'client_id'   => (string) $row['client_id'],
					'client_name' => (string) $row['client_name'],
					'verified'    => (string) ( $row['verified_host'] ?? '' ),
					'resource'    => (string) $row['resource'],
					'scope'       => self::scope_of( self::access( (array) $row['scope'] ) ),
					'blog'        => get_current_blog_id(), // User meta is network-wide: a grant belongs to one site.
					'created'     => time(),
				)
			);
		}
		if ( 'refresh_token' === $grant ) {
			$found = self::find( (string) ( $p['refresh_token'] ?? '' ), 'refresh' );
			if ( null === $found ) {
				return self::oauth_error( 'invalid_grant', 'The refresh token is unknown, used or expired.' );
			}
			list( $user_id, $grant_id, $row ) = $found;
			if ( ( $p['client_id'] ?? $row['client_id'] ) !== $row['client_id'] ) {
				return self::oauth_error( 'invalid_grant', 'client_id does not match.' );
			}
			if ( ! user_can( $user_id, Caps::CONNECT ) ) {
				self::revoke_grant( $user_id, $grant_id );
				return self::oauth_error( 'invalid_grant', 'The user can no longer connect apps.' );
			}
			return self::issue( $user_id, $grant_id, $row );
		}
		return self::oauth_error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	/**
	 * A new access + refresh pair for a grant.
	 *
	 * @param int                  $user_id  User.
	 * @param string               $grant_id Grant.
	 * @param array<string, mixed> $row      Grant data.
	 */
	private static function issue( int $user_id, string $grant_id, array $row ): \WP_REST_Response {
		$access           = 'fat_' . $user_id . '_' . $grant_id . '_' . bin2hex( random_bytes( 24 ) );
		$refresh          = 'frt_' . $user_id . '_' . $grant_id . '_' . bin2hex( random_bytes( 24 ) );
		$row['access']    = self::digest( $access );
		$row['access_x']  = time() + self::ACCESS_TTL;
		$row['used']      = $row['refresh'] ?? null; // The previous refresh token: seeing it again means it was copied.
		$row['refresh']   = self::digest( $refresh );
		$row['refresh_x'] = time() + self::REFRESH_TTL;
		update_user_meta( $user_id, self::GRANT_META . $grant_id, $row );
		return self::no_store(
			new \WP_REST_Response(
				array(
					'access_token'  => $access,
					'token_type'    => 'Bearer',
					'expires_in'    => self::ACCESS_TTL,
					'refresh_token' => $refresh,
					'scope'         => implode( ' ', self::scope_of( self::access( (array) $row['scope'] ) ) ),
				)
			)
		);
	}

	/**
	 * Look a token up by the user and grant it names, then compare its HMAC.
	 *
	 * @param string $token Token.
	 * @param string $kind  access|refresh.
	 * @return array{0: int, 1: string, 2: array<string, mixed>}|null
	 */
	private static function find( string $token, string $kind ): ?array {
		$prefix = 'access' === $kind ? 'fat' : 'frt';
		if ( 1 !== preg_match( '/^' . $prefix . '_(\d+)_([a-f0-9]{16})_[a-f0-9]{48}$/', $token, $m ) ) {
			return null;
		}
		$user_id  = (int) $m[1];
		$grant_id = $m[2];
		$row      = get_user_meta( $user_id, self::GRANT_META . $grant_id, true );
		if ( ! is_array( $row ) || ! self::this_site( $row ) ) {
			return null;
		}
		$digest = self::digest( $token );
		if ( 'refresh' === $kind && is_string( $row['used'] ?? null ) && hash_equals( $row['used'], $digest ) ) {
			self::revoke_grant( $user_id, $grant_id ); // A rotated refresh token came back: revoke the grant.
			return null;
		}
		if ( ! hash_equals( (string) ( $row[ $kind ] ?? '' ), $digest ) || time() >= (int) ( $row[ $kind . '_x' ] ?? 0 ) ) {
			return null;
		}
		$row['id'] = $grant_id;
		return array( $user_id, $grant_id, $row );
	}

	/**
	 * RFC 7009 revocation: always 200.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function revoke( \WP_REST_Request $request ): \WP_REST_Response {
		$token = (string) ( $request->get_param( 'token' ) ?? '' );
		$found = self::find( $token, str_starts_with( $token, 'frt_' ) ? 'refresh' : 'access' );
		if ( null !== $found ) {
			self::revoke_grant( $found[0], $found[1] );
		}
		return self::no_store( new \WP_REST_Response( null, 200 ) );
	}

	/* ---------------------------------------------------- connected apps */

	/**
	 * Connected apps, for one user or everyone, newest first. Never the token digests.
	 *
	 * @param int $user_id A user, or 0 for every user.
	 * @return list<array<string, mixed>>
	 */
	public static function grants( int $user_id = 0 ): array {
		global $wpdb;
		$like = $wpdb->esc_like( self::GRANT_META ) . '%';
		$rows = $user_id
			? $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $user_id, $like ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			: $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$g = maybe_unserialize( (string) $r['meta_value'] );
			if ( ! is_array( $g ) || ! self::this_site( $g ) ) {
				continue;
			}
			$user  = get_userdata( (int) $r['user_id'] );
			$out[] = array(
				'id'          => substr( (string) $r['meta_key'], strlen( self::GRANT_META ) ),
				'user_id'     => (int) $r['user_id'],
				'user'        => $user ? $user->display_name : '',
				'client_name' => (string) ( $g['client_name'] ?? '' ),
				'verified'    => (string) ( $g['verified'] ?? '' ),
				'scope'       => self::access( (array) ( $g['scope'] ?? array() ) ), // D22: read, edit.
				'created'     => (int) ( $g['created'] ?? 0 ),
				'last_used'   => (int) get_user_meta( (int) $r['user_id'], self::USED_META . substr( (string) $r['meta_key'], strlen( self::GRANT_META ) ), true ),
				'expires'     => (int) ( $g['refresh_x'] ?? 0 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => $b['created'] <=> $a['created'] );
		return $out;
	}

	/**
	 * A grant's access words, from its stored scopes: read, edit (in that order). Old development scopes
	 * (the Permanent and drafts ones) mean nothing now (D20, D21).
	 *
	 * @param array<int, mixed> $scope Stored scopes (or access words).
	 * @return list<string>
	 */
	public static function access( array $scope ): array {
		$out = array();
		foreach ( $scope as $s ) {
			$word = self::ACCESS[ (string) $s ] ?? ( in_array( $s, array( 'read', 'edit' ), true ) ? (string) $s : null );
			if ( null !== $word ) {
				$out[ $word ] = true;
			}
		}
		return array_values( array_intersect( array( 'read', 'edit' ), array_keys( $out ) ) );
	}

	/**
	 * The scopes a grant stores for access words.
	 *
	 * @param array<int, string> $access read, edit.
	 * @return list<string>
	 */
	public static function scope_of( array $access ): array {
		return array_values( array_filter( self::SCOPES, static fn( string $s ): bool => in_array( self::ACCESS[ $s ], $access, true ) ) );
	}

	/**
	 * Change a connected app's access (D22): read, edit or both. It applies on the app's next call (every call
	 * reads the grant again); its tokens stay.
	 *
	 * @param int                $user_id  User.
	 * @param string             $grant_id Grant.
	 * @param array<int, string> $access   read, edit (at least one).
	 * @return array<string, mixed>|null The app as grants() lists it, or null when it isn't connected here.
	 */
	public static function set_access( int $user_id, string $grant_id, array $access ): ?array {
		$access = self::access( $access );
		if ( array() === $access || 1 !== preg_match( '/^[a-f0-9]{16}$/', $grant_id ) ) {
			return null;
		}
		$row = get_user_meta( $user_id, self::GRANT_META . $grant_id, true );
		if ( ! is_array( $row ) || ! self::this_site( $row ) ) {
			return null;
		}
		$row['scope'] = self::scope_of( $access );
		update_user_meta( $user_id, self::GRANT_META . $grant_id, $row );
		foreach ( self::grants( $user_id ) as $app ) {
			if ( $app['id'] === $grant_id ) {
				return $app;
			}
		}
		return null;
	}

	/**
	 * Disconnect one app.
	 *
	 * @param int    $user_id  User.
	 * @param string $grant_id Grant.
	 */
	public static function revoke_grant( int $user_id, string $grant_id ): bool {
		if ( 1 !== preg_match( '/^[a-f0-9]{16}$/', $grant_id ) ) {
			return false;
		}
		$row = get_user_meta( $user_id, self::GRANT_META . $grant_id, true );
		if ( ! is_array( $row ) || ! self::this_site( $row ) || ! delete_user_meta( $user_id, self::GRANT_META . $grant_id ) ) {
			return false;
		}
		delete_user_meta( $user_id, self::USED_META . $grant_id );
		return true;
	}

	/**
	 * Whether a grant belongs to the current site (multisite: user meta is shared by the whole network).
	 *
	 * @param array<string, mixed> $grant Grant.
	 */
	public static function this_site( array $grant ): bool {
		return ! is_multisite() || (int) ( $grant['blog'] ?? 1 ) === get_current_blog_id();
	}

	/**
	 * Whether an app (a grant) is still connected for this user.
	 *
	 * @param int    $user_id  User.
	 * @param string $grant_id Grant.
	 */
	public static function connected( int $user_id, string $grant_id ): bool {
		$row = 1 === preg_match( '/^[a-f0-9]{16}$/', $grant_id ) ? get_user_meta( $user_id, self::GRANT_META . $grant_id, true ) : null;
		return is_array( $row ) && self::this_site( $row );
	}

	/**
	 * Disconnect every app of every user (the kill switch).
	 */
	public static function revoke_all(): int {
		global $wpdb;
		// Row by row through delete_user_meta(), so each user's cached meta goes too, on any object cache
		// (a group flush isn't supported everywhere, and a stale cached grant would be written back on refresh).
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( self::GRANT_META ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n    = 0;
		foreach ( (array) $rows as $r ) {
			$n += self::revoke_grant( (int) $r['user_id'], substr( (string) $r['meta_key'], strlen( self::GRANT_META ) ) ) ? 1 : 0;
		}
		return $n;
	}

	/**
	 * Keep a user under GRANT_CAP: drop the least recently used grants.
	 *
	 * @param int $user_id User.
	 */
	private static function make_room( int $user_id ): void {
		$grants = self::grants( $user_id );
		if ( count( $grants ) < self::GRANT_CAP ) {
			return;
		}
		usort( $grants, static fn( array $a, array $b ): int => max( $a['last_used'], $a['created'] ) <=> max( $b['last_used'], $b['created'] ) );
		foreach ( array_slice( $grants, 0, count( $grants ) - self::GRANT_CAP + 1 ) as $old ) {
			self::revoke_grant( $user_id, (string) $old['id'] );
		}
	}

	/**
	 * Daily: grants whose refresh token expired can never be used again.
	 */
	public static function delete_expired(): int {
		$n = 0;
		foreach ( self::grants() as $g ) {
			if ( $g['expires'] > 0 && $g['expires'] < time() && self::revoke_grant( (int) $g['user_id'], (string) $g['id'] ) ) {
				++$n;
			}
		}
		return $n;
	}

	/* --------------------------------------------------- bearer on the route */

	/**
	 * Whether this request is for the MCP endpoint (pretty or ?rest_route=).
	 */
	public static function is_mcp_request(): bool {
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
		$route = isset( $_GET['rest_route'] ) ? (string) wp_unslash( $_GET['rest_route'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only.
		$path  = (string) wp_parse_url( self::resource(), PHP_URL_PATH );
		return untrailingslashit( (string) wp_parse_url( $uri, PHP_URL_PATH ) ) === untrailingslashit( $path ) || '/' . Server::NS . '/' . Server::ROUTE === untrailingslashit( $route );
	}

	/**
	 * The bearer token, wherever this host left it (S-M4): Authorization, its two REDIRECT_ copies,
	 * getallheaders(), then X-Flareo-Authorization. Never the query string.
	 */
	public static function bearer(): ?string {
		$candidates = array(
			$_SERVER['HTTP_AUTHORIZATION'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Matched against a strict pattern below.
			$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		);
		if ( function_exists( 'getallheaders' ) ) {
			$h            = array_change_key_case( (array) getallheaders(), CASE_LOWER );
			$candidates[] = $h['authorization'] ?? null;
		}
		$candidates[] = $_SERVER['HTTP_X_FLAREO_AUTHORIZATION'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		foreach ( $candidates as $value ) {
			if ( is_string( $value ) && 1 === preg_match( '/^Bearer\s+(f(?:at|rt)_[A-Za-z0-9_]+)$/', trim( $value ), $m ) ) {
				return $m[1];
			}
		}
		return null;
	}

	/**
	 * Bearer auth on the MCP route only: a valid access token logs its user in.
	 *
	 * @param int|false $user_id User so far.
	 * @return int|false
	 */
	public static function bearer_user( $user_id ) {
		if ( ! self::is_mcp_request() ) {
			return $user_id;
		}
		$token = self::bearer();
		if ( null === $token ) {
			return $user_id;
		}
		$found = self::find( $token, 'access' );
		if ( null === $found || untrailingslashit( (string) $found[2]['resource'] ) !== untrailingslashit( self::resource() ) || ! user_can( $found[0], Caps::CONNECT ) ) {
			self::$bad_token = true;
			return false; // A bad bearer never falls back to a cookie.
		}
		self::$grant = $found[2];
		if ( (int) get_user_meta( $found[0], self::USED_META . $found[1], true ) < time() - 5 * MINUTE_IN_SECONDS ) {
			update_user_meta( $found[0], self::USED_META . $found[1], time() ); // At most one write per 5 minutes, never the grant itself.
		}
		return $found[0];
	}

	/**
	 * The current request's grant (null without one).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function grant(): ?array {
		return self::$grant;
	}

	/**
	 * Tests only: act as a grant.
	 *
	 * @param array<string, mixed>|null $grant Grant.
	 */
	public static function set_grant( ?array $grant ): void {
		self::$grant = $grant;
	}

	/**
	 * Requests per minute, per connected app (the Safety card's setting). 429 with Retry-After past it.
	 *
	 * @param mixed            $result  Earlier result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function rate_limit( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The hook passes it.
		if ( null !== $result || null === self::$grant || '/' . Server::NS . '/' . Server::ROUTE !== untrailingslashit( $request->get_route() ) ) {
			return $result;
		}
		$key = 'p21_flareo_mcp_rpm_' . self::$grant['id'] . '_' . intdiv( time(), 60 );
		$n   = (int) get_transient( $key ) + 1;
		set_transient( $key, $n, 2 * MINUTE_IN_SECONDS );
		if ( $n > (int) Mcp_Options::get( 'rate_per_minute' ) ) {
			$response = new \WP_REST_Response(
				array(
					'code'    => 'rate_limited',
					'message' => __( 'Too many requests from this app. Try again in a minute.', 'flareo' ),
				),
				429
			);
			$response->header( 'Retry-After', (string) ( 60 - time() % 60 ) );
			return $response;
		}
		return $result;
	}

	/**
	 * The RFC 9728 / RFC 6750 challenge on 401s from the MCP route.
	 *
	 * @param \WP_HTTP_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return mixed
	 */
	public static function challenge( $response, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The hook passes it.
		if ( ! $response instanceof \WP_HTTP_Response || '/' . Server::NS . '/' . Server::ROUTE !== untrailingslashit( $request->get_route() ) ) {
			return $response;
		}
		if ( ( self::$bad_token || Server::untrusted() ) && 403 === $response->get_status() ) { // D18: another plugin's sign-in is no sign-in here.
			$response->set_status( 401 );
		}
		if ( 401 === $response->get_status() ) {
			$value = sprintf( 'Bearer resource_metadata="%s", scope="%s"', self::resource_metadata_url(), implode( ' ', self::SCOPES ) );
			if ( self::$bad_token ) {
				$value .= ', error="invalid_token"';
			}
			$response->header( 'WWW-Authenticate', $value );
		}
		return $response;
	}

	/* --------------------------------------------------------------- helpers */

	/**
	 * An HMAC of a token under a key from this site's salts.
	 *
	 * @param string $token Token.
	 */
	private static function digest( string $token ): string {
		return hash_hmac( 'sha256', $token, wp_salt( 'auth' ) . 'flareo-oauth-token' );
	}

	/**
	 * A signed, URL-safe blob (the stateless DCR client ID).
	 *
	 * @param string               $purpose Purpose, part of the key.
	 * @param array<string, mixed> $payload Data.
	 */
	public static function sign( string $purpose, array $payload ): string {
		$body = rtrim( strtr( base64_encode( (string) wp_json_encode( $payload ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url.
		return 'fc1.' . $body . '.' . substr( hash_hmac( 'sha256', $body, wp_salt( 'auth' ) . 'flareo-' . $purpose ), 0, 32 );
	}

	/**
	 * Check a signed blob.
	 *
	 * @param string $purpose Purpose.
	 * @param string $blob    Blob.
	 * @return array<string, mixed>|null
	 */
	private static function verify( string $purpose, string $blob ): ?array {
		if ( 1 !== preg_match( '/^fc1\.([A-Za-z0-9_-]+)\.([a-f0-9]{32})$/', $blob, $m ) ) {
			return null;
		}
		if ( ! hash_equals( substr( hash_hmac( 'sha256', $m[1], wp_salt( 'auth' ) . 'flareo-' . $purpose ), 0, 32 ), $m[2] ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $m[1], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url.
		return is_array( $data ) ? $data : null;
	}

	/**
	 * RFC 6749 §5.2 error.
	 *
	 * @param string $code   Error code.
	 * @param string $desc   Description.
	 * @param int    $status HTTP status.
	 */
	private static function oauth_error( string $code, string $desc, int $status = 400 ): \WP_REST_Response {
		return self::no_store(
			new \WP_REST_Response(
				array(
					'error'             => $code,
					'error_description' => $desc,
				),
				$status
			)
		);
	}

	/**
	 * Token responses are never cached.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private static function no_store( \WP_REST_Response $response ): \WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}
}
