<?php
/**
 * PR 5: the AI Chatbot's abilities with both modules on. Knowledge entries (with undo), delete and reindex
 * held for approval, the bot's texts (only the allowed ones; instructions queue a rebuild), conversations.
 * tests/php/modules-off and tests/php/mcp-off check that they don't exist with either module off.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Conversations\Repository;
use P21\Flareo\Knowledge\Index;
use P21\Flareo\Knowledge\Knowledge_Base;
use P21\Flareo\Mcp\Approvals;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Mcp\Tools\Chatbot_Tools;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Chatbot tools.
 *
 * @covers \P21\Flareo\Mcp\Tools\Chatbot_Tools
 */
final class Chatbot_Tools_Test extends Integration_Test_Case {

	private const GRANT = '0123456789abcdef';

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$grant = array(
			'id'          => self::GRANT,
			'client_name' => 'Claude',
			'scope'       => OAuth::SCOPES,
		);
		OAuth::set_grant( $grant );
		update_user_meta( $this->admin, OAuth::GRANT_META . self::GRANT, $grant + array( 'created' => time() ) );
		Tools::reset();
		delete_option( Index::REBUILD_OPTION );
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		parent::tear_down();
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

	public function test_registered_with_both_modules_for_administrators_only(): void {
		$this->assertTrue( Chatbot_Tools::available() );
		$names = array( 'flareo/knowledge-list', 'flareo/knowledge-get', 'flareo/knowledge-create', 'flareo/knowledge-update', 'flareo/knowledge-delete', 'flareo/knowledge-index-status', 'flareo/knowledge-reindex', 'flareo/bot-settings-get', 'flareo/bot-settings-update', 'flareo/conversations-list', 'flareo/conversation-get' );
		$this->assertSame( $names, array_values( array_intersect( array_keys( Tools::defs() ), $names ) ) );
		foreach ( $names as $name ) {
			$this->assertSame( 'manage_options', Tools::defs()[ $name ]['cap'], $name . ': as the chatbot\'s own screens' );
		}
		$this->assertSame( 'permanent', Tools::defs()['flareo/knowledge-delete']['class'] );
		$this->assertSame( 'permanent', Tools::defs()['flareo/knowledge-reindex']['class'] );
	}

