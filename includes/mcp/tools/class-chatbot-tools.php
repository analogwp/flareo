<?php
/**
 * The AI Chatbot's abilities (PR 5): knowledge entries, the index and its rebuild, the bot's texts and
 * instructions, and conversations. They exist only while both modules run: this group is MCP code (no
 * MCP, no abilities) and is available only when the chatbot module loaded.
 *
 * Every one needs manage_options, as the chatbot's own admin screens do (transcripts hold visitors'
 * names and emails).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Conversations\Repository;
use P21\Flareo\Features;
use P21\Flareo\Knowledge\Index;
use P21\Flareo\Knowledge\Knowledge_Base;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Rest\Admin_Controller;
use P21\Flareo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Chatbot.
 */
final class Chatbot_Tools extends Group {

	/** The bot settings an app may read and change: what the bot says and how it answers. */
	public const SETTINGS = array( 'bot_name', 'greeting', 'intro', 'bot_intro', 'instructions', 'teaser_enabled', 'teaser_text', 'human_reply_text', 'bot_card_title', 'bot_card_text', 'human_card_title', 'continue_card_title', 'continue_human_title' );

	/** The fields of an entry that undo puts back. */
	private const ENTRY = array( 'title', 'content', 'status' );

	/**
	 * Only while the chatbot module runs.
	 */
	public static function available(): bool {
		return Features::loaded( 'chatbot' ) && class_exists( Knowledge_Base::class );
	}

