<?php
/**
 * Flareo's MCP server on the real WordPress.org MCP Adapter (pinned to Mcp_Adapter::TESTED in CI; the weekly
 * workflow runs the latest release). The JSON-RPC requests go through the adapter's own REST transport.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Adapter;

use P21\Flareo\Features;
use P21\Flareo\Mcp\Mcp_Adapter;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Context;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Server;

/**
 * Real adapter.
 *
 * @covers \P21\Flareo\Mcp\Server
 * @covers \P21\Flareo\Mcp\OAuth
 */
final class Adapter_Server_Test extends \WP_UnitTestCase {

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
		Server::reset();
		parent::tear_down();
	}

	/**
	 * One JSON-RPC request to /flareo/v1/mcp.
	 *
	 * @param string               $method  Method.
	 * @param array<string, mixed> $params  Params.
	 * @param string|null          $session Mcp-Session-Id.
	 */
	private function rpc( string $method, array $params = array(), ?string $session = null ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/' . Server::NS . '/' . Server::ROUTE );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'accept', 'application/json, text/event-stream' );
		if ( null !== $session ) {
			$request->set_header( 'mcp-session-id', $session );
			$request->set_header( 'mcp-protocol-version', '2025-06-18' );
		}
		$body = array(
			'jsonrpc' => '2.0',
			'id'      => wp_rand( 1, 99999 ),
			'method'  => $method,
		);
		if ( array() !== $params ) {
			$body['params'] = $params;
		}
		$request->set_body( (string) wp_json_encode( $body ) );
		// As serve_request() does: rest_post_dispatch adds the 401 challenge. Data as the app reads it.
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( rest_get_server()->dispatch( $request ) ), rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's filter.
		$response->set_data( json_decode( (string) wp_json_encode( $response->get_data() ), true ) );
		return $response;
	}

	/**
	 * initialize, then the session ID.
	 */
	private function session(): string {
		$r = $this->rpc(
			'initialize',
			array(
				'protocolVersion' => '2025-06-18',
				'capabilities'    => new \stdClass(),
				'clientInfo'      => array(
					'name'    => 'flareo-tests',
					'version' => '1',
				),
			)
		);
		$this->assertSame( 200, $r->get_status(), (string) wp_json_encode( $r->get_data() ) );
		$this->assertSame( 'Flareo AI', $r->get_data()['result']['serverInfo']['name'] ?? null, (string) wp_json_encode( $r->get_data() ) );
		$headers = array_change_key_case( $r->get_headers() );
		$this->assertArrayHasKey( 'mcp-session-id', $headers );
		return (string) $headers['mcp-session-id'];
	}

	/**
	 * Tool names from tools/list.
	 *
	 * @return list<string>
	 */
	private function tool_names( string $session ): array {
		$r = $this->rpc( 'tools/list', array(), $session );
		$this->assertSame( 200, $r->get_status() );
		$names = array_column( (array) ( $r->get_data()['result']['tools'] ?? array() ), 'name' );
		sort( $names );
		return $names;
	}

	/**
	 * The structured content of a tools/call result.
	 *
	 * @param array<string, mixed> $r The JSON-RPC response.
	 * @return array<string, mixed>
	 */
	private function structured( array $r ): array {
		$this->assertFalse( (bool) ( $r['result']['isError'] ?? isset( $r['error'] ) ), (string) wp_json_encode( $r ) );
		$result = (array) ( $r['result'] ?? array() );
		if ( isset( $result['structuredContent'] ) ) {
			return (array) json_decode( (string) wp_json_encode( $result['structuredContent'] ), true );
		}
		return (array) json_decode( (string) ( $result['content'][0]['text'] ?? '' ), true );
	}

	/**
	 * A tool's structured result (or its error).
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>
	 */
	private function call_tool( string $session, string $name, array $args ): array {
		$r = $this->rpc(
			'tools/call',
			array(
				'name'      => $name,
				'arguments' => array() === $args ? new \stdClass() : $args,
			),
			$session
		);
		return (array) $r->get_data();
	}

	public function test_the_adapter_is_the_tested_one_and_ready(): void {
		$this->assertTrue( Mcp_Adapter::ready() );
		$this->assertTrue( Features::loaded( 'mcp' ) );
		$this->assertTrue( version_compare( Mcp_Adapter::running_version(), Mcp_Adapter::TESTED, '>=' ), 'the tested version (CI) or newer (weekly)' );
		$this->assertContains( Mcp_Adapter::state()['status'], array( 'ok', 'newer' ) );
	}

	public function test_routes_and_no_default_server(): void {
		$routes = array_keys( rest_get_server()->get_routes() );
		foreach ( array( '/flareo/v1/mcp', '/flareo/v1/oauth/register', '/flareo/v1/oauth/token', '/flareo/v1/oauth/revoke' ) as $route ) {
			$this->assertContains( $route, $routes );
		}
		foreach ( $routes as $route ) {
			$this->assertStringNotContainsString( 'mcp-adapter-default-server', $route, 'Flareo keeps the adapter\'s default server off' );
		}
	}

	public function test_no_token_gets_a_challenge(): void {
		wp_set_current_user( 0 );
		$r = $this->rpc( 'tools/list', array(), 'x' );
		$this->assertSame( 401, $r->get_status() );
		$this->assertStringContainsString( 'resource_metadata="', (string) ( $r->get_headers()['WWW-Authenticate'] ?? '' ) );
	}

	/**
	 * D18, default deny: the route takes a Flareo OAuth token (the tests below), an Application Password or
	 * WP-CLI. Another plugin's sign-in (JWT, Basic Auth: a user set through determine_current_user) and a bare
	 * cookie get 401 and no scopes, even for an administrator.
	 */
	public function test_only_oauth_application_passwords_and_wp_cli_may_use_the_route(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// A bare cookie (wp-admin's own session, no OAuth token).
		wp_set_current_user( $admin );
		Server::reset();
		$r = $this->rpc( 'tools/list', array(), 'x' );
		$this->assertSame( 401, $r->get_status(), 'a cookie: refused' );
		$this->assertStringContainsString( 'resource_metadata="', (string) ( $r->get_headers()['WWW-Authenticate'] ?? '' ), 'the challenge points to OAuth' );
		$this->assertSame( array(), Context::scopes() );

		// Another auth plugin.
		wp_set_current_user( 0 );
		$auth = static fn( $user ) => $user ? $user : $admin;
		add_filter( 'determine_current_user', $auth, 40 );
		try {
			$GLOBALS['current_user'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress asks determine_current_user again.
			$this->assertSame( $admin, get_current_user_id(), 'signed in by the other plugin' );
			Server::reset();
			$r = $this->rpc( 'tools/list', array(), 'x' );
			$this->assertSame( 401, $r->get_status(), 'another plugin\'s sign-in: refused' );
			$this->assertSame( array(), Context::scopes() );
		} finally {
			remove_filter( 'determine_current_user', $auth, 40 );
			wp_set_current_user( 0 );
		}

		// An Application Password: Read and Edit, as OAuth with both ticked (D22).
		wp_set_current_user( $admin );
		do_action( 'application_password_did_authenticate', wp_get_current_user(), array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		try {
			Server::reset();
			$this->assertTrue( Server::can_connect() );
			$this->assertSame( array( 'read', 'edit' ), Context::scopes() );
			$session = $this->session();
			$post    = self::factory()->post->create();
			$done    = $this->call_tool(
				$session,
				'execute-ability',
				array(
					'ability' => 'flareo/post-delete',
					'input'   => array( 'id' => $post ),
				)
			);
			$this->assertFalse( (bool) ( $done['result']['isError'] ?? isset( $done['error'] ) ), (string) wp_json_encode( $done ) );
			$this->assertNull( get_post( $post ), 'every ability, as OAuth' );
		} finally {
			unset( $GLOBALS['wp_actions']['application_password_did_authenticate'] ); // Other tests run without it.
		}

		// WP-CLI (mcp-adapter serve): Read and Edit too.
		$this->assertSame( array( 'read', 'edit' ), Context::scopes_for( 'wp-cli' ) );
		$this->assertSame( array(), Context::scopes_for( 'wp-admin' ) );
		Server::reset();
	}

	/**
	 * Register, code, token, then the whole MCP conversation with the bearer: initialize, tools/list
	 * filtered by the grant's access, a write that's logged, then Read only (D22): the next call is refused.
	 */
	public function test_the_oauth_flow_and_tools_through_the_adapter(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		$register = new \WP_REST_Request( 'POST', '/flareo/v1/oauth/register' );
		$register->set_header( 'content-type', 'application/json' );
		$register->set_body(
			(string) wp_json_encode(
				array(
					'client_name'   => 'Claude',
					'redirect_uris' => array( self::REDIRECT ),
				)
			)
		);
		$reg = rest_get_server()->dispatch( $register );
		$this->assertSame( 201, $reg->get_status() );
		$client   = (string) $reg->get_data()['client_id'];
		$verifier = str_repeat( 'v', 50 );
		$code     = OAuth::issue_code(
			array(
				'client_id'      => $client,
				'client_name'    => 'Claude',
				'verified_host'  => null,
				'redirect_uri'   => self::REDIRECT,
				'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'resource'       => OAuth::resource(),
				'scope'          => array( 'flareo.read', 'flareo.edit' ),
				'user_id'        => $editor,
			)
		);
		$token    = new \WP_REST_Request( 'POST', '/flareo/v1/oauth/token' );
		$token->set_body_params(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $verifier,
				'client_id'     => $client,
				'redirect_uri'  => self::REDIRECT,
			)
		);
		$tok = rest_get_server()->dispatch( $token );
		$this->assertSame( 200, $tok->get_status(), (string) wp_json_encode( $tok->get_data() ) );

		// The app's requests: no cookie, the bearer only.
		wp_set_current_user( 0 );
		$_SERVER['REQUEST_URI']        = (string) wp_parse_url( OAuth::resource(), PHP_URL_PATH );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tok->get_data()['access_token'];
		wp_set_current_user( (int) apply_filters( 'determine_current_user', false ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's filter.
		$this->assertSame( $editor, get_current_user_id() );

		$session = $this->session();
		$this->assertSame( array( 'discover-abilities', 'execute-ability', 'get-ability-info', 'get-started' ), $this->tool_names( $session ), 'D14: exactly four tools' );
		$found = array_column( (array) $this->structured( $this->call_tool( $session, 'discover-abilities', array( 'per_page' => 50 ) ) )['abilities'], 'name' );
		sort( $found );
		foreach ( array( 'flareo/post-create', 'flareo/post-find-replace', 'flareo/post-get', 'flareo/post-trash', 'flareo/post-update', 'flareo/posts-list', 'flareo/site-info' ) as $name ) {
			$this->assertContains( $name, $found );
		}
		$this->assertContains( 'flareo/post-delete', $found, 'D21: Edit is every change, no Permanent tier' );
		$this->assertNotContains( 'flareo/options-update', $found, 'an editor can\'t change site settings' );

		$created = $this->call_tool(
			$session,
			'execute-ability',
			array(
				'ability' => 'flareo/post-create',
				'input'   => array(
					'title'   => 'From the adapter',
					'content' => 'Hello',
				),
			)
		);
		$this->assertArrayNotHasKey( 'error', $created, (string) wp_json_encode( $created ) );
		$this->assertFalse( (bool) ( $created['result']['isError'] ?? false ), (string) wp_json_encode( $created ) );
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( 'flareo/post-create', $row['ability'] );
		$this->assertSame( 'Claude', $row['client_name'] );
		$this->assertSame( Changes::APPLIED, $row['status'] );

		// The administrator unticks Edit (Connections → MCP Server): the app's next call, same token, can't change.
		$app = OAuth::grants( get_current_user_id() )[0];
		$this->assertSame( array( 'read' ), OAuth::set_access( get_current_user_id(), $app['id'], array( 'read' ) )['scope'] );
		wp_set_current_user( (int) apply_filters( 'determine_current_user', false ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's filter. The app's next request.
		$denied = $this->call_tool(
			$session,
			'execute-ability',
			array(
				'ability' => 'flareo/post-trash',
				'input'   => array( 'id' => (int) $row['object_id'] ),
			)
		);
		$this->assertStringContainsString( 'Read access only', (string) wp_json_encode( $denied ) );
		$this->assertSame( 'draft', get_post_status( (int) $row['object_id'] ), 'a change outside the grant never runs' );
		$this->assertTrue( isset( $denied['error'] ) || ! empty( $denied['result']['isError'] ), (string) wp_json_encode( $denied ) );
	}

	public function test_a_change_that_cant_be_undone_runs_at_once_with_edit(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		OAuth::set_grant(
			array(
				'id'          => '0123456789abcdef',
				'client_name' => 'Claude',
				'scope'       => OAuth::SCOPES,
			)
		);
		$session = $this->session();
		$info    = $this->structured( $this->call_tool( $session, 'get-ability-info', array( 'ability' => 'flareo/post-delete' ) ) );
		$this->assertSame( 'destructive', $info['kind'] );
		$this->assertTrue( $info['annotations']['destructive'] );
		$post = self::factory()->post->create( array( 'post_author' => $editor ) );
		$done = $this->call_tool(
			$session,
			'execute-ability',
			array(
				'ability' => 'flareo/post-delete',
				'input'   => array( 'id' => $post ),
			)
		);
		$this->assertFalse( (bool) ( $done['result']['isError'] ?? false ), (string) wp_json_encode( $done ) );
		$this->assertNull( get_post( $post ), 'D18: deleted at once' );
		$this->assertStringNotContainsString( 'approval', (string) wp_json_encode( $done ) );
		$this->assertSame( 'flareo/post-delete', Changes::query( array( 'per_page' => 1 ) )['items'][0]['ability'] );
	}
}
