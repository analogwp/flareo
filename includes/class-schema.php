<?php
/**
 * The plugin's tables (§6, §10b), created and upgraded with dbDelta.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

defined( 'ABSPATH' ) || exit;

/**
 * Tables already shaped for release 2. Migrations are additive only: a column is never dropped or
 * renamed, so an older release runs on a newer schema (rollback, §15).
 */
final class Schema {

	/** Bump when the CREATE TABLE statements change. */
	public const VERSION = 8; // 6: usage.estimated (D3). 7: changes (MCP change log). 8: change log without held changes (D18).

	/**
	 * Option holding the installed schema version. Not `p21_flareo_db_version`: Flareo 0.5.0, the confetti
	 * plugin this one replaced, kept its own version string there.
	 */
	public const OPTION = 'p21_flareo_schema_version';

	/**
	 * Conversations table name.
	 */
	public static function conversations(): string {
		global $wpdb;
		return $wpdb->prefix . 'p21_flareo_conversations';
	}

	/**
	 * Messages table name.
	 */
	public static function messages(): string {
		global $wpdb;
		return $wpdb->prefix . 'p21_flareo_messages';
	}

	/**
	 * Counters table (§10b): atomic rate-limit, concurrency-fallback and usage counters.
	 */
	public static function counters(): string {
		global $wpdb;
		return $wpdb->prefix . 'p21_flareo_counters';
	}

	/**
	 * Knowledge chunks (W1): one row per chunk of a source post, with its vector when embedded.
	 */
	public static function chunks(): string {
		global $wpdb;
		return $wpdb->prefix . 'p21_flareo_chunks';
	}

	/**
	 * Daily usage rollup (W9): calls, tokens and estimated cost per day and model.
	 */
	public static function usage(): string {
		global $wpdb;
		return $wpdb->prefix . 'p21_flareo_usage';
	}

	/**
	 * MCP change log (D1). Core, like the other tables: the module may be off.
	 */
	public static function changes(): string {
		global $wpdb;
		return $wpdb->prefix . 'p21_flareo_changes';
	}

	/**
	 * Option set when the tables were created or upgraded: the knowledge index is (re)built once
	 * Action Scheduler is ready (Index::maybe_build_after_upgrade).
	 */
	public const NEEDS_INDEX_OPTION = 'p21_flareo_index_needs_build';

	/** The install lock (1.0.1): an option row holding the time it was taken. */
	public const LOCK_OPTION = 'p21_flareo_schema_lock';

	/** A lock older than this is from a request that died; the next request may take it over. */
	public const LOCK_TTL = 60;

	/**
	 * Install or upgrade when the stored version is older. Cheap: one autoloaded option read.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION, 0 ) < self::VERSION ) {
			self::install_locked();
		}
	}

	/**
	 * Install under the lock (1.0.1). Right after an upgrade, two requests can both find the old version;
	 * only the one that takes the lock installs, and the other skips (its tables are being made; a later
	 * request sees the new version). Without it the second request's dbDelta logged "Table … already exists".
	 *
	 * @return bool Whether this request installed.
	 */
	public static function install_locked(): bool {
		if ( ! self::lock() ) {
			return false;
		}
		try {
			self::install();
		} finally {
			delete_option( self::LOCK_OPTION );
		}
		return true;
	}

	/**
	 * Take the install lock: atomic, as WP_Upgrader::create_lock() does it (add_option() is not: it reads
	 * first, then writes with ON DUPLICATE KEY UPDATE, so two requests could both "add" it). A lock older
	 * than LOCK_TTL is taken over once.
	 */
	private static function lock(): bool {
		global $wpdb;
		$insert = static fn(): bool => 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::LOCK_OPTION, (string) time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic lock: no cache may answer it.
		if ( $insert() ) {
			return true;
		}
		$taken = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock row as stored now.
		if ( $taken > time() - self::LOCK_TTL ) {
			return false;
		}
		// A stale lock: remove that exact row (another request may be doing the same) and try once more.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, (string) $taken ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the stale row.
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		return $insert();
	}

