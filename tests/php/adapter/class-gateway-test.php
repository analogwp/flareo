<?php
/**
 * D14: the four tools. Discover is filtered by the app's access and the user's role; execute refuses anything
 * discover doesn't list; Permanent access (D18) and undo work through execute; an unknown ability is a clean error.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Adapter;

use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Context;
use P21\Flareo\Mcp\Gateway;
use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Others;
use P21\Flareo\Mcp\Tools;

/**
 * Gateway.
 *
 * @covers \P21\Flareo\Mcp\Gateway
 */
final class Gateway_Test extends \WP_UnitTestCase {

	private const GRANT = '0123456789abcdef';

	/**
	 * Editor.
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->editor );
		$this->app( OAuth::SCOPES );
		Others::update( array( 'enabled' => false ) ); // Flareo's own here; other plugins' are in Others_Test.
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		delete_option( Others::OPTION );
		Others::reset();
		parent::tear_down();
	}

	/**
	 * Act as a connected app with these scopes.
	 *
	 * @param list<string> $scope Scopes.
	 */
	private function app( array $scope ): void {
		$grant = array(
			'id'          => self::GRANT,
			'client_name' => 'Claude',
			'scope'       => $scope,
		);
		OAuth::set_grant( $grant );
		update_user_meta( get_current_user_id(), OAuth::GRANT_META . self::GRANT, $grant + array( 'created' => time() ) );
	}

	/**
	 * Names discover lists.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return list<string>
	 */
	private static function names( array $input = array() ): array {
		$names = array_column( Gateway::discover( $input + array( 'per_page' => 50 ) )['abilities'], 'name' );
		sort( $names );
		return $names;
	}

