<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Answerer;
use P21\Flareo\Knowledge\Chunks;
use P21\Flareo\Knowledge\Index;
use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * D36: the chatbot's Follow Rules and Use Skills switches.
 *
 * @covers \P21\Flareo\AI\Answerer
 * @covers \P21\Flareo\Knowledge\Index
 */
final class Skills_Chatbot_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		delete_option( Skills::SYNC_OPTION );
		Skills::maybe_sync_builtins();
		Chunks::delete_source_type( 'skill' );
	}

	/**
	 * The prompt for one question.
	 *
	 * @param string $question Question.
	 * @return array<string, mixed>
	 */
	private static function ask( string $question ): array {
		return Answerer::prompt(
			array(
				array(
					'role'    => 'user',
					'content' => $question,
				),
			),
			home_url( '/' )
		);
	}

	/**
	 * Skill chunks in the index, by skill id.
	 *
	 * @return list<int>
	 */
	private static function indexed(): array {
		$ids = Chunks::source_ids( 'skill' );
		sort( $ids );
		return $ids;
	}

	public function test_both_switches_are_off_by_default(): void {
		$this->assertFalse( \P21\Flareo\Settings::get( 'follow_rules' ) );
		$this->assertFalse( \P21\Flareo\Settings::get( 'use_skills' ) );
		$settings = $this->rest( 'GET', '/admin/settings' )->get_data()['settings'];
		$this->assertFalse( $settings['follow_rules'] );
		$this->assertFalse( $settings['use_skills'] );
	}

	public function test_the_settings_count_every_rule_and_the_owners_enabled_skills(): void {
		$counts = fn(): array => $this->rest( 'GET', '/admin/settings' )->get_data()['context_counts'];
		$this->assertSame(
			array(
				'rules'  => 0,
				'skills' => 0,
			),
			$counts(),
			'built-ins do not count'
		);
		Rules::create( 'On.' );
		Rules::create( 'Off.', false );
		Skills::create(
			array(
				'name' => 'Mine',
				'when' => 'Always.',
				'body' => 'Steps.',
			)
		);
		Skills::create(
			array(
				'name'    => 'Mine off',
				'when'    => 'Never.',
				'body'    => 'Steps.',
				'enabled' => false,
			)
		);
		$this->assertSame(
			array(
				'rules'  => 2,
				'skills' => 1,
			),
			$counts()
		);
	}

	public function test_follow_rules_puts_the_enabled_rules_before_the_bot_instructions(): void {
		Rules::create( 'Call customers members.' );
		Rules::create( 'Off rule.', false );
		$this->settings( array( 'instructions' => 'Only talk about fonts.' ) );
		$off = Answerer::rules();
		$this->assertStringNotContainsString( 'Call customers members.', $off, 'off: not in the prompt' );

		$this->settings( array( 'follow_rules' => true ) );
		$on = Answerer::rules();
		$this->assertStringContainsString( "<owner_instructions>\nSite rules (for every AI on this site):\n- Call customers members.\n\nOnly talk about fonts.", $on );
		$this->assertStringNotContainsString( 'Off rule.', $on );
		$this->assertLessThan( strpos( $on, 'The following system rules always apply' ), strpos( $on, 'Call customers members.' ), 'the fixed system rules come last and win' );
		$this->assertStringContainsString( 'Call customers members.', Answerer::reminder(), 'restated in the reminder' );

		$this->settings( array( 'instructions' => '' ) );
		$this->assertStringContainsString( 'Call customers members.', Answerer::reminder(), 'a reminder even with the default instructions' );
		$this->settings( array( 'follow_rules' => false ) );
		$this->assertSame( '', Answerer::reminder(), 'none without rules and with the default instructions' );
	}

	public function test_rule_changes_recount_the_prefix_only_with_follow_rules_on(): void {
		as_unschedule_all_actions( Index::ACTION_FINALIZE );
		Rules::create( 'One.' );
		$this->assertSame( array(), $this->pending( Index::ACTION_FINALIZE ) );
		$this->settings( array( 'follow_rules' => true ) );
		Rules::create( 'Two.' );
		$this->assertNotEmpty( $this->pending( Index::ACTION_FINALIZE ) );
	}

	public function test_use_skills_indexes_the_enabled_skills_and_off_removes_them(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->doc( 'Billing', '<p>Invoices are sent monthly.</p>' );
		Index::rebuild_now();
		$this->assertSame( array(), self::indexed(), 'off: no skill in the index' );

		$this->settings( array( 'use_skills' => true ) );
		Index::rebuild_now();
		$enabled = array_column( Skills::enabled(), 'id' );
		sort( $enabled );
		$this->assertSame( $enabled, self::indexed() );

		// A skill turned off leaves the index; a new one is queued, then indexed.
		$users = Skills::find( 'manage-users-safely' );
		Skills::update( $users, array( 'enabled' => false ) );
		$this->assertNotEmpty( $this->pending( Index::ACTION_SKILL, array( $users->ID ) ) );
		Index::run_skill( $users->ID );
		$this->assertNotContains( $users->ID, self::indexed() );
		$new = Skills::create(
			array(
				'name' => 'Refunds',
				'when' => 'When asked about refunds.',
				'body' => 'Refunds take five days.',
			)
		);
		Index::run_skill( $new->ID );
		$this->assertContains( $new->ID, self::indexed() );
		Skills::delete( $new );
		$this->assertNotContains( $new->ID, self::indexed(), 'deleted: gone at once' );

		$this->settings( array( 'use_skills' => false ) );
		Index::rebuild_now();
		$this->assertSame( array(), self::indexed(), 'switched off: all out' );
		$this->assertGreaterThan( 0, Index::counts()['chunks'], 'the pages stay' );
		Skills::update( Skills::find( 'manage-users-safely' ), array( 'enabled' => true ) );
	}

	public function test_saving_a_switch_rebuilds_the_index(): void {
		$this->settings( array( 'sources' => array( 'post' ) ) );
		$this->rest( 'POST', '/admin/settings', array( 'use_skills' => true ) );
		$this->assertNotEmpty( $this->pending( Index::ACTION_REBUILD ) );
	}

	public function test_a_matching_skill_is_used_but_never_cited_in_both_modes(): void {
		$this->settings(
			array(
				'sources'    => array( 'post' ),
				'use_skills' => true,
			)
		);
		$this->doc( 'Billing', '<p>Invoices are sent monthly.</p>' );
		Skills::create(
			array(
				'name' => 'Refund requests',
				'when' => 'When a visitor asks for a refund.',
				'body' => 'Refunds are paid within five working days to the original card.',
			)
		);
		Index::rebuild_now();
		$this->assertSame( 'whole', Index::mode()['mode'] );
		$whole = self::ask( 'How do I get a refund to my card?' );
		$this->assertStringContainsString( "<skills>\n", $whole['prompt']->dynamic );
		$this->assertStringContainsString( 'five working days', $whole['prompt']->dynamic );
		$this->assertStringNotContainsString( 'five working days', $whole['prompt']->cached, 'not in the cached docs' );
		$this->assertNotContains( 'Refund requests', array_column( $whole['sources'], 'title' ), 'never a source card' );
		$this->assertNotContains( 'Refund requests', array_column( $whole['map'], 'title' ), 'never numbered' );

		$this->settings( array( 'context_budget' => 1000 ) );
		$this->doc( 'Filler', '<p>' . str_repeat( 'Unrelated words about something else. ', 300 ) . '</p>' );
		Index::rebuild_now();
		$this->assertNotSame( 'whole', Index::mode()['mode'] );
		$retrieval = self::ask( 'How do I get a refund to my card?' );
		$this->assertStringContainsString( 'five working days', $retrieval['prompt']->dynamic );
		$this->assertStringNotContainsString( 'url=""', $retrieval['prompt']->dynamic, 'no doc without a url' );
		$this->assertNotContains( 'Refund requests', array_column( $retrieval['sources'], 'title' ) );
		$this->assertNotContains( 'Refund requests', array_column( $retrieval['map'], 'title' ) );
		$this->assertArrayNotHasKey( '', $retrieval['docs'], 'no link target' );

		$this->settings( array( 'use_skills' => false ) );
		$this->assertStringNotContainsString( '<skills>', self::ask( 'How do I get a refund to my card?' )['prompt']->dynamic, 'off: never in the prompt' );
	}
}
