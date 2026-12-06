<?php
/**
 * PR 4b-1: the core WordPress abilities (media, terms, menus, comments, users, settings, plugins and themes):
 * each write logged and undone, each permanent one run at once and logged (D18: the gateway requires
 * Permanent access), the role × ability matrix, and Drafts only.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Mcp\Tools\Comment_Tools;
use P21\Flareo\Mcp\Tools\Extension_Tools;
use P21\Flareo\Mcp\Tools\Media_Tools;
use P21\Flareo\Mcp\Tools\Menu_Tools;
use P21\Flareo\Mcp\Tools\Option_Tools;
use P21\Flareo\Mcp\Tools\Term_Tools;
use P21\Flareo\Mcp\Tools\User_Tools;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Ability groups.
 *
 * @covers \P21\Flareo\Mcp\Tools
 * @covers \P21\Flareo\Mcp\Tools\Group
 * @covers \P21\Flareo\Mcp\Tools\Media_Tools
 * @covers \P21\Flareo\Mcp\Tools\Term_Tools
 * @covers \P21\Flareo\Mcp\Tools\Menu_Tools
 * @covers \P21\Flareo\Mcp\Tools\Comment_Tools
 * @covers \P21\Flareo\Mcp\Tools\User_Tools
 * @covers \P21\Flareo\Mcp\Tools\Option_Tools
 * @covers \P21\Flareo\Mcp\Tools\Extension_Tools
 */
final class Tool_Groups_Test extends Integration_Test_Case {

	private const GRANT = '0123456789abcdef';

	/** A 1×1 PNG. */
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * A dummy plugin file this test wrote.
	 *
	 * @var string
	 */
	private string $dummy = '';

	public function set_up(): void {
		parent::set_up();
		// D18: installs run at once now. No WordPress.org call in tests (plugins_api warns when HTTP fails).
		add_filter( 'plugins_api', static fn() => new \WP_Error( 'no_network', 'No network in tests.' ) );
		add_filter( 'themes_api', static fn() => new \WP_Error( 'no_network', 'No network in tests.' ) );
		delete_option( Mcp_Options::OPTION );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->as( $this->admin );
		Tools::reset();
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		if ( '' !== $this->dummy ) {
			wp_delete_file( $this->dummy );
			wp_clean_plugins_cache();
		}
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
	 * Run an ability's callback (Gateway's gates are tested in the adapter suite).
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

	public function test_every_group_is_registered_with_a_class_and_edits_have_undo(): void {
		$defs = Tools::defs();
		foreach ( array( 'flareo/media-upload', 'flareo/term-create', 'flareo/menu-item-add', 'flareo/comment-moderate', 'flareo/users-list', 'flareo/options-update', 'flareo/plugin-activate', 'flareo/theme-activate' ) as $name ) {
			$this->assertArrayHasKey( $name, $defs );
		}
		foreach ( $defs as $name => $def ) {
			$this->assertMatchesRegularExpression( '#^flareo/[a-z]+(-[a-z]+)*$#', $name );
			$this->assertContains( $def['class'], array( 'view', 'edit', 'permanent' ), $name );
			if ( 'edit' === $def['class'] ) {
				$this->assertNotNull( $def['undo'], $name . ': every edit can be undone' );
			}
			if ( 'permanent' === $def['class'] && ! in_array( $name, array( 'flareo/plugin-activate', 'flareo/plugin-deactivate', 'flareo/theme-activate' ), true ) ) {
				$this->assertNull( $def['undo'], $name . ': permanent means no undo (switches run code, so they need Permanent, and are still undoable)' );
			}
			$this->assertLessThanOrEqual( Tools::PAGE_MAX, $def['properties']['per_page']['maximum'] ?? Tools::PAGE_MAX, $name . ': lists cap at 50 (§8)' );
		}
		$this->assertSame( array_map( static fn( $d ) => $d['class'], $defs ), Tools::classes() );
	}

