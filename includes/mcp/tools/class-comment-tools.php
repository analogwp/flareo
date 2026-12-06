<?php
/**
 * Comment abilities: list, reply, moderate (approve, hold, spam, trash), delete (permanent).
 * Commenters' email and IP addresses are never returned.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Comments.
 */
final class Comment_Tools extends Group {

	/** Moderation states an app may set, and what wp_get_comment_status() calls them. */
	private const STATES = array(
		'approve' => 'approved',
		'hold'    => 'unapproved',
		'spam'    => 'spam',
		'trash'   => 'trash',
	);

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		return array(
			'flareo/comments-list'    => Tools::def(
				'view',
				__( 'List comments', 'flareo' ),
				'List comments, newest first: id, post, author name, date, status, content. Filter by post, status (approve, hold, spam, trash, all) and search. Email and IP addresses are never shown.',
				array(
					'post'   => self::id( 'Only this post\'s comments.' ),
					'status' => array(
						'type'    => 'string',
						'enum'    => array( 'approve', 'hold', 'spam', 'trash', 'all' ),
						'default' => 'all',
					),
					'search' => self::text( 'Words in the comment.' ),
				) + self::paging(),
				array(),
				array( self::class, 'items' )
			),
			'flareo/comment-reply'    => Tools::def(
				'edit',
				__( 'Reply to a comment', 'flareo' ),
				'Reply to a comment as the connected user (approved at once if they may moderate). Undo moves the reply to the trash.',
				array(
					'id'      => self::id( 'The comment to reply to.' ),
					'content' => self::text( 'The reply.', 10000 ),
				),
				array( 'id', 'content' ),
				array( self::class, 'reply' ),
				self::undoer( 'undo' )
			),
			'flareo/comment-moderate' => Tools::def(
				'edit',
				__( 'Moderate a comment', 'flareo' ),
				'Approve, hold, mark as spam or trash a comment. Can be undone, but a spam report already sent to an anti-spam service (such as Akismet) stays sent.',
				array(
					'id'     => self::id(),
					'status' => array(
						'type' => 'string',
						'enum' => array_keys( self::STATES ),
					),
				),
				array( 'id', 'status' ),
				array( self::class, 'moderate' ),
				self::undoer( 'undo' )
			),
			'flareo/comment-delete'   => Tools::def(
				'permanent',
				__( 'Delete a comment', 'flareo' ),
				'Delete a comment permanently (not to the trash). Waits for an administrator\'s approval.',
				array( 'id' => self::id() ),
				array( 'id' ),
				array( self::class, 'delete' )
			),
		);
	}

	/**
	 * A comment the user may act on.
	 *
	 * @param int $id ID.
	 * @return \WP_Comment|\WP_Error
	 */
	private static function comment( int $id ) {
		$comment = get_comment( $id );
		if ( ! $comment instanceof \WP_Comment ) {
			return self::not_found( __( 'comment', 'flareo' ) );
		}
		if ( ! current_user_can( 'edit_comment', $comment->comment_ID ) ) {
			return self::forbidden( __( 'moderate this comment', 'flareo' ) );
		}
		return $comment;
	}

	/**
	 * A comment, as the app reads it. No email, no IP, no user agent.
	 *
	 * @param \WP_Comment $c Comment.
	 * @return array<string, mixed>
	 */
	private static function item( \WP_Comment $c ): array {
		return array(
			'id'      => (int) $c->comment_ID,
			'post'    => (int) $c->comment_post_ID,
			'parent'  => (int) $c->comment_parent,
			'author'  => $c->comment_author,
			'date'    => mysql_to_rfc3339( $c->comment_date_gmt ),
			'status'  => (string) wp_get_comment_status( $c ),
			'content' => $c->comment_content,
		);
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input = array() ) {
		$input  = (array) $input;
		$status = (string) ( $input['status'] ?? 'all' );
		$post   = (int) ( $input['post'] ?? 0 );
		// Others' unapproved, spam and trashed comments need moderate_comments; a post's author sees its own.
		if ( ! current_user_can( 'moderate_comments' ) && ! ( $post && current_user_can( 'edit_post', $post ) ) ) {
			return self::forbidden( __( 'moderate comments', 'flareo' ) );
		}
		list( $page, $per ) = self::page( $input );
		$args               = array(
			'status'  => $status,
			'post_id' => $post,
			'search'  => (string) ( $input['search'] ?? '' ),
			'type'    => 'comment',
		);
		$total              = (int) get_comments( $args + array( 'count' => true ) );
		$comments           = get_comments(
			$args + array(
				'number'  => $per,
				'offset'  => ( $page - 1 ) * $per,
				'orderby' => 'comment_date_gmt',
				'order'   => 'DESC',
			)
		);
		return self::listing( array_map( array( self::class, 'item' ), is_array( $comments ) ? $comments : array() ), $total, $page, $per );
	}

	/**
	 * Reply.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reply( $input ) {
		$input  = (array) $input;
		$parent = get_comment( (int) $input['id'] );
		if ( ! $parent instanceof \WP_Comment ) {
			return self::not_found( __( 'comment', 'flareo' ) );
		}
		$post = (int) $parent->comment_post_ID;
		if ( ! current_user_can( 'moderate_comments' ) && ! current_user_can( 'edit_post', $post ) ) {
			return self::forbidden( __( 'reply to comments on this post', 'flareo' ) );
		}
		$user = wp_get_current_user();
		$id   = wp_insert_comment(
			wp_slash(
				array(
					'comment_post_ID'      => $post,
					'comment_parent'       => (int) $parent->comment_ID,
					'comment_content'      => wp_kses_post( (string) $input['content'] ),
					'user_id'              => $user->ID,
					'comment_author'       => $user->display_name,
					'comment_author_email' => $user->user_email,
					'comment_author_url'   => $user->user_url,
					'comment_approved'     => current_user_can( 'moderate_comments' ) ? 1 : 0,
					'comment_type'         => 'comment',
				)
			)
		);
		if ( ! $id ) {
			return new \WP_Error( 'failed', __( 'The reply could not be saved.', 'flareo' ) );
		}
		$reply = get_comment( $id );
		Tools::log(
			array(
				'ability'     => 'flareo/comment-reply',
				'object_type' => 'comment',
				'object_id'   => (int) $id,
				/* translators: %s: a commenter's name. */
				'summary'     => sprintf( __( 'Reply to %s', 'flareo' ), $parent->comment_author ),
				'after'       => array( 'status' => (string) wp_get_comment_status( $reply ) ),
			)
		);
		return self::item( $reply );
	}

	/**
	 * Moderate.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function moderate( $input ) {
		$input   = (array) $input;
		$comment = self::comment( (int) $input['id'] );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		$to     = (string) $input['status'];
		$before = (string) wp_get_comment_status( $comment );
		$done   = 'trash' === $to ? wp_trash_comment( $comment ) : ( 'spam' === $to ? wp_spam_comment( $comment ) : wp_set_comment_status( $comment, $to, true ) );
		if ( ! $done || is_wp_error( $done ) ) {
			return is_wp_error( $done ) ? $done : new \WP_Error( 'failed', __( 'The comment could not be changed.', 'flareo' ) );
		}
		$comment = get_comment( $comment->comment_ID );
		Tools::log(
			array(
				'ability'     => 'flareo/comment-moderate',
				'object_type' => 'comment',
				'object_id'   => (int) $comment->comment_ID,
				/* translators: 1: a commenter's name, 2: approve, hold, spam or trash. */
				'summary'     => sprintf( __( 'Comment by %1$s: %2$s', 'flareo' ), $comment->comment_author, $to ),
				'before'      => array( 'status' => $before ),
				'after'       => array( 'status' => (string) wp_get_comment_status( $comment ) ),
			)
		);
		return self::item( $comment );
	}

	/**
	 * Delete permanently (held for approval).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input ) {
		$input   = (array) $input;
		$comment = self::comment( (int) $input['id'] );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}
		/* translators: %s: a commenter's name. */
		$summary = sprintf( __( 'Delete the comment by %s permanently', 'flareo' ), $comment->comment_author );
		$before  = self::item( $comment );
		$held    = Tools::hold(
			array(
				'ability'     => 'flareo/comment-delete',
				'object_type' => 'comment',
				'object_id'   => (int) $comment->comment_ID,
				'summary'     => $summary,
				'args'        => $input,
				'before'      => $before,
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		if ( ! wp_delete_comment( $comment, true ) ) {
			return new \WP_Error( 'failed', __( 'The comment could not be deleted.', 'flareo' ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/comment-delete',
				'object_type' => 'comment',
				'object_id'   => (int) $comment->comment_ID,
				'summary'     => $summary,
				'before'      => $before,
			)
		);
		return array(
			'deleted' => true,
			'id'      => (int) $comment->comment_ID,
		);
	}

	/**
	 * Undo a reply (trash it) or a moderation (the earlier status back).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$comment = get_comment( (int) $row['object_id'] );
		if ( ! $comment instanceof \WP_Comment ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the comment was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_comment', $comment->comment_ID ) ) {
			return self::forbidden( __( 'moderate this comment', 'flareo' ) );
		}
		$ok = self::unchanged( array( 'status' => (string) wp_get_comment_status( $comment ) ), (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( 'flareo/comment-reply' === $row['ability'] ) {
			return wp_trash_comment( $comment ) ? true : new \WP_Error( 'failed', __( 'Couldn\'t undo: WordPress refused the change.', 'flareo' ), array( 'status' => 500 ) );
		}
		$was  = (string) ( (array) $row['before_data'] )['status'];
		$now  = (string) wp_get_comment_status( $comment );
		$done = true;
		if ( 'trash' === $now ) {
			$done = wp_untrash_comment( $comment );
		} elseif ( 'spam' === $now ) {
			$done = wp_unspam_comment( $comment );
		}
		$comment = get_comment( $comment->comment_ID );
		if ( (string) wp_get_comment_status( $comment ) !== $was ) {
			$map  = array_flip( self::STATES );
			$done = 'trash' === $was ? wp_trash_comment( $comment ) : ( 'spam' === $was ? wp_spam_comment( $comment ) : wp_set_comment_status( $comment, $map[ $was ] ?? 'hold', true ) );
		}
		return false === $done || is_wp_error( $done ) ? new \WP_Error( 'failed', __( 'Couldn\'t undo: WordPress refused the change.', 'flareo' ), array( 'status' => 500 ) ) : true;
	}
}
