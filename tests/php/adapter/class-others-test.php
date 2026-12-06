<?php
/**
 * PR 4b-2: other plugins' abilities through the four tools. The switch and the per-plugin checklist; reads
 * run under View and are masked; every write is held each time (bypass or not) and runs only once approved;
 * Drafts only refuses them; the adapter's own abilities never pass through; the REST fields WAD's screen uses.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Adapter;

use P21\Flareo\Mcp\Approvals;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Gateway;
use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Others;
use P21\Flareo\Mcp\Tools;

/**
 * Others.
 *
 * @covers \P21\Flareo\Mcp\Others
 * @covers \P21\Flareo\Mcp\Gateway
 */
final class Others_Test extends \WP_UnitTestCase {

	private const GRANT = '0123456789abcdef';

	/** The fake plugins' abilities: name => annotations (null: none) and whether MCP may use it. */
	private const FAKES = array(
		'acme/read-thing'  => array( array( 'readonly' => true ), true ),
		'acme/write-thing' => array( null, true ),
		'acme/nuke'        => array( array( 'destructive' => true ), true ),
		'acme/hidden'      => array( array( 'readonly' => true ), false ),
		'beta/status'      => array( array( 'readonly' => true ), true ),
		'beta/locked'      => array( array( 'readonly' => true ), true ),
		'mcp-adapter/fake' => array( null, true ), // The adapter's own gateway (only there with its default server on).
		'acme/both'        => array(
			array(
				'readonly'    => true,
				'destructive' => true,
			),
			true,
		),
		'acme/by-input'    => array( array( 'readonly' => true ), true ), // Its permission looks at input id.
		'flareo/foreign-x' => array( array( 'readonly' => true ), true ), // Another plugin in Flareo's namespace.
	);

	/**
	 * Calls per fake ability.
	 *
	 * @var array<string, int>
	 */
	public static array $calls = array();

	/**
	 * Editor.
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		self::$calls = array();
		$registry    = \WP_Abilities_Registry::get_instance();
		foreach ( self::FAKES as $name => list( $notes, $public ) ) {
			$meta = array( 'mcp' => array( 'public' => $public ) );
			if ( null !== $notes ) {
				$meta['annotations'] = $notes;
			}
			$registry->register(
				$name,
				array(
					'label'               => ucfirst( str_replace( array( '/', '-' ), ' ', $name ) ),
					'description'         => 'A test ability.',
					'category'            => Tools::CATEGORY,
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'n'        => array( 'type' => 'integer' ),
							'id'       => array( 'type' => 'integer' ),
							'meta_key' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => static function ( $input ) use ( $name ) {
						self::$calls[ $name ] = ( self::$calls[ $name ] ?? 0 ) + 1;
						return array(
							'ran'     => $name,
							'n'       => (int) ( ( (array) $input )['n'] ?? 0 ),
							'api_key' => 'sk-live-123',
						);
					},
					'permission_callback' => match ( $name ) {
						'beta/locked'   => '__return_false',
						'acme/by-input' => static fn( $input = null ): bool => current_user_can( 'edit_post', (int) ( ( (array) $input )['id'] ?? 0 ) ),
						default         => static fn(): bool => current_user_can( 'edit_posts' ),
					},
					'meta'                => $meta,
				)
			);
		}
		Others::reset();
		delete_option( Others::OPTION );
		delete_option( Mcp_Options::OPTION );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->editor );
		$this->app( OAuth::SCOPES );
	}

	public function tear_down(): void {
		$registry = \WP_Abilities_Registry::get_instance();
		foreach ( array_keys( self::FAKES ) as $name ) {
			$registry->unregister( $name );
		}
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
	 * Run through execute-ability.
	 *
	 * @param string               $name  Ability.
	 * @param array<string, mixed> $input Input.
	 * @return mixed
	 */
	private static function call( string $name, array $input = array() ) {
		return Gateway::execute(
			array(
				'ability' => $name,
				'input'   => $input,
			)
		);
	}

	public function test_classes_come_from_the_annotations_and_opt_outs_and_the_adapter_stay_out(): void {
		$catalog = Gateway::catalog();
		$this->assertSame( 'view', $catalog['acme/read-thing'] );
		$this->assertSame( 'edit', $catalog['acme/write-thing'], 'no annotations: a write' );
		$this->assertSame( 'permanent', $catalog['acme/nuke'] );
		$this->assertArrayNotHasKey( 'acme/hidden', $catalog, 'mcp.public false opts out' );
		$this->assertSame( array(), preg_grep( '#^mcp-adapter/#', array_keys( $catalog ) ), 'the adapter\'s own gateway never passes through' );
		$this->assertNotNull( wp_get_ability( 'mcp-adapter/fake' ), 'one is there, so the check above means something' );
		$this->assertSame( 'view', $catalog['flareo/post-get'], 'Flareo\'s own stay as they were' );
	}