	/**
	 * Role × ability: who may run what (on top of the app's access, which Gateway checks).
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>}>
	 */
	public static function matrix(): array {
		$all  = array( 'administrator', 'editor', 'author', 'contributor' );
		$self = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );
		return array(
			'posts-list'     => array( 'flareo/posts-list', array(), $all ),
			'media-list'     => array( 'flareo/media-list', array(), array( 'administrator', 'editor', 'author' ) ),
			'terms-list'     => array( 'flareo/terms-list', array(), $all ),
			'menus-list'     => array( 'flareo/menus-list', array(), array( 'administrator' ) ),
			'comments-list'  => array( 'flareo/comments-list', array(), array( 'administrator', 'editor' ) ),
			'users-list'     => array( 'flareo/users-list', array(), array( 'administrator' ) ),
			'user-get self'  => array( 'flareo/user-get', array( 'id' => 0 ), $self ),
			'options-get'    => array( 'flareo/options-get', array(), array( 'administrator' ) ),
			'plugins-list'   => array( 'flareo/plugins-list', array(), array( 'administrator' ) ),
			'themes-list'    => array( 'flareo/themes-list', array(), array( 'administrator' ) ),
			'term-create'    => array( 'flareo/term-create', array( 'name' => 'Matrix' ), array( 'administrator', 'editor' ) ),
			'menu-item-add'  => array( 'flareo/menu-item-add', array( 'menu' => -1 ), array( 'administrator' ) ),
			'options-update' => array( 'flareo/options-update', array( 'values' => array( 'blogdescription' => 'Matrix' ) ), array( 'administrator' ) ),
			'plugin-install' => array( 'flareo/plugin-install', array( 'slug' => 'x' ), array( 'administrator' ) ),
		);
	}

	/**
	 * The role × ability matrix.
	 *
	 * @dataProvider matrix
	 *
	 * @param string               $ability Ability.
	 * @param array<string, mixed> $input   Input.
	 * @param list<string>         $allowed Roles that may run it.
	 */
	public function test_role_matrix( string $ability, array $input, array $allowed ): void {
		$menu = wp_create_nav_menu( 'Matrix ' . wp_rand() );
		foreach ( array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ) as $role ) {
			$user = self::factory()->user->create( array( 'role' => $role ) );
			$this->as( $user );
			$args = $input;
			if ( isset( $args['id'] ) && 0 === $args['id'] ) {
				$args['id'] = $user;
			}
			if ( isset( $args['menu'] ) ) {
				$args['menu'] = $menu;
				$args        += array(
					'title' => 'Home',
					'url'   => 'https://example.org/',
				);
			}
			$r      = self::ability( $ability, $args );
			$denied = is_wp_error( $r ) && 'forbidden' === $r->get_error_code();
			$this->assertSame( ! in_array( $role, $allowed, true ), $denied, $ability . ' as ' . $role . ': ' . ( is_wp_error( $r ) ? $r->get_error_code() : 'ran' ) );
		}
	}

	public function test_media_upload_types_and_ssrf(): void {
		$r = self::ability(
			'flareo/media-upload',
			array(
				'data'     => self::PNG,
				'filename' => 'dot.png',
				'alt'      => 'A dot',
			)
		);
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$this->assertSame( 'image/png', $r['type'] );
		$this->assertSame( 'A dot', $r['alt'] );
		$row = self::last();
		$this->assertSame( 'flareo/media-upload', $row['ability'] );

		$svg = base64_encode( '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertSame( 'file_type', self::ability( 'flareo/media-upload', array( 'data' => $svg, 'filename' => 'x.svg' ) )->get_error_code(), 'SVG refused by name' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'file_type', self::ability( 'flareo/media-upload', array( 'data' => $svg, 'filename' => 'x.png' ) )->get_error_code(), 'an SVG renamed .png is refused by content' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'bad_url', self::ability( 'flareo/media-upload', array( 'url' => 'http://example.org/a.png' ) )->get_error_code(), 'https only' );
		$this->assertSame( 'download_failed', self::ability( 'flareo/media-upload', array( 'url' => 'https://127.0.0.1/a.png' ) )->get_error_code(), 'no loopback (SSRF)' );
		$this->assertSame( 'download_failed', self::ability( 'flareo/media-upload', array( 'url' => 'https://169.254.169.254/a.png' ) )->get_error_code(), 'no link-local (cloud metadata)' );

		wp_set_current_user( $this->admin );
		$this->assertSame( array( 'undone' => $row['id'] ), Tools::undo( $row['id'] ) );
		$this->assertNull( get_post( (int) $row['object_id'] ), 'undo of an upload deletes it' );
	}

	public function test_media_update_undo_and_delete(): void {
		$id = self::factory()->attachment->create(
			array(
				'post_title'     => 'Old',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$r  = self::ability(
			'flareo/media-update',
			array(
				'id'    => $id,
				'title' => 'New',
				'alt'   => 'Alt',
			)
		);
		$this->assertSame( 'New', $r['title'] );
		$row = self::last();
		$this->assertSame( 'Old', $row['before_data']['title'] );
		Tools::undo( $row['id'] );
		$this->assertSame( 'Old', get_post( $id )->post_title );
		$this->assertSame( '', get_post_meta( $id, '_wp_attachment_image_alt', true ) );

		$this->assertFalse( is_wp_error( self::ability( 'flareo/media-delete', array( 'id' => $id ) ) ) );
		$this->assertNull( get_post( $id ), 'D18: runs at once' );
		$this->assertSame( 'flareo/media-delete', self::last()['ability'] );
		$this->assertSame( 'not_undoable', Tools::undo( self::last()['id'] )->get_error_code() );
	}

	public function test_terms(): void {
		$made = self::ability(
			'flareo/term-create',
			array(
				'taxonomy' => 'category',
				'name'     => 'News',
			)
		);
		$this->assertSame( 'News', $made['name'] );
		$create = self::last();
		self::ability(
			'flareo/term-update',
			array(
				'id'   => $made['id'],
				'name' => 'Updates',
			)
		);
		$update = self::last();
		$this->assertSame( 'News', $update['before_data']['name'] );
		$this->assertSame( 'conflict', Tools::undo( $create['id'] )->get_error_code(), 'renamed since: undo of the create waits' );
		Tools::undo( $update['id'] );
		$this->assertSame( 'News', get_term( $made['id'] )->name );

		$post = self::factory()->post->create();
		$set  = self::ability(
			'flareo/post-terms-set',
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( 'alpha', 'beta' ),
			)
		);
		$this->assertCount( 2, $set['terms'] );
		$this->assertSame( array( 'alpha', 'beta' ), self::last()['after_data']['created'] === array() ? array() : wp_list_pluck( array_map( 'get_term', self::last()['after_data']['created'] ), 'name' ), 'the new tags are recorded' );
		$this->assertSame( 'unknown_term', self::ability( 'flareo/post-terms-set', array( 'id' => $post, 'terms' => array( 'Nope' ) ) )->get_error_code(), 'categories by name must exist' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$created = self::last()['after_data']['created'];
		Tools::undo( self::last()['id'] );
		$this->assertSame( array(), wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
		foreach ( $created as $tag ) {
			$this->assertNull( get_term( $tag, 'post_tag' ), 'undo removes the tags it made, unused now' );
		}
		self::ability(
			'flareo/post-terms-set',
			array(
				'id'       => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( '2024' ),
			)
		);
		$this->assertSame( array( '2024' ), wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'names' ) ), '"2024" is a name, not term 2024' );
		$this->assertSame( 'bad_taxonomy', self::ability( 'flareo/terms-list', array( 'taxonomy' => 'nav_menu' ) )->get_error_code(), 'private taxonomies are out of reach' );

		$this->assertFalse( is_wp_error( self::ability( 'flareo/term-delete', array( 'id' => $made['id'] ) ) ) );
		$this->assertNull( get_term( $made['id'] ), 'D18: runs at once' );
		$this->assertSame( 'flareo/term-delete', self::last()['ability'] );
	}

	public function test_menus(): void {
		$menu = wp_create_nav_menu( 'Main' );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'About',
			)
		);
		$item = self::ability(
			'flareo/menu-item-add',
			array(
				'menu'      => $menu,
				'object'    => 'page',
				'object_id' => $page,
			)
		);
		$this->assertSame( 'About', $item['title'] );
		$this->assertSame( 'post_type', $item['type'] );
		$add = self::last();
		self::ability(
			'flareo/menu-item-update',
			array(
				'id'    => $item['id'],
				'title' => 'About us',
			)
		);
		$update = self::last();
		Tools::undo( $update['id'] );
		$listed = self::ability( 'flareo/menus-list', array( 'menu' => $menu ) )['menus'][0]['items'];
		$this->assertSame( 'About', $listed[0]['title'] );

		self::ability( 'flareo/menu-item-remove', array( 'id' => $item['id'] ) );
		$this->assertCount( 0, (array) wp_get_nav_menu_items( $menu ) );
		Tools::undo( self::last()['id'] );
		$back = (array) wp_get_nav_menu_items( $menu );
		$this->assertCount( 1, $back, 'removal undone: the item is back' );
		$this->assertSame( $page, (int) $back[0]->object_id );
		$this->assertSame( 'gone', Tools::undo( $add['id'] )->get_error_code(), 'the original item no longer exists' );
	}

	public function test_a_menu_update_keeps_the_fields_it_was_not_given_and_undo_puts_them_back(): void {
		$menu = wp_create_nav_menu( 'Kept' );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Shop',
			)
		);
		$id   = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-type'        => 'post_type',
				'menu-item-object'      => 'page',
				'menu-item-object-id'   => $page,
				'menu-item-classes'     => 'cta highlight',
				'menu-item-target'      => '_blank',
				'menu-item-attr-title'  => 'Our shop',
				'menu-item-description' => 'Everything we sell',
				'menu-item-xfn'         => 'nofollow',
				'menu-item-status'      => 'publish',
			)
		);
		$kept = static fn(): array => array(
			implode( ' ', (array) get_post_meta( $id, '_menu_item_classes', true ) ),
			get_post_meta( $id, '_menu_item_target', true ),
			get_post( $id )->post_excerpt,
			get_post( $id )->post_content,
			get_post_meta( $id, '_menu_item_xfn', true ),
		);
		$set  = array( 'cta highlight', '_blank', 'Our shop', 'Everything we sell', 'nofollow' );

		$shown = self::ability(
			'flareo/menu-item-update',
			array(
				'id'       => $id,
				'position' => 3,
			)
		);
		$this->assertSame( $set, $kept(), 'classes, target, attr title, description and XFN survive' );
		$this->assertSame( 'cta highlight', $shown['classes'] );
		$this->assertTrue( $shown['new_tab'] );
		$this->assertSame( '', get_post( $id )->post_title, 'still follows the page title' );
		wp_update_post(
			array(
				'ID'         => $page,
				'post_title' => 'Store',
			)
		);
		$this->assertSame( 'Store', self::ability( 'flareo/menus-list', array( 'menu' => $menu ) )['menus'][0]['items'][0]['title'], 'a rename shows in the menu' );

		self::ability(
			'flareo/menu-item-update',
			array(
				'id'      => $id,
				'title'   => 'Buy',
				'classes' => 'plain',
				'new_tab' => false,
			)
		);
		$this->assertSame( array( 'plain', '', 'Our shop', 'Everything we sell', 'nofollow' ), $kept() );
		$this->assertSame( 'conflict', Tools::undo( self::last()['id'] - 1 )->get_error_code(), 'the first update was changed again' );
		Tools::undo( self::last()['id'] );
		clean_post_cache( $id );
		$this->assertSame( $set, $kept(), 'undo puts every field back' );
		$this->assertSame( '', get_post( $id )->post_title );

		self::ability( 'flareo/menu-item-remove', array( 'id' => $id ) );
		Tools::undo( self::last()['id'] );
		$back = (array) wp_get_nav_menu_items( $menu );
		$this->assertSame( array( 'cta', 'highlight' ), array_values( array_filter( (array) $back[0]->classes ) ), 'a removal undone keeps the fields too' );
		$this->assertSame( '_blank', $back[0]->target );
	}

	public function test_comments(): void {
		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post,
				'comment_author_email' => 'reader@example.org',
				'comment_author_IP'    => '192.0.2.1',
			)
		);
		$listed  = self::ability( 'flareo/comments-list', array( 'post' => $post ) );
		$this->assertSame( 1, $listed['total'] );
		$this->assertStringNotContainsString( 'reader@example.org', (string) wp_json_encode( $listed ), 'no email' );
		$this->assertStringNotContainsString( '192.0.2.1', (string) wp_json_encode( $listed ), 'no IP' );

		self::ability(
			'flareo/comment-moderate',
			array(
				'id'     => $comment,
				'status' => 'spam',
			)
		);
		$this->assertSame( 'spam', wp_get_comment_status( $comment ) );
		Tools::undo( self::last()['id'] );
		$this->assertSame( 'approved', wp_get_comment_status( $comment ) );

		$reply = self::ability(
			'flareo/comment-reply',
			array(
				'id'      => $comment,
				'content' => 'Thanks!',
			)
		);
		$this->assertSame( 'approved', $reply['status'] );
		$this->assertSame( $comment, $reply['parent'] );
		Tools::undo( self::last()['id'] );
		$this->assertSame( 'trash', wp_get_comment_status( $reply['id'] ) );

		$this->assertFalse( is_wp_error( self::ability( 'flareo/comment-delete', array( 'id' => $comment ) ) ) );
		$this->assertNull( get_comment( $comment ), 'D18: runs at once' );
		$this->assertSame( 'flareo/comment-delete', self::last()['ability'] );
	}

	public function test_users_are_read_only_and_without_secrets(): void {
		self::factory()->user->create(
			array(
				'role'         => 'author',
				'user_login'   => 'secretlogin',
				'user_email'   => 'author@example.org',
				'display_name' => 'Ann Author',
			)
		);
		$listed = self::ability( 'flareo/users-list', array( 'search' => 'Ann' ) );
		$this->assertSame( 'Ann Author', $listed['items'][0]['name'] );
		$json = (string) wp_json_encode( $listed );
		$this->assertStringNotContainsString( 'author@example.org', $json );
		$this->assertStringNotContainsString( 'secretlogin', $json );
		$this->assertStringNotContainsString( 'user_pass', $json );
		foreach ( array_keys( Tools::defs() ) as $name ) {
			if ( str_starts_with( $name, 'flareo/user' ) ) {
				$this->assertSame( 'view', Tools::classes()[ $name ], $name . ': users are read only in 1.1' );
			}
		}
	}

	public function test_options_allowlist_undo_and_validation(): void {
		update_option( 'blogdescription', 'Before' );
		$r = self::ability( 'flareo/options-update', array( 'values' => array( 'blogdescription' => 'After <b>' ) ) );
		$this->assertSame( 'After', trim( (string) $r['blogdescription'] ) );
		Tools::undo( self::last()['id'] );
		$this->assertSame( 'Before', get_option( 'blogdescription' ) );
		$this->assertSame( 'not_allowed', self::ability( 'flareo/options-update', array( 'values' => array( 'siteurl' => 'https://evil.example' ) ) )->get_error_code() );
		$this->assertSame( 'not_allowed', self::ability( 'flareo/options-update', array( 'values' => array( 'users_can_register' => 1 ) ) )->get_error_code() );
		$this->assertSame( 'bad_value', self::ability( 'flareo/options-update', array( 'values' => array( 'page_on_front' => 999999 ) ) )->get_error_code() );
		$this->assertSame( 'bad_value', self::ability( 'flareo/options-update', array( 'values' => array( 'timezone_string' => 'Mars/Base' ) ) )->get_error_code() );
		$this->assertSame( array( 'blogdescription' ), array_keys( self::ability( 'flareo/options-get', array( 'names' => array( 'blogdescription', 'admin_email' ) ) ) ), 'never outside the list' );
		$this->assertArrayNotHasKey( 'admin_email', Option_Tools::ALLOWED );
	}

	public function test_plugins_and_themes(): void {
		$this->dummy = WP_PLUGIN_DIR . '/flareo-test-dummy.php';
		file_put_contents( $this->dummy, "<?php\n/**\n * Plugin Name: Flareo Test Dummy\n * Version: 1.0\n */\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		wp_clean_plugins_cache();
		$this->assertContains( 'flareo-test-dummy.php', array_column( self::ability( 'flareo/plugins-list' )['items'], 'plugin' ) );
		$ran = 0;
		add_action(
			'activate_flareo-test-dummy.php',
			static function () use ( &$ran ): void {
				++$ran;
			}
		);
		$this->assertFalse( is_wp_error( self::ability( 'flareo/plugin-activate', array( 'plugin' => 'flareo-test-dummy' ) ) ) );
		$this->assertTrue( is_plugin_active( 'flareo-test-dummy.php' ), 'D18: runs at once (the gateway required Permanent)' );
		$this->assertSame( 1, $ran, 'its activation step ran (not silent)' );
		Tools::undo( self::last()['id'] );
		$this->assertFalse( is_plugin_active( 'flareo-test-dummy.php' ), 'undo deactivates' );
		$this->as( $this->admin );
		$this->assertSame( 'protected', self::ability( 'flareo/plugin-deactivate', array( 'plugin' => plugin_basename( P21_FLAREO_FILE ) ) )->get_error_code(), 'never cuts its own connection' );
		$this->assertSame( 'not_found', self::ability( 'flareo/plugin-activate', array( 'plugin' => 'nope' ) )->get_error_code() );
		activate_plugin( 'flareo-test-dummy.php' );
		$this->assertFalse( is_wp_error( self::ability( 'flareo/plugin-deactivate', array( 'plugin' => 'flareo-test-dummy' ) ) ) );
		$this->assertFalse( is_plugin_active( 'flareo-test-dummy.php' ) );

		add_filter( 'filesystem_method', static fn() => 'direct' ); // CI's checkout may be owned by another user.
		$install = self::ability( 'flareo/plugin-install', array( 'slug' => 'akismet' ) );
		$this->assertWPError( $install, 'runs at once; the tests\' no-HTTP guard stops the WordPress.org call' );
		$this->assertNotSame( 'forbidden', $install->get_error_code() );
		$this->assertSame( 'up_to_date', self::ability( 'flareo/plugin-update', array( 'plugin' => 'flareo-test-dummy' ) )->get_error_code(), 'nothing to update' );
		// D18: updates run at once, so wp_update_plugins() asks WordPress.org: answer it here, and refuse
		// every download (nothing is fetched in tests).
		$package = 'https://downloads.wordpress.org/plugin/flareo-test-dummy.2.0.zip';
		$this->answer_http(
			static function ( string $url ) use ( &$package ) {
				if ( ! str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
					return new \WP_Error( 'no_network', 'No downloads in tests.' );
				}
				$plugins = array(
					'flareo-test-dummy.php'            => array(
						'new_version' => '2.0',
						'package'     => $package,
					),
					plugin_basename( P21_FLAREO_FILE ) => array( 'new_version' => '9.9' ),
				);
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode(
						array(
							'plugins'      => $plugins,
							'translations' => array(),
							'no_update'    => array(),
						)
					),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
		);
		$updates                                    = (object) array( 'response' => array() );
		$updates->response['flareo-test-dummy.php'] = (object) array(
			'new_version' => '2.0',
			'package'     => $package,
		);
		$updates->response[ plugin_basename( P21_FLAREO_FILE ) ] = (object) array( 'new_version' => '9.9' );
		set_site_transient( 'update_plugins', $updates );
		$update = self::ability( 'flareo/plugin-update', array( 'plugin' => 'flareo-test-dummy' ) );
		$this->assertWPError( $update, 'runs at once; the download is stopped by the no-HTTP guard' );
		$this->assertSame( '1.0', get_plugin_data( $this->dummy, false, false )['Version'], 'not updated' );
		$this->assertSame( 'protected', self::ability( 'flareo/plugin-update', array( 'plugin' => plugin_basename( P21_FLAREO_FILE ) ) )->get_error_code(), 'never updates its own connection mid-request' );
		$package = 'https://evil.example/x.zip';
		$updates->response['flareo-test-dummy.php']->package = $package;
		set_site_transient( 'update_plugins', $updates );
		$this->assertSame( 'not_wporg', self::ability( 'flareo/plugin-update', array( 'plugin' => 'flareo-test-dummy' ) )->get_error_code(), 'packages only from downloads.wordpress.org' );
		delete_site_transient( 'update_plugins' );
		add_filter( 'file_mod_allowed', '__return_false' );
		$this->assertSame( 'file_mods_disabled', self::ability( 'flareo/theme-install', array( 'slug' => 'x' ) )->get_error_code(), 'DISALLOW_FILE_MODS' );
		remove_filter( 'file_mod_allowed', '__return_false' );

		$current = get_stylesheet();
		$other   = '';
		foreach ( wp_get_themes() as $slug => $theme ) {
			if ( $slug !== $current && ! $theme->errors() ) {
				$other = (string) $slug;
				break;
			}
		}
		if ( '' === $other ) {
			$this->markTestIncomplete( 'No second theme installed.' );
		}
		$this->assertFalse( is_wp_error( self::ability( 'flareo/theme-activate', array( 'theme' => $other ) ) ) );
		$this->assertSame( $other, get_stylesheet(), 'D18: runs at once' );
		Tools::undo( self::last()['id'] );
		$this->assertSame( $current, get_stylesheet(), 'undo switches back' );
	}

	public function test_drafts_only(): void {
		$draft     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$published = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$scheduled = self::factory()->post->create(
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertTrue( Tools::drafts_allow( 'flareo/post-create', array( 'title' => 'x' ) ) );
		$this->assertTrue( Tools::drafts_allow( 'flareo/post-update', array( 'id' => $draft ) ) );
		$this->assertTrue( Tools::drafts_allow( 'flareo/post-terms-set', array( 'id' => $draft ) ), 'a draft\'s categories and tags' );
		$this->assertFalse( Tools::drafts_allow( 'flareo/post-terms-set', array( 'id' => $published ) ) );
		foreach ( array( $published, $scheduled ) as $live ) {
			foreach ( array( 'flareo/post-update', 'flareo/post-find-replace', 'flareo/post-trash', 'flareo/post-delete' ) as $ability ) {
				$this->assertFalse( Tools::drafts_allow( $ability, array( 'id' => $live ) ), $ability . ' on live content' );
			}
		}
		$this->assertTrue( Tools::drafts_allow( 'flareo/media-upload', array() ), 'drafts need images' );
		$this->assertTrue( Tools::drafts_allow( 'flareo/media-upload', array( 'post' => $draft ) ), 'attached to a draft' );
		$this->assertFalse( Tools::drafts_allow( 'flareo/media-upload', array( 'post' => $published ) ), 'not attached to a live post (its galleries change)' );
		$tag = self::factory()->tag->create( array( 'name' => 'Known' ) );
		$this->assertTrue( Tools::drafts_allow( 'flareo/post-terms-set', array( 'id' => $draft, 'taxonomy' => 'post_tag', 'terms' => array( 'Known', $tag ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( Tools::drafts_allow( 'flareo/post-terms-set', array( 'id' => $draft, 'taxonomy' => 'post_tag', 'terms' => array( 'Brand new' ) ) ), 'no new site-wide tags under Drafts only' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		foreach ( array( 'flareo/media-update', 'flareo/media-delete', 'flareo/term-create', 'flareo/menu-item-add', 'flareo/comment-moderate', 'flareo/options-update', 'flareo/plugin-activate', 'flareo/theme-activate' ) as $ability ) {
			$this->assertFalse( Tools::drafts_allow( $ability, array( 'id' => $draft ) ), $ability . ': outside posts counts as live' );
		}
		$this->assertTrue( Tools::drafts_allow( 'flareo/media-list', array() ), 'reads are never limited' );
	}
}
