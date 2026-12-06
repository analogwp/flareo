<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Schema;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * The install lock (1.0.1, gate-6 finding of RC2): right after an upgrade, two requests both found the old
 * schema version and both ran the install; the second logged "Table … already exists". Now only the request
 * that takes the lock installs; the other skips and runs no schema query.
 *
 * @covers \P21\Flareo\Schema
 */
final class Schema_Lock_Test extends Integration_Test_Case {

	/**
	 * Schema queries seen (DESCRIBE, CREATE, ALTER on Flareo's tables).
	 *
	 * @var list<string>
	 */
	private array $schema_queries = array();

	public function set_up(): void {
		parent::set_up();
		$this->schema_queries = array();
		add_filter( 'query', array( $this, 'watch' ) );
		update_option( Schema::OPTION, Schema::VERSION - 1, true ); // Just upgraded: the stored schema is older.
	}

	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'watch' ) );
		parent::tear_down();
	}

	/**
	 * Record the schema queries on Flareo's tables.
	 *
	 * @param string $query SQL.
	 */
	public function watch( $query ) {
		if ( preg_match( '/^\s*(DESCRIBE|CREATE TABLE|ALTER TABLE)\b.*p21_flareo_/is', (string) $query ) ) {
			$this->schema_queries[] = (string) $query;
		}
		return $query;
	}

	/**
	 * Take the lock the way another request's install holds it.
	 *
	 * @param int $at When that request took it.
	 */
	private static function held_by_another_request( int $at ): void {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->options,
			array(
				'option_name'  => Schema::LOCK_OPTION,
				'option_value' => (string) $at,
				'autoload'     => 'off',
			)
		);
		wp_cache_delete( Schema::LOCK_OPTION, 'options' );
	}

	/** The lock row, straight from the table (null when there is none). */
	private static function lock_row(): ?string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Schema::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null === $value ? null : (string) $value;
	}

	public function test_two_installs_at_once_only_one_runs_and_nothing_is_logged(): void {
		global $wpdb;
		$second = null;
		$probe  = 'DESCRIBE ' . Schema::conversations();
		// While the first install runs its first schema query, a second request arrives and tries too.
		$racer = function ( $query ) use ( &$second, $probe ) {
			if ( null === $second && 0 === strpos( (string) $query, $probe ) ) {
				$second = false; // Mark before the call: the racer must not re-enter itself.
				$before = count( $this->schema_queries );
				$second = array( Schema::install_locked(), count( $this->schema_queries ) - $before );
			}
			return $query;
		};
		add_filter( 'query', $racer );
		$first = Schema::install_locked();
		remove_filter( 'query', $racer );

		$this->assertTrue( $first, 'the first request installs' );
		$this->assertSame( array( false, 0 ), $second, 'the second skips, with no schema query of its own' );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
		$this->assertNull( self::lock_row(), 'the lock is released' );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_a_request_that_finds_the_lock_held_skips_until_the_install_is_done(): void {
		global $wpdb;
		self::held_by_another_request( time() );
		Schema::maybe_upgrade();
		$this->assertSame( array(), $this->schema_queries, 'no schema query while another request installs' );
		$this->assertSame( Schema::VERSION - 1, (int) get_option( Schema::OPTION ), 'nothing installed here' );
		$this->assertNotNull( self::lock_row(), 'the other request\'s lock is left alone' );

		// The other request finishes; a later request upgrades if it still has to.
		delete_option( Schema::LOCK_OPTION );
		Schema::maybe_upgrade();
		$this->assertNotSame( array(), $this->schema_queries );
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
		$this->assertNull( self::lock_row() );
		$this->assertSame( '', $wpdb->last_error );

		// Up to date: no lock, no schema query.
		$this->schema_queries = array();
		Schema::maybe_upgrade();
		$this->assertSame( array(), $this->schema_queries );
		$this->assertNull( self::lock_row() );
	}

	public function test_a_lock_left_by_a_request_that_died_is_taken_over_after_a_minute(): void {
		self::held_by_another_request( time() - Schema::LOCK_TTL + 5 );
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION - 1, (int) get_option( Schema::OPTION ), 'still fresh: left alone' );

		delete_option( Schema::LOCK_OPTION );
		self::held_by_another_request( time() - Schema::LOCK_TTL - 1 );
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ), 'stale: taken over and installed' );
		$this->assertNull( self::lock_row() );
	}

	public function test_activation_installs_under_the_lock(): void {
		self::held_by_another_request( time() );
		\P21\Flareo\Plugin::activate();
		$this->assertSame( array(), $this->schema_queries, 'a request already installing: activation does not install again' );
		delete_option( Schema::LOCK_OPTION );
		\P21\Flareo\Plugin::activate();
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
	}

	public function test_uninstall_removes_a_left_lock(): void {
		$this->assertStringContainsString( "'" . Schema::LOCK_OPTION . "'", (string) file_get_contents( P21_FLAREO_DIR . '/uninstall.php' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