	public function test_the_switch_and_the_checklist(): void {
		Others::update( array( 'enabled' => false ) );
		$this->assertArrayNotHasKey( 'acme/read-thing', Gateway::catalog() );
		$this->assertSame( 'unknown_ability', self::call( 'acme/read-thing' )->get_error_code() );
		Others::update(
			array(
				'enabled' => true,
				'sources' => array( 'acme' => false ),
			)
		);
		$this->assertArrayNotHasKey( 'acme/read-thing', Gateway::catalog() );
		$this->assertArrayHasKey( 'beta/status', Gateway::catalog(), 'one plugin off leaves the others on' );
		Others::update( array( 'sources' => array( 'acme' => true ) ) );
		$this->assertArrayHasKey( 'acme/read-thing', Gateway::catalog() );
		$this->assertSame( array(), Others::settings()['off'] );
		foreach ( array( 'flareo', 'mcp-adapter', 'Bad NS', '' ) as $ns ) {
			$this->assertSame( 'invalid_setting', Others::update( array( 'sources' => array( $ns => true ) ) )->get_error_code(), $ns );
		}
	}

	public function test_a_read_runs_under_view_masked_and_the_role_still_counts(): void {
		$this->app( array( 'flareo.read' ) );
		$out = self::call( 'acme/read-thing', array( 'n' => 3 ) );
		$this->assertSame( 'acme/read-thing', $out['ran'] );
		$this->assertSame( 3, $out['n'] );
		$this->assertSame( Mask::PLACEHOLDER, $out['api_key'], 'secrets in another plugin\'s answer are hidden' );
		$this->assertSame( 'insufficient_scope', self::call( 'acme/write-thing' )->get_error_code(), 'View only: no writes' );
		$this->assertSame( 'not_allowed', self::call( 'beta/locked' )->get_error_code(), 'the ability\'s own permission check' );
		$this->assertNotContains( 'beta/locked', array_column( Gateway::discover( array( 'per_page' => 50 ) )['abilities'], 'name' ) );
		$this->assertInstanceOf( \WP_Error::class, self::call( 'acme/read-thing', array( 'n' => 'x' ) ), 'its schema still applies' );
		$this->assertSame( 0, Changes::query( array( 'per_page' => 5 ) )['total'], 'reads are not logged' );
	}

