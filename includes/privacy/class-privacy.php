<?php
/**
 * Retention purge, personal data exporter and eraser, privacy policy text (§11).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Privacy;

use P21\Flareo\AI\Embeddings;
use P21\Flareo\AI\Providers;
use P21\Flareo\AI\Registry;
use P21\Flareo\Conversations\Repository;
use P21\Flareo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Conversations are keyed by the visitor's email for export and erasure. An anonymous AI chat has
 * no email; it is removed by the retention purge.
 */
final class Privacy {

	/** A follow-up purge run when one run had more to delete than its bound. */
	public const CRON_MORE = 'p21_flareo_purge_more';


	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'policy_text' ) );
	}

	/**
	 * Delete conversations whose last activity is older than the retention period.
	 *
	 * @return int Conversations deleted.
	 */
	public static function purge(): int {
		$repo   = new Repository();
		$before = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * max( 1, (int) Settings::get( 'retention_days' ) ) );
		$empty  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$total  = 0;
		$more   = false;
		// Bounded work per run; what is left goes on in a follow-up run a few minutes later (§10b).
		for ( $i = 0; $i < 20; $i++ ) {
			$ids = $repo->stale_ids( $before, 500 );
			if ( ! $ids ) {
				break;
			}
			$total += $repo->delete( $ids );
			$more   = 19 === $i;
		}
		// Conversations without a message after 24 h (§10b): a first ask that failed, or rows from
		// before 0.1.7, when POST /conversations still wrote one for anyone.
		for ( $i = 0; $i < 20; $i++ ) {
			$ids = $repo->empty_ids( $empty, 500 );
			if ( ! $ids ) {
				break;
			}
			$total += $repo->delete( $ids );
			$more   = $more || 19 === $i;
		}
		Repository::purge_counters();
		if ( $more && ! wp_next_scheduled( self::CRON_MORE ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::CRON_MORE );
		}
		return $total;
	}

	/**
	 * Register the exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['flareo']         = array(
			'exporter_friendly_name' => __( 'Flareo AI chats', 'flareo' ),
			'callback'               => array( self::class, 'export' ),
		);
		$exporters['flareo-changes'] = array(
			'exporter_friendly_name' => __( 'Flareo AI change log', 'flareo' ),
			'callback'               => array( self::class, 'export_changes' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['flareo']         = array(
			'eraser_friendly_name' => __( 'Flareo AI chats', 'flareo' ),
			'callback'             => array( self::class, 'erase' ),
		);
		$erasers['flareo-changes'] = array(
			'eraser_friendly_name' => __( 'Flareo AI change log', 'flareo' ),
			'callback'             => array( self::class, 'erase_changes' ),
		);
		return $erasers;
	}

	/**
	 * Export the chats of an email.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page (one page holds everything).
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes the page; one page holds everything.
		$repo = new Repository();
		$data = array();
		foreach ( $repo->find_by_email( (string) $email ) as $conversation ) {
			$transcript = array();
			// Every message, in batches of 500 (§10b: no cap at 500).
			for ( $batch = 1; ; $batch++ ) {
				$messages = $repo->messages_page( (int) $conversation['id'], $batch, 500 );
				foreach ( $messages as $message ) {
					$transcript[] = sprintf( '[%s UTC] %s: %s', $message['created_at'], $message['sender'], $message['body'] );
				}
				if ( count( $messages ) < 500 ) {
					break;
				}
			}
			$data[] = array(
				'group_id'    => 'flareo',
				'group_label' => __( 'Help chats', 'flareo' ),
				'item_id'     => 'flareo-' . $conversation['uuid'],
				'data'        => array(
					array(
						'name'  => __( 'Name', 'flareo' ),
						'value' => (string) $conversation['visitor_name'],
					),
					array(
						'name'  => __( 'Email', 'flareo' ),
						'value' => (string) $conversation['visitor_email'],
					),
					array(
						'name'  => __( 'Started', 'flareo' ),
						'value' => (string) $conversation['created_at'] . ' UTC',
					),
					array(
						'name'  => __( 'Page', 'flareo' ),
						'value' => (string) $conversation['page_url'],
					),
					array(
						'name'  => __( 'Transcript', 'flareo' ),
						'value' => implode( "\n", $transcript ),
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erase the chats of an email (whole conversations: the messages are the personal data).
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- As export().
		$repo    = new Repository();
		$ids     = array_map( static fn( array $c ): int => (int) $c['id'], $repo->find_by_email( (string) $email ) );
		$removed = $repo->delete( $ids );
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/** The account fields a user change-log entry keeps (D31), erased on request. */
	private const ACCOUNT_FIELDS = array( 'email', 'display_name', 'first_name', 'last_name', 'nickname', 'website', 'bio' );

	/**
	 * D31: the change-log entries about a person's user account (a user ability's snapshot holds their email
	 * and names). Matched by the account the email belongs to, and by the email in a snapshot (a deleted
	 * account's entries). Read straight from the table: it outlives the MCP Server being turned off.
	 *
	 * @param string $email Email.
	 * @return list<array<string, mixed>>
	 */
	private static function change_rows( string $email ): array {
		global $wpdb;
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array();
		}
		$table = \P21\Flareo\Schema::changes();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}
		$user = get_user_by( 'email', $email );
		$like = '%' . $wpdb->esc_like( '"email":' . wp_json_encode( $email, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '%'; // Encoded as the change log stores it.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id, ability, summary, before_data, after_data, created_at FROM {$table} WHERE object_type = 'user' AND ( object_id = %d OR LOWER( before_data ) LIKE %s OR LOWER( after_data ) LIKE %s ) ORDER BY id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
				$user ? (int) $user->ID : 0,
				$like,
				$like
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Export the change-log entries about an email's account.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page (one page holds everything).
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export_changes( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- As export().
		$data = array();
		foreach ( self::change_rows( (string) $email ) as $row ) {
			$fields = array(
				array(
					'name'  => __( 'Change', 'flareo' ),
					'value' => (string) $row['summary'],
				),
				array(
					'name'  => __( 'Date', 'flareo' ),
					'value' => (string) $row['created_at'] . ' UTC',
				),
			);
			foreach ( array(
				'before_data' => __( 'Before', 'flareo' ),
				'after_data'  => __( 'After', 'flareo' ),
			) as $col => $label ) {
				if ( null !== $row[ $col ] && '' !== (string) $row[ $col ] ) {
					$fields[] = array(
						'name'  => $label,
						'value' => (string) $row[ $col ],
					);
				}
			}
			$data[] = array(
				'group_id'    => 'flareo-changes',
				'group_label' => __( 'AI app changes to your account', 'flareo' ),
				'item_id'     => 'flareo-change-' . (int) $row['id'],
				'data'        => $fields,
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erase: anonymise the account fields in those entries; they can't be undone afterwards.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase_changes( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- As export().
		global $wpdb;
		$done = 0;
		foreach ( self::change_rows( (string) $email ) as $row ) {
			$set = array();
			foreach ( array( 'before_data', 'after_data' ) as $col ) {
				$data = json_decode( (string) $row[ $col ], true );
				if ( ! is_array( $data ) ) {
					continue;
				}
				foreach ( self::ACCOUNT_FIELDS as $field ) {
					if ( isset( $data[ $field ] ) && '' !== $data[ $field ] ) {
						$data[ $field ] = 'email' === $field ? wp_privacy_anonymize_data( 'email', (string) $data[ $field ] ) : wp_privacy_anonymize_data( 'text', (string) $data[ $field ] );
					}
				}
				$data['_erased'] = true; // Undo refuses an erased entry (it would write the placeholders back).
				$set[ $col ]     = (string) wp_json_encode( $data );
			}
			if ( array() !== $set ) {
				$set['summary'] = __( 'A change to a user account (details erased on request)', 'flareo' );
				$done          += (int) $wpdb->update( \P21\Flareo\Schema::changes(), $set, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
			}
		}
		return array(
			'items_removed'  => $done > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Who processes the visitor's text for a provider (audit M3): the company, or for the
	 * OpenAI-compatible profile the preset's name, else the base URL's host.
	 *
	 * @param string $provider Provider id.
	 */
	public static function processor( string $provider ): string {
		switch ( $provider ) {
			case 'anthropic':
				return 'Anthropic';
			case 'openai':
				return 'OpenAI';
			case 'google':
				return 'Google';
			case 'compatible':
				$profile = (array) Settings::get( 'compatible' );
				$preset  = Registry::preset( (string) ( $profile['preset'] ?? '' ) );
				if ( null !== $preset && ! in_array( $preset['id'], array( 'custom', 'ollama', 'lmstudio' ), true ) ) {
					return $preset['label'];
				}
				$host = wp_parse_url( (string) ( $profile['base_url'] ?? '' ), PHP_URL_HOST );
				return is_string( $host ) ? $host : '';
			default:
				// D30: a named service by its name; a local server or a custom one by its host (an owner's name
				// for a custom service may not say where the data goes).
				if ( ! Providers::is_compat( $provider ) ) {
					return '';
				}
				if ( ! in_array( Providers::preset_of( $provider ), array( 'custom', 'ollama', 'lmstudio' ), true ) ) {
					return Providers::label( $provider );
				}
				return Providers::host( $provider );
		}
	}

	/**
	 * Whether a provider runs on this server (the compatible profile on localhost, 127.0.0.1 or ::1),
	 * so nothing goes to an outside AI company (SMM 07-privacy-text, string 1b).
	 *
	 * @param string $provider Provider id.
	 */
	public static function runs_here( string $provider ): bool {
		if ( 'compatible' !== $provider && ! Providers::is_compat( $provider ) ) {
			return false;
		}
		$host = trim( 'compatible' === $provider ? Settings::compatible_host() : Providers::host( $provider ), '[]' );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/**
	 * Suggested privacy policy text, naming the AI provider (and the embeddings provider and
	 * Cloudflare Turnstile when they are used) as processors.
	 */
	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$chat     = (string) Settings::get( 'provider' );
		$provider = self::processor( $chat );
		$embed    = (string) Settings::get( 'embed_provider' );
		$embed    = '' === $embed ? $chat : $embed;
		$embedder = 'none' !== $embed && null !== Embeddings::current() ? self::processor( $embed ) : '';
		$days     = max( 1, (int) Settings::get( 'retention_days' ) ); // As the purge counts it.
		$local    = self::runs_here( $chat );
		$p        = static fn( string $html ): string => '<p>' . $html . '</p>';

		$parts = array();
		$keep  = sprintf(
			/* translators: %d: number of days. */
			esc_html( _n( 'We keep the chat and the page you started it on for %d day after the last message, then delete them.', 'We keep the chat and the page you started it on for %d days after the last message, then delete them.', $days, 'flareo' ) ),
			$days
		);
		$parts[] = $p(
			( $local
				? esc_html__( 'Our chat answers your questions with AI, using information from this site. The AI model runs on the same server as this site, so what you type is not sent to an outside AI company.', 'flareo' )
				: sprintf(
					/* translators: %s: AI provider name. */
					esc_html__( 'Our chat answers your questions with AI, using information from this site. When you ask a question, we send %1$s what you type, the earlier messages in that chat and the address of the page you are on, and %1$s processes them on our behalf to write the answer. We don\'t send them the name or email address you give us, unless you type them into a question.', 'flareo' ),
					esc_html( '' !== $provider ? $provider : __( 'our AI provider', 'flareo' ) )
				) ) . ' ' . $keep
		);
		$parts[] = $p( esc_html__( 'To limit how many questions can be asked, we use a scrambled form of your IP address that changes every day. We don\'t store your IP address itself.', 'flareo' ) );
		if ( '' !== $embedder && $embedder !== $provider && ! self::runs_here( $embed ) ) {
			$parts[] = $p(
				sprintf(
					/* translators: %s: embeddings provider name. */
					esc_html__( 'To find the right part of this site, your question (and your previous question in that chat) may also be sent to %s, which turns it into numbers used for search.', 'flareo' ),
					esc_html( $embedder )
				)
			);
		}
		if ( Settings::turnstile_on() ) {
			$parts[] = $p( esc_html__( 'To keep out spam, the chat may ask Cloudflare Turnstile to check that you are a person, for example when you send a message to our team. Your browser loads Turnstile from Cloudflare and sends it your IP address and some browser details, and this site sends Cloudflare the result and your IP address to confirm the check.', 'flareo' ) );
		}
		if ( Settings::get( 'voice_input' ) ) {
			$parts[] = $p( esc_html__( 'You can dictate a question instead of typing it. Your browser turns your speech into text: depending on the browser, on your device or with the browser maker\'s speech service (Google for Chrome, Microsoft for Edge, Apple for Safari). This site never receives the audio, only the text you choose to send.', 'flareo' ) );
		}
		$parts[] = $p( esc_html__( 'If you send a message to our team from the chat, we store your name and email address with the chat and email the conversation to our team, so they can reply to you by email. If you gave us your email address, you can ask us to export or erase your chats. Chats without an email address can\'t be linked to you; they are deleted after the period above.', 'flareo' ) );
		if ( \P21\Flareo\Features::enabled( 'mcp' ) ) {
			// 1.1 (ARCH, #94): with the MCP Server on too, the site's team can read chats through their AI app.
			$parts[] = $p( esc_html__( 'Our team may use an AI app (such as Claude or ChatGPT) to review chats. When they open a chat that way, your messages in it are sent to that AI app\'s provider so the app can read them. Lists of chats hide email addresses, and each time a full chat is opened this way, it is recorded on this site.', 'flareo' ) );
			// D31 (SMM 07, string 9): the change log keeps account details a user ability changed.
			$log_days = (int) \P21\Flareo\Mcp\Mcp_Options::get( 'retention_days' );
			$parts[]  = $p(
				sprintf(
					/* translators: %d: number of days the change log is kept (30, 90 or 365). */
					esc_html__( 'If our team uses an AI app to create or change your user account on this site, a copy of your account details, including your email address, is kept in a change log so the change can be undone. It is deleted after %d days, and it is included when you ask us to export or erase your personal data.', 'flareo' ),
					$log_days
				)
			);
		}
		$parts[] = $p( esc_html__( 'While you chat, your browser keeps the conversation in this tab\'s session storage so it stays visible as you move between pages; it is removed when you close the tab. Your browser also keeps a random key for the chat for 24 hours so you can continue it. The key contains nothing about you.', 'flareo' ) );
		$text    = implode( '', $parts );
		wp_add_privacy_policy_content( __( 'Flareo AI', 'flareo' ), wp_kses_post( $text ) );
	}
}
