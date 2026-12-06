<?php
/**
 * D19: Context → Abilities, GET /admin/context/abilities (Core route; MCP on here, see mcp-off for off).
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\Tools;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * The read-only abilities list.
 *
 * @covers \P21\Flareo\Rest\Context_Controller
 */
final class Context_Controller_Test extends Integration_Test_Case {

	public function test_admins_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/admin/context/abilities' )->get_status() );
	}

	public function test_every_ability_with_its_area_access_and_drafts_rule(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Tools::reset();
		$response = $this->rest( 'GET', '/admin/context/abilities' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'items', 'mcp', 'assistant' ), array_keys( $data ) );
		$this->assertTrue( $data['mcp'] );
		$this->assertFalse( $data['assistant'] );
		$this->assertSame( array_keys( Tools::defs() ), array_column( $data['items'], 'name' ), 'every ability this site has, in order' );

		$rows = array_column( $data['items'], null, 'name' );
		foreach ( $rows as $name => $row ) {
			$this->assertSame( array( 'name', 'label', 'description', 'area', 'access', 'drafts' ), array_keys( $row ), $name );
			$this->assertContains( $row['access'], array( 'view', 'edit', 'permanent' ), $name );
			$this->assertContains( $row['drafts'], array( 'allowed', 'drafts', 'not_allowed' ), $name );
			$this->assertContains( $row['area'], array( 'site', 'posts', 'media', 'terms', 'menus', 'comments', 'users', 'plugins', 'seo', 'woo', 'chatbot' ), $name );
			$this->assertNotSame( '', $row['label'], $name );
		}
		$expect = array(
			'flareo/site-info'      => array( 'site', 'view', 'allowed' ),
			'flareo/options-update' => array( 'site', 'edit', 'not_allowed' ),
			'flareo/post-create'    => array( 'posts', 'edit', 'allowed' ),
			'flareo/post-update'    => array( 'posts', 'edit', 'drafts' ),
			'flareo/post-delete'    => array( 'posts', 'permanent', 'drafts' ), // A draft, with Permanent access (Gateway's drafts rule).
			'flareo/media-upload'   => array( 'media', 'edit', 'allowed' ),
			'flareo/plugin-install' => array( 'plugins', 'permanent', 'not_allowed' ),
		);
		foreach ( $expect as $name => $want ) {
			$this->assertArrayHasKey( $name, $rows );
			$this->assertSame( $want, array( $rows[ $name ]['area'], $rows[ $name ]['access'], $rows[ $name ]['drafts'] ), $name );
		}
		$this->assertArrayNotHasKey( 'flareo/woo-products-list', $rows, 'WooCommerce\'s group only where WooCommerce runs' );
	}
}