	/**
	 * Every ability discover lists, over all pages.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function all(): array {
		$out    = array();
		$cursor = null;
		do {
			$page   = Gateway::discover( array( 'per_page' => 50 ) + ( null === $cursor ? array() : array( 'cursor' => $cursor ) ) );
			$out    = array_merge( $out, $page['abilities'] );
			$cursor = $page['next_cursor'];
		} while ( null !== $cursor );
		return $out;
	}

	public function test_the_four_abilities_and_their_tool_names(): void {
		foreach ( Gateway::TOOLS as $tool => $name ) {
			$ability = wp_get_ability( $name );
			$this->assertNotNull( $ability, $name );
			$this->assertSame( $tool, Gateway::tool_name( 'flareo-x', $ability ) );
			$this->assertSame( 'execute-ability' !== $tool, $ability->get_meta()['annotations']['readonly'], $tool );
		}
		$this->assertSame( 'flareo-post-get', Gateway::tool_name( 'flareo-post-get', wp_get_ability( 'flareo/post-get' ) ), 'other abilities keep theirs' );
		$this->assertArrayNotHasKey( 'flareo/execute-ability', Gateway::catalog(), 'never lists itself' );
	}

	public function test_discover_follows_the_apps_access(): void {
		$this->app( array( 'flareo.read' ) );
		$kinds = static fn(): array => array_values( array_unique( array_column( self::all(), 'kind' ) ) );
		$this->assertSame( array( 'read' ), $kinds(), 'View only: the read abilities' );
		$this->assertContains( 'flareo/posts-list', array_column( self::all(), 'name' ) );
		$this->app( array( 'flareo.read', 'flareo.write' ) );
		$this->assertNotContains( 'destructive', $kinds() );
		$this->assertContains( 'flareo/post-create', array_column( self::all(), 'name' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->app( OAuth::SCOPES );
		$this->assertEqualsCanonicalizing( array_keys( Tools::classes() ), array_column( self::all(), 'name' ), 'an administrator with every access sees them all' );
	}

	public function test_permanent_without_edit_reaches_only_the_permanent_abilities(): void {
		// Consent lets the user untick Edit and keep Permanent: each class checks its own scope.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->app( array( 'flareo.read', 'flareo.destructive' ) );
		$names = array_column( self::all(), 'name' );
		foreach ( array( 'flareo/post-delete', 'flareo/plugin-install', 'flareo/term-delete' ) as $permanent ) {
			$this->assertContains( $permanent, $names, $permanent );
			$this->assertTrue( wp_get_ability( $permanent )->check_permissions(), $permanent . ': its own check agrees' );
		}
		foreach ( array( 'flareo/post-create', 'flareo/options-update', 'flareo/menu-item-add' ) as $write ) {
			$this->assertNotContains( $write, $names, $write );
			$this->assertNotTrue( wp_get_ability( $write )->check_permissions(), $write . ': refused by its own check too' );
		}
		$this->assertContains( 'flareo/posts-list', $names );
	}

	public function test_discover_follows_the_users_role(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->app( OAuth::SCOPES );
		$this->assertSame( array(), self::names(), 'a role that can\'t connect apps sees nothing' );
		$this->assertSame( 'not_allowed', Gateway::execute( array( 'ability' => 'flareo/site-info' ) )->get_error_code() );
		$this->assertInstanceOf( \WP_Error::class, wp_get_ability( 'flareo/discover-abilities' )->execute( array() ), 'nor the tool itself' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->app( OAuth::SCOPES );
		$this->assertNotContains( 'flareo/options-get', array_column( self::all(), 'name' ), 'abilities the role can\'t use are not listed' );
		$this->assertContains( 'flareo/posts-list', array_column( self::all(), 'name' ) );
		$this->assertSame( 'not_allowed', Gateway::execute( array( 'ability' => 'flareo/options-get' ) )->get_error_code(), 'nor run' );
	}

	public function test_discover_search_kind_and_cursor(): void {
		$this->assertSame( array( 'flareo/post-find-replace' ), self::names( array( 'search' => 'FIND-REPLACE' ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->app( OAuth::SCOPES );
		$this->assertContains( 'flareo/post-delete', self::names( array( 'kind' => 'destructive' ) ) );
		$this->assertSame( array_keys( array_filter( Tools::classes(), static fn( $c ) => 'permanent' === $c ) ), array_values( array_intersect( array_keys( Tools::classes() ), self::names( array( 'kind' => 'destructive' ) ) ) ) );
		$this->assertSame( array(), self::names( array( 'category' => 'other' ) ) );
		$first = Gateway::discover( array( 'per_page' => 3 ) );
		$this->assertCount( 3, $first['abilities'] );
		$this->assertSame( count( Tools::classes() ), $first['total'] );
		$this->assertSame( '3', $first['next_cursor'] );
		$this->assertCount( count( Tools::classes() ), self::all(), 'the cursor reaches every one' );
	}

	public function test_info_and_unknown_abilities(): void {
		$info = Gateway::info( array( 'ability' => 'flareo/post-create' ) );
		$this->assertSame( 'write', $info['kind'] );
		$this->assertContains( 'title', array_keys( $info['input_schema']['properties'] ) );
		foreach ( array( 'flareo/nope', 'core/get-site-info', 'flareo/execute-ability', '' ) as $name ) {
			$this->assertSame( 'unknown_ability', Gateway::info( array( 'ability' => $name ) )->get_error_code(), $name );
			$this->assertSame( 'unknown_ability', Gateway::execute( array( 'ability' => $name ) )->get_error_code(), $name );
		}
		$this->assertStringContainsString( 'discover-abilities', Gateway::execute( array( 'ability' => 'flareo/nope' ) )->get_error_message() );
	}

	public function test_execute_refuses_what_discover_does_not_list(): void {
		$post = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_title'  => 'Keep',
			)
		);
		$this->app( array( 'flareo.read' ) );
		$r = Gateway::execute(
			array(
				'ability' => 'flareo/post-update',
				'input'   => array(
					'id'    => $post,
					'title' => 'Changed',
				),
			)
		);
		$this->assertSame( 'insufficient_scope', $r->get_error_code() );
		$this->assertSame( 'Keep', get_post( $post )->post_title, 'nothing ran' );
		$this->assertSame( 'insufficient_scope', Gateway::info( array( 'ability' => 'flareo/post-update' ) )->get_error_code() );
		$this->assertSame( 'Keep', Gateway::execute( array( 'ability' => 'flareo/post-get', 'input' => array( 'id' => $post ) ) )['title'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_writes_are_logged_and_undone_through_execute(): void {
		$r = Gateway::execute(
			array(
				'ability' => 'flareo/post-create',
				'input'   => array(
					'title'   => 'Via execute',
					'content' => 'x',
				),
			)
		);
		$this->assertIsArray( $r );
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( 'flareo/post-create', $row['ability'], 'logged as the ability, not the gateway' );
		$this->assertSame( 'Claude', $row['client_name'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'undone' => $row['id'] ), Tools::undo( $row['id'] ) );
		$this->assertSame( 'trash', get_post_status( (int) $row['object_id'] ) );
	}

	/**
	 * D18: every permanent ability (each one an approval used to hold) is refused without Permanent access,
	 * with needs_permanent_access, and runs at once with it.
	 */
	public function test_permanent_abilities_need_permanent_access_and_then_run_at_once(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->app( array( 'flareo.read', 'flareo.write' ) );
		$permanent = array_keys( array_filter( Gateway::catalog(), static fn( string $class ): bool => 'permanent' === $class ) );
		foreach ( array( 'flareo/post-delete', 'flareo/media-delete', 'flareo/term-delete', 'flareo/comment-delete', 'flareo/plugin-install', 'flareo/plugin-update', 'flareo/plugin-activate', 'flareo/plugin-deactivate', 'flareo/theme-install', 'flareo/theme-update', 'flareo/theme-activate', 'flareo/knowledge-delete', 'flareo/knowledge-reindex' ) as $name ) {
			$this->assertContains( $name, $permanent, $name . ' needs Permanent' );
		}
		$this->assertSame( 'edit', Gateway::catalog()['flareo/post-trash'], 'an undoable delete stays under Edit' );
		foreach ( $permanent as $name ) {
			$refused = Gateway::execute(
				array(
					'ability' => $name,
					'input'   => array( 'id' => 1 ),
				)
			);
			$this->assertWPError( $refused, $name );
			$this->assertSame( 'needs_permanent_access', $refused->get_error_code(), $name );
			$this->assertSame( 403, $refused->get_error_data()['status'] ?? 0, $name );
			$this->assertStringContainsString( 'Permanent access', $refused->get_error_message() );
		}

		$post = self::factory()->post->create();
		$this->app( OAuth::SCOPES );
		$done = Gateway::execute(
			array(
				'ability' => 'flareo/post-delete',
				'input'   => array( 'id' => $post ),
			)
		);
		$this->assertTrue( $done['deleted'], 'with Permanent: runs at once' );
		$this->assertNull( get_post( $post ) );
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( array( 'flareo/post-delete', Changes::APPLIED, 'Claude' ), array( $row['ability'], $row['status'], $row['client_name'] ), 'logged, as the app' );
	}

