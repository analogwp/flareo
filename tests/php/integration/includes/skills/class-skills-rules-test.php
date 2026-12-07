<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * D36: skills and rules, their limits, the built-ins and the admin routes.
 *
 * @covers \P21\Flareo\Skills\Skills
 * @covers \P21\Flareo\Skills\Rules
 * @covers \P21\Flareo\Rest\Skills_Controller
 */
final class Skills_Rules_Test extends Integration_Test_Case {

	/** The starter skills shipped in skills/*.md. */
	private const BUILTINS = array( 'edit-woocommerce-products-in-bulk', 'manage-users-safely', 'tidy-up-the-media-library', 'work-with-seo-plugin-fields', 'write-and-publish-a-post' );

	/**
	 * The built-ins, as on a site: the test suite empties the posts table after the bootstrap's init.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( Skills::SYNC_OPTION );
		Skills::maybe_sync_builtins();
	}

	/**
	 * A valid new skill.
	 *
	 * @param array<string, mixed> $over Fields to change.
	 * @return array<string, mixed>
	 */
	private static function skill( array $over = array() ): array {
		return $over + array(
			'name' => 'Write a product page',
			'when' => 'When asked to write a product page.',
			'body' => "1. Read the product.\n2. Write <b>200</b> words.",
		);
	}

	public function test_the_post_types_are_private_and_admin_only(): void {
		foreach ( array( Skills::POST_TYPE, Rules::POST_TYPE ) as $type ) {
			$object = get_post_type_object( $type );
			$this->assertNotNull( $object, $type );
			$this->assertFalse( $object->public );
			$this->assertFalse( $object->show_in_rest );
			$this->assertFalse( $object->show_ui );
			$this->assertSame( 'manage_options', $object->cap->edit_posts );
			$this->assertSame( 'manage_options', $object->cap->create_posts );
		}
	}

	public function test_the_built_in_skills_are_synced_from_the_files_read_only(): void {
		$slugs = array_column( array_map( array( Skills::class, 'to_array' ), Skills::posts() ), 'source', 'slug' );
		foreach ( self::BUILTINS as $slug ) {
			$this->assertSame( 'builtin', $slugs[ $slug ] ?? null, $slug );
		}
		$this->assertEqualsCanonicalizing( self::BUILTINS, array_slice( array_keys( $slugs ), 0, 5 ), 'built-ins first' );

		$post = Skills::find( 'manage-users-safely' );
		$this->assertStringContainsString( 'flareo/user-create', $post->post_content );
		$this->assertSame( 'builtin', Skills::update( $post, array( 'body' => 'x' ) )->get_error_code() );
		$this->assertSame( 'builtin', Skills::delete( $post )->get_error_code() );

		// Off is kept across a sync; an edited copy in the database is put back from the file.
		Skills::update( $post, array( 'enabled' => false ) );
		Skills::insert(
			array(
				'ID'           => $post->ID,
				'post_content' => 'tampered',
			)
		);
		update_post_meta( $post->ID, Skills::META_BUILTIN, 'old-hash' );
		Skills::sync_builtins();
		$post = Skills::find( 'manage-users-safely' );
		$this->assertStringContainsString( 'flareo/user-create', $post->post_content, 'refreshed from the file' );
		$this->assertSame( 'draft', $post->post_status, 'still off' );
		Skills::update( $post, array( 'enabled' => true ) );
	}

	public function test_the_front_matter_parser(): void {
		$this->assertSame(
			array(
				'slug' => 'do-x',
				'name' => 'Do X',
				'when' => 'When asked to do X.',
				'body' => "# Do X\n\nSteps.\n",
			),
			Skills::parse( "---\r\nname: Do X\r\nslug: Do X\r\nwhen_to_use: \"When asked to do X.\"\r\n---\r\n\r\n# Do X\r\n\r\nSteps.\r\n" )
		);
		$this->assertNull( Skills::parse( "---\nname: No slug\n---\nBody" ) );
		$this->assertNull( Skills::parse( 'No front matter' ) );
	}

