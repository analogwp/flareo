<?php
/**
 * D14: the four tools. Discover is filtered by the app's access and the user's role; execute refuses anything
 * discover doesn't list; approvals and undo work through execute; an unknown ability is a clean error.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Adapter;

use P21\Flareo\Mcp\Approvals;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Gateway;
use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\OAuth;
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
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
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
		$this->assertSame( array( 'flareo/post-get', 'flareo/posts-list', 'flareo/site-info' ), self::names(), 'View only: the read abilities' );
		$this->app( array( 'flareo.read', 'flareo.write' ) );
		$this->assertNotContains( 'flareo/post-delete', self::names() );
		$this->assertContains( 'flareo/post-create', self::names() );
		$this->app( OAuth::SCOPES );
		$this->assertSame( array_keys( Tools::CLASSES ), array_column( Gateway::discover( array( 'per_page' => 50 ) )['abilities'], 'name' ) );
	}

	public function test_discover_follows_the_users_role(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->app( OAuth::SCOPES );
		$this->assertSame( array(), self::names(), 'a role that can\'t connect apps sees nothing' );
		$this->assertSame( 'not_allowed', Gateway::execute( array( 'ability' => 'flareo/site-info' ) )->get_error_code() );
		$this->assertInstanceOf( \WP_Error::class, wp_get_ability( 'flareo/discover-abilities' )->execute( array() ), 'nor the tool itself' );
	}

	public function test_discover_search_kind_and_cursor(): void {
		$this->assertSame( array( 'flareo/post-find-replace' ), self::names( array( 'search' => 'FIND-REPLACE' ) ) );
		$this->assertSame( array( 'flareo/post-delete' ), self::names( array( 'kind' => 'destructive' ) ) );
		$this->assertSame( array(), self::names( array( 'category' => 'other' ) ) );
		$first = Gateway::discover( array( 'per_page' => 3 ) );
		$this->assertCount( 3, $first['abilities'] );
		$this->assertSame( count( Tools::CLASSES ), $first['total'] );
		$this->assertSame( '3', $first['next_cursor'] );
		$rest = Gateway::discover(
			array(
				'per_page' => 50,
				'cursor'   => $first['next_cursor'],
			)
		);
		$this->assertCount( count( Tools::CLASSES ) - 3, $rest['abilities'] );
		$this->assertNull( $rest['next_cursor'] );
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

	public function test_a_permanent_change_waits_for_approval_through_execute(): void {
		$post = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$held = Gateway::execute(
			array(
				'ability' => 'flareo/post-delete',
				'input'   => array( 'id' => $post ),
			)
		);
		$this->assertSame( 'waiting_for_approval', $held['status'] );
		$this->assertNotNull( get_post( $post ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		OAuth::set_grant( null );
		$this->assertSame( Changes::APPLIED, Approvals::approve( $held['approval_id'] )['status'] );
		$this->assertNull( get_post( $post ) );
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

	public function test_get_started_says_what_this_connection_may_do(): void {
		$this->app( array( 'flareo.read' ) );
		$brief = Gateway::get_started();
		$this->assertSame( array( 'read' ), $brief['access'] );
		$this->assertSame( array( 'read' => 3 ), $brief['abilities'] );
		$this->assertStringContainsString( 'only read', $brief['next'] );
		$this->app( OAuth::SCOPES );
		$this->assertSame( array( 'read', 'write', 'destructive' ), Gateway::get_started()['access'] );
		$this->assertStringContainsString( 'get-started', Gateway::instructions() );
	}
}