	public function test_only_an_oauth_grant_or_wp_cli_has_permanent_access(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		OAuth::set_grant( null );
		$this->assertSame( array(), Context::scopes(), 'D18, default deny: no grant, no access (cookie calls, other auth plugins)' );
		$post = self::factory()->post->create();
		do_action( 'application_password_did_authenticate', wp_get_current_user(), array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		try {
			$this->assertSame( 'app-password', Context::client()['via'] );
			$this->assertSame( array( 'flareo.read', 'flareo.write' ), Context::scopes(), 'an Application Password: View and Edit only' );
			$refused = Gateway::execute(
				array(
					'ability' => 'flareo/post-delete',
					'input'   => array( 'id' => $post ),
				)
			);
			$this->assertWPError( $refused );
			$this->assertSame( 'needs_permanent_access', $refused->get_error_code() );
			$this->assertStringContainsString( 'Application Password', $refused->get_error_message() );
			$this->assertInstanceOf( \WP_Post::class, get_post( $post ), 'nothing deleted' );
			$trashed = Gateway::execute(
				array(
					'ability' => 'flareo/post-trash',
					'input'   => array( 'id' => $post ),
				)
			);
			$this->assertNotWPError( $trashed, 'an undoable write still runs' );
			$this->assertSame( 'trash', get_post_status( $post ) );
		} finally {
			unset( $GLOBALS['wp_actions']['application_password_did_authenticate'] ); // Other tests run without it.
		}
	}

	/**
	 * Another auth plugin (JWT, Basic Auth) signs a REST request in through determine_current_user: no grant, so
	 * no access, even for an administrator, whichever way the ability is called (the MCP route answers 401).
	 */
	public function test_a_request_signed_in_by_another_auth_plugin_has_no_access(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post  = self::factory()->post->create();
		OAuth::set_grant( null );
		wp_set_current_user( 0 );
		$auth = static fn( $user ) => $user ? $user : $admin;
		add_filter( 'determine_current_user', $auth, 30 );
		try {
			$GLOBALS['current_user'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Make WordPress ask determine_current_user again.
			$this->assertSame( $admin, get_current_user_id(), 'signed in by the filter' );
			$this->assertSame( 'wp-admin', Context::client()['via'] );
			$this->assertSame( array(), Context::scopes() );
			$this->assertNotTrue( wp_get_ability( 'flareo/post-delete' )->check_permissions( array( 'id' => $post ) ), 'the ability\'s own permission check, as any caller meets it' );
			$this->assertNotTrue( wp_get_ability( 'flareo/post-trash' )->check_permissions( array( 'id' => $post ) ), 'nor Edit: no access at all' );
			$this->assertInstanceOf( \WP_Post::class, get_post( $post ), 'nothing deleted' );
			$refused = Gateway::execute(
				array(
					'ability' => 'flareo/post-delete',
					'input'   => array( 'id' => $post ),
				)
			);
			$this->assertSame( 'needs_permanent_access', $refused->get_error_code() );
			$this->assertInstanceOf( \WP_Post::class, get_post( $post ) );
		} finally {
			remove_filter( 'determine_current_user', $auth, 30 );
			wp_set_current_user( 0 );
		}
	}

	public function test_masked_values_and_bad_input(): void {
		$post = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$r    = Gateway::execute(
			array(
				'ability' => 'flareo/post-update',
				'input'   => array(
					'id'      => $post,
					'content' => 'key ' . Mask::PLACEHOLDER,
				),
			)
		);
		$this->assertSame( 'masked_value', $r->get_error_code() );
		$this->assertInstanceOf( \WP_Error::class, Gateway::execute( array( 'ability' => 'flareo/post-get', 'input' => array( 'nope' => 1 ) ) ), 'the ability\'s own schema still applies' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_drafts_only_is_enforced_in_execute(): void {
		$this->app( array( 'flareo.read', 'flareo.write', OAuth::DRAFTS_ONLY ) );
		$draft     = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'draft',
				'post_title'  => 'Draft',
			)
		);
		$published = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'publish',
				'post_title'  => 'Live',
			)
		);
		$edit      = static fn( int $id ) => Gateway::execute(
			array(
				'ability' => 'flareo/post-update',
				'input'   => array(
					'id'    => $id,
					'title' => 'Changed',
				),
			)
		);
		$this->assertIsArray( $edit( $draft ), 'a draft can be edited' );
		$this->assertSame( 'drafts_only', $edit( $published )->get_error_code(), 'live content is refused' );
		$this->assertSame( 'Live', get_post( $published )->post_title );
		$this->assertSame( 'drafts_only', Gateway::execute( array( 'ability' => 'flareo/post-trash', 'input' => array( 'id' => $published ) ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'drafts_only', Gateway::execute( array( 'ability' => 'flareo/term-create', 'input' => array( 'name' => 'X' ) ) )->get_error_code(), 'outside posts counts as live' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertIsArray( Gateway::execute( array( 'ability' => 'flareo/post-create', 'input' => array( 'title' => 'New', 'content' => 'x' ) ) ), 'new drafts are fine' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertIsArray( Gateway::execute( array( 'ability' => 'flareo/posts-list' ) ), 'reads are never limited' );
		$this->assertTrue( Gateway::get_started()['drafts_only'] );
	}

	public function test_get_started_says_what_this_connection_may_do(): void {
		$this->app( array( 'flareo.read' ) );
		$brief = Gateway::get_started();
		$this->assertSame( array( 'read' ), $brief['access'] );
		$this->assertSame( array( 'read' => count( self::all() ) ), $brief['abilities'], 'what discover lists for this user' );
		$this->assertStringContainsString( 'only read', $brief['next'] );
		$this->app( OAuth::SCOPES );
		$this->assertSame( array( 'read', 'write', 'destructive' ), Gateway::get_started()['access'] );
		$this->assertStringContainsString( 'get-started', Gateway::instructions() );
	}
}
