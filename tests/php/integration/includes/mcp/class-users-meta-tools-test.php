<?php
/**
 * D31: users (create, update, delete, with wp-admin's guards) and custom fields (post meta) abilities.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Mcp\Tools\Post_Meta_Tools;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Users and post meta.
 *
 * @covers \P21\Flareo\Mcp\Tools\User_Tools
 * @covers \P21\Flareo\Mcp\Tools\Post_Meta_Tools
 */
final class Users_Meta_Tools_Test extends Integration_Test_Case {

	private const GRANT = 'fedcba9876543210';

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( Mcp_Options::OPTION );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->as( $this->admin );
		Tools::reset();
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		parent::tear_down();
	}

	/**
	 * Act as this user through a connected app.
	 *
	 * @param int          $user  User.
	 * @param list<string> $scope Scopes.
	 */
	private function as( int $user, array $scope = OAuth::SCOPES ): void {
		wp_set_current_user( $user );
		$grant = array(
			'id'          => self::GRANT,
			'client_name' => 'Claude',
			'scope'       => $scope,
		);
		OAuth::set_grant( $grant );
		update_user_meta( $user, OAuth::GRANT_META . self::GRANT, $grant + array( 'created' => time() ) );
	}

	/**
	 * Run an ability's callback.
	 *
	 * @param string               $name  Ability.
	 * @param array<string, mixed> $input Input.
	 * @return mixed
	 */
	private static function ability( string $name, array $input = array() ) {
		return call_user_func( Tools::defs()[ $name ]['callback'], $input );
	}

	/**
	 * The newest change row.
	 *
	 * @return array<string, mixed>
	 */
	private static function last(): array {
		return Changes::query( array( 'per_page' => 1 ) )['items'][0];
	}

	public function test_the_abilities_their_classes_and_areas(): void {
		$defs = Tools::defs();
		$want = array(
			'flareo/user-create'      => 'edit',
			'flareo/user-update'      => 'edit',
			'flareo/user-delete'      => 'permanent',
			'flareo/post-meta-list'   => 'view',
			'flareo/post-meta-get'    => 'view',
			'flareo/post-meta-update' => 'edit',
			'flareo/post-meta-delete' => 'edit',
		);
		foreach ( $want as $name => $class ) {
			$this->assertSame( $class, $defs[ $name ]['class'], $name );
			$this->assertSame( 'permanent' !== $class && 'view' !== $class, null !== $defs[ $name ]['undo'], $name . ': undo' );
		}
		$areas = array_column( \P21\Flareo\Rest\Context_Controller::abilities()->get_data()['items'], 'area', 'name' );
		$this->assertSame( 'users', $areas['flareo/user-create'] );
		$this->assertSame( 'posts', $areas['flareo/post-meta-update'] );

		// A Read connection can run the reads and none of the writes (the registered permission callback).
		$this->as( $this->admin, array( 'read' ) );
		$this->assertTrue( Tools::can( 'view' ) );
		$this->assertFalse( Tools::can( 'edit' ) );
		$this->assertFalse( Tools::can( 'permanent' ) );
	}

	public function test_user_create_with_a_role_notify_and_undo(): void {
		$r = self::ability(
			'flareo/user-create',
			array(
				'login'        => 'newbie',
				'email'        => 'newbie@example.org',
				'role'         => 'editor',
				'display_name' => 'New Bie',
				'password'     => 'Sup3r-secret-pass!',
				'bio'          => 'Hi <script>x</script>',
			)
		);
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$this->assertSame( array( 'editor' ), $r['roles'] );
		$this->assertArrayNotHasKey( 'password', $r );
		$user = get_userdata( $r['id'] );
		$this->assertTrue( wp_check_password( 'Sup3r-secret-pass!', $user->user_pass, $user->ID ) );
		$this->assertStringNotContainsString( '<script>', $user->description );
		$this->assertNotEmpty( tests_retrieve_phpmailer_instance()->get_sent(), 'the standard new-user email' );

		$row = self::last();
		$this->assertSame( 'flareo/user-create', $row['ability'] );
		$this->assertStringNotContainsString( 'Sup3r', (string) wp_json_encode( $row ), 'never logged' );

		// Content they wrote goes to the one undoing.
		$post = self::factory()->post->create( array( 'post_author' => $r['id'] ) );
		$this->assertSame( array( 'undone' => $row['id'] ), Tools::undo( $row['id'] ) );
		$this->assertFalse( get_userdata( $r['id'] ) );
		$this->assertSame( $this->admin, (int) get_post( $post )->post_author );
	}

	public function test_user_create_checks(): void {
		reset_phpmailer_instance();
		$quiet = self::ability(
			'flareo/user-create',
			array(
				'login'  => 'quiet',
				'email'  => 'quiet@example.org',
				'notify' => false,
			)
		);
		$this->assertSame( array( get_option( 'default_role' ) ), $quiet['roles'], 'the default role' );
		$this->assertFalse( tests_retrieve_phpmailer_instance()->get_sent(), 'notify false: no email' );

		$bad = array(
			array( 'login' => 'quiet', 'email' => 'other@example.org' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			array( 'login' => 'other', 'email' => 'quiet@example.org' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			array( 'login' => 'bad<name>', 'email' => 'b@example.org' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			array( 'login' => 'mail', 'email' => 'not-an-email' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			array( 'login' => 'ghost', 'email' => 'g@example.org', 'role' => 'nope' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		);
		foreach ( $bad as $input ) {
			$this->assertWPError( self::ability( 'flareo/user-create', $input ), (string) wp_json_encode( $input ) );
		}

		// An editor can't create users at all.
		$this->as( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/user-create', array( 'login' => 'x1', 'email' => 'x1@example.org' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_a_role_other_than_the_default_needs_promote_users(): void {
		$role = add_role( 'hr', 'HR', array( 'read' => true, 'create_users' => true, 'list_users' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertNotNull( $role );
		$this->as( self::factory()->user->create( array( 'role' => 'hr' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/user-create', array( 'login' => 'p1', 'email' => 'p1@example.org', 'role' => 'editor' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertIsArray( self::ability( 'flareo/user-create', array( 'login' => 'p2', 'email' => 'p2@example.org', 'notify' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		remove_role( 'hr' );
	}

	public function test_user_update_guards_and_undo(): void {
		$editor = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Ed',
			)
		);
		$r      = self::ability(
			'flareo/user-update',
			array(
				'id'           => $editor,
				'display_name' => 'Edith',
				'role'         => 'author',
				'website'      => 'https://edith.example.org',
			)
		);
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$this->assertSame( array( 'author' ), $r['roles'] );
		$this->assertSame( 'Edith', $r['name'] );
		$row = self::last();
		$this->assertSame( array( 'undone' => $row['id'] ), Tools::undo( $row['id'] ) );
		clean_user_cache( $editor );
		$back = get_userdata( $editor );
		$this->assertSame( 'Ed', $back->display_name );
		$this->assertSame( array( 'editor' ), array_values( $back->roles ) );

		// A password change is never logged or returned, and the log says it can't be undone.
		$p = self::ability(
			'flareo/user-update',
			array(
				'id'       => $editor,
				'password' => 'An0ther-secret!',
			)
		);
		$this->assertTrue( $p['password_changed'] );
		$row = self::last();
		$this->assertStringNotContainsString( 'An0ther', (string) wp_json_encode( $row ) );
		$this->assertStringContainsString( 'can\'t be undone', (string) $row['note'] );

		// Guards.
		$this->assertSame( 'own_role', self::ability( 'flareo/user-update', array( 'id' => $this->admin, 'role' => 'editor' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'bad_role', self::ability( 'flareo/user-update', array( 'id' => $editor, 'role' => 'nope' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertSame( 'bad_value', self::ability( 'flareo/user-update', array( 'id' => $other, 'email' => get_userdata( $editor )->user_email ) )->get_error_code(), 'email taken' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// The last administrator can't be demoted, even by another account that may edit them.
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => 'ID',
			)
		);
		foreach ( $admins as $a ) {
			if ( (int) $a !== $this->admin ) {
				get_userdata( (int) $a )->set_role( 'editor' );
			}
		}
		$helper = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $helper )->add_cap( 'promote_users' );
		get_userdata( $helper )->add_cap( 'edit_users' );
		$this->as( $helper );
		$this->assertSame( 'last_admin', self::ability( 'flareo/user-update', array( 'id' => $this->admin, 'role' => 'editor' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// A subscriber edits only themself, never a role.
		$this->as( $other );
		$this->assertIsArray( self::ability( 'flareo/user-update', array( 'id' => $other, 'first_name' => 'Me' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'forbidden', self::ability( 'flareo/user-update', array( 'id' => $editor, 'first_name' => 'You' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_send_reset_link(): void {
		$u = self::factory()->user->create( array( 'role' => 'author' ) );
		reset_phpmailer_instance();
		$r = self::ability(
			'flareo/user-update',
			array(
				'id'              => $u,
				'send_reset_link' => true,
			)
		);
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$this->assertNotEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	public function test_user_delete_guards_and_reassign(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = self::factory()->post->create( array( 'post_author' => $author ) );
		$this->assertSame( 'reassign_required', self::ability( 'flareo/user-delete', array( 'id' => $author ) )->get_error_code() );
		$this->assertSame( 'bad_value', self::ability( 'flareo/user-delete', array( 'id' => $author, 'reassign_to' => $author ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'self', self::ability( 'flareo/user-delete', array( 'id' => $this->admin ) )->get_error_code() );

		$r = self::ability( 'flareo/user-delete', array( 'id' => $author, 'reassign_to' => $this->admin ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( $author, $r['deleted'] );
		$this->assertSame( $this->admin, (int) get_post( $post )->post_author );
		$row = self::last();
		$this->assertSame( 'flareo/user-delete', $row['ability'] );
		$this->assertSame( 'not_undoable', Tools::undo( $row['id'] )->get_error_code() );

		$empty = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertSame( $empty, self::ability( 'flareo/user-delete', array( 'id' => $empty ) )['deleted'], 'no content: no reassign needed' );

		// The last administrator, by someone else who may delete users.
		foreach ( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) ) as $a ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			if ( (int) $a !== $this->admin ) {
				get_userdata( (int) $a )->set_role( 'editor' );
			}
		}
		$helper = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $helper )->add_cap( 'delete_users' );
		$this->as( $helper );
		$this->assertSame( 'last_admin', self::ability( 'flareo/user-delete', array( 'id' => $this->admin ) )->get_error_code() );

		$this->as( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/user-delete', array( 'id' => $helper ) )->get_error_code() );
	}

	/**
	 * Multisite only (WP_TESTS_MULTISITE=1): core lets a site admin remove a super admin from the site; an app may not.
	 *
	 * @group ms-required
	 */
	public function test_a_site_admin_never_removes_a_super_admin(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$super = self::factory()->user->create( array( 'role' => 'subscriber' ) ); // No content: only the guard can refuse.
		grant_super_admin( $super );
		$this->assertTrue( current_user_can( 'remove_user', $super ), 'core alone would allow it' );
		$this->assertSame( 'forbidden', self::ability( 'flareo/user-delete', array( 'id' => $super ) )->get_error_code() );
		$this->assertTrue( is_user_member_of_blog( $super ) );

		grant_super_admin( $this->admin );
		$this->as( $this->admin );
		$this->assertSame( $super, self::ability( 'flareo/user-delete', array( 'id' => $super ) )['deleted'], 'a super admin still can' );
		revoke_super_admin( $this->admin );
		revoke_super_admin( $super );
	}

	public function test_post_meta_read_masks_and_never_builds_objects(): void {
		$post = self::factory()->post->create();
		add_post_meta( $post, 'subtitle', 'Spring sale' );
		add_post_meta( $post, 'colour', 'red' );
		add_post_meta( $post, 'colour', 'blue' );
		add_post_meta( $post, 'api_key', 'sk-live-1234' );
		add_post_meta( $post, 'settings', array( 'size' => 3, 'password' => 'hunter2' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		global $wpdb;
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $post, 'meta_key' => 'evil', 'meta_value' => 'O:8:"stdClass":1:{s:1:"a";i:1;}' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A stored PHP object, as a plugin might leave one.
		wp_cache_delete( $post, 'post_meta' );

		$list = self::ability( 'flareo/post-meta-list', array( 'id' => $post ) );
		$by   = array_column( $list['items'], 'values', 'key' );
		$this->assertSame( array( 'Spring sale' ), $by['subtitle'] );
		$this->assertSame( array( 'red', 'blue' ), $by['colour'] );
		$this->assertSame( array( Mask::PLACEHOLDER ), $by['api_key'] );
		$this->assertSame( Mask::PLACEHOLDER, $by['settings'][0]['password'] );
		$this->assertSame( 3, $by['settings'][0]['size'] );
		$this->assertSame( array( Post_Meta_Tools::OBJECT ), $by['evil'], 'never unserialized into an object' );

		$this->assertSame( array( 'key' => 'subtitle', 'value' => 'Spring sale' ), self::ability( 'flareo/post-meta-get', array( 'id' => $post, 'key' => 'subtitle' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 'red', 'blue' ), self::ability( 'flareo/post-meta-get', array( 'id' => $post, 'key' => 'colour' ) )['values'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'not_found', self::ability( 'flareo/post-meta-get', array( 'id' => $post, 'key' => 'nope' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// Someone who can't edit the post reads nothing.
		$this->as( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/post-meta-list', array( 'id' => $post ) )->get_error_code() );
	}

	public function test_post_meta_update_add_and_undo(): void {
		$post = self::factory()->post->create();
		add_post_meta( $post, 'colour', 'red' );
		add_post_meta( $post, 'colour', 'blue' );
		$r = self::ability(
			'flareo/post-meta-update',
			array(
				'id'     => $post,
				'values' => array(
					'colour' => 'green',
					'specs'  => array( 'w' => 10, 'tags' => array( 'a', 'b' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				),
			)
		);
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$this->assertSame( array( 'green' ), get_post_meta( $post, 'colour' ), 'replaced: one value' );
		$this->assertSame( array( 'w' => 10, 'tags' => array( 'a', 'b' ) ), get_post_meta( $post, 'specs', true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$row = self::last();
		$this->assertSame( 'flareo/post-meta-update', $row['ability'] );

		self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( 'colour' => 'pink' ), 'add' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 'green', 'pink' ), get_post_meta( $post, 'colour' ) );
		$add = self::last();
		$this->assertSame( 'conflict', Tools::undo( $row['id'] )->get_error_code(), 'changed again since' );
		Tools::undo( $add['id'] );
		$this->assertSame( array( 'undone' => $row['id'] ), Tools::undo( $row['id'] ) );
		$this->assertSame( array( 'red', 'blue' ), get_post_meta( $post, 'colour' ) );
		$this->assertSame( array(), get_post_meta( $post, 'specs' ), 'a new key goes on undo' );
	}

	public function test_post_meta_refuses_serialized_php_and_respects_meta_caps(): void {
		$post = self::factory()->post->create();
		foreach ( array( 'O:8:"stdClass":0:{}', 'a:1:{i:0;s:1:"x";}', array( 'nested' => 'O:1:"X":0:{}' ) ) as $bad ) {
			$r = self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( 'x' => $bad ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$this->assertSame( 'bad_value', $r->get_error_code(), (string) wp_json_encode( $bad ) );
		}
		$this->assertSame( array(), get_post_meta( $post, 'x' ) );

		// Protected keys: as WordPress decides (an admin by default may not; a filter can allow it).
		$this->assertSame( 'forbidden', self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( '_secret_flag' => '1' ) ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		add_filter( 'auth_post_meta__seo_title', '__return_true' );
		$this->assertIsArray( self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( '_seo_title' => 'Hi' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'Hi', get_post_meta( $post, '_seo_title', true ) );

		$this->assertSame( 'bad_value', self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array_fill_keys( array_map( 'strval', range( 1, 51 ) ), 'x' ) ) )->get_error_code(), '50 keys at most' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// An author can't touch someone else's post.
		$this->as( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( 'a' => 'b' ) ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_post_meta_delete_one_value_all_and_undo(): void {
		$post = self::factory()->post->create();
		add_post_meta( $post, 'colour', 'red' );
		add_post_meta( $post, 'colour', 'blue' );
		add_post_meta( $post, 'size', 'L' );
		$this->assertSame( 'bad_value', self::ability( 'flareo/post-meta-delete', array( 'id' => $post, 'keys' => array( 'colour', 'size' ), 'value' => 'red' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		self::ability( 'flareo/post-meta-delete', array( 'id' => $post, 'keys' => array( 'colour' ), 'value' => 'red' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 'blue' ), get_post_meta( $post, 'colour' ) );
		$one = self::last();
		Tools::undo( $one['id'] );
		$this->assertEqualsCanonicalizing( array( 'red', 'blue' ), get_post_meta( $post, 'colour' ) );

		self::ability( 'flareo/post-meta-delete', array( 'id' => $post, 'keys' => array( 'colour', 'size' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array(), get_post_meta( $post, 'size' ) );
		$this->assertSame( 'not_found', self::ability( 'flareo/post-meta-delete', array( 'id' => $post, 'keys' => array( 'size' ) ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		Tools::undo( self::last()['id'] );
		$this->assertSame( array( 'L' ), get_post_meta( $post, 'size' ) );
	}

	public function test_a_secret_looking_field_is_masked_in_the_log_and_not_undone(): void {
		$post = self::factory()->post->create();
		add_post_meta( $post, 'api_key', 'sk-old-1111' );
		self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( 'api_key' => 'sk-new-2222' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$row = self::last();
		$this->assertStringNotContainsString( 'sk-old', (string) wp_json_encode( $row ) );
		$this->assertStringNotContainsString( 'sk-new', (string) wp_json_encode( $row ) );
		$this->assertSame( 'not_undoable', Tools::undo( $row['id'] )->get_error_code() );
		$this->assertSame( 'sk-new-2222', get_post_meta( $post, 'api_key', true ), 'never overwritten with the mask' );
	}

	public function test_a_slashed_key_never_reaches_a_protected_one(): void {
		$post = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $post, '_wp_page_template', 'default' );
		$r = self::ability( 'flareo/post-meta-update', array( 'id' => $post, 'values' => array( '\\_wp_page_template' => 'evil.php' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$this->assertSame( 'default', get_post_meta( $post, '_wp_page_template', true ), 'core unslashes keys: the key is slashed first' );
		$this->assertSame( 'evil.php', get_post_meta( $post, '\\_wp_page_template', true ), 'stored under its literal name' );
		self::ability( 'flareo/post-meta-delete', array( 'id' => $post, 'keys' => array( '\\_wp_page_template' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'default', get_post_meta( $post, '_wp_page_template', true ) );
		$this->assertSame( '', get_post_meta( $post, '\\_wp_page_template', true ) );
	}

	public function test_protected_keys_are_read_only_where_wordpress_allows_editing_them(): void {
		$post = self::factory()->post->create();
		add_post_meta( $post, '_private_note', 'hidden' );
		add_post_meta( $post, '_open_note', 'shown' );
		add_post_meta( $post, 'count', '5' );
		add_filter( 'auth_post_meta__open_note', '__return_true' );
		$keys = array_column( self::ability( 'flareo/post-meta-list', array( 'id' => $post ) )['items'], 'key' );
		$this->assertNotContains( '_private_note', $keys );
		$this->assertContains( '_open_note', $keys );
		$this->assertSame( 'forbidden', self::ability( 'flareo/post-meta-get', array( 'id' => $post, 'key' => '_private_note' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// A JSON 5 means the stored "5".
		$this->assertIsArray( self::ability( 'flareo/post-meta-delete', array( 'id' => $post, 'keys' => array( 'count' ), 'value' => 5 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array(), get_post_meta( $post, 'count' ) );
	}

	public function test_undoing_a_role_change_keeps_the_guards(): void {
		$u = self::factory()->user->create( array( 'role' => 'editor' ) );
		self::ability( 'flareo/user-update', array( 'id' => $u, 'role' => 'author' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$row = self::last();
		remove_role( 'editor' ); // The earlier role no longer exists: undo can't give it.
		$this->assertSame( 'bad_role', Tools::undo( $row['id'] )->get_error_code() );
		populate_roles();
	}

	public function test_an_app_never_changes_your_own_email_or_password(): void {
		foreach ( array( array( 'email' => 'me2@example.org' ), array( 'password' => 'N3w-pass-word!' ) ) as $change ) {
			$r = self::ability( 'flareo/user-update', array( 'id' => $this->admin ) + $change );
			$this->assertSame( 'own_account', $r->get_error_code(), (string) wp_json_encode( array_keys( $change ) ) );
		}
		$this->assertIsArray( self::ability( 'flareo/user-update', array( 'id' => $this->admin, 'first_name' => 'Ada' ) ), 'other own fields are fine' );
		$this->assertIsArray( self::ability( 'flareo/user-update', array( 'id' => $this->admin, 'email' => strtoupper( get_userdata( $this->admin )->user_email ), 'first_name' => 'Ada' ) ), 'the same email is no change' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertIsArray( self::ability( 'flareo/user-update', array( 'id' => $other, 'email' => 'other-new@example.org' ) ), 'another user\'s email, under edit_user' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_change_log_entries_are_exported_and_erased_with_the_account(): void {
		$u = self::ability(
			'flareo/user-create',
			array(
				'login'        => 'privacy',
				'email'        => 'privacy@example.org',
				'display_name' => 'Pri Vacy',
				'notify'       => false,
			)
		);
		self::ability( 'flareo/user-update', array( 'id' => $u['id'], 'email' => 'privacy2@example.org' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$update = self::last();

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$this->assertArrayHasKey( 'flareo-changes', $exporters );
		$export = call_user_func( $exporters['flareo-changes']['callback'], 'privacy2@example.org', 1 );
		$this->assertCount( 2, $export['data'], 'the create and the update, by account' );
		$this->assertStringContainsString( 'privacy@example.org', (string) wp_json_encode( $export['data'] ), 'the earlier email too' );
		$old = call_user_func( $exporters['flareo-changes']['callback'], 'privacy@example.org', 1 );
		$this->assertCount( 2, $old['data'], 'the earlier email finds the entries that hold it' );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$erased  = call_user_func( $erasers['flareo-changes']['callback'], 'privacy2@example.org', 1 );
		$this->assertTrue( $erased['items_removed'] );
		$row  = Changes::get( $update['id'] );
		$json = (string) wp_json_encode( $row );
		$this->assertStringNotContainsString( 'privacy@example.org', $json );
		$this->assertStringNotContainsString( 'privacy2@example.org', $json );
		$this->assertStringNotContainsString( 'Pri Vacy', $json );
		$this->assertSame( 'not_undoable', Tools::undo( $update['id'] )->get_error_code() );
		$this->assertSame( 'not_undoable', Tools::undo( $update['id'], true )->get_error_code(), 'not even forced' );
		$this->assertSame( 'privacy2@example.org', get_userdata( $u['id'] )->user_email, 'the account itself is WordPress\'s to erase' );
	}
}
