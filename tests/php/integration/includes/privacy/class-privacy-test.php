<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Providers;
use P21\Flareo\Conversations\Repository;
use P21\Flareo\Privacy\Privacy;
use P21\Flareo\Schema;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Retention purge, exporter, eraser, and the tables themselves (§6, §11).
 *
 * @covers \P21\Flareo\Privacy\Privacy
 * @covers \P21\Flareo\Schema
 */
final class Privacy_Test extends Integration_Test_Case {

	private function handed_off( string $email ): string {
		[ $uuid, $token ] = $this->conversation();
		$this->rest(
			'POST',
			"/conversations/{$uuid}/handoff",
			array(
				'name'  => 'Ann',
				'email' => $email,
				'text'  => 'My question',
			),
			array( 'X-Flareo-Token' => $token )
		);
		return $uuid;
	}

	/** The suggested privacy policy text, as WordPress takes it on admin_init in wp-admin. */
	private static function policy(): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$store = new \ReflectionProperty( \WP_Privacy_Policy_Content::class, 'policy_content' );
		$store->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions -- Needed before PHP 8.1 semantics; harmless after.
		$store->setValue( null, array() );
		set_current_screen( 'dashboard' );
		$GLOBALS['wp_current_filter'][] = 'admin_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress only takes policy text on admin_init.
		try {
			Privacy::policy_text();
			return implode( '', array_column( (array) $store->getValue(), 'policy_text' ) );
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
			$store->setValue( null, array() );
			set_current_screen( 'front' );
		}
	}

	public function test_the_policy_text_says_the_team_may_read_chats_through_an_ai_app_only_with_mcp_on(): void {
		$line = 'Our team may use an AI app (such as Claude or ChatGPT) to review chats.';
		update_option( \P21\Flareo\Features::OPTION, array( 'mcp' => true ) );
		$text = self::policy();
		$this->assertStringContainsString( $line, $text );
		$this->assertStringContainsString( 'each time a full chat is opened this way, it is recorded on this site.', $text );
		$this->assertGreaterThan( strpos( $text, 'export or erase your chats' ), strpos( $text, $line ), 'after the hand-off paragraph (SMM string 5)' );
		$this->assertLessThan( strpos( $text, 'session storage' ), strpos( $text, $line ), 'before the browser storage one (string 6)' );
		update_option( \P21\Flareo\Features::OPTION, array( 'mcp' => false ) );
		$this->assertStringNotContainsString( $line, self::policy() );
		delete_option( \P21\Flareo\Features::OPTION );
	}

	public function test_the_policy_text_names_the_processors_actually_used(): void {
		$this->settings(
			array(
				'provider'   => 'google',
				'google_key' => 'AIza-test-key-0000',
			)
		);
		$text = self::policy();
		$this->assertStringContainsString( 'we send Google what you type, the earlier messages in that chat and the address of the page you are on', $text, 'audit M3: not "Anthropic" for every provider' );
		$this->assertStringNotContainsString( 'Anthropic', $text );
		$this->assertStringContainsString( 'for 90 days after the last message, then delete them.', $text, 'plural via _n()' );
		$this->assertStringNotContainsString( 'Turnstile', $text );
		$this->assertStringNotContainsString( 'numbers used for search', $text, 'Google embeds too: one processor' );

		$this->settings(
			array(
				'provider'       => 'anthropic',
				'anthropic_key'  => 'sk-ant-test-0000',
				'embed_provider' => 'openai',
				'openai_key'     => 'sk-test-0000',
			)
		);
		$text = self::policy();
		$this->assertStringContainsString( 'we send Anthropic what you type', $text );
		$this->assertStringContainsString( 'may also be sent to OpenAI, which turns it into numbers used for search', $text, 'the embeddings provider when it differs' );

		Providers::save( 'mistral', array( 'key' => 'mistral-key-0000' ) );
		$this->settings(
			array(
				'provider'        => 'mistral',
				'embed_provider'  => 'none',
				'provider_models' => array( 'mistral' => 'mistral-small-latest' ),
			)
		);
		$this->assertStringContainsString( 'we send Mistral what you type', self::policy(), 'the preset name' );

		$custom = Providers::add_custom( 'My gateway', 'https://llm.example.net/v1' );
		$this->assertSame( 'custom-1', $custom );
		$this->settings(
			array(
				'provider'        => $custom,
				'provider_models' => array( $custom => 'm1' ),
			)
		);
		$this->assertStringContainsString( 'we send llm.example.net what you type', self::policy(), 'a custom one: its host, not the owner\'s name' );

		$this->settings(
			array(
				'turnstile_enabled'  => true,
				'turnstile_site_key' => '1x00000000000000000000AA',
				'turnstile_secret'   => '1x0000000000000000000000000000000AA',
			)
		);
		$text = self::policy();
		$this->assertStringContainsString( 'Cloudflare Turnstile', $text );
		$this->assertStringContainsString( 'this site sends Cloudflare the result and your IP address', $text, 'siteverify' );

		// SMM 07: the lines that always show.
		foreach ( array( 'scrambled form of your IP address', 'random key for the chat for 24 hours', 'If you gave us your email address, you can ask us to export or erase your chats', 'Apple for Safari' ) as $line ) {
			$this->assertStringContainsString( $line, $text, $line );
		}
		foreach ( array( 'public documentation', 'who reply to you' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $text, $gone );
		}
	}

	public function test_a_model_on_this_server_is_not_called_an_outside_processor(): void {
		Providers::save( 'ollama', array( 'test_model' => 'llama3.3' ) );
		$this->settings(
			array(
				'provider'        => 'ollama',
				'embed_provider'  => 'none',
				'provider_models' => array( 'ollama' => 'llama3.3' ),
			)
		);
		update_option( Settings::OPTION, array_merge( (array) get_option( Settings::OPTION ), array( 'retention_days' => 0 ) ) ); // Stored by hand: a save refuses 0.
		Settings::flush();
		$text = self::policy();
		$this->assertStringContainsString( 'runs on the same server as this site', $text, 'string 1b' );
		$this->assertStringNotContainsString( 'localhost', $text, 'never "sent to localhost"' );
		$this->assertStringContainsString( 'for 1 day after the last message', $text, 'max(1, retention_days), as the purge counts it' );
	}

	public function test_the_tables_exist_with_the_release_2_columns(): void {
		global $wpdb;
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Schema::conversations() ); // phpcs:ignore WordPress.DB
		foreach ( array( 'uuid', 'token_hash', 'status', 'assigned_user_id', 'deadline_at', 'first_agent_reply_at' ) as $column ) {
			$this->assertContains( $column, $columns );
		}
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
	}

	public function test_the_exporter_returns_the_chats_of_an_email(): void {
		$this->handed_off( 'ann@example.test' );
		$this->handed_off( 'bob@example.test' );
		$export = Privacy::export( 'ann@example.test' );
		$this->assertCount( 1, $export['data'] );
		$this->assertStringContainsString( 'My question', (string) wp_json_encode( $export['data'] ) );
		$this->assertTrue( $export['done'] );
	}

	public function test_the_eraser_deletes_the_chats_of_an_email_and_their_messages(): void {
		global $wpdb;
		$uuid = $this->handed_off( 'ann@example.test' );
		$id   = ( new Repository() )->find_by_uuid( $uuid )['id'];
		$this->handed_off( 'bob@example.test' );
		$this->assertTrue( Privacy::erase( 'ann@example.test' )['items_removed'] );
		$this->assertNull( ( new Repository() )->find_by_uuid( $uuid ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::messages() . ' WHERE conversation_id = %d', $id ) ) ); // phpcs:ignore WordPress.DB
		$this->assertCount( 1, Privacy::export( 'bob@example.test' )['data'], 'other visitors keep theirs' );
	}

	public function test_the_purge_deletes_only_chats_older_than_the_retention_period(): void {
		global $wpdb;
		$this->settings( array( 'retention_days' => 30 ) );
		$old = $this->handed_off( 'old@example.test' );
		$new = $this->handed_off( 'new@example.test' );
		$wpdb->update( Schema::conversations(), array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'uuid' => $old ) ); // phpcs:ignore WordPress.DB
		$this->assertSame( 1, Privacy::purge() );
		$this->assertNull( ( new Repository() )->find_by_uuid( $old ) );
		$this->assertNotNull( ( new Repository() )->find_by_uuid( $new ) );
	}

	public function test_the_purge_runs_daily(): void {
		$this->assertNotFalse( wp_next_scheduled( 'p21_flareo_purge' ) );
	}

	public function test_the_change_log_line_shows_with_the_mcp_server_on(): void {
		if ( ! \P21\Flareo\Features::enabled( 'mcp' ) ) {
			$this->assertStringNotContainsString( 'change log', self::policy() );
			return;
		}
		$this->assertStringContainsString( 'kept in a change log so the change can be undone. It is deleted after 90 days, and it is included when you ask us to export or erase your personal data.', self::policy(), 'D31, SMM 07 string 9' );
	}
}