	public function test_knowledge_create_update_and_their_undo(): void {
		$made = self::ability(
			'flareo/knowledge-create',
			array(
				'title'   => 'Returns',
				'content' => 'Returns are free within 30 days.',
			)
		);
		$this->assertSame( 'draft', $made['status'], 'a draft unless asked' );
		$this->assertSame( 'Returns are free within 30 days.', $made['content'] );
		$created = self::last();
		$this->assertSame( 'flareo/knowledge-create', $created['ability'] );

		self::ability(
			'flareo/knowledge-update',
			array(
				'id'     => $made['id'],
				'title'  => 'Returns and refunds',
				'active' => true,
			)
		);
		$post = Knowledge_Base::find( $made['id'] );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( 'Returns are free within 30 days.', $post->post_content, 'fields left out stay' );
		$list = self::ability( 'flareo/knowledge-list', array( 'status' => 'active' ) );
		$this->assertSame( array( $made['id'] ), array_column( $list['items'], 'id' ) );
		$this->assertSame( 1, $list['counts']['active'] );

		$this->assertSame( 'conflict', Tools::undo( (int) $created['id'] )->get_error_code(), 'it changed after it was added' );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) self::last()['id'] ) );
		$post = Knowledge_Base::find( $made['id'] );
		$this->assertSame( array( 'Returns', 'draft' ), array( $post->post_title, $post->post_status ) );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $created['id'] ) );
		$this->assertNull( Knowledge_Base::find( $made['id'] ), 'undoing the add deletes it' );
	}

	public function test_knowledge_checks_and_drafts_only(): void {
		$this->assertSame( 'invalid_entry', self::ability( 'flareo/knowledge-create', array( 'title' => '', 'content' => 'x' ) )->get_error_code() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'not_found', self::ability( 'flareo/knowledge-get', array( 'id' => self::factory()->post->create() ) )->get_error_code(), 'a post is no entry' );
		$draft  = Knowledge_Base::create( 'Draft', 'Text', false );
		$active = Knowledge_Base::create( 'Live', 'Text', true );
		$this->assertSame( 'bad_value', self::ability( 'flareo/knowledge-update', array( 'id' => $draft ) )->get_error_code(), 'nothing to change' );
		$this->assertTrue( Tools::drafts_allow( 'flareo/knowledge-create', array( 'title' => 'a' ) ) );
		$this->assertFalse( Tools::drafts_allow( 'flareo/knowledge-create', array( 'active' => true ) ), 'a live entry answers visitors' );
		$this->assertTrue( Tools::drafts_allow( 'flareo/knowledge-update', array( 'id' => $draft ) ) );
		$this->assertFalse( Tools::drafts_allow( 'flareo/knowledge-update', array( 'id' => $draft, 'active' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( Tools::drafts_allow( 'flareo/knowledge-update', array( 'id' => $active ) ) );
		$this->assertFalse( Tools::drafts_allow( 'flareo/bot-settings-update', array( 'greeting' => 'Hi' ) ), 'the bot\'s texts are live' );
		$this->assertTrue( Tools::drafts_allow( 'flareo/conversations-list', array() ) );
	}

	public function test_delete_and_reindex_wait_for_approval(): void {
		$id   = Knowledge_Base::create( 'Old', 'Text', true );
		$held = self::ability( 'flareo/knowledge-delete', array( 'id' => $id ) );
		$this->assertSame( 'waiting_for_approval', $held['status'] );
		$this->assertNotNull( Knowledge_Base::find( $id ) );
		$this->assertSame( 'waiting_for_approval', self::ability( 'flareo/knowledge-reindex' )['status'] );
		$this->assertFalse( get_option( Index::REBUILD_OPTION ), 'nothing queued yet' );

		OAuth::set_grant( null );
		foreach ( Changes::query( array( 'status' => Changes::PENDING ) )['items'] as $row ) {
			$this->assertSame( Changes::APPLIED, Approvals::approve( (int) $row['id'] )['status'], $row['ability'] );
		}
		$this->assertNull( Knowledge_Base::find( $id ) );
		$this->assertIsArray( get_option( Index::REBUILD_OPTION ), 'the rebuild is queued (Action Scheduler runs it)' );
	}

	public function test_bot_settings_only_the_allowed_ones_with_undo(): void {
		$got = self::ability( 'flareo/bot-settings-get' );
		$this->assertEqualsCanonicalizing( Chatbot_Tools::SETTINGS, array_keys( $got['settings'] ) );
		$this->assertArrayNotHasKey( 'support_email', $got['settings'] );
		$this->assertArrayHasKey( 'greeting', $got['defaults'] );

		$this->assertSame( 'bad_value', self::ability( 'flareo/bot-settings-update', array( 'support_email' => 'x@example.org' ) )->get_error_code(), 'only the allowed ones' );
		$before = Settings::get( 'greeting' );
		$out    = self::ability(
			'flareo/bot-settings-update',
			array(
				'greeting'      => 'Hello there!',
				'support_email' => 'x@example.org',
			)
		);
		$this->assertSame( 'Hello there!', $out['settings']['greeting'] );
		$this->assertNotSame( 'x@example.org', Settings::get( 'support_email' ), 'not an allowed setting: ignored' );
		$this->assertFalse( get_option( Index::REBUILD_OPTION ), 'texts don\'t touch the index' );
		$row = self::last();
		$this->assertSame( array( 'greeting' => $before ), $row['before_data'] );

		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'] ) );
		$this->assertSame( $before, Settings::get( 'greeting' ) );

		self::ability( 'flareo/bot-settings-update', array( 'instructions' => 'Answer in short sentences.' ) );
		$this->assertIsArray( get_option( Index::REBUILD_OPTION ), 'instructions are in the counted prefix: rebuilt' );
		$this->assertSame( 'invalid_setting', self::ability( 'flareo/bot-settings-update', array( 'bot_name' => str_repeat( 'x', 40 ) ) )->get_error_code() );
	}

	public function test_conversations(): void {
		$repo = new Repository();
		$a    = $repo->create( hash( 'sha256', 'a' ), 'https://example.org/pricing/', 'en_US' );
		$repo->add_message( (int) $a['id'], 'visitor', 'How much is it?' );
		$repo->add_message( (int) $a['id'], 'bot', 'It is 10 USD.' );
		$repo->add_message( (int) $a['id'], 'visitor', 'Thanks' );
		$b = $repo->create( hash( 'sha256', 'b' ), 'https://example.org/', 'en_US' );
		$repo->add_message( (int) $b['id'], 'visitor', 'Hello' );

		$repo->update( (int) $a['id'], array( 'visitor_email' => 'jane.doe@example.com' ) );
		$list = self::ability( 'flareo/conversations-list', array( 'search' => 'much' ) );
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 'j***@example.com', $list['items'][0]['visitor_email'], 'the list masks emails' );
		$this->assertArrayNotHasKey( 'first_question', $list['items'][0], 'and carries no message text' );
		$this->assertArrayNotHasKey( 'token_hash', $list['items'][0] );
		$this->assertSame( 0, Changes::query( array() )['total'], 'listing isn\'t logged' );

		$one = self::ability(
			'flareo/conversation-get',
			array(
				'uuid'     => $a['uuid'],
				'per_page' => 2,
			)
		);
		$this->assertSame( array( 'How much is it?', 'It is 10 USD.' ), array_column( $one['messages'], 'body' ) );
		$this->assertSame( 2, $one['next_page'] );
		$two = self::ability(
			'flareo/conversation-get',
			array(
				'uuid'     => $a['uuid'],
				'page'     => 2,
				'per_page' => 2,
			)
		);
		$this->assertSame( array( 'Thanks' ), array_column( $two['messages'], 'body' ) );
		$this->assertNull( $two['next_page'] );
		$this->assertSame( 'jane.doe@example.com', $one['conversation']['visitor_email'], 'one conversation shows it' );
		$this->assertSame( 'not_found', self::ability( 'flareo/conversation-get', array( 'uuid' => wp_generate_uuid4() ) )->get_error_code() );
		$rows = Changes::query( array() );
		$this->assertSame( 2, $rows['total'], 'each read of a transcript is an access row' );
		$this->assertSame( 'flareo/conversation-get', $rows['items'][0]['ability'] );
		$this->assertSame( (int) $a['id'], (int) $rows['items'][0]['object_id'] );
		$this->assertSame( 'not_undoable', Tools::undo( (int) $rows['items'][0]['id'] )->get_error_code() );
		$this->assertSame( '***', Chatbot_Tools::mask_email( 'nobody' ) );
		$this->assertSame( '', Chatbot_Tools::mask_email( '' ) );
	}

	public function test_the_admin_right_is_checked_again_on_approval_and_undo(): void {
		$id = Knowledge_Base::create( 'Old', 'Text', true );
		self::ability( 'flareo/knowledge-delete', array( 'id' => $id ) );
		$pending = Changes::query( array( 'status' => Changes::PENDING ) )['items'][0];
		$this->assertSame( 'Old', $pending['before_data']['title'], 'the approver sees what goes' );
		get_userdata( $this->admin )->set_role( 'editor' ); // Demoted after asking.
		OAuth::set_grant( null );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( Changes::FAILED, Approvals::approve( (int) $pending['id'] )['status'] );
		$this->assertNotNull( Knowledge_Base::find( $id ), 'not deleted' );

		get_userdata( $this->admin )->set_role( 'administrator' );
		wp_set_current_user( $this->admin );
		self::ability(
			'flareo/bot-settings-update',
			array( 'greeting' => 'Hey!' )
		);
		$row = self::last();
		get_userdata( $this->admin )->set_role( 'editor' );
		wp_set_current_user( 0 ); // Same id again would keep the cached user and its old role.
		wp_set_current_user( $this->admin );
		$this->assertSame( 'forbidden', Tools::undo( (int) $row['id'] )->get_error_code() );
		$this->assertSame( 'forbidden', self::ability( 'flareo/conversations-list' )->get_error_code() );
	}

	public function test_undo_anyway_of_an_edited_add_makes_it_a_draft(): void {
		$made = self::ability(
			'flareo/knowledge-create',
			array(
				'title'   => 'Shipping',
				'content' => 'We ship worldwide.',
				'active'  => true,
			)
		);
		$row  = self::last();
		Knowledge_Base::update( $made['id'], array( 'content' => 'We ship worldwide in 3 days.' ) );
		$this->assertSame( 'conflict', Tools::undo( (int) $row['id'] )->get_error_code() );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'], true ) );
		$post = Knowledge_Base::find( $made['id'] );
		$this->assertSame( 'draft', $post->post_status, 'out of the answers' );
		$this->assertSame( 'We ship worldwide in 3 days.', $post->post_content, 'the later edit stays' );
	}

	public function test_output_and_log_details(): void {
		$repo = new Repository();
		$c    = $repo->create( hash( 'sha256', 'c' ), 'https://example.org/', 'en_US' );
		$repo->update( (int) $c['id'], array( 'handoff_key' => 'secret-key' ) );
		$this->assertArrayNotHasKey( 'handoff_key', self::ability( 'flareo/conversations-list' )['items'][0] );
		$this->assertArrayNotHasKey( 'handoff_key', self::ability( 'flareo/conversation-get', array( 'uuid' => $c['uuid'] ) )['conversation'] );

		$same = self::ability( 'flareo/bot-settings-update', array( 'bot_name' => (string) Settings::get( 'bot_name' ) ) );
		$this->assertFalse( $same['changed'] );
		$this->assertSame( array( 'flareo/conversation-get' ), array_column( Changes::query( array() )['items'], 'ability' ), 'the save changed nothing: only the transcript read is logged' );
		$schema = Tools::defs()['flareo/bot-settings-update']['properties'];
		$this->assertSame( 60, $schema['greeting']['maxLength'] );
		$this->assertSame( Settings::INSTRUCTIONS_MAX, $schema['instructions']['maxLength'] );
	}
}