	/**
	 * Create or update the tables.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset       = $wpdb->get_charset_collate();
		$conversations = self::conversations();
		$messages      = self::messages();
		$counters      = self::counters();
		$chunks        = self::chunks();
		$usage         = self::usage();
		$changes       = self::changes();

		// dbDelta wants two spaces after PRIMARY KEY and one field per line.
		dbDelta(
			"CREATE TABLE {$conversations} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uuid char(36) NOT NULL,
  token_hash char(64) NOT NULL,
  mode varchar(10) NOT NULL DEFAULT 'ai',
  status varchar(12) NOT NULL DEFAULT 'open',
  visitor_name varchar(100) NULL,
  visitor_email varchar(190) NULL,
  assigned_user_id bigint(20) unsigned NULL,
  page_url varchar(500) NOT NULL DEFAULT '',
  locale varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  handoff_at datetime NULL,
  deadline_at datetime NULL,
  first_agent_reply_at datetime NULL,
  emailed_at datetime NULL,
  closed_at datetime NULL,
  email_status varchar(10) NULL,
  handoff_key char(36) NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uuid (uuid),
  KEY status_deadline (status,deadline_at),
  KEY updated_at (updated_at),
  KEY visitor_email (visitor_email),
  KEY email_status (email_status)
) {$charset};
CREATE TABLE {$messages} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  conversation_id bigint(20) unsigned NOT NULL,
  sender varchar(10) NOT NULL,
  user_id bigint(20) unsigned NULL,
  body text NOT NULL,
  meta longtext NULL,
  request_id char(36) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY conversation_id (conversation_id,id),
  UNIQUE KEY request (conversation_id,request_id,sender)
) {$charset};
CREATE TABLE {$counters} (
  bucket varchar(100) NOT NULL,
  n bigint(20) unsigned NOT NULL DEFAULT 0,
  expires_at datetime NOT NULL,
  PRIMARY KEY  (bucket),
  KEY expires_at (expires_at)
) {$charset};
CREATE TABLE {$chunks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_type varchar(20) NOT NULL DEFAULT 'post',
  source_id bigint(20) unsigned NOT NULL,
  post_type varchar(20) NOT NULL DEFAULT '',
  idx int(10) unsigned NOT NULL DEFAULT 0,
  url varchar(500) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  heading varchar(255) NOT NULL DEFAULT '',
  content mediumtext NOT NULL,
  tokens int(10) unsigned NOT NULL DEFAULT 0,
  hash char(40) NOT NULL DEFAULT '',
  updated date NULL,
  vec blob NULL,
  embed_model varchar(100) NOT NULL DEFAULT '',
  dims smallint(5) unsigned NOT NULL DEFAULT 0,
  indexed_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source (source_type,source_id,idx),
  KEY embed_model (embed_model,id),
  KEY indexed_at (indexed_at)
) {$charset};
CREATE TABLE {$usage} (
  day date NOT NULL,
  surface varchar(20) NOT NULL DEFAULT 'chatbot',
  subject bigint(20) unsigned NOT NULL DEFAULT 0,
  model varchar(100) NOT NULL DEFAULT '',
  calls int(10) unsigned NOT NULL DEFAULT 0,
  estimated int(10) unsigned NOT NULL DEFAULT 0,
  tokens_in bigint(20) unsigned NOT NULL DEFAULT 0,
  tokens_out bigint(20) unsigned NOT NULL DEFAULT 0,
  cost_est decimal(14,6) NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,surface,subject,model)
) {$charset};
CREATE TABLE {$changes} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  client_id varchar(64) NOT NULL DEFAULT '',
  client_name varchar(100) NOT NULL DEFAULT '',
  ability varchar(100) NOT NULL DEFAULT '',
  object_type varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  summary varchar(255) NOT NULL DEFAULT '',
  args longtext NULL,
  before_data longtext NULL,
  after_data longtext NULL,
  status varchar(10) NOT NULL DEFAULT 'applied',
  note varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_created (status,created_at),
  KEY user_id (user_id,id),
  KEY client_id (client_id)
) {$charset};"
		);

		// FULLTEXT (W2) apart from dbDelta: a server without InnoDB FULLTEXT (MySQL < 5.6) still gets
		// the table, and search falls back to BM25 in PHP (Search::keyword).
		self::add_fulltext();
		self::drop_held_changes();
		update_option( self::NEEDS_INDEX_OPTION, 1, false );

		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * D18: 1.1 development builds (schema 7) kept held changes (waiting for an admin) in the change log. dbDelta never drops
	 * a column, so the decider column goes here, with any row that isn't an applied or undone change.
	 * Released versions never had them: this runs only on sites that ran those builds.
	 */
	private static function drop_held_changes(): void {
		global $wpdb;
		$table = self::changes();
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'decided_by' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table name.
			return;
		}
		$wpdb->query( "DELETE FROM {$table} WHERE status NOT IN ( 'applied', 'undone' )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table, fixed values.
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN decided_by" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- The plugin's own table.
	}

	/**
	 * Add the three FULLTEXT indexes (title, heading, content) when missing. Each is its own index so
	 * each MATCH() can weigh its field (title ×3, heading ×2).
	 */
	public static function add_fulltext(): void {
		global $wpdb;
		$table = self::chunks();
		foreach ( array( 'title', 'heading', 'content' ) as $column ) {
			if ( self::has_index( 'ft_' . $column ) ) {
				continue;
			}
			$wpdb->suppress_errors( true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table and fixed column names.
			$wpdb->query( "ALTER TABLE {$table} ADD FULLTEXT KEY ft_{$column} ({$column})" );
			$wpdb->suppress_errors( false );
		}
		delete_transient( 'p21_flareo_fulltext' );
	}

	/**
	 * Whether the chunks table has its three FULLTEXT indexes. Cached for a day.
	 */
	public static function has_fulltext(): bool {
		$cached = get_transient( 'p21_flareo_fulltext' );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}
		$ok = self::has_index( 'ft_title' ) && self::has_index( 'ft_heading' ) && self::has_index( 'ft_content' );
		set_transient( 'p21_flareo_fulltext', $ok ? 'yes' : 'no', DAY_IN_SECONDS );
		return $ok;
	}

	/**
	 * Whether the chunks table has an index of that name.
	 *
	 * @param string $name Index name.
	 */
	private static function has_index( string $name ): bool {
		global $wpdb;
		$table = self::chunks();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $name ) );
	}

	/**
	 * Drop the tables (uninstall with "Delete data on uninstall" on).
	 */
	public static function drop(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table names are the plugin's own.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::messages() . ', ' . self::conversations() . ', ' . self::counters() . ', ' . self::chunks() . ', ' . self::usage() . ', ' . self::changes() );
		delete_option( self::OPTION );
		delete_option( self::NEEDS_INDEX_OPTION );
		delete_transient( 'p21_flareo_fulltext' );
	}
}
