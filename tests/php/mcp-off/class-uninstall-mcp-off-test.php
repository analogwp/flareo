<?php
/**
 * Uninstall with the MCP Server off removes its data (settings, change log, connected apps, .htaccess
 * lines) without loading the module, and leaves the MCP Adapter alone. Group "uninstall": it drops the
 * tables, so npm run test:int:off runs it alone, after the rest.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\McpOff;

use P21\Flareo\Features;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Schema;
use P21\Flareo\Settings;

/**
 * Uninstall, MCP off.
 *
 * @group uninstall
 */
final class Uninstall_Mcp_Off_Test extends \WP_UnitTestCase {

	public function test_uninstall_removes_the_mcp_data_with_mcp_off(): void {
		global $wpdb;
		$this->assertFalse( Features::loaded( 'mcp' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		Settings::update( array( 'delete_on_uninstall' => false ) );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_p21_flareo_seo_title', 'Own title' );
		update_post_meta( $post, '_yoast_wpseo_title', 'Yoast title' );
		Mcp_Options::update( array( 'bypass_approvals' => true ) );
		update_user_meta( $admin, 'p21_flareo_oauth_grant_0123456789abcdef', array( 'client_name' => 'Claude' ) );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			Schema::changes(),
			array(
				'user_id'    => $admin,
				'ability'    => 'flareo/post-create',
				'created_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			)
		);
		wp_schedule_event( time() + 60, 'daily', 'p21_flareo_mcp_changes_daily' );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'flareo/flareo.php' );
		}
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		// "Delete data on uninstall" off: the connected apps' grants go anyway (they hold token hashes).
		include P21_FLAREO_DIR . '/uninstall.php';
		wp_cache_flush();
		$this->assertSame( '', get_user_meta( $admin, 'p21_flareo_oauth_grant_0123456789abcdef', true ) );
		$this->assertFalse( wp_next_scheduled( 'p21_flareo_mcp_changes_daily' ) );
		$this->assertNotFalse( get_option( Mcp_Options::OPTION ), 'the settings stay unless the data goes' );
		$this->assertSame( 'Own title', get_post_meta( $post, '_p21_flareo_seo_title', true ), 'kept data keeps the SEO fields' );

		// On: everything.
		Settings::update( array( 'delete_on_uninstall' => true ) );
		include P21_FLAREO_DIR . '/uninstall.php';
		wp_cache_flush();
		$this->assertFalse( get_option( Mcp_Options::OPTION ) );
		$this->assertSame( '', get_post_meta( $post, '_p21_flareo_seo_title', true ), 'Flareo\'s SEO fields go with the data' );
		$this->assertSame( 'Yoast title', get_post_meta( $post, '_yoast_wpseo_title', true ), 'an SEO plugin\'s fields stay' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::changes() ) ), 'the change log is dropped' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$included = array_map( 'wp_normalize_path', get_included_files() );
		foreach ( Features::FILES['mcp'] as $file ) {
			$this->assertNotContains( wp_normalize_path( P21_FLAREO_DIR . '/' . $file ), $included, 'Uninstall loaded ' . $file . '.' );
		}
		$this->assertTrue( class_exists( \WP\MCP\Core\McpAdapter::class ), 'the adapter is never removed' );
	}
}