	public function test_skill_limits_and_unique_names(): void {
		$this->assertSame( 'bad_value', Skills::create( self::skill( array( 'name' => ' ' ) ) )->get_error_code() );
		$this->assertSame( 'bad_value', Skills::create( self::skill( array( 'when' => '' ) ) )->get_error_code() );
		$long = Skills::create( self::skill( array( 'name' => str_repeat( 'é', 81 ) ) ) );
		$this->assertSame( array( 'too_long', 'name', 80 ), array( $long->get_error_code(), $long->get_error_data()['field'], $long->get_error_data()['max'] ) );
		$this->assertInstanceOf( \WP_Post::class, Skills::create( self::skill( array( 'name' => str_repeat( 'é', 80 ) ) ) ), '80 characters, not bytes' );
		$this->assertSame( 'too_long', Skills::create( self::skill( array( 'when' => str_repeat( 'w', 201 ) ) ) )->get_error_code() );
		$this->assertSame( 'too_long', Skills::create( self::skill( array( 'body' => str_repeat( 'b', Skills::MAX_BODY + 1 ) ) ) )->get_error_code() );

		$one = Skills::create( self::skill() );
		$this->assertSame( 'write-a-product-page', $one->post_name );
		$this->assertSame( "1. Read the product.\n2. Write <b>200</b> words.", $one->post_content, 'stored exactly as written (no kses)' );
		$this->assertSame( 'name_taken', Skills::create( self::skill( array( 'name' => 'WRITE A PRODUCT PAGE' ) ) )->get_error_code() );
		$this->assertInstanceOf( \WP_Post::class, Skills::update( $one, array( 'name' => 'Write a product page' ) ), 'its own name is no clash' );

		$count = count( Skills::posts() );
		for ( $i = $count; $i < Skills::MAX_SKILLS; $i++ ) {
			Skills::insert(
				array(
					'post_type'   => Skills::POST_TYPE,
					'post_title'  => 'Filler ' . $i,
					'post_name'   => 'filler-' . $i,
					'post_status' => 'draft',
				)
			);
		}
		$this->assertSame( 'skills_max', Skills::create( self::skill( array( 'name' => 'One too many' ) ) )->get_error_code() );
	}

	public function test_a_kses_user_saves_markdown_as_written(): void {
		// A multisite site administrator has no unfiltered_html: kses would strip the tags.
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		get_userdata( $user )->remove_cap( 'unfiltered_html' );
		add_filter( 'map_meta_cap', static fn( array $caps, string $cap ): array => 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps, 10, 2 );
		kses_init();
		$post = Skills::create( self::skill( array( 'body' => 'Use <script>-free `<b>` tags.' ) ) );
		$this->assertSame( 'Use <script>-free `<b>` tags.', $post->post_content );
		kses_remove_filters();
	}

	public function test_duplicate_to_edit_makes_a_custom_copy_and_turns_the_built_in_off(): void {
		$builtin = Skills::find( 'write-and-publish-a-post' );
		$copy    = Skills::duplicate( $builtin );
		$this->assertSame( $builtin->post_title . ' (copy)', $copy->post_title );
		$this->assertSame( $builtin->post_content, $copy->post_content );
		$this->assertSame( 'custom', Skills::to_array( $copy )['source'] );
		$this->assertTrue( Skills::to_array( $copy )['enabled'] );
		$this->assertFalse( Skills::to_array( Skills::find( 'write-and-publish-a-post' ) )['enabled'] );
		$this->assertSame( $builtin->post_title . ' (copy 2)', Skills::duplicate( Skills::find( 'write-and-publish-a-post' ) )->post_title );
		$this->assertSame( 'bad_value', Skills::duplicate( $copy )->get_error_code(), 'only built-ins' );
		Skills::update( Skills::find( 'write-and-publish-a-post' ), array( 'enabled' => true ) );
	}

	public function test_rules_limits_total_and_order(): void {
		$this->assertSame( 'bad_value', Rules::create( '  ' )->get_error_code() );
		$this->assertSame( 'too_long', Rules::create( str_repeat( 'r', 1001 ) )->get_error_code() );
		$a = Rules::create( str_repeat( 'a', 1000 ) );
		$b = Rules::create( str_repeat( 'b', 1000 ) );
		$c = Rules::create( str_repeat( 'c', 1000 ) );
		Rules::create( str_repeat( 'd', 1000 ) );
		Rules::create( str_repeat( 'e', 1000 ) );
		Rules::create( str_repeat( 'f', 1000 ) );
		$this->assertSame( 6000, Rules::total() );
		$over = Rules::create( 'One more' );
		$this->assertSame( array( 'rules_total', 6008, 6000 ), array( $over->get_error_code(), $over->get_error_data()['total'], $over->get_error_data()['max'] ) );
		$off = Rules::create( 'One more', false );
		$this->assertInstanceOf( \WP_Post::class, $off, 'an off rule doesn\'t count' );
		$this->assertSame( 'rules_total', Rules::update( $off, array( 'enabled' => true ) )->get_error_code() );
		$this->assertInstanceOf( \WP_Post::class, Rules::update( $a, array( 'text' => 'Short.' ) ) );
		$this->assertSame( 5006, Rules::total() );

		$ids = array_column( Rules::listing()['items'], 'id' );
		$this->assertSame( array( $a->ID, $b->ID, $c->ID ), array_slice( $ids, 0, 3 ) );
		$this->assertSame( 'bad_value', Rules::reorder( array( $a->ID ) )->get_error_code(), 'every id' );
		$this->assertTrue( Rules::reorder( array_reverse( $ids ) ) );
		$this->assertSame( array_reverse( $ids ), array_column( Rules::listing()['items'], 'id' ) );
		Rules::update( $a, array( 'position' => 1 ) );
		$this->assertSame( $a->ID, Rules::listing()['items'][0]['id'] );
		$this->assertSame( 'Short.', Rules::enabled()[0] );
		$at2 = Rules::create( 'Second', false, 2 );
		$this->assertSame( $at2->ID, Rules::listing()['items'][1]['id'] );
	}

