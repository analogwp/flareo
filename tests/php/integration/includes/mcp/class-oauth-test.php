<?php
/**
 * OAuth for MCP clients (S-M2 productised): registration, the approve request, PKCE, refresh rotation,
 * revocation, the grant cap, the bearer reader order.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Consent;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * OAuth.
 *
 * @covers \P21\Flareo\Mcp\OAuth
 * @covers \P21\Flareo\Mcp\Consent
 */
final class OAuth_Test extends Integration_Test_Case {

	private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

	/**
	 * The request's server vars, put back.
	 *
	 * @var array<string, mixed>
	 */
	private array $server = array();

	public function set_up(): void {
		parent::set_up();
		$this->server           = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 1, 250 );
		OAuth::set_grant( null );
	}

	public function tear_down(): void {
		$_SERVER = $this->server;
		OAuth::set_grant( null );
		parent::tear_down();
	}

	/**
	 * A POST to an OAuth endpoint.
	 *
	 * @param string               $method register|token|revoke.
	 * @param array<string, mixed> $body   Body.
	 * @param bool                 $json   JSON (register) or form (token, revoke).
	 */
	private function call( string $method, array $body, bool $json = false ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/flareo/v1/oauth/' . $method );
		if ( $json ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		} else {
			$request->set_body_params( $body );
		}
		return OAuth::$method( $request );
	}

	/**
	 * A registered client ID.
	 */
	private function client(): string {
		$r = $this->call(
			'register',
			array(
				'client_name'   => 'Claude',
				'redirect_uris' => array( self::REDIRECT ),
			),
			true
		);
		$this->assertSame( 201, $r->get_status() );
		return (string) $r->get_data()['client_id'];
	}

	/**
	 * A verifier and its S256 challenge.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function pkce(): array {
		$verifier = str_repeat( 'v', 50 );
		return array( $verifier, rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Tokens for the current user.
	 *
	 * @param list<string> $scope Scopes.
	 * @return array<string, mixed>
	 */
	private function tokens( array $scope = array( 'flareo.read', 'flareo.edit' ) ): array {
		$client                       = $this->client();
		list( $verifier, $challenge ) = self::pkce();
		$code                         = OAuth::issue_code(
			array(
				'client_id'      => $client,
				'client_name'    => 'Claude',
				'verified_host'  => null,
				'redirect_uri'   => self::REDIRECT,
				'code_challenge' => $challenge,
				'resource'       => OAuth::resource(),
				'scope'          => $scope,
				'user_id'        => get_current_user_id(),
			)
		);
		$r                            = $this->call(
			'token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $verifier,
				'client_id'     => $client,
				'redirect_uri'  => self::REDIRECT,
			)
		);
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		$this->assertSame( 'no-store', $r->get_headers()['Cache-Control'] );
		return $r->get_data() + array( 'client_id' => $client );
	}

	public function test_registration_is_signed_and_checked(): void {
		$id = $this->client();
		$this->assertStringStartsWith( 'fc1.', $id );
		$this->assertSame( 'Claude', OAuth::client( $id )['name'] );
		$this->assertNull( OAuth::client( $id . 'x' ), 'a changed signature' );
		$bad = $this->call( 'register', array( 'redirect_uris' => array( 'http://evil.example/cb' ) ), true );
		$this->assertSame( 400, $bad->get_status() );
		$this->assertSame( 'invalid_redirect_uri', $bad->get_data()['error'] );
		$this->assertSame(
			400,
			$this->call(
				'register',
				array(
					'redirect_uris'              => array( self::REDIRECT ),
					'token_endpoint_auth_method' => 'client_secret_basic',
				),
				true
			)->get_status()
		);
		$this->assertTrue( OAuth::redirect_allowed( 'http://127.0.0.1:33418/callback' ), 'loopback for desktop apps' );
	}

	public function test_registration_is_capped_per_address(): void {
		for ( $i = 0; $i < 19; $i++ ) {
			$this->client();
		}
		$r = $this->call( 'register', array( 'redirect_uris' => array( self::REDIRECT ) ), true );
		$this->assertSame( 201, $r->get_status(), 'the 20th' );
		$this->assertSame( 429, $this->call( 'register', array( 'redirect_uris' => array( self::REDIRECT ) ), true )->get_status(), 'the 21st within 10 minutes' );
		add_filter( 'p21_flareo_mcp_client_ip', static fn() => '198.51.100.77' ); // A site behind a trusted proxy.
		$this->assertSame( 201, $this->call( 'register', array( 'redirect_uris' => array( self::REDIRECT ) ), true )->get_status(), 'counted by the filtered address' );
	}

	public function test_the_authorization_request_is_validated(): void {
		$client              = $this->client();
		list( , $challenge ) = self::pkce();
		$good                = array(
			'client_id'             => $client,
			'redirect_uri'          => self::REDIRECT,
			'response_type'         => 'code',
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
			'state'                 => 'xyz',
			'scope'                 => 'flareo.read flareo.write',
		);
		$req                 = Consent::validate( $good );
		$this->assertIsArray( $req );
		$this->assertArrayNotHasKey( 'scope', $req, 'D22: what the app asks for doesn\'t limit the choice' );
		$this->assertIsString( Consent::validate( array( 'client_id' => 'nope' ) + $good ), 'unknown app: shown here, never redirected' );
		$this->assertIsString( Consent::validate( array( 'redirect_uri' => 'https://claude.ai/other' ) + $good ), 'a return address not registered' );
		$this->assertSame( 'invalid_request', Consent::validate( array( 'code_challenge_method' => 'plain' ) + $good )['error'] );
		$this->assertSame( 'invalid_target', Consent::validate( array( 'resource' => 'https://other.example/mcp' ) + $good )['error'] );
		$this->assertIsArray( Consent::validate( array( 'scope' => 'admin' ) + $good ), 'an unknown scope is ignored, not an error' );
	}

	/**
	 * D22: Read and Edit are two boxes, both ticked by default; none ticked is refused; old development scopes
	 * mean nothing; an app's access changes on its next call.
	 */
	public function test_read_and_edit_scopes_and_changing_them(): void {
		$this->assertSame( array( 'read', 'edit' ), Consent::ticked( array( 'read' => '1', 'edit' => '1' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 'read' ), Consent::ticked( array( 'read' => '1' ) ) );
		$this->assertSame( array( 'edit' ), Consent::ticked( array( 'edit' => '1' ) ) );
		$this->assertSame( array(), Consent::ticked( array( 'approve' => '1' ) ), 'none ticked: the screen asks again' );
		$this->assertSame( array( 'flareo.read', 'flareo.edit' ), OAuth::SCOPES );
		$this->assertSame( array( 'read', 'edit' ), OAuth::access( array( 'flareo.edit', 'flareo.destructive', 'flareo.read', 'flareo.drafts' . '_only' ) ), 'the old Permanent and drafts scopes are ignored' );
		$this->assertSame( array( 'edit' ), OAuth::access( array( 'flareo.write' ) ), '1.1 development grants: write is edit' );

		$t = $this->tokens( array( 'flareo.read' ) );
		$this->assertSame( 'flareo.read', $t['scope'] );
		$app = OAuth::grants( get_current_user_id() )[0];
		$this->assertSame( array( 'read' ), $app['scope'] );
		$this->assertNull( OAuth::set_access( get_current_user_id(), $app['id'], array() ), 'at least one' );
		$this->assertSame( array( 'read', 'edit' ), OAuth::set_access( get_current_user_id(), $app['id'], array( 'edit', 'read' ) )['scope'] );

		$_SERVER['REQUEST_URI']        = (string) wp_parse_url( OAuth::resource(), PHP_URL_PATH );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $t['access_token'];
		$this->assertSame( get_current_user_id(), OAuth::bearer_user( false ) );
		$this->assertSame( array( 'read', 'edit' ), \P21\Flareo\Mcp\Context::scopes(), 'the next call has the new access, same token' );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		OAuth::set_grant( null );
	}

	public function test_code_exchange_needs_pkce_and_is_single_use(): void {
		$client                       = $this->client();
		list( $verifier, $challenge ) = self::pkce();
		$row                          = array(
			'client_id'      => $client,
			'client_name'    => 'Claude',
			'redirect_uri'   => self::REDIRECT,
			'code_challenge' => $challenge,
			'resource'       => OAuth::resource(),
			'scope'          => array( 'flareo.read' ),
			'user_id'        => get_current_user_id(),
		);
		$body                         = array(
			'grant_type'   => 'authorization_code',
			'client_id'    => $client,
			'redirect_uri' => self::REDIRECT,
		);
		$this->assertSame(
			'invalid_grant',
			$this->call(
				'token',
				array(
					'code'          => OAuth::issue_code( $row ),
					'code_verifier' => str_repeat( 'w', 50 ),
				) + $body
			)->get_data()['error'],
			'wrong verifier'
		);
		$code = OAuth::issue_code( $row );
		$this->assertSame(
			200,
			$this->call(
				'token',
				array(
					'code'          => $code,
					'code_verifier' => $verifier,
				) + $body
			)->get_status()
		);
		$this->assertSame(
			'invalid_grant',
			$this->call(
				'token',
				array(
					'code'          => $code,
					'code_verifier' => $verifier,
				) + $body
			)->get_data()['error'],
			'used twice'
		);
	}

	public function test_refresh_rotates_and_reuse_revokes(): void {
		$t     = $this->tokens();
		$first = $this->call(
			'token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $t['refresh_token'],
			)
		);
		$this->assertSame( 200, $first->get_status() );
		$this->assertNotSame( $t['refresh_token'], $first->get_data()['refresh_token'] );
		$this->assertCount( 1, OAuth::grants( get_current_user_id() ) );
		$reuse = $this->call(
			'token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $t['refresh_token'],
			)
		);
		$this->assertSame( 'invalid_grant', $reuse->get_data()['error'] );
		$this->assertCount( 0, OAuth::grants( get_current_user_id() ), 'a copied refresh token revokes the grant' );
	}

	public function test_bearer_logs_in_on_the_mcp_route_only(): void {
		$t                             = $this->tokens( array( 'flareo.read' ) );
		$user                          = get_current_user_id();
		$_SERVER['REQUEST_URI']        = (string) wp_parse_url( OAuth::resource(), PHP_URL_PATH );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $t['access_token'];
		$this->assertSame( $user, OAuth::bearer_user( false ) );
		$this->assertSame( array( 'flareo.read' ), OAuth::grant()['scope'] );
		$this->assertSame( 'Claude', \P21\Flareo\Mcp\Context::client()['name'] );
		$grant = OAuth::grant();
		$this->assertGreaterThan( time() - 5, (int) get_user_meta( $user, OAuth::USED_META . $grant['id'], true ), 'last used: its own meta' );
		$this->assertArrayNotHasKey( 'last_used', (array) get_user_meta( $user, OAuth::GRANT_META . $grant['id'], true ), 'the grant itself is not rewritten (no race with a refresh)' );
		$this->assertGreaterThan( 0, OAuth::grants( $user )[0]['last_used'] );

		OAuth::set_grant( null );
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
		$this->assertFalse( OAuth::bearer_user( false ), 'never on other routes' );

		$_SERVER['REQUEST_URI'] = (string) wp_parse_url( OAuth::resource(), PHP_URL_PATH );
		// Change the last hex digit (always: a token that already ends in 0 stayed valid, 1 run in 16).
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . substr( $t['access_token'], 0, -1 ) . ( '0' === substr( $t['access_token'], -1 ) ? '1' : '0' );
		$this->assertFalse( OAuth::bearer_user( 7 ), 'a bad bearer never falls back to the cookie user' );
	}

	public function test_bearer_reader_order_and_no_query_string(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_FLAREO_AUTHORIZATION'] );
		$token                = 'fat_1_0123456789abcdef_' . str_repeat( 'a', 48 );
		$_GET['access_token'] = $token;
		$this->assertNull( OAuth::bearer(), 'a token in the query string is never read' );
		unset( $_GET['access_token'] );
		$_SERVER['HTTP_X_FLAREO_AUTHORIZATION'] = 'Bearer ' . $token;
		$this->assertSame( $token, OAuth::bearer(), 'the fallback header (hosts that strip Authorization)' );
		$_SERVER['REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer fat_2_0123456789abcdef_' . str_repeat( 'b', 48 );
		$this->assertStringStartsWith( 'fat_2_', OAuth::bearer() );
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer fat_3_0123456789abcdef_' . str_repeat( 'c', 48 );
		$this->assertStringStartsWith( 'fat_3_', OAuth::bearer() );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer fat_4_0123456789abcdef_' . str_repeat( 'd', 48 );
		$this->assertStringStartsWith( 'fat_4_', OAuth::bearer(), 'Authorization first' );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic abc';
		$this->assertStringStartsWith( 'fat_3_', OAuth::bearer(), 'a non-bearer Authorization is skipped' );
	}

	public function test_revoke_and_the_grant_cap(): void {
		$t = $this->tokens();
		$this->assertSame( 200, $this->call( 'revoke', array( 'token' => $t['refresh_token'] ) )->get_status() );
		$this->assertCount( 0, OAuth::grants( get_current_user_id() ) );
		$this->assertSame( 200, $this->call( 'revoke', array( 'token' => 'nonsense' ) )->get_status(), 'always 200 (RFC 7009)' );

		for ( $i = 0; $i < OAuth::GRANT_CAP + 2; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . $i; // Past the registration cap per address.
			$this->tokens();
		}
		$this->assertCount( OAuth::GRANT_CAP, OAuth::grants( get_current_user_id() ), 'the oldest are dropped' );
		$listed = OAuth::grants( get_current_user_id() )[0];
		$this->assertArrayNotHasKey( 'access', $listed, 'never a token digest' );
		$this->assertSame( 'Claude', $listed['client_name'] );
	}

	public function test_revoke_all_clears_each_users_cached_grants(): void {
		$this->tokens();
		$user = get_current_user_id();
		$this->assertCount( 1, OAuth::grants( $user ) );
		get_user_meta( $user ); // Cached.
		$this->assertNotFalse( wp_cache_get( $user, 'user_meta' ) );
		$this->assertSame( 1, OAuth::revoke_all() );
		$this->assertFalse( wp_cache_get( $user, 'user_meta' ), 'per user, not a group flush (unsupported on some object caches)' );
		$this->assertSame( array(), array_filter( array_keys( get_user_meta( $user ) ), static fn( $k ) => str_starts_with( (string) $k, OAuth::GRANT_META ) ) );
	}

	public function test_request_errors_are_shown_on_the_site_never_redirected(): void {
		$client              = $this->client();
		list( , $challenge ) = self::pkce();
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'client_id'             => $client,
			'redirect_uri'          => self::REDIRECT,
			'response_type'         => 'token', // Unsupported: an error the old code sent to the app's address.
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
		);
		$redirected                = '';
		add_filter(
			'wp_redirect',
			static function ( $to ) use ( &$redirected ) {
				$redirected = $to;
				throw new \RuntimeException( 'redirect' );
			}
		);
		add_filter(
			'status_header',
			static function ( $header, $code ) {
				throw new \RuntimeException( 'page ' . $code );
			},
			10,
			2
		);
		try {
			Consent::handle();
			$this->fail( 'handle() always stops' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'page 400', $e->getMessage(), 'an error page here, before login' );
		} finally {
			$_GET = array();
		}
		$this->assertSame( '', $redirected, 'never a redirect to a self-registered address (RFC 9700 §4.11.2)' );
	}

	public function test_expired_grants_are_deleted_daily(): void {
		$this->tokens();
		$grant             = OAuth::grants( get_current_user_id() )[0];
		$meta              = get_user_meta( get_current_user_id(), OAuth::GRANT_META . $grant['id'], true );
		$meta['refresh_x'] = time() - 1;
		update_user_meta( get_current_user_id(), OAuth::GRANT_META . $grant['id'], $meta );
		$this->assertSame( 1, OAuth::delete_expired() );
		$this->assertCount( 0, OAuth::grants( get_current_user_id() ) );
	}

	public function test_metadata(): void {
		$this->assertSame( OAuth::resource(), OAuth::resource_metadata()['resource'] );
		$this->assertSame( rest_url( 'flareo/v1/mcp' ), OAuth::resource() );
		$meta = OAuth::server_metadata();
		$this->assertSame( array( 'S256' ), $meta['code_challenge_methods_supported'] );
		$this->assertSame( array( 'none' ), $meta['token_endpoint_auth_methods_supported'] );
		$this->assertTrue( $meta['client_id_metadata_document_supported'] );
		$this->assertStringEndsWith( '/flareo-oauth/authorize', $meta['authorization_endpoint'] );
	}

	public function test_a_user_who_cannot_connect_gets_no_token(): void {
		$t = $this->tokens();
		( new \WP_User( get_current_user_id() ) )->set_role( 'subscriber' );
		$r = $this->call(
			'token',
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $t['refresh_token'],
			)
		);
		$this->assertSame( 'invalid_grant', $r->get_data()['error'] );
		$this->assertCount( 0, OAuth::grants( get_current_user_id() ), 'and the grant is gone' );
	}
}
