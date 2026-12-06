<?php
/**
 * Approvals for permanent changes (PLAN-MCP D3, design §3): the call is held, an administrator approves or
 * declines it in wp-admin, and an approved one runs then, as the user and app that asked.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Admin\Admin_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Pending rows live in the change log (Changes::PENDING). No bulk approve, on purpose.
 */
final class Approvals {

	/**
	 * Hold a permanent change and tell the app it waits.
	 *
	 * @param array<string, mixed> $row The change row (ability, object, summary, args, before).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function hold( array $row ) {
		// What is stored is what runs once approved: input the log would mask or cut can't be held.
		$args = $row['args'] ?? null;
		if ( null !== $args && ( Mask::value( $args ) !== $args || strlen( (string) wp_json_encode( $args ) ) > Changes::BODY_MAX ) ) {
			return new \WP_Error( 'cannot_hold', __( 'This request can\'t wait for approval: its input has a field that looks like a secret (a key, token or password) or is too large to keep. Ask the user to do it in wp-admin.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( strlen( (string) ( $row['ability'] ?? '' ) ) > 100 ) {
			return new \WP_Error( 'cannot_hold', __( 'This ability\'s name is too long to keep in the change log.', 'flareo' ), array( 'status' => 400 ) );
		}
		$id = Changes::add( array( 'status' => Changes::PENDING ) + $row );
		if ( 0 === $id ) {
			return new \WP_Error( 'failed', __( 'The request could not be saved for approval.', 'flareo' ) );
		}
		return array(
			'status'       => 'waiting_for_approval',
			'approval_id'  => $id,
			'approval_url' => self::url( $id ),
			'expires_in'   => Changes::PENDING_TTL,
			'message'      => __( 'Nothing has changed yet. This permanent change waits for an administrator of this site to approve it in wp-admin (link above). It runs as soon as they approve; if nobody answers within 1 hour, it is declined. Tell the user.', 'flareo' ),
		);
	}

	/**
	 * Where a request is answered.
	 *
	 * @param int $id Row ID.
	 */
	public static function url( int $id ): string {
		return Admin_Page::url( Admin_Page::SLUG, 'approvals' ) . '#request-' . $id;
	}

	/**
	 * Pending requests, newest first (expired ones are moved out first).
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function pending(): array {
		Changes::expire();
		return Changes::query(
			array(
				'status'   => Changes::PENDING,
				'per_page' => 100,
			)
		)['items'];
	}

	/**
	 * Approve: run it as the user and app that asked. The checks run again now (the object may have changed).
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|\WP_Error The change row after.
	 */
	public static function approve( int $id ) {
		Changes::expire();
		$row = Changes::get( $id );
		if ( null === $row || Changes::PENDING !== $row['status'] ) {
			return new \WP_Error( 'not_pending', __( 'This request was already answered or has expired.', 'flareo' ), array( 'status' => 409 ) );
		}
		// Claim it first: only the one request that moves it out of pending runs it.
		if ( ! Changes::transition( $id, Changes::PENDING, Changes::RUNNING ) ) {
			return new \WP_Error( 'not_pending', __( 'This request was already answered or has expired.', 'flareo' ), array( 'status' => 409 ) );
		}
		$admin = get_current_user_id();
		$asker = (int) $row['user_id'];
		if ( ! user_can( $asker, Caps::CONNECT ) ) {
			Changes::transition( $id, Changes::RUNNING, Changes::FAILED, array( 'note' => __( 'The user who asked can no longer connect apps.', 'flareo' ) ) );
			return self::answered( $id, $admin );
		}
		// An app connected over OAuth must still be connected (revoked since: nothing runs).
		$client = (string) $row['client_id'];
		if ( 1 === preg_match( '/^[a-f0-9]{16}$/', $client ) && ! OAuth::connected( $asker, $client ) ) {
			Changes::transition( $id, Changes::RUNNING, Changes::DECLINED, array( 'note' => __( 'The app was disconnected.', 'flareo' ) ) );
			return self::answered( $id, $admin );
		}
		wp_set_current_user( $asker );
		try {
			$result = Context::run_as(
				array(
					'id'   => (string) $row['client_id'],
					'name' => (string) $row['client_name'],
				),
				static fn() => Tools::run_approved( $id, (string) $row['ability'], (array) $row['args'] )
			);
		} finally {
			wp_set_current_user( $admin );
		}
		if ( is_wp_error( $result ) ) {
			Changes::transition( $id, Changes::RUNNING, Changes::FAILED, array( 'note' => $result->get_error_message() ) );
		}
		Changes::transition( $id, Changes::RUNNING, Changes::APPLIED ); // It ran without a change to log (already so).
		return self::answered( $id, $admin );
	}

	/**
	 * Decline: nothing runs.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function decline( int $id ) {
		if ( ! Changes::transition( $id, Changes::PENDING, Changes::DECLINED, array( 'note' => __( 'Declined by an administrator.', 'flareo' ) ) ) ) {
			return new \WP_Error( 'not_pending', __( 'This request was already answered or has expired.', 'flareo' ), array( 'status' => 409 ) );
		}
		return self::answered( $id, get_current_user_id() );
	}

	/**
	 * The answered row, with who answered it.
	 *
	 * @param int $id    Row ID.
	 * @param int $admin Who answered.
	 * @return array<string, mixed>
	 */
	private static function answered( int $id, int $admin ): array {
		Changes::set_decider( $id, $admin );
		return (array) Changes::get( $id );
	}
}
