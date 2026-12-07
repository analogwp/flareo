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

	public function test_every_ability_with_its_area_and_read_tag(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Tools::reset();
		$response = $this->rest( 'GET', '/admin/context/abilities' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'items', 'mcp', 'assistant' ), array_keys( $data ) );
		$this->assertTrue( $data['mcp'] );
		$this->assertFalse( $data['assistant'] );
		$this->assertSame( array_keys( Tools::defs() ), array_column( $data['items'], 'name' ), 'every ability this site has, in order (no other plugin\'s here)' );

		$rows = array_column( $data['items'], null, 'name' );
		foreach ( $rows as $name => $row ) {
			$this->assertSame( array( 'name', 'label', 'description', 'area', 'readonly' ), array_keys( $row ), $name . ': D20/D21: no access or drafts field' );
			$this->assertIsBool( $row['readonly'], $name );
			$this->assertContains( $row['area'], array( 'site', 'posts', 'media', 'terms', 'menus', 'comments', 'users', 'plugins', 'woo', 'chatbot', 'skills' ), $name );
			$this->assertNotSame( '', $row['label'], $name );
			$this->assertStringNotContainsStringIgnoringCase( 'draft only', $row['description'], $name );
		}
		$expect = array(
			'flareo/site-info'      => array( 'site', true ),
			'flareo/options-update' => array( 'site', false ),
			'flareo/post-create'    => array( 'posts', false ),
			'flareo/post-delete'    => array( 'posts', false ),
			'flareo/media-upload'   => array( 'media', false ),
			'flareo/plugin-install' => array( 'plugins', false ),
		);
		foreach ( $expect as $name => $want ) {
			$this->assertArrayHasKey( $name, $rows );
			$this->assertSame( $want, array( $rows[ $name ]['area'], $rows[ $name ]['readonly'] ), $name );
		}
		$this->assertSame( 'Create a post', $rows['flareo/post-create']['label'], 'D20' );
		$this->assertArrayNotHasKey( 'flareo/woo-products-list', $rows, 'WooCommerce\'s group only where WooCommerce runs' );
	}
}