	/**
	 * The chatbot's admin right, checked again in every callback and undo: an approved request runs later, and
	 * undo is open to the change's own user, so discovery's check alone isn't enough.
	 */
	private static function guard(): ?\WP_Error {
		return current_user_can( 'manage_options' ) ? null : self::forbidden( __( 'manage the chatbot', 'flareo' ) );
	}

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$entry_fields = array(
			'title'   => self::text( 'Title (what the entry is about).', 200 ),
			'content' => self::text( 'The text the chatbot answers from (Markdown).' ),
			'active'  => array(
				'type'        => 'boolean',
				'description' => 'true: the chatbot answers from it; false: a draft.',
			),
		);
		$settings     = array();
		foreach ( self::SETTINGS as $key ) {
			if ( 'teaser_enabled' === $key ) {
				$settings[ $key ] = array(
					'type'        => 'boolean',
					'description' => 'Show the teaser bubble next to the launcher.',
				);
				continue;
			}
			$max              = 'instructions' === $key ? Settings::INSTRUCTIONS_MAX : ( 'bot_name' === $key ? 30 : (int) ( Settings::TEXTS[ $key ] ?? 300 ) );
			$settings[ $key ] = self::text( 'instructions' === $key ? 'The site\'s own answering rules, on top of Flareo\'s fixed ones; "" for the default. Saving them refreshes the index in the background (unchanged parts aren\'t embedded again).' : 'A text the chatbot shows; "" for the default.', $max );
		}
		$defs = array(
			'flareo/knowledge-list'         => Tools::def(
				'view',
				__( 'List knowledge entries', 'flareo' ),
				'The chatbot\'s knowledge entries (texts it answers from besides the site\'s pages), newest change first: id, title, status (active or draft), words. Filters: status (all, active, draft), search. With counts.',
				array(
					'status' => array(
						'type' => 'string',
						'enum' => array( 'all', 'active', 'draft' ),
					),
					'search' => self::text( 'Words in the title or text.', 200 ),
				) + self::paging(),
				array(),
				array( self::class, 'knowledge_list' )
			),
			'flareo/knowledge-get'          => Tools::def(
				'view',
				__( 'Get a knowledge entry', 'flareo' ),
				'One knowledge entry with its text.',
				array( 'id' => self::id( 'Entry ID.' ) ),
				array( 'id' ),
				array( self::class, 'knowledge_get' )
			),
			'flareo/knowledge-create'       => Tools::def(
				'edit',
				__( 'Add a knowledge entry', 'flareo' ),
				'Add a knowledge entry: title, content (Markdown, up to 1 MB), active (default false: a draft the chatbot doesn\'t use yet). Can be undone, except for entries over 256 KB.',
				$entry_fields,
				array( 'title', 'content' ),
				array( self::class, 'knowledge_create' ),
				self::undoer( 'knowledge_create_undo' ),
				static fn( $input ): bool => empty( ( (array) $input )['active'] )
			),
			'flareo/knowledge-update'       => Tools::def(
				'edit',
				__( 'Change a knowledge entry', 'flareo' ),
				'Change a knowledge entry\'s title, content or active state. Fields left out stay. Can be undone, except for entries over 256 KB.',
				array( 'id' => self::id( 'Entry ID.' ) ) + $entry_fields,
				array( 'id' ),
				array( self::class, 'knowledge_update' ),
				self::undoer( 'knowledge_update_undo' ),
				array( self::class, 'draft_entry' )
			),
			'flareo/knowledge-delete'       => Tools::def(
				'permanent',
				__( 'Delete a knowledge entry', 'flareo' ),
				'Delete a knowledge entry for good. Waits for an administrator\'s approval on the site.',
				array( 'id' => self::id( 'Entry ID.' ) ),
				array( 'id' ),
				array( self::class, 'knowledge_delete' )
			),
			'flareo/knowledge-index-status' => Tools::def(
				'view',
				__( 'Get the chatbot index status', 'flareo' ),
				'The chatbot\'s search index: how it answers (mode), what is indexed, whether a rebuild is running or pending.',
				array(),
				array(),
				array( self::class, 'index_status' )
			),
			'flareo/knowledge-reindex'      => Tools::def(
				'permanent',
				__( 'Rebuild the chatbot index', 'flareo' ),
				'Rebuild the chatbot\'s index of the site\'s pages and knowledge in the background (it may call the embeddings provider, which can cost money). Waits for an administrator\'s approval on the site. Changed posts are reindexed on their own; this is for after big changes.',
				array(),
				array(),
				array( self::class, 'reindex' )
			),
			'flareo/bot-settings-get'       => Tools::def(
				'view',
				__( 'Get the chatbot\'s texts', 'flareo' ),
				'What the chatbot says and how it answers: ' . implode( ', ', self::SETTINGS ) . '. An empty text uses the default (listed under defaults). instructions are the site\'s own answering rules on top of Flareo\'s fixed ones.',
				array(),
				array(),
				array( self::class, 'settings_get' )
			),
			'flareo/bot-settings-update'    => Tools::def(
				'edit',
				__( 'Change the chatbot\'s texts', 'flareo' ),
				'Change one or more of: ' . implode( ', ', self::SETTINGS ) . '. "" puts a text back to its default. Live on the site at once; can be undone. Keys, providers, mail and security settings aren\'t changed here.',
				$settings,
				array(),
				array( self::class, 'settings_update' ),
				self::undoer( 'settings_undo' )
			),
			'flareo/conversations-list'     => Tools::def(
				'view',
				__( 'List chatbot conversations', 'flareo' ),
				'Visitors\' conversations with the chatbot, latest activity first, with the message count; emails are masked and no message text is included (use flareo/conversation-get for one). Filters: status (open, waiting, active, emailed, closed), search (email, name, page, or message text). Holds visitors\' personal data: use it only for the site\'s support.',
				array(
					'status' => array(
						'type' => 'string',
						'enum' => array( '', 'open', 'waiting', 'active', 'emailed', 'closed' ),
					),
					'search' => self::text( 'Words to find.', 200 ),
				) + self::paging(),
				array(),
				array( self::class, 'conversations_list' )
			),
			'flareo/conversation-get'       => Tools::def(
				'view',
				__( 'Get a chatbot conversation', 'flareo' ),
				'One conversation (by its uuid from flareo/conversations-list) and its messages, oldest first, paged. Each read is recorded in the site\'s change log (visitors\' personal data).',
				array( 'uuid' => self::text( 'Conversation uuid.', 36 ) ) + self::paging(),
				array( 'uuid' ),
				array( self::class, 'conversation_get' )
			),
		);
		return array_map( static fn( array $def ): array => self::needs( 'manage_options', $def ), $defs );
	}

	/* ----------------------------------------------------------------- knowledge */

	/**
	 * Drafts only: an entry that is a draft and stays one.
	 *
	 * @param mixed $input Input.
	 */
	public static function draft_entry( $input ): bool {
		$input = (array) $input;
		$post  = Knowledge_Base::find( (int) ( $input['id'] ?? 0 ) );
		return null !== $post && 'draft' === $post->post_status && empty( $input['active'] );
	}

	/**
	 * An entry, or the error.
	 *
	 * @param int $id Entry ID.
	 * @return \WP_Post|\WP_Error
	 */
	private static function entry( int $id ) {
		$post = Knowledge_Base::find( $id );
		return null === $post ? self::not_found( __( 'knowledge entry', 'flareo' ) ) : $post;
	}

	/**
	 * The fields undo compares and puts back.
	 *
	 * @param int $id Entry ID.
	 * @return array<string, string>|null
	 */
	private static function entry_state( int $id ): ?array {
		$post = Knowledge_Base::find( $id );
		return null === $post ? null : array_intersect_key( Knowledge_Base::to_array( $post ), array_flip( self::ENTRY ) );
	}

	/**
	 * List entries.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function knowledge_list( $input = array() ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input              = (array) $input;
		list( $page, $per ) = self::page( $input );
		$result             = Knowledge_Base::query( (string) ( $input['status'] ?? 'all' ), trim( (string) ( $input['search'] ?? '' ) ), $page, $per );
		return self::listing( $result['items'], $result['total'], $page, $per ) + Knowledge_Base::summary();
	}

	/**
	 * Get an entry.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function knowledge_get( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = self::entry( (int) ( ( (array) $input )['id'] ?? 0 ) );
		return is_wp_error( $post ) ? $post : Knowledge_Base::to_array( $post );
	}

	/**
	 * Create an entry.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function knowledge_create( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input = (array) $input;
		$id    = Knowledge_Base::create( (string) ( $input['title'] ?? '' ), (string) ( $input['content'] ?? '' ), ! empty( $input['active'] ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$after = self::entry_state( $id );
		Tools::log(
			array(
				'ability'     => 'flareo/knowledge-create',
				'object_type' => Knowledge_Base::POST_TYPE,
				'object_id'   => $id,
				/* translators: %s: an entry title. */
				'summary'     => sprintf( __( 'Add knowledge entry “%s”', 'flareo' ), (string) ( $after['title'] ?? '' ) ),
				'before'      => null,
				'after'       => $after,
			)
		);
		return Knowledge_Base::to_array( get_post( $id ) );
	}

	/**
	 * Undo a create: delete the entry, unless it changed since (then "undo anyway" makes it a draft).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function knowledge_create_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$id  = (int) $row['object_id'];
		$now = self::entry_state( $id );
		if ( null === $now ) {
			return true; // Already gone.
		}
		$changed = is_wp_error( self::unchanged( $now, (array) $row['after_data'], false ) );
		if ( $changed && ! $force ) {
			return self::unchanged( $now, (array) $row['after_data'], false );
		}
		if ( $changed ) {
			// Edited since it was added: undo anyway takes it out of the chatbot's answers (a draft), keeping the edits.
			$done = Knowledge_Base::set_active( $id, false );
			return is_wp_error( $done ) ? $done : true;
		}
		return Knowledge_Base::delete( $id );
	}

	/**
	 * Update an entry.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function knowledge_update( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input = (array) $input;
		$post  = self::entry( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = array_intersect_key( $input, array_flip( array( 'title', 'content', 'active' ) ) );
		if ( array() === $fields ) {
			return new \WP_Error( 'bad_value', __( 'Give at least one field to change.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( isset( $fields['active'] ) ) {
			$fields['active'] = (bool) $fields['active'];
		}
		$before = self::entry_state( $post->ID );
		$done   = Knowledge_Base::update( $post->ID, $fields );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$after = self::entry_state( $post->ID );
		Tools::log(
			array(
				'ability'     => 'flareo/knowledge-update',
				'object_type' => Knowledge_Base::POST_TYPE,
				'object_id'   => $post->ID,
				/* translators: 1: field names, 2: an entry title. */
				'summary'     => sprintf( __( 'Change %1$s of knowledge entry “%2$s”', 'flareo' ), implode( ', ', array_keys( $fields ) ), (string) ( $after['title'] ?? '' ) ),
				'before'      => $before,
				'after'       => $after,
			)
		);
		return Knowledge_Base::to_array( get_post( $post->ID ) );
	}

	/**
	 * Undo an update: the earlier title, text and state, unless it changed again.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function knowledge_update_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$id  = (int) $row['object_id'];
		$now = self::entry_state( $id );
		if ( null === $now ) {
			return self::not_found( __( 'knowledge entry', 'flareo' ) );
		}
		$ok = self::unchanged( $now, (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$before = (array) $row['before_data'];
		$done   = Knowledge_Base::update(
			$id,
			array(
				'title'   => (string) ( $before['title'] ?? '' ),
				'content' => (string) ( $before['content'] ?? '' ),
				'active'  => 'active' === ( $before['status'] ?? '' ),
			)
		);
		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Delete an entry (held for approval).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function knowledge_delete( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = self::entry( (int) ( ( (array) $input )['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		/* translators: %s: an entry title. */
		$summary = sprintf( __( 'Delete knowledge entry “%s”', 'flareo' ), $post->post_title );
		$held    = Tools::hold(
			array(
				'ability'     => 'flareo/knowledge-delete',
				'object_type' => Knowledge_Base::POST_TYPE,
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'args'        => array( 'id' => $post->ID ),
				// What the approver sees.
				'before'      => array_diff_key(
					Knowledge_Base::to_array( $post, false ),
					array(
						'source'      => 0,
						'imported_at' => 0,
					)
				),
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		$before = self::entry_state( $post->ID );
		$done   = Knowledge_Base::delete( $post->ID );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		Tools::log(
			array(
				'ability'     => 'flareo/knowledge-delete',
				'object_type' => Knowledge_Base::POST_TYPE,
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'before'      => $before,
				'after'       => null,
			)
		);
		return array(
			'id'      => $post->ID,
			'deleted' => true,
		);
	}

	/**
	 * The index status.
	 *
	 * @param array<string, mixed> $input Input (none).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function index_status( $input = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The ability callback signature.
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		return Index::status();
	}

	/**
	 * Queue a rebuild (held for approval). It runs in Action Scheduler, never in this request.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reindex( $input = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The ability callback signature.
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$summary = __( 'Rebuild the chatbot index', 'flareo' );
		$held    = Tools::hold(
			array(
				'ability'     => 'flareo/knowledge-reindex',
				'object_type' => 'index',
				'object_id'   => 0,
				'summary'     => $summary,
				'args'        => array(),
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		Index::queue_rebuild();
		Tools::log(
			array(
				'ability'     => 'flareo/knowledge-reindex',
				'object_type' => 'index',
				'object_id'   => 0,
				'summary'     => $summary,
				'before'      => null,
				'after'       => null,
			)
		);
		return array( 'queued' => true ) + Index::status();
	}

	/* ----------------------------------------------------------------- bot settings */

	/**
	 * The allowed settings as saved.
	 *
	 * @return array<string, mixed>
	 */
	private static function settings_now(): array {
		return array_intersect_key( Settings::all(), array_flip( self::SETTINGS ) );
	}

	/**
	 * Get the bot's texts.
	 *
	 * @param array<string, mixed> $input Input (none).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function settings_get( $input = array() ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The ability callback signature.
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		return array(
			'settings'             => self::settings_now(),
			'defaults'             => array_intersect_key( Settings::text_defaults(), array_flip( self::SETTINGS ) ),
			'instructions_default' => Settings::default_instructions(),
			'instructions_max'     => Settings::INSTRUCTIONS_MAX,
		);
	}

	/**
	 * Save some of the allowed settings; the index follows when the instructions changed (they are in
	 * its counted prefix, as the Settings screen's save does).
	 *
	 * @param array<string, mixed> $values Values.
	 * @return true|\WP_Error
	 */
	private static function save( array $values ) {
		$instructions = Settings::get( 'instructions' );
		$saved        = Settings::update( $values );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( Settings::get( 'instructions' ) !== $instructions ) {
			Index::queue_rebuild();
		}
		return true;
	}

	/**
	 * Change the bot's texts.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function settings_update( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$values = array_intersect_key( (array) $input, array_flip( self::SETTINGS ) );
		if ( array() === $values ) {
			return new \WP_Error( 'bad_value', __( 'Give at least one setting to change.', 'flareo' ), array( 'status' => 400 ) );
		}
		$before = self::settings_now();
		$saved  = self::save( $values );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$after = self::settings_now();
		if ( array_intersect_key( $before, $values ) === array_intersect_key( $after, $values ) ) {
			return array(
				'settings' => $after,
				'changed'  => false,
			);
		}
		Tools::log(
			array(
				'ability'     => 'flareo/bot-settings-update',
				'object_type' => 'settings',
				'object_id'   => 0,
				/* translators: %s: setting names. */
				'summary'     => sprintf( __( 'Change the chatbot\'s %s', 'flareo' ), implode( ', ', array_keys( $values ) ) ),
				'before'      => array_intersect_key( $before, $values ),
				'after'       => array_intersect_key( $after, $values ),
			)
		);
		return array( 'settings' => $after );
	}

	/**
	 * Undo: the earlier values back, unless they changed again.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function settings_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$after = (array) $row['after_data'];
		$ok    = self::unchanged( array_intersect_key( self::settings_now(), $after ), $after, $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return self::save( array_intersect_key( (array) $row['before_data'], array_flip( self::SETTINGS ) ) );
	}

	/* ----------------------------------------------------------------- conversations */

	/**
	 * List conversations.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function conversations_list( $input = array() ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input              = (array) $input;
		list( $page, $per ) = self::page( $input );
		$result             = ( new Repository() )->list(
			array(
				'page'     => $page,
				'per_page' => $per,
				'status'   => (string) ( $input['status'] ?? '' ),
				'search'   => trim( (string) ( $input['search'] ?? '' ) ),
			)
		);
		// ARCH: the list masks emails and carries no message text; one conversation (logged) shows them.
		$items = array_map(
			static function ( array $row ): array {
				$row = self::conversation( $row );
				unset( $row['first_question'] );
				$row['visitor_email'] = self::mask_email( (string) ( $row['visitor_email'] ?? '' ) );
				return $row;
			},
			$result['items']
		);
		return self::listing( $items, $result['total'], $page, $per );
	}

	/**
	 * An email shown as j***@example.com.
	 *
	 * @param string $email Email.
	 */
	public static function mask_email( string $email ): string {
		$at = strpos( $email, '@' );
		if ( '' === $email || false === $at ) {
			return '' === $email ? '' : '***';
		}
		return mb_substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}

	/**
	 * A conversation for the app: as the admin screen shows it, without the hand-off's idempotency key.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function conversation( array $row ): array {
		return array_diff_key( Repository::shape_conversation( $row ), array( 'handoff_key' => 0 ) );
	}

	/**
	 * Get a conversation and a page of its messages.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function conversation_get( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input              = (array) $input;
		list( $page, $per ) = self::page( $input );
		$repo               = new Repository();
		$conversation       = $repo->find_by_uuid( (string) ( $input['uuid'] ?? '' ) );
		if ( ! $conversation ) {
			return self::not_found( __( 'conversation', 'flareo' ) );
		}
		$messages = array_map( array( Admin_Controller::class, 'with_knowledge' ), $repo->messages_page( (int) $conversation['id'], $page, $per ) );
		// One row past this page (OFFSET page × per) tells whether a next page exists.
		$more = array() !== $repo->messages_page( (int) $conversation['id'], $page * $per + 1, 1 );
		// ARCH: every read of a transcript (visitors' personal data) is an access row in the change log: which
		// app, which user, when. Nothing to undo.
		Tools::log(
			array(
				'ability'     => 'flareo/conversation-get',
				'object_type' => 'conversation',
				'object_id'   => (int) $conversation['id'],
				/* translators: 1: a conversation's short id, 2: a page number. */
				'summary'     => sprintf( __( 'Read conversation %1$s (page %2$d)', 'flareo' ), substr( (string) $conversation['uuid'], 0, 8 ), $page ),
				'before'      => null,
				'after'       => null,
			)
		);
		return array(
			'conversation' => self::conversation( $conversation ),
			'messages'     => $messages,
			'page'         => $page,
			'next_page'    => $more ? $page + 1 : null,
		);
	}
}