	public function test_every_write_is_held_each_time_even_with_bypass_and_runs_once_approved(): void {
		Mcp_Options::update( array( 'bypass_approvals' => true ) );
		$held = self::call( 'acme/write-thing', array( 'n' => 7 ) );
		$this->assertSame( 'waiting_for_approval', $held['status'] );
		$this->assertSame( 0, self::$calls['acme/write-thing'] ?? 0, 'nothing ran' );
		$again = self::call( 'acme/write-thing', array( 'n' => 7 ) );
		$this->assertNotSame( $held['approval_id'], $again['approval_id'], 'held again: no remembered approval' );
		$row = Changes::get( $held['approval_id'] );
		$this->assertSame( Changes::PENDING, $row['status'] );
		$this->assertSame( 'acme', $row['before_data']['plugin_label'], 'the approvals screen names the plugin' );
		$this->assertSame( array( 'n' => 7 ), $row['args'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		OAuth::set_grant( null );
		$done = Approvals::approve( $held['approval_id'] );
		$this->assertSame( Changes::APPLIED, $done['status'] );
		$this->assertSame( 1, self::$calls['acme/write-thing'] );
		$this->assertSame( Mask::PLACEHOLDER, $done['after_data']['api_key'], 'the log keeps no secret' );
		$this->assertSame( $this->editor, (int) $done['user_id'], 'ran as the user who asked' );
		$this->assertSame( 'not_undoable', Tools::undo( $held['approval_id'] )->get_error_code(), 'Flareo can\'t undo another plugin\'s change' );
	}

	public function test_an_approval_for_a_plugin_turned_off_since_does_not_run(): void {
		$held = self::call( 'acme/nuke' );
		$this->assertSame( 'waiting_for_approval', $held['status'] );
		Others::update( array( 'sources' => array( 'acme' => false ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		OAuth::set_grant( null );
		$done = Approvals::approve( $held['approval_id'] );
		$this->assertSame( Changes::FAILED, $done['status'] );
		$this->assertSame( 0, self::$calls['acme/nuke'] ?? 0 );
	}

	public function test_drafts_only_refuses_their_writes_but_not_their_reads(): void {
		$this->app( array_merge( OAuth::SCOPES, array( OAuth::DRAFTS_ONLY ) ) );
		$this->assertSame( 'drafts_only', self::call( 'acme/write-thing' )->get_error_code() );
		$this->assertSame( 'drafts_only', self::call( 'acme/nuke' )->get_error_code() );
		$this->assertSame( 'acme/read-thing', self::call( 'acme/read-thing' )['ran'] );
		$this->assertSame( 0, Changes::query( array( 'per_page' => 5 ) )['total'], 'nothing held' );
	}

	public function test_input_storage_would_change_is_never_held_and_a_damaged_row_never_runs(): void {
		$refused = self::call( 'acme/write-thing', array( 'meta_key' => '_price' ) );
		$this->assertSame( 'cannot_hold', $refused->get_error_code(), 'meta_key would be stored masked and run as the placeholder' );
		$this->assertSame( 0, Changes::query( array( 'per_page' => 5 ) )['total'], 'nothing held' );

		$id = Changes::add(
			array(
				'ability' => 'acme/write-thing',
				'summary' => 'damaged',
				'status'  => Changes::PENDING,
				'args'    => array( 'api_key' => 'x' ), // Stored masked.
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		OAuth::set_grant( null );
		$this->assertSame( Changes::FAILED, Approvals::approve( $id )['status'] );
		$this->assertSame( 0, self::$calls['acme/write-thing'] ?? 0 );
	}

	public function test_readonly_and_destructive_is_held_and_foreign_flareo_names_stay_out(): void {
		$this->assertSame( 'permanent', Gateway::catalog()['acme/both'], 'destructive wins' );
		$this->assertSame( 'waiting_for_approval', self::call( 'acme/both' )['status'] );
		$this->assertSame( 0, self::$calls['acme/both'] ?? 0 );
		$this->assertArrayNotHasKey( 'flareo/foreign-x', Gateway::catalog(), 'Flareo\'s namespace is Flareo\'s own abilities only' );
		$this->assertSame( 'unknown_ability', self::call( 'flareo/foreign-x' )->get_error_code() );
	}

	public function test_a_permission_that_depends_on_the_input_is_checked_with_it(): void {
		$mine  = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$names = array_column( Gateway::discover( array( 'per_page' => 50 ) )['abilities'], 'name' );
		$this->assertNotContains( 'acme/by-input', $names, 'without input it can\'t say yes' );
		$this->assertSame( 'acme/by-input', self::call( 'acme/by-input', array( 'id' => $mine ) )['ran'], 'with the post ID it can' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->app( OAuth::SCOPES );
		$this->assertSame( 'not_allowed', self::call( 'acme/by-input', array( 'id' => $mine ) )->get_error_code(), 'someone else\'s post' );
	}

	public function test_get_started_says_so(): void {
		$this->assertContains( 'Abilities from other plugins (not flareo/…) that change anything always wait for an administrator\'s approval, and can\'t be undone from Flareo.', Gateway::get_started()['how_it_works'] );
	}

	public function test_the_rest_fields(): void {
		do_action( 'rest_api_init' );
		$get = static fn(): \WP_REST_Response => rest_do_request( new \WP_REST_Request( 'GET', '/p21-flareo/v1/admin/mcp/others' ) );
		$this->assertSame( 403, $get()->get_status(), 'an editor can\'t see or change it' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$state = $get()->get_data();
		$this->assertTrue( $state['enabled'] );
		$acme = array_values( array_filter( $state['sources'], static fn( $s ) => 'acme' === $s['id'] ) )[0];
		$this->assertSame( 'acme', $acme['label'], 'no plugin with that folder: the namespace' );
		$this->assertTrue( $acme['on'] );
		$this->assertSame(
			array(
				'read'        => 2, // read-thing, by-input.
				'write'       => 1,
				'destructive' => 2, // nuke, both.
			),
			$acme['counts']
		);
		$this->assertSame( array( 'name', 'label', 'description', 'kind' ), array_keys( $acme['abilities'][0] ) );
		$this->assertNotContains( 'acme/hidden', array_column( $acme['abilities'], 'name' ) );
		$this->assertSame( 'WordPress', array_values( array_filter( $state['sources'], static fn( $s ) => 'core' === $s['id'] ) )[0]['label'] ?? 'WordPress' );

		$post = new \WP_REST_Request( 'POST', '/p21-flareo/v1/admin/mcp/others' );
		$post->set_header( 'Content-Type', 'application/json' );
		$post->set_body(
			(string) wp_json_encode(
				array(
					'enabled' => true,
					'sources' => array( 'beta' => false ),
				)
			)
		);
		$saved = rest_do_request( $post )->get_data();
		$this->assertFalse( array_values( array_filter( $saved['sources'], static fn( $s ) => 'beta' === $s['id'] ) )[0]['on'] );
		$this->assertArrayNotHasKey( 'beta/status', Gateway::catalog() );

		$str = new \WP_REST_Request( 'POST', '/p21-flareo/v1/admin/mcp/others' );
		$str->set_header( 'Content-Type', 'application/json' );
		$str->set_body( (string) wp_json_encode( array( 'enabled' => 'false' ) ) );
		$this->assertFalse( rest_do_request( $str )->get_data()['enabled'], '"false" is false' );
		Others::update( array( 'enabled' => true ) );

		$bad = new \WP_REST_Request( 'POST', '/p21-flareo/v1/admin/mcp/others' );
		$bad->set_header( 'Content-Type', 'application/json' );
		$bad->set_body( (string) wp_json_encode( array( 'sources' => array( 'beta' => 'maybe' ) ) ) );
		$this->assertSame( 400, rest_do_request( $bad )->get_status() );
	}
}
