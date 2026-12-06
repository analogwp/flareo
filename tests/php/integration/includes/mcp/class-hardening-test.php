<?php
/**
 * #82 review follow-ups: the too-large marker keeps what undo needs, approvals are claimed before they run,
 * the abilities' own permission checks look at the app's access, the .htaccess block goes above WordPress's.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Approvals;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Self_Test;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Schema;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Hardening.
 *
 * @covers \P21\Flareo\Mcp\Changes
 * @covers \P21\Flareo\Mcp\Approvals
 * @covers \P21\Flareo\Mcp\Tools
 * @covers \P21\Flareo\Mcp\Self_Test
 */
final class Mcp_Hardening_Test extends Integration_Test_Case {

	public function tear_down(): void {
		OAuth::set_grant( null );
		parent::tear_down();
	}

	public function test_a_large_copy_keeps_the_conflict_fields_and_unicode_is_not_escaped(): void {
		$big = Changes::get(
			Changes::add(
				array(
					'ability' => 'flareo/post-update',
					'after'   => array(
						'content'      => str_repeat( 'x', Changes::BODY_MAX + 10 ),
						'modified_gmt' => '2026-12-06 10:00:00',
						'status'       => 'publish',
					),
				)
			)
		);
		$this->assertArrayHasKey( '_too_large', $big['after_data'] );
		$this->assertSame( '2026-12-06 10:00:00', $big['after_data']['modified_gmt'], 'undo can still see a later edit' );
		$this->assertSame( 'publish', $big['after_data']['status'] );

		$text = str_repeat( 'é', 100000 ); // 200 KB in UTF-8; 600 KB as é escapes.
		$row  = Changes::get(
			Changes::add(
				array(
					'ability' => 'flareo/post-update',
					'after'   => array( 'content' => $text ),
				)
			)
		);
		$this->assertSame( $text, $row['after_data']['content'], 'kept in full' );
	}

	public function test_an_approval_is_claimed_before_it_runs(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$grant = array(
			'id'          => '0123456789abcdef',
			'client_name' => 'Claude',
			'scope'       => OAuth::SCOPES,
		);
		OAuth::set_grant( $grant );
		update_user_meta( $editor, OAuth::GRANT_META . $grant['id'], $grant );
		$post = self::factory()->post->create( array( 'post_author' => $editor ) );
		$held = Tools::post_delete( array( 'id' => $post ) );
		OAuth::set_grant( null );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		global $wpdb;
		$wpdb->update( Schema::changes(), array( 'status' => Changes::RUNNING ), array( 'id' => $held['approval_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Another click got there first.
		$this->assertSame( 'not_pending', Approvals::approve( $held['approval_id'] )->get_error_code() );
		$this->assertNotNull( get_post( $post ), 'it ran once at most' );

		$wpdb->update( Schema::changes(), array( 'status' => Changes::PENDING ), array( 'id' => $held['approval_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( Changes::APPLIED, Approvals::approve( $held['approval_id'] )['status'] );
		$this->assertNull( get_post( $post ) );
	}

	public function test_the_abilities_own_checks_look_at_the_apps_access(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		OAuth::set_grant(
			array(
				'id'          => '0123456789abcdef',
				'client_name' => 'Claude',
				'scope'       => array( 'flareo.read' ),
			)
		);
		$this->assertTrue( Tools::can_view() );
		$this->assertFalse( Tools::can_edit(), 'fails closed, not only in the gateway' );
		OAuth::set_grant( null );
		$this->assertTrue( Tools::can_edit(), 'no app (wp-admin, an approval run): the user\'s own rights' );
	}

	public function test_the_htaccess_block_goes_above_wordpress(): void {
		$wp     = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteRule . /index.php [L]\n</IfModule>\n# END WordPress\n";
		$placed = Self_Test::place_block( "Options -Indexes\n\n" . $wp );
		$this->assertLessThan( strpos( $placed, '# BEGIN WordPress' ), strpos( $placed, '# BEGIN ' . Self_Test::MARKER ), 'before WordPress\'s [L] rules, or it never runs' );
		$this->assertStringStartsWith( "Options -Indexes\n", $placed, 'the rest stays as it was' );
		$this->assertSame( $placed, Self_Test::place_block( $placed ), 'running it again changes nothing' );
		$this->assertSame( 1, substr_count( $placed, 'E=HTTP_AUTHORIZATION' ) );
		$this->assertStringStartsWith( '# BEGIN ' . Self_Test::MARKER, Self_Test::place_block( '' ) );

		$this->assertFalse( Self_Test::needs_block( $placed ), 'in place: nothing to do' );
		$old = $wp . "\n# BEGIN " . Self_Test::MARKER . "\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n# END " . Self_Test::MARKER . "\n";
		$this->assertTrue( Self_Test::needs_block( $old ), 'an older Flareo block below WordPress\'s is moved' );
		$this->assertFalse( Self_Test::needs_block( "SetEnvIf Authorization \"(.*)\" HTTP_AUTHORIZATION=$1\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n" . $wp ), 'someone else passes it on already' );
	}

	public function test_a_run_that_never_finished_is_failed_after_an_hour(): void {
		$id = Changes::add(
			array(
				'ability' => 'flareo/post-delete',
				'summary' => 'x',
				'status'  => Changes::PENDING,
			)
		);
		Changes::transition( $id, Changes::PENDING, Changes::RUNNING );
		global $wpdb;
		$wpdb->update( Schema::changes(), array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Changes::expire();
		$this->assertSame( Changes::FAILED, Changes::get( $id )['status'] );
	}

	public function test_undo_refuses_a_before_too_large_to_keep(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = self::factory()->post->create();
		$id   = Changes::add(
			array(
				'ability'     => 'flareo/post-update',
				'object_type' => 'post',
				'object_id'   => $post,
				'summary'     => 'x',
				'before'      => array( 'content' => str_repeat( 'a', 2 * MB_IN_BYTES ) ),
				'after'       => array( 'title' => 'y' ),
			)
		);
		$this->assertArrayHasKey( '_too_large', Changes::get( $id )['before_data'] );
		$this->assertSame( 'not_undoable', Tools::undo( $id, true )->get_error_code(), 'even Undo anyway: it would write the marker back' );
	}
}
