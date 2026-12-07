<?php
/**
 * D14: the four tools. Discover is filtered by the app's access and the user's role; execute refuses anything
 * discover doesn't list; Read and Edit access (D22) and undo work through execute; an unknown ability is a clean error.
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

	/**
	 * D22: Read lists the read abilities, Edit every other one, both everything (no Permanent tier, D21).
	 */
	public function test_discover_follows_the_apps_access(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$readonly = static fn(): array => array_values( array_unique( array_map( static fn( array $a ): bool => 'read' === $a['kind'], self::all() ) ) );
		$this->app( array( 'flareo.read' ) );
		$this->assertSame( array( true ), $readonly(), 'Read only: the read abilities' );
		$this->assertContains( 'flareo/posts-list', array_column( self::all(), 'name' ) );
		$this->app( array( 'flareo.edit' ) );
		$this->assertSame( array( false ), $readonly(), 'Edit only: every change, no reads' );
		foreach ( array( 'flareo/post-create', 'flareo/post-delete', 'flareo/plugin-install', 'flareo/options-update' ) as $name ) {
			$this->assertContains( $name, array_column( self::all(), 'name' ), $name . ': no other tiers' );
		}
		$this->app( array( 'flareo.read', 'flareo.edit' ) );
		$this->assertEqualsCanonicalizing( array_keys( Tools::classes() ), array_column( self::all(), 'name' ), 'both: every ability' );
		$this->app( array( 'flareo.read', 'flareo.destructive' ) );
		$this->assertSame( array( true ), $readonly(), 'an old Permanent scope gives nothing more' );
	}

	/**
	 * D22: each scope on its own, through execute and the abilities' own checks.
	 */
	public function test_read_only_and_edit_only_connections_are_refused_the_other_kind(): void {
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
		$this->assertSame( 'read_only_connection', $r->get_error_code() );
		$this->assertStringContainsString( 'tick Edit', $r->get_error_message() );
		$this->assertNotTrue( wp_get_ability( 'flareo/post-update' )->check_permissions(), 'its own check agrees' );
		$this->assertSame( 'Keep', get_post( $post )->post_title, 'nothing ran' );

		$this->app( array( 'flareo.edit' ) );
		$r = Gateway::execute( array( 'ability' => 'flareo/post-get', 'input' => array( 'id' => $post ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'edit_only_connection', $r->get_error_code() );
		$this->assertStringContainsString( 'tick Read', $r->get_error_message() );
		$this->assertNotTrue( wp_get_ability( 'flareo/post-get' )->check_permissions() );
		$this->assertSame( 'Changed', Gateway::execute( array( 'ability' => 'flareo/post-update', 'input' => array( 'id' => $post, 'title' => 'Changed' ) ) )['title'], 'Edit only still changes things' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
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
		$this->assertNotContains( 'flareo/post-update', array_column( self::all(), 'name' ) );
		$this->assertSame( 'read_only_connection', Gateway::info( array( 'ability' => 'flareo/post-update' ) )->get_error_code() );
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
	 * D21/D22: an Edit connection runs every ability, those that can't be undone included, at once; an editor's
	 * app is still refused what the editor's role can't do (WordPress capabilities, not scopes).
	 */
	public function test_edit_runs_every_ability_and_the_role_still_counts(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->app( array( 'flareo.edit' ) );
		foreach ( array_keys( array_filter( Gateway::catalog(), static fn( string $class ): bool => 'view' !== $class ) ) as $name ) {
			$this->assertTrue( Gateway::allowed( $name ), $name . ': no other tier' );
		}
		$post = self::factory()->post->create();
		$done = Gateway::execute(
			array(
				'ability' => 'flareo/post-delete',
				'input'   => array( 'id' => $post ),
			)
		);
		$this->assertTrue( $done['deleted'], 'runs at once' );
		$this->assertNull( get_post( $post ) );
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( array( 'flareo/post-delete', Changes::APPLIED, 'Claude' ), array( $row['ability'], $row['status'], $row['client_name'] ), 'logged, as the app' );

		wp_set_current_user( $this->editor );
		$this->app( array( 'flareo.read', 'flareo.edit' ) );
		foreach ( array( 'flareo/plugin-install', 'flareo/options-update', 'flareo/user-role-set' ) as $admin_only ) {
			if ( isset( Gateway::catalog()[ $admin_only ] ) ) {
				$this->assertSame( 'not_allowed', Gateway::allowed( $admin_only )->get_error_code(), $admin_only . ': an editor can\'t' );
			}
		}
	}

	public function test_an_application_password_is_read_and_edit(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		OAuth::set_grant( null );
		$this->assertSame( array(), Context::scopes(), 'default deny: no grant, no access (cookie calls, other auth plugins)' );
		$post = self::factory()->post->create();
		do_action( 'application_password_did_authenticate', wp_get_current_user(), array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		try {
			$this->assertSame( 'app-password', Context::client()['via'] );
			$this->assertSame( array( 'read', 'edit' ), Context::scopes(), 'D22: as OAuth with both ticked' );
			$this->assertSame( 'Keep', Gateway::execute( array( 'ability' => 'flareo/post-update', 'input' => array( 'id' => $post, 'title' => 'Keep' ) ) )['title'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$done = Gateway::execute(
				array(
					'ability' => 'flareo/post-delete',
					'input'   => array( 'id' => $post ),
				)
			);
			$this->assertTrue( $done['deleted'], 'every ability, as OAuth' );
		} finally {
			unset( $GLOBALS['wp_actions']['application_password_did_authenticate'] ); // Other tests run without it.
		}
		$this->assertSame( array( 'read', 'edit' ), Context::scopes_for( 'wp-cli' ) );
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
			$this->assertSame( 'read_only_connection', $refused->get_error_code(), 'no access at all: the first gate it meets' );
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

	public function test_no_drafts_only_limit_is_left(): void {
		$this->assertFalse( method_exists( Tools::class, 'drafts_allow' ) || method_exists( Tools::class, 'draft_post' ) );
		$this->assertFalse( defined( OAuth::class . '::DRAFTS_ONLY' ) );
		$this->assertArrayNotHasKey( 'drafts', Tools::defs()['flareo/post-update'] );
		$this->app( array( 'flareo.read', 'flareo.edit', 'flareo.drafts' . '_only' ) );
		$published = self::factory()->post->create(
			array(
				'post_author' => $this->editor,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'Live edit', Gateway::execute( array( 'ability' => 'flareo/post-update', 'input' => array( 'id' => $published, 'title' => 'Live edit' ) ) )['title'], 'an old drafts scope limits nothing' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertArrayNotHasKey( 'drafts_only', Gateway::get_started() );
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( P21_FLAREO_DIR . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$code = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the plugin's own code.
				foreach ( array( 'drafts_only', 'DRAFTS_ONLY', 'drafts_allow', 'needs_permanent_access', 'flareo.destructive' ) as $gone ) {
					$this->assertStringNotContainsString( $gone, $code, $file->getFilename() . ': ' . $gone );
				}
			}
		}
	}

	public function test_get_started_says_what_this_connection_may_do(): void {
		$this->app( array( 'flareo.read' ) );
		$brief = Gateway::get_started();
		$this->assertSame( array( 'read' ), $brief['access'] );
		$this->assertSame( array( 'read' => count( self::all() ) ), $brief['abilities'], 'what discover lists for this user' );
		$this->app( array( 'flareo.edit' ) );
		$this->assertSame( array( 'edit' ), Gateway::get_started()['access'] );
		$this->assertStringContainsString( 'not read', Gateway::get_started()['next'] );
		$this->app( OAuth::SCOPES );
		$this->assertSame( array( 'read', 'edit' ), Gateway::get_started()['access'] );
		$this->assertStringNotContainsString( 'Permanent', implode( ' ', Gateway::get_started()['how_it_works'] ) . Gateway::instructions() );
		$this->assertStringContainsString( 'get-started', Gateway::instructions() );
		$this->assertArrayNotHasKey( 'rules', Gateway::get_started(), 'D36: nothing when there are no rules' );
		\P21\Flareo\Skills\Rules::create( 'Never publish without asking.' );
		$this->assertSame( array( 'Never publish without asking.' ), Gateway::get_started()['rules']['items'] );
	}
}
