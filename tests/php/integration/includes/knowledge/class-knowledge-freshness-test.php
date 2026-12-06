<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Answerer;
use P21\Flareo\Knowledge\Index;
use P21\Flareo\Knowledge\Knowledge_Base;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Security re-review (0.2.5, low): a deleted, drafted or edited knowledge entry stops being used at once, as the delete
 * dialog says, without waiting for a background job. Action Scheduler never runs in these tests.
 *
 * @covers \P21\Flareo\Knowledge\Index::knowledge
 * @covers \P21\Flareo\Knowledge\Knowledge_Base::schedule_rebuild
 */
final class Knowledge_Freshness_Test extends Integration_Test_Case {

	/** The knowledge the next answer's prompt carries. */
	private static function next_prompt(): string {
		$prompt = Answerer::prompt(
			array(
				array(
					'role'    => 'user',
					'content' => 'What is the staff discount?',
				),
			),
			home_url( '/' )
		)['prompt'];
		return $prompt->cached . "\n" . $prompt->dynamic;
	}

	public function test_a_deleted_drafted_or_edited_entry_is_gone_from_the_very_next_prompt(): void {
		$keep   = Knowledge_Base::create( 'Opening hours', 'We answer Monday to Friday.', true );
		$secret = Knowledge_Base::create( 'Staff discount', 'The staff code is ZEBRA-42.', true );
		Index::rebuild_now();
		$this->assertStringContainsString( 'ZEBRA-42', self::next_prompt(), 'in use while active' );
		$cached = get_option( Index::KB_OPTION );
		$this->assertSame( Knowledge_Base::revision(), $cached['rev'], 'nothing changed: the cached block is used as is' );

		wp_delete_post( $secret, true );
		$this->assertNotSame( $cached['rev'], Knowledge_Base::revision() );
		$this->assertNotEmpty( $this->pending( Index::ACTION_FINALIZE ), 'the stats follow in the background' );
		$prompt = self::next_prompt();
		$this->assertStringNotContainsString( 'ZEBRA-42', $prompt, 'deleted: gone from the next answer at once' );
		$this->assertStringContainsString( 'Monday to Friday', $prompt, 'the other entries stay' );

		$draft = Knowledge_Base::create( 'Supplier', 'Our supplier is ACME-77.', true );
		$this->assertStringContainsString( 'ACME-77', self::next_prompt() );
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);
		$this->assertStringNotContainsString( 'ACME-77', self::next_prompt(), 'moved to draft: gone at once' );

		wp_update_post(
			array(
				'ID'           => $keep,
				'post_content' => 'We answer Monday to Saturday.',
			)
		);
		$this->assertStringContainsString( 'Monday to Saturday', self::next_prompt(), 'edited: the new text at once' );
	}

	public function test_entries_over_half_the_budget_are_reported_to_the_admin_oldest_kept(): void {
		// D11: an active entry that does not fit is named in /admin/index/status, not dropped silently.
		$this->settings( array( 'context_budget' => 1000 ) ); // Knowledge gets 500 tokens.
		$older  = Knowledge_Base::create( 'Older entry', str_repeat( 'Older words here. ', 50 ), true ); // ~320 tokens.
		$newer  = Knowledge_Base::create( 'Newer entry', str_repeat( 'Newer words here. ', 50 ), true );
		$status = Index::status();
		$this->assertSame( 500, $status['kb_budget'] );
		$this->assertSame(
			array(
				array(
					'id'    => $newer,
					'title' => 'Newer entry',
				),
			),
			$status['kb_left_out'],
			'the newer one is left out: the oldest stay first, for the prompt cache'
		);
		$this->assertGreaterThan( 0, $status['kb_tokens'] );
		$this->assertLessThanOrEqual( 500, $status['kb_tokens'] );
		$this->assertStringContainsString( 'kb-' . $older . '"', Index::knowledge()['text'] );

		$this->settings( array( 'context_budget' => 4000 ) );
		$status = Index::status();
		$this->assertSame( array(), $status['kb_left_out'], 'a bigger budget takes both at once (the cache keys on the budget)' );
		$this->assertSame( 2000, $status['kb_budget'] );
	}

	public function test_a_cached_block_without_a_revision_is_rebuilt(): void {
		Knowledge_Base::create( 'Returns', 'Returns within 30 days.', true );
		update_option(
			Index::KB_OPTION,
			array(
				'text'     => 'STALE',
				'entries'  => array(),
				'left_out' => array(),
			),
			false
		);
		$this->assertStringContainsString( 'Returns within 30 days.', self::next_prompt() );
		$this->assertStringNotContainsString( 'STALE', self::next_prompt() );
	}
}
