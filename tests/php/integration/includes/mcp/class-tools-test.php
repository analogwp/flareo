<?php
/**
 * The MCP tools, the change log and undo (D3; D18: no approvals).
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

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
 * @covers \P21\Flareo\Mcp\Changes
 */
final class Mcp_Tools_Test extends Integration_Test_Case {

	/** An editor, connected as "Claude" with Read + Edit. */
	private int $editor = 0;

	public function set_up(): void {
		parent::set_up();
		delete_option( Mcp_Options::OPTION );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->editor );
		self::as_app( array( 'flareo.read', 'flareo.edit' ) );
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

	/**
	 * D20: no draft-only limits. post-create takes a status (draft only when none is given) and a date.
	 */
	public function test_create_with_each_status(): void {
		$future = gmdate( 'Y-m-d\\TH:i:s\\Z', time() + 2 * DAY_IN_SECONDS );
		foreach (
			array(
				'publish' => array( array( 'status' => 'publish' ), 'publish' ),
				'future'  => array( array( 'status' => 'future', 'date' => $future ), 'future' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				'pending' => array( array( 'status' => 'pending' ), 'pending' ),
				'private' => array( array( 'status' => 'private' ), 'private' ),
				'draft'   => array( array( 'status' => 'draft' ), 'draft' ),
				'none'    => array( array(), 'draft' ),
			) as $case => list( $extra, $status )
		) {
			$r = Tools::post_create(
				array(
					'title'     => 'Post ' . $case,
					'content'   => 'Text',
					'post_type' => 'page',
				) + $extra
			);
			$this->assertIsArray( $r, $case );
			$this->assertSame( $status, $r['status'], $case );
			$this->assertSame( 'page', $r['type'], 'pages too' );
		}
		$post = get_page_by_path( 'post-future', OBJECT, 'page' );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', strtotime( $future ) ), $post->post_date_gmt, 'scheduled on the given date' );
		$this->assertStringContainsString( '(Published)', Changes::query( array( 'search' => 'Post publish' ) )['items'][0]['summary'] ?? '', 'the log says what it did' );

		$this->assertSame( 'bad_date', Tools::post_create( array( 'title' => 'x', 'content' => 'y', 'status' => 'future' ) )->get_error_code(), 'future needs a date' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'bad_status', Tools::post_create( array( 'title' => 'x', 'content' => 'y', 'status' => 'trash' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'bad_date', Tools::post_create( array( 'title' => 'x', 'content' => 'y', 'date' => 'soon' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		// WordPress's own rule still applies: a contributor can't publish (and can't through Flareo).
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame( 'forbidden', Tools::post_create( array( 'title' => 'x', 'content' => 'y', 'status' => 'publish' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'pending', Tools::post_create( array( 'title' => 'x', 'content' => 'y', 'status' => 'pending' ) )['status'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * D20: post-update publishes, unpublishes and schedules; undo puts back the earlier status and date.
	 */
	public function test_publish_then_unpublish_then_undo(): void {
		$id        = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_author' => $this->editor,
				'post_title'  => 'News',
			)
		);
		$published = Tools::post_update(
			array(
				'id'     => $id,
				'status' => 'publish',
			)
		);
		$this->assertSame( 'publish', $published['status'], 'status alone is a change' );
		$this->assertStringContainsString( '(now Published)', self::last()['summary'] );
		$live_date = get_post( $id )->post_date_gmt;

		$this->assertSame(
			'draft',
			Tools::post_update(
				array(
					'id'     => $id,
					'status' => 'draft',
				)
			)['status'],
			'unpublish'
		);
		$this->assertSame( array( 'undone' => self::last()['id'] ), Tools::undo( self::last()['id'] ) );
		clean_post_cache( $id );
		$this->assertSame( 'publish', get_post_status( $id ), 'undo of an unpublish publishes again' );
		$this->assertSame( $live_date, get_post( $id )->post_date_gmt, 'on its old date' );

		$later = gmdate( 'Y-m-d\\TH:i:s\\Z', time() + 3 * DAY_IN_SECONDS );
		$this->assertSame(
			'future',
			Tools::post_update(
				array(
					'id'     => $id,
					'status' => 'future',
					'date'   => $later,
				)
			)['status'],
			'reschedule'
		);
		Tools::undo( self::last()['id'] );
		clean_post_cache( $id );
		$this->assertSame( array( 'publish', $live_date ), array( get_post_status( $id ), get_post( $id )->post_date_gmt ), 'undo of a schedule' );

		$this->assertSame( 'private', Tools::post_update( array( 'id' => $id, 'status' => 'private' ) )['status'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * D21: the change log says per row whether it can be undone (the screen no longer works it out).
	 */
	public function test_change_rows_say_whether_they_can_be_undone(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::as_app( array( 'flareo.read', 'flareo.edit' ) );
		$made = Tools::post_create( array( 'title' => 'A', 'content' => 'b' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$gone = self::factory()->post->create();
		Tools::post_delete( array( 'id' => $gone ) );
		$rows = array_column( $this->rest( 'GET', '/admin/mcp/changes' )->get_data()['items'], null, 'ability' );
		$this->assertTrue( $rows['flareo/post-create']['undoable'] );
		$this->assertFalse( $rows['flareo/post-delete']['undoable'], 'can\'t be undone' );
		Tools::undo( $rows['flareo/post-create']['id'] );
		$rows = array_column( $this->rest( 'GET', '/admin/mcp/changes' )->get_data()['items'], null, 'ability' );
		$this->assertFalse( $rows['flareo/post-create']['undoable'], 'already undone' );
		$this->assertFalse( $rows['flareo/undo']['undoable'], 'an undo itself' );
		$this->assertSame( 'trash', get_post_status( $made['id'] ) );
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
		// 1.1.1: the edit time carries its zone, so a browser outside UTC reads it right.
		$this->assertSame( gmdate( 'Y-m-d\\TH:i:s\\Z', strtotime( get_post( $id )->post_modified_gmt . ' UTC' ) ), $conflict->get_error_data()['edited_at'] );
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
	 * 1.1.1: stored GMT times go out as ISO 8601 with a Z, whatever the site's time zone; a zero date is empty.
	 */
	public function test_utc_times_carry_their_zone(): void {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$this->assertSame( '2026-12-07T10:15:00Z', Tools::utc( '2026-12-07 10:15:00' ) );
		$this->assertSame( '', Tools::utc( '0000-00-00 00:00:00' ) );
		$this->assertSame( '', Tools::utc( '' ) );
		$id = self::factory()->post->create( array( 'post_date_gmt' => '2026-12-07 10:15:00', 'post_date' => '2026-12-07 15:45:00' ) );
		$got = Tools::post_get( array( 'id' => $id ) );
		$this->assertSame( '2026-12-07T10:15:00Z', $got['date'] );
		$this->assertStringEndsWith( 'Z', $got['modified'] );
		delete_option( 'timezone_string' );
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
		$before = Changes::counts();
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
		$this->assertSame( $before, Changes::counts(), 'nothing logged for a request the user could not make' );
	}

	public function test_permanent_delete_runs_at_once_and_is_logged_without_undo(): void {
		$id = self::factory()->post->create( array( 'post_author' => $this->editor ) );
		$r  = Tools::post_delete( array( 'id' => $id ) );
		$this->assertSame(
			array(
				'id'      => $id,
				'deleted' => true,
			),
			$r,
			'D18: no hold, D21: no Permanent tier'
		);
		$this->assertNull( get_post( $id ) );
		$row = self::last();
		$this->assertSame( 'flareo/post-delete', $row['ability'] );
		$this->assertSame( Changes::APPLIED, $row['status'] );
		$this->assertSame( 'Claude', $row['client_name'] );
		$this->assertArrayNotHasKey( 'decided_by', $row );
		$this->assertSame( 'not_undoable', Tools::undo( $row['id'] )->get_error_code() );
	}

	public function test_no_approval_code_or_setting_is_left(): void {
		$this->assertFalse( class_exists( 'P21\\Flareo\\Mcp\\Approvals' ) );
		$this->assertFalse( method_exists( Tools::class, 'hold' ) || method_exists( Tools::class, 'run_approved' ) );
		$this->assertSame( array( Changes::APPLIED, Changes::UNDONE ), Changes::STATUSES );
		$this->assertArrayNotHasKey( 'bypass_approvals', Mcp_Options::all() );
		update_option( Mcp_Options::OPTION, array( 'bypass_approvals' => true ) );
		$this->assertArrayNotHasKey( 'bypass_approvals', Mcp_Options::all(), 'a stored dev-build value is ignored' );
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
		$this->assertSame( 'unknown_tool', Server::guard( array( 'id' => 1 ), 'flareo-post-update', null, $server )->get_error_code(), 'D14: only the four tools' );
		$this->assertSame( array( 'ability' => 'flareo/post-get' ), Server::guard( array( 'ability' => 'flareo/post-get' ), 'execute-ability', null, $server ) );
		$this->assertSame(
			'masked_value',
			Server::guard(
				array(
					'ability' => 'flareo/post-update',
					'input'   => array(
						'id'      => 1,
						'content' => 'key: ' . Mask::PLACEHOLDER,
					),
				),
				'execute-ability',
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

	public function test_retention_prunes_old_rows(): void {
		Tools::post_create(
			array(
				'title'   => 'Old',
				'content' => 'x',
			)
		);
		$old = self::last()['id'];
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \P21\Flareo\Schema::changes() . ' SET created_at = %s', gmdate( 'Y-m-d H:i:s', time() - 100 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		Tools::post_create(
			array(
				'title'   => 'New',
				'content' => 'x',
			)
		);
		$new = self::last()['id'];
		Changes::prune();
		$this->assertNull( Changes::get( $old ) );
		$this->assertNotNull( Changes::get( $new ) );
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
