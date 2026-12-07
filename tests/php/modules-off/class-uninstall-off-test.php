<?php
/**
 * D11: uninstall with the chatbot off removes every module's data, and loads no module to do it.
 * Group "uninstall": it drops the tables, so npm run test:int:off runs it alone, after the rest.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\ModulesOff;

use P21\Flareo\Conversations\Repository;
use P21\Flareo\Features;
use P21\Flareo\Schema;
use P21\Flareo\Settings;

/**
 * Uninstall, chatbot off.
 *
 * @group uninstall
 */
final class Uninstall_Off_Test extends \WP_UnitTestCase {

	/**
	 * Every p21_flareo_* option, table, user meta and post is gone.
	 */
	public function test_uninstall_removes_everything_with_the_chatbot_off(): void {
		global $wpdb;
		$this->assertFalse( Features::loaded( 'chatbot' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		// Data of every kind the chatbot leaves behind when it was on before.
		Settings::update( array( 'delete_on_uninstall' => true ) );
		update_option( Features::OPTION, array( 'chatbot' => false ) );
		update_option( 'p21_flareo_corpus', array( 'x' => 1 ) );
		update_option( 'p21_flareo_version', P21_FLAREO_VERSION );
		update_user_meta( $admin, 'p21_flareo_chat_name', 'Sam' );
		update_user_meta( $admin, 'p21_flareo_dismissed_notices', array( 'x' ) );
		$conversation = ( new Repository() )->create( str_repeat( 'b', 64 ), 'https://example.org/', 'en_US' );
		( new Repository() )->add_message( (int) $conversation['id'], 'visitor', 'Hello' );
		$entry = wp_insert_post(
			array(
				'post_type'   => 'p21_flareo_entry', // Not registered now (the chatbot owns it): uninstall must still find it.
				'post_status' => 'publish',
				'post_title'  => 'Refunds',
			)
		);
		$this->assertGreaterThan( 0, $entry );
		$skill  = \P21\Flareo\Skills\Skills::create(
			array(
				'name' => 'Refunds',
				'when' => 'When asked about refunds.',
				'body' => 'Five days.',
			)
		)->ID;
		$rule   = \P21\Flareo\Skills\Rules::create( 'Be brief.', false )->ID; // An off one too.
		$tables = array( Schema::conversations(), Schema::messages() );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'flareo/flareo.php' );
		}
		// The test library turns DROP TABLE into DROP TEMPORARY TABLE; uninstall drops the real ones here.
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		include P21_FLAREO_DIR . '/uninstall.php';
		wp_cache_flush();

		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'p21\\_flareo\\_%' AND option_name NOT LIKE '\\_transient%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $left, 'Options left after uninstall.' );
		$meta = $wpdb->get_col( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE 'p21\\_flareo\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $meta, 'User meta left after uninstall.' );
		foreach ( $tables as $table ) {
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), $table . ' is still there.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->assertNull( get_post( $entry ) );
		$this->assertNull( get_post( $skill ), 'D36: skills go with the data' );
		$this->assertNull( get_post( $rule ), 'D36: rules go with the data' );

		$included = array_map( 'wp_normalize_path', get_included_files() );
		foreach ( Features::FILES['chatbot'] as $file ) {
			$this->assertNotContains( wp_normalize_path( P21_FLAREO_DIR . '/' . $file ), $included, 'Uninstall loaded ' . $file . '.' );
		}
	}
}
