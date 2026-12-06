<?php
/**
 * The change log and the approvals queue (PLAN-MCP D3, design §3–4): one table, one row per write.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Rows: applied (a write that ran), pending (a permanent change waiting for an admin), declined, expired,
 * failed (approved but it couldn't run), undone. Bodies are masked before they are stored.
 */
final class Changes {

	public const APPLIED  = 'applied';
	public const PENDING  = 'pending';
	public const DECLINED = 'declined';
	public const EXPIRED  = 'expired';
	public const FAILED   = 'failed';
	public const UNDONE   = 'undone';
	public const RUNNING  = 'running'; // An approved request while it runs (claimed, so a second click can't run it too).

	public const STATUSES = array( self::APPLIED, self::PENDING, self::DECLINED, self::EXPIRED, self::FAILED, self::UNDONE, self::RUNNING );

	/** A pending request is declined after this long (design §3, 1 h). */
	public const PENDING_TTL = HOUR_IN_SECONDS;

	/** Bodies larger than this are stored as a marker; undo then uses WordPress revisions (PLAN-MCP §8). */
	public const BODY_MAX = 262144;

	/** The daily cron: expire, prune. */
	public const CRON = 'p21_flareo_mcp_changes_daily';

	/**
	 * Add a row.
	 *
	 * @param array<string, mixed> $row ability, summary, object_type, object_id, before, after, args, status, note.
	 * @return int The row ID (0 on failure).
	 */
	public static function add( array $row ): int {
		global $wpdb;
		$client = Context::client();
		$now    = current_time( 'mysql', true );
		$ok     = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
			Schema::changes(),
			array(
				'user_id'     => get_current_user_id(),
				'client_id'   => $client['id'],
				'client_name' => mb_substr( $client['name'], 0, 100 ),
				'ability'     => (string) ( $row['ability'] ?? '' ),
				'object_type' => (string) ( $row['object_type'] ?? '' ),
				'object_id'   => (int) ( $row['object_id'] ?? 0 ),
				'summary'     => mb_substr( (string) ( $row['summary'] ?? '' ), 0, 255 ),
				'args'        => self::body( $row['args'] ?? null ),
				'before_data' => self::body( $row['before'] ?? null ),
				'after_data'  => self::body( $row['after'] ?? null ),
				'status'      => (string) ( $row['status'] ?? self::APPLIED ),
				'note'        => mb_substr( (string) ( $row['note'] ?? '' ), 0, 255 ),
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Masked JSON, or a marker when too large.
	 *
	 * @param mixed $data Data.
	 */
	private static function body( $data ): ?string {
		if ( null === $data ) {
			return null;
		}
		$data  = Mask::value( $data );
		$flags = self::flags();
		$json  = (string) wp_json_encode( $data, $flags );
		if ( strlen( $json ) <= self::BODY_MAX ) {
			return $json;
		}
		// Too large to keep: a marker, with the small fields undo's conflict check needs.
		$marker = array( '_too_large' => strlen( $json ) );
		if ( is_array( $data ) ) {
			$marker += array_intersect_key( $data, array_flip( array( 'modified_gmt', 'status', 'title' ) ) );
		}
		return (string) wp_json_encode( $marker, $flags );
	}

	/**
	 * JSON flags for stored bodies: unescaped unicode only where the table stores 4-byte characters (utf8mb4);
	 * an older utf8 (3-byte) table would refuse an emoji, so there it stays escaped.
	 */
	private static function flags(): int {
		static $flags = null;
		if ( null === $flags ) {
			global $wpdb;
			$charset = $wpdb->get_col_charset( Schema::changes(), 'args' );
			$flags   = JSON_UNESCAPED_SLASHES | ( 'utf8mb4' === $charset ? JSON_UNESCAPED_UNICODE : 0 );
		}
		return $flags;
	}

	/**
	 * One row, decoded.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$table = Schema::changes();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * A stored row for the API.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function decode( array $row ): array {
		foreach ( array( 'args', 'before_data', 'after_data' ) as $field ) {
			$row[ $field ] = null === $row[ $field ] ? null : json_decode( (string) $row[ $field ], true );
		}
		foreach ( array( 'id', 'user_id', 'object_id', 'decided_by' ) as $field ) {
			$row[ $field ] = (int) $row[ $field ];
		}
		// For the admin screen: who, and what (a deleted post keeps the title it had).
		$user                = $row['user_id'] ? get_userdata( $row['user_id'] ) : false;
		$row['user']         = $user ? (string) $user->display_name : '';
		$post                = 'post' === $row['object_type'] && $row['object_id'] ? get_post( $row['object_id'] ) : null;
		$before              = is_array( $row['before_data'] ) ? $row['before_data'] : array();
		$after               = is_array( $row['after_data'] ) ? $row['after_data'] : array();
		$row['object_title'] = $post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES ) : (string) ( $after['title'] ?? $before['title'] ?? '' );
		$row['object_url']   = $post && current_user_can( 'edit_post', $post->ID ) ? (string) get_edit_post_link( $post->ID, 'raw' ) : '';
		return $row;
	}

	/**
	 * Move a row to a new status, only from the expected one (no double approval).
	 *
	 * @param int                  $id    Row ID.
	 * @param string               $from  Expected status.
	 * @param string               $to    New status.
	 * @param array<string, mixed> $extra note, before, after, object_id.
	 */
	public static function transition( int $id, string $from, string $to, array $extra = array() ): bool {
		global $wpdb;
		$set = array(
			'status'     => $to,
			'updated_at' => current_time( 'mysql', true ),
			'decided_by' => get_current_user_id(),
		);
		if ( isset( $extra['note'] ) ) {
			$set['note'] = mb_substr( (string) $extra['note'], 0, 255 );
		}
		if ( array_key_exists( 'before', $extra ) ) {
			$set['before_data'] = self::body( $extra['before'] );
		}
		if ( array_key_exists( 'after', $extra ) ) {
			$set['after_data'] = self::body( $extra['after'] );
		}
		if ( isset( $extra['object_id'] ) ) {
			$set['object_id'] = (int) $extra['object_id'];
		}
		return 1 === (int) $wpdb->update(
			Schema::changes(),
			$set,
			array(
				'id'     => $id,
				'status' => $from,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table; the status in WHERE makes it a compare-and-set.
	}

	/**
	 * Record who answered a request (an approved one runs as the asker, so transition() saw them).
	 *
	 * @param int $id      Row ID.
	 * @param int $user_id The administrator.
	 */
	public static function set_decider( int $id, int $user_id ): void {
		global $wpdb;
		$wpdb->update( Schema::changes(), array( 'decided_by' => $user_id ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
	}

	/**
	 * A page of rows, newest first.
	 *
	 * @param array<string, mixed> $filter status, client, user, from, to (Y-m-d, site time), search, page, per_page.
	 * @return array{items: list<array<string, mixed>>, total: int, counts: array<string, int>}
	 */
	public static function query( array $filter ): array {
		global $wpdb;
		$table = Schema::changes();
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $filter['status'] ) && in_array( $filter['status'], self::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$args[]  = $filter['status'];
		}
		if ( ! empty( $filter['client'] ) ) {
			$where[] = 'client_id = %s';
			$args[]  = (string) $filter['client'];
		}
		if ( ! empty( $filter['user'] ) ) {
			$where[] = 'user_id = %d';
			$args[]  = (int) $filter['user'];
		}
		foreach ( array(
			'from' => '>=',
			'to'   => '<',
		) as $key => $op ) {
			if ( ! empty( $filter[ $key ] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filter[ $key ] ) ) {
				$local   = (string) $filter[ $key ] . ( 'to' === $key ? ' 23:59:59' : ' 00:00:00' );
				$where[] = "created_at {$op} %s";
				$args[]  = get_gmt_from_date( $local );
			}
		}
		if ( ! empty( $filter['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $filter['search'] ) . '%';
			$where[] = '(summary LIKE %s OR ability LIKE %s)';
			array_push( $args, $like, $like );
		}
		$per   = max( 1, min( 100, (int) ( $filter['per_page'] ?? 20 ) ) );
		$page  = max( 1, (int) ( $filter['page'] ?? 1 ) );
		$sql   = implode( ' AND ', $where );
		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$sql}", $args ) : "SELECT COUNT(*) FROM {$table} WHERE {$sql}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Built from fixed parts and placeholders.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Built from fixed parts and placeholders.
		$rows  = (array) $rows;
		_prime_post_caches( array_filter( array_map( 'intval', array_column( $rows, 'object_id' ) ) ), false, false );
		cache_users( array_filter( array_map( 'intval', array_column( $rows, 'user_id' ) ) ) );
		return array(
			'items'  => array_map( array( self::class, 'decode' ), $rows ),
			'total'  => $total,
			'counts' => self::counts( isset( $filter['user'] ) ? (int) $filter['user'] : 0 ),
		);
	}

	/**
	 * Rows per status (the views' counts).
	 *
	 * @param int $user_id Only this user's rows; 0 for all.
	 * @return array<string, int>
	 */
	public static function counts( int $user_id = 0 ): array {
		global $wpdb;
		$table = Schema::changes();
		$rows  = $user_id
			? $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) n FROM {$table} WHERE user_id = %d GROUP BY status", $user_id ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
			: $wpdb->get_results( "SELECT status, COUNT(*) n FROM {$table} GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$out   = array_fill_keys( self::STATUSES, 0 );
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Decline every pending request (MCP Server turned off, D11), each logged with the reason.
	 *
	 * @param string $note Why.
	 * @return int How many.
	 */
	public static function decline_pending( string $note ): int {
		global $wpdb;
		$table = Schema::changes();
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, note = %s, updated_at = %s WHERE status = %s", self::DECLINED, $note, current_time( 'mysql', true ), self::PENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/**
	 * Decline one app's pending requests (it was disconnected), each logged with the reason.
	 *
	 * @param string $client_id The app (grant) ID.
	 * @param string $note      Why.
	 * @return int How many.
	 */
	public static function decline_for_client( string $client_id, string $note ): int {
		global $wpdb;
		$table = Schema::changes();
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, note = %s, updated_at = %s WHERE status = %s AND client_id = %s", self::DECLINED, $note, current_time( 'mysql', true ), self::PENDING, $client_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/**
	 * Pending requests past PENDING_TTL become expired (nothing ran).
	 */
	public static function expire(): int {
		global $wpdb;
		$table = Schema::changes();
		// An approval that never finished (a fatal error mid-run) leaves its row running: failed after an hour.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, note = %s WHERE status = %s AND updated_at < %s", self::FAILED, 'Stopped before it finished.', self::RUNNING, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, note = %s, updated_at = %s WHERE status = %s AND created_at < %s", self::EXPIRED, 'No answer within 1 hour.', current_time( 'mysql', true ), self::PENDING, gmdate( 'Y-m-d H:i:s', time() - self::PENDING_TTL ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
	}

	/**
	 * Retention: rows older than the setting, then all but the newest MAX_ROWS. Pending rows are kept.
	 */
	public static function prune(): void {
		global $wpdb;
		$table = Schema::changes();
		$days  = (int) Mcp_Options::get( 'retention_days' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status <> %s AND created_at < %s", self::PENDING, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", Mcp_Options::MAX_ROWS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		if ( $cut > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d AND status <> %s", $cut, self::PENDING ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		}
	}

	/**
	 * The daily job.
	 */
	public static function daily(): void {
		self::expire();
		self::prune();
	}
}
