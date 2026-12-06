<?php
/**
 * The MCP tools, the change log, undo and approvals (D3).
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Approvals;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\Server;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Tools.
 *
 * @covers \P21\Flareo\Mcp\Tools
 * @covers \P21\Flareo\Mcp\Approvals
 * @covers \P21\Flareo\Mcp\Changes
 */
final class Mcp_Tools_Test extends Integration_Test_Case {

	/** An editor, connected as "Claude" with View + Edit. */
	private int $editor = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( Mcp_Options::OPTION );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->editor );
		self::as_app( array( 'flareo.read', 'flareo.write', 'flareo.destructive' ) );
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
	private static function as_app( array $scope ): void {
		$grant = array(
			'id'          => '0123456789abcdef',
			'client_name' => 'Claude',
			'scope'       => $scope,
		);
		OAuth::set_grant( $grant );
		update_user_meta( get_current_user_id(), OAuth::GRANT_META . $grant['id'], $grant + array( 'created' => time() ) ); // Connected.
	}

	/**
	 * The newest change row.
	 *
	 * @return array<string, mixed>
	 */
	private static function last(): array {
		return Changes::query( array( 'per_page' => 1 ) )['items'][0];
	}

	public function test_create_is_a_draft_and_logged_then_undone(): void {
		$r = Tools::post_create(
			array(
				'title'   => 'Hello',
				'content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertSame( 'draft', $r['status'] );
		$row = self::last();
		$this->assertSame( 'flareo/post-create', $row['ability'] );
		$this->assertSame( 'Claude', $row['client_name'] );
		$this->assertSame( '0123456789abcdef', $row['client_id'] );
		$this->assertSame( $this->editor, $row['user_id'] );
		$this->assertSame( array( 'undone' => $row['id'] ), Tools::undo( $row['id'] ) );
		$this->assertSame( 'trash', get_post_status( $r['id'] ), 'undo of a created draft trashes it' );
		$this->assertSame( Changes::UNDONE, Changes::get( $row['id'] )['status'] );
		$this->assertSame( 'flareo/undo', self::last()['ability'], 'undo is logged too' );
	}

	public function test_update_find_replace_and_undo_with_conflict(): void {
		$id = self::factory()->post->create(
			array(
				'post_title'   => 'Prices',
				'post_content' => 'Plan A costs $10. Plan B costs $10.',
				'post_author'  => $this->editor,
			)
		);
		$this->assertSame(
			'ambiguous',
			Tools::post_find_replace(
				array(
					'id'      => $id,
					'find'    => '$10',
					'replace' => '$12',
				)
			)->get_error_code()
		);
		$this->assertSame(
			'not_found',
			Tools::post_find_replace(
				array(
					'id'      => $id,
					'find'    => '$99',
					'replace' => '$12',
				)
			)->get_error_code()
		);
		$r = Tools::post_find_replace(
			array(
				'id'      => $id,
				'find'    => 'Plan A costs $10',
				'replace' => 'Plan A costs $12',
			)
		);
		$this->assertSame( 1, $r['replaced'] );
		$this->assertSame( 'Plan A costs $12. Plan B costs $10.', get_post( $id )->post_content );
		$change = self::last();

		// Someone edits after the AI: undo asks first (409), then puts the AI's "before" back when forced.
		$this->tick();
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Edited by hand.',
			)
		);
		$conflict = Tools::undo( $change['id'] );
		$this->assertSame( 'conflict', $conflict->get_error_code() );
		$this->assertSame( 409, $conflict->get_error_data()['status'] );
		Tools::undo( $change['id'], true );
		$this->assertSame( 'Plan A costs $10. Plan B costs $10.', get_post( $id )->post_content );

		$u = Tools::post_update(
			array(
				'id'    => $id,
				'title' => 'New prices',
			)
		);
		$this->assertSame( 'New prices', $u['title'] );
		$this->assertSame( 'nothing_to_change', Tools::post_update( array( 'id' => $id ) )->get_error_code() );
	}

	/**
	 * The modified time has one-second resolution.
	 */
	private function tick(): void {
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_modified_gmt = DATE_SUB(post_modified_gmt, INTERVAL 5 SECOND)" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = self::last();
		$wpdb->update( \P21\Flareo\Schema::changes(), array( 'after_data' => wp_json_encode( array_merge( (array) $row['after_data'], array( 'modified_gmt' => '2000-01-01 00:00:00' ) ) ) ), array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_trash_and_undo_restore_the_status(): void {
		$id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $this->editor,
			)
		);
		Tools::post_trash( array( 'id' => $id ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
		Tools::undo( self::last()['id'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_the_user_s_own_rights_apply(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$theirs = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		wp_set_current_user( $author );
		$this->assertSame(
			'forbidden',
			Tools::post_update(
				array(
					'id'    => $theirs,
					'title' => 'x',
				)
			)->get_error_code()
		);
		$this->assertSame( 'forbidden', Tools::post_get( array( 'id' => $theirs ) )->get_error_code() );
		$this->assertSame( 'forbidden', Tools::post_delete( array( 'id' => $theirs ) )->get_error_code() );
		$this->assertSame( 0, Changes::counts()['pending'], 'nothing is held for a request the user could not make' );
	}

	public function test_permanent_delete_waits_for_approval(): void {
		$id = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$r  = Tools::post_delete( array( 'id' => $id ) );
		$this->assertSame( 'waiting_for_approval', $r['status'] );
		$this->assertStringContainsString( 'page=flareo&tab=approvals#request-' . $r['approval_id'], $r['approval_url'] );
		$this->assertNotNull( get_post( $id ), 'nothing deleted yet' );
		$this->assertCount( 1, Approvals::pending() );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		OAuth::set_grant( null );
		$row = Approvals::approve( $r['approval_id'] );
		$this->assertSame( Changes::APPLIED, $row['status'] );
		$this->assertNull( get_post( $id ), 'deleted on approval' );
		$this->assertSame( $this->editor, $row['user_id'], 'it ran as the user who asked' );
		$this->assertSame( 'Claude', $row['client_name'] );
		$this->assertSame( $admin, $row['decided_by'] );
		$this->assertSame( 'not_pending', Approvals::approve( $r['approval_id'] )->get_error_code(), 'never twice' );
		$this->assertSame( 'not_undoable', Tools::undo( $row['id'] )->get_error_code() );
	}

	public function test_a_disconnected_apps_requests_cannot_be_approved(): void {
		$a     = Tools::post_delete( array( 'id' => self::factory()->post->create( array( 'post_author' => $this->editor ) ) ) );
		$b     = Tools::post_delete( array( 'id' => self::factory()->post->create( array( 'post_author' => $this->editor ) ) ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// Gone without revoke_grant() (e.g. the meta deleted elsewhere): approve() checks.
		delete_user_meta( $this->editor, OAuth::GRANT_META . '0123456789abcdef' );
		wp_set_current_user( $admin );
		$row = Approvals::approve( $a['approval_id'] );
		$this->assertSame( Changes::DECLINED, $row['status'] );
		$this->assertSame( 'The app was disconnected.', $row['note'] );
		$this->assertNotNull( get_post( (int) $row['object_id'] ), 'nothing ran' );

		// Revoked: its waiting requests are declined at once.
		wp_set_current_user( $this->editor );
		self::as_app( array( 'flareo.read', 'flareo.write', 'flareo.destructive' ) );
		$this->assertTrue( OAuth::revoke_grant( $this->editor, '0123456789abcdef' ) );
		$this->assertSame( Changes::DECLINED, Changes::get( $b['approval_id'] )['status'] );
		$this->assertSame( array(), Approvals::pending() );
	}

	public function test_decline_expire_and_bypass(): void {
		$a = Tools::post_delete( array( 'id' => self::factory()->post->create( array( 'post_author' => $this->editor ) ) ) );
		$b = Tools::post_delete( array( 'id' => self::factory()->post->create( array( 'post_author' => $this->editor ) ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( Changes::DECLINED, Approvals::decline( $a['approval_id'] )['status'] );
		global $wpdb;
		$wpdb->update( \P21\Flareo\Schema::changes(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ) ), array( 'id' => $b['approval_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), Approvals::pending() );
		$this->assertSame( Changes::EXPIRED, Changes::get( $b['approval_id'] )['status'] );

		Mcp_Options::update( array( 'bypass_approvals' => true ) );
		wp_set_current_user( $this->editor );
		$id = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$this->assertTrue( Tools::post_delete( array( 'id' => $id ) )['deleted'] );
		$this->assertSame( Changes::APPLIED, self::last()['status'], 'bypassed, still logged' );
	}

	public function test_the_guard_enforces_access_and_masking(): void {
		$server = new class() {
			/**
			 * The server ID.
			 */
			public function get_server_id(): string {
				return Server::ID;
			}
		};
		self::as_app( array( 'flareo.read' ) );
		$this->assertSame( 'insufficient_scope', Server::guard( array( 'id' => 1 ), 'flareo-post-update', null, $server )->get_error_code() );
		$this->assertSame( array( 'id' => 1 ), Server::guard( array( 'id' => 1 ), 'flareo-post-get', null, $server ) );
		self::as_app( array( 'flareo.read', 'flareo.write' ) );
		$this->assertSame( 'insufficient_scope', Server::guard( array( 'id' => 1 ), 'flareo-post-delete', null, $server )->get_error_code(), 'Permanent was not ticked' );
		$this->assertSame(
			'masked_value',
			Server::guard(
				array(
					'id'      => 1,
					'content' => 'key: ' . Mask::PLACEHOLDER,
				),
				'flareo-post-update',
				null,
				$server
			)->get_error_code()
		);
		$this->assertSame( array( 'x' => 1 ), Server::guard( array( 'x' => 1 ), 'other-tool', null, new \stdClass() ), 'other servers are left alone' );
	}

	public function test_masking(): void {
		$masked = Mask::value(
			array(
				'title'       => 'ok',
				'api_key'     => 'sk-123',
				'keywords'    => 'seo',
				'nested'      => array(
					'smtp_password' => 'p',
					'author'        => 'Jane',
				),
				'secret_hash' => '',
			)
		);
		$this->assertSame( Mask::PLACEHOLDER, $masked['api_key'] );
		$this->assertSame( 'seo', $masked['keywords'] );
		$this->assertSame( Mask::PLACEHOLDER, $masked['nested']['smtp_password'] );
		$this->assertSame( 'Jane', $masked['nested']['author'] );
		$this->assertSame( '', $masked['secret_hash'], 'an empty value has nothing to hide' );
	}

	public function test_retention_prunes_but_keeps_pending(): void {
		Tools::post_create(
			array(
				'title'   => 'Old',
				'content' => 'x',
			)
		);
		$old  = self::last()['id'];
		$held = Tools::post_delete( array( 'id' => self::factory()->post->create( array( 'post_author' => $this->editor ) ) ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \P21\Flareo\Schema::changes() . ' SET created_at = %s', gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		Changes::prune();
		$this->assertNull( Changes::get( $old ) );
		$this->assertNotNull( Changes::get( $held['approval_id'] ), 'a pending request is not pruned (it expires instead)' );
	}

	public function test_list_and_read(): void {
		$id   = self::factory()->post->create(
			array(
				'post_title'  => 'Findme',
				'post_status' => 'draft',
				'post_author' => $this->editor,
			)
		);
		$list = Tools::posts_list( array( 'search' => 'Findme' ) );
		$this->assertSame( $id, $list['items'][0]['id'] );
		$this->assertSame( 'Findme', Tools::post_get( array( 'id' => $id ) )['title'] );
		$this->assertSame( 'forbidden', Tools::posts_list( array( 'post_type' => 'nope' ) )->get_error_code() );
		$info = Tools::site_info();
		$this->assertSame( $this->editor, $info['acting_as']['id'] );
	}
}
