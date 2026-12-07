<?php
/**
 * D36: the skills and rules abilities and get-started.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Gateway;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Skills and rules abilities.
 *
 * @covers \P21\Flareo\Mcp\Tools\Skill_Tools
 * @covers \P21\Flareo\Mcp\Gateway::skills_and_rules
 */
final class Skill_Tools_Test extends Integration_Test_Case {

	private const GRANT = 'a1b2c3d4e5f60718';

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( Mcp_Options::OPTION );
		delete_option( Skills::SYNC_OPTION );
		Skills::maybe_sync_builtins();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->as( $this->admin );
		Tools::reset();
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		parent::tear_down();
	}

	/**
	 * Act as this user through a connected app.
	 *
	 * @param int $user User.
	 */
	private function as( int $user ): void {
		wp_set_current_user( $user );
		$grant = array(
			'id'          => self::GRANT,
			'client_name' => 'Claude',
			'scope'       => OAuth::SCOPES,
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
	 * The newest change row's id.
	 */
	private static function last(): int {
		return (int) Changes::query( array( 'per_page' => 1 ) )['items'][0]['id'];
	}

	public function test_the_abilities_their_classes_caps_and_area(): void {
		$defs = Tools::defs();
		$want = array(
			'flareo/skills-list'  => 'view',
			'flareo/skill-get'    => 'view',
			'flareo/rules-list'   => 'view',
			'flareo/skill-create' => 'edit',
			'flareo/skill-update' => 'edit',
			'flareo/skill-delete' => 'edit',
			'flareo/rule-create'  => 'edit',
			'flareo/rule-update'  => 'edit',
			'flareo/rule-delete'  => 'edit',
		);
		foreach ( $want as $name => $class ) {
			$this->assertSame( $class, $defs[ $name ]['class'], $name );
			$this->assertSame( 'edit' === $class, null !== $defs[ $name ]['undo'], $name . ': undo' );
			$this->assertSame( 'edit' === $class ? 'manage_options' : null, $defs[ $name ]['cap'], $name . ': cap' );
		}
		$areas = array_column( \P21\Flareo\Rest\Context_Controller::abilities()->get_data()['items'], 'area', 'name' );
		$this->assertSame( 'skills', $areas['flareo/skill-get'] );
	}

	public function test_reads_show_what_is_on_and_admins_see_everything(): void {
		$off = Skills::create(
			array(
				'name'    => 'Hidden',
				'when'    => 'Never.',
				'body'    => 'Secret steps.',
				'enabled' => false,
			)
		);
		Rules::create( 'Off rule', false );
		Rules::create( 'On rule' );
		$this->assertContains( 'hidden', array_column( self::ability( 'flareo/skills-list' )['items'], 'slug' ) );
		$this->assertSame( 'Secret steps.', self::ability( 'flareo/skill-get', array( 'slug' => 'hidden' ) )['body'] );
		$this->assertCount( 2, self::ability( 'flareo/rules-list' )['items'] );

		$this->as( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$list = self::ability( 'flareo/skills-list' )['items'];
		$this->assertNotContains( 'hidden', array_column( $list, 'slug' ) );
		$this->assertContains( 'manage-users-safely', array_column( $list, 'slug' ) );
		$this->assertSame( array( 'slug', 'name', 'enabled', 'source', 'updated', 'when_to_use' ), array_keys( $list[0] ) );
		$this->assertSame( 'not_found', self::ability( 'flareo/skill-get', array( 'slug' => $off->post_name ) )->get_error_code() );
		$this->assertStringContainsString( 'flareo/user-delete', self::ability( 'flareo/skill-get', array( 'slug' => 'manage-users-safely' ) )['body'] );
		$this->assertSame( array( 'On rule' ), array_column( self::ability( 'flareo/rules-list' )['items'], 'text' ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/rule-create', array( 'text' => 'x' ) )->get_error_code(), 'the callback checks too' );
		$this->assertSame( 'forbidden', self::ability( 'flareo/skill-update', array( 'slug' => 'hidden', 'enabled' => true ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_skill_create_update_delete_and_their_undo(): void {
		$made = self::ability(
			'flareo/skill-create',
			array(
				'name'        => 'Price check',
				'when_to_use' => 'When asked to check prices.',
				'body'        => 'Compare with the sheet.',
			)
		);
		$this->assertSame( 'price-check', $made['slug'] );
		$this->assertSame( 'When asked to check prices.', $made['when_to_use'] );
		$create = self::last();

		self::ability(
			'flareo/skill-update',
			array(
				'slug' => 'price-check',
				'body' => 'Compare with the new sheet.',
			)
		);
		$update = self::last();
		$this->assertArrayHasKey( 'undone', Tools::undo( $update ) );
		$this->assertSame( 'Compare with the sheet.', Skills::find( 'price-check' )->post_content );

		$this->assertSame( array( 'deleted' => 'price-check' ), self::ability( 'flareo/skill-delete', array( 'slug' => 'price-check' ) ) );
		$this->assertNull( Skills::find( 'price-check' ) );
		$this->assertArrayHasKey( 'undone', Tools::undo( self::last() ) );
		$back = Skills::find( 'price-check' );
		$this->assertSame( array( 'Price check', 'Compare with the sheet.', 'publish' ), array( $back->post_title, $back->post_content, $back->post_status ), 'restored with its slug' );

		$this->assertArrayHasKey( 'undone', Tools::undo( $create ) );
		$this->assertNull( Skills::find( 'price-check' ), 'undoing the create deletes it' );
	}

	public function test_a_built_in_can_only_be_turned_on_or_off_over_mcp(): void {
		$this->assertSame( 'builtin', self::ability( 'flareo/skill-update', array( 'slug' => 'manage-users-safely', 'body' => 'x' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'builtin', self::ability( 'flareo/skill-delete', array( 'slug' => 'manage-users-safely' ) )->get_error_code() );
		$this->assertFalse( self::ability( 'flareo/skill-update', array( 'slug' => 'manage-users-safely', 'enabled' => false ) )['enabled'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertArrayHasKey( 'undone', Tools::undo( self::last() ) );
		$this->assertSame( 'publish', Skills::find( 'manage-users-safely' )->post_status );
	}

	public function test_rule_create_update_delete_limits_and_undo(): void {
		$first = self::ability( 'flareo/rule-create', array( 'text' => 'Be brief.' ) );
		$this->assertSame( array( 1, 9 ), array( $first['position'], $first['total'] ) );
		$create = self::last();
		$top    = self::ability(
			'flareo/rule-create',
			array(
				'text'     => 'British spelling.',
				'position' => 1,
			)
		);
		$this->assertSame( 1, $top['position'] );

		self::ability(
			'flareo/rule-update',
			array(
				'id'       => $first['id'],
				'text'     => 'Be very brief.',
				'position' => 1,
			)
		);
		$this->assertSame( array( 'Be very brief.', 'British spelling.' ), Rules::enabled() );
		$this->assertArrayHasKey( 'undone', Tools::undo( self::last() ) );
		$this->assertSame( array( 'British spelling.', 'Be brief.' ), Rules::enabled(), 'text and position back' );

		$this->assertSame( 'too_long', self::ability( 'flareo/rule-create', array( 'text' => str_repeat( 'x', 1001 ) ) )->get_error_code() );
		for ( $i = 0; $i < 5; $i++ ) {
			Rules::create( str_repeat( (string) $i, 1000 ) );
		}
		$this->assertSame( 'rules_total', self::ability( 'flareo/rule-create', array( 'text' => str_repeat( 'y', 1000 ) ) )->get_error_code() );

		self::ability( 'flareo/rule-delete', array( 'id' => $top['id'] ) );
		$this->assertNotContains( 'British spelling.', Rules::enabled() );
		$this->assertArrayHasKey( 'undone', Tools::undo( self::last() ) );
		$this->assertSame( 'British spelling.', Rules::enabled()[0], 'back at its position' );

		$this->assertArrayHasKey( 'undone', Tools::undo( $create ) );
		$this->assertNotContains( 'Be brief.', Rules::enabled() );
	}

	public function test_get_started_lists_the_enabled_rules_and_skills_and_nothing_when_none(): void {
		foreach ( Skills::posts() as $post ) {
			if ( 'publish' === $post->post_status ) {
				Skills::update( $post, array( 'enabled' => false ) );
			}
		}
		$this->assertSame( array(), Gateway::skills_and_rules(), 'nothing when there are none' );
		Rules::create( 'Never publish without asking.' );
		Rules::create( 'Off', false );
		Skills::update( Skills::find( 'manage-users-safely' ), array( 'enabled' => true ) );
		$this->assertSame(
			array(
				'rules'  => array(
					'note'  => 'Rules for this site (always follow these):',
					'items' => array( 'Never publish without asking.' ),
				),
				'skills' => array(
					'note'  => 'Skills (load one with flareo/skill-get before a task it covers):',
					'items' => array( 'manage-users-safely: Manage users safely. ' . Skills::find( 'manage-users-safely' )->post_excerpt ),
				),
			),
			Gateway::skills_and_rules()
		);
		foreach ( Skills::posts() as $post ) {
			Skills::update( $post, array( 'enabled' => true ) );
		}
	}
}