	public function test_the_admin_routes_and_their_shape(): void {
		$list = $this->rest( 'GET', '/admin/skills' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( 100, $list->get_data()['max'] );
		$this->assertSame(
			array(
				'name' => 80,
				'when' => 200,
				'body' => 20480,
			),
			$list->get_data()['limits']
		);
		$this->assertSame( array( 'slug', 'name', 'when', 'enabled', 'source', 'chars', 'updated' ), array_keys( $list->get_data()['items'][0] ) );

		$made = $this->rest( 'POST', '/admin/skills', self::skill() );
		$this->assertSame( 201, $made->get_status() );
		$this->assertSame( 'custom', $made->get_data()['source'] );
		$this->assertArrayHasKey( 'body', $made->get_data() );
		$slug = $made->get_data()['slug'];
		$this->assertSame( 'Changed', $this->rest( 'PUT', '/admin/skills/' . $slug, array( 'name' => 'Changed' ) )->get_data()['name'] );
		$this->assertSame( 'bad_value', $this->rest( 'POST', '/admin/skills', array( 'name' => 'X' ) )->get_data()['code'] );
		$this->assertSame( 'builtin', $this->rest( 'PUT', '/admin/skills/manage-users-safely', array( 'name' => 'Mine' ) )->get_data()['code'] );
		$this->assertFalse( $this->rest( 'PUT', '/admin/skills/manage-users-safely', array( 'enabled' => false ) )->get_data()['enabled'] );
		$dup = $this->rest( 'POST', '/admin/skills/manage-users-safely/duplicate' );
		$this->assertSame( array( 201, 'manage-users-safely' ), array( $dup->get_status(), $dup->get_data()['turned_off'] ) );
		$this->assertSame( array( 'deleted' => $slug ), $this->rest( 'DELETE', '/admin/skills/' . $slug )->get_data() );
		$this->assertSame( 404, $this->rest( 'GET', '/admin/skills/' . $slug )->get_status() );
		$this->assertSame( 'builtin', $this->rest( 'DELETE', '/admin/skills/manage-users-safely' )->get_data()['code'] );

		$rule = $this->rest( 'POST', '/admin/rules', array( 'text' => 'Be brief.' ) );
		$this->assertSame( 201, $rule->get_status() );
		$this->assertSame(
			array(
				'text'    => 'Be brief.',
				'enabled' => true,
				'total'   => 9,
			),
			array_diff_key( $rule->get_data(), array( 'id' => 0 ) )
		);
		$id = $rule->get_data()['id'];
		$this->assertSame( 0, $this->rest( 'PUT', '/admin/rules/' . $id, array( 'enabled' => false ) )->get_data()['total'] );
		$two = $this->rest( 'POST', '/admin/rules', array( 'text' => 'Use British spelling.' ) )->get_data()['id'];
		$this->assertSame( array( $two, $id ), array_column( $this->rest( 'PUT', '/admin/rules/order', array( 'ids' => array( $two, $id ) ) )->get_data()['items'], 'id' ) );
		$this->assertSame( array( 'total', 'max_total', 'max_text' ), array_slice( array_keys( $this->rest( 'GET', '/admin/rules' )->get_data() ), 1 ) );
		$this->assertSame( $id, $this->rest( 'DELETE', '/admin/rules/' . $id )->get_data()['deleted'] );
		$this->assertSame( 404, $this->rest( 'PUT', '/admin/rules/' . $id, array( 'text' => 'x' ) )->get_status() );
		Skills::update( Skills::find( 'manage-users-safely' ), array( 'enabled' => true ) );
	}

	public function test_only_administrators_reach_the_routes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( array( 'GET', '/admin/skills' ), array( 'POST', '/admin/skills' ), array( 'GET', '/admin/rules' ), array( 'PUT', '/admin/rules/order' ) ) as $call ) {
			$this->assertSame( 403, $this->rest( $call[0], $call[1], array( 'x' => 1 ) )->get_status(), implode( ' ', $call ) );
		}
	}
}
