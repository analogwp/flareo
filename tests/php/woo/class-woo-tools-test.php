<?php
/**
 * PR 4b-2: WooCommerce product abilities, with WooCommerce loaded (FLAREO_TESTS_WOO). One product's change
 * and its undo, the checks, and the bulk change: a dry run first, one approval for the batch, one undo.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Woo;

use P21\Flareo\Mcp\Approvals;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Mcp_Options;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Mcp\Tools\Woo_Tools;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Woo tools.
 *
 * @covers \P21\Flareo\Mcp\Tools\Woo_Tools
 */
final class Woo_Tools_Test extends Integration_Test_Case {

	/**
	 * Shop manager.
	 *
	 * @var int
	 */
	private int $manager = 0;

	public function set_up(): void {
		parent::set_up();
		// The test case resets post types and taxonomies after each test; WooCommerce registers its own on init.
		\WC_Post_Types::register_taxonomies();
		\WC_Post_Types::register_post_types();
		\WC_Post_Types::register_post_status();
		$this->manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $this->manager );
		$grant = array(
			'id'          => '0123456789abcdef',
			'client_name' => 'Claude',
			'scope'       => OAuth::SCOPES,
		);
		OAuth::set_grant( $grant );
		update_user_meta( $this->manager, OAuth::GRANT_META . $grant['id'], $grant + array( 'created' => time() ) ); // A connected app (approval checks it).
		Tools::reset();
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		parent::tear_down();
	}

	/**
	 * Run an ability's callback.
	 *
	 * @param string               $name  Ability.
	 * @param array<string, mixed> $input Input.
	 * @return mixed
	 */
	private static function ability( string $name, array $input = array() ) {
		return call_user_func( Tools::defs()[ $name ]['callback'], $input );
	}

	/**
	 * A simple product.
	 *
	 * @param array<string, mixed> $props Props.
	 */
	private static function product( array $props = array() ): \WC_Product_Simple {
		$p = new \WC_Product_Simple();
		$p->set_props(
			$props + array(
				'name'          => 'Mug',
				'regular_price' => '10',
				'status'        => 'publish',
			)
		);
		$p->save();
		return $p;
	}

	public function test_the_group_is_there_with_woocommerce(): void {
		$this->assertTrue( Woo_Tools::available() );
		foreach ( array( 'flareo/woo-products-list', 'flareo/woo-product-get', 'flareo/woo-product-update', 'flareo/woo-products-bulk-update' ) as $name ) {
			$this->assertArrayHasKey( $name, Tools::defs() );
			$this->assertSame( 'edit_products', Tools::defs()[ $name ]['cap'] );
		}
		$this->assertSame( 'permanent', Tools::defs()['flareo/woo-products-bulk-update']['class'] );
		$this->assertNotNull( Tools::defs()['flareo/woo-products-bulk-update']['undo'], 'one undo for the batch' );
	}

	public function test_list_and_get(): void {
		$a   = self::product(
			array(
				'name' => 'Blue mug',
				'sku'  => 'MUG-B',
			)
		);
		$b   = self::product(
			array(
				'name'         => 'Red mug',
				'stock_status' => 'outofstock',
				'status'       => 'draft',
			)
		);
		$out = self::ability( 'flareo/woo-products-list' );
		$this->assertSame( 2, $out['total'] );
		$this->assertSame( array( $b->get_id(), $a->get_id() ), array_column( $out['items'], 'id' ), 'newest first, drafts too' );
		$this->assertSame( array( $a->get_id() ), array_column( self::ability( 'flareo/woo-products-list', array( 'sku' => 'MUG-B' ) )['items'], 'id' ) );
		$this->assertSame( array( $b->get_id() ), array_column( self::ability( 'flareo/woo-products-list', array( 'stock_status' => 'outofstock' ) )['items'], 'id' ) );
		$this->assertSame( array(), self::ability( 'flareo/woo-products-list', array( 'sku' => 'NOPE' ) )['items'] );

		$got = self::ability( 'flareo/woo-product-get', array( 'id' => $a->get_id() ) );
		$this->assertSame( 'Blue mug', $got['name'] );
		$this->assertSame( '10', $got['regular_price'] );
		$this->assertSame( 'simple', $got['type'] );
		$this->assertSame( 'not_found', self::ability( 'flareo/woo-product-get', array( 'id' => 999999 ) )->get_error_code() );
		$this->assertSame( 'not_found', self::ability( 'flareo/woo-product-get', array( 'id' => self::factory()->post->create() ) )->get_error_code(), 'a post is no product' );
	}

	public function test_update_and_undo(): void {
		$p   = self::product();
		$out = self::ability(
			'flareo/woo-product-update',
			array(
				'id'             => $p->get_id(),
				'sale_price'     => '7.5',
				'manage_stock'   => true,
				'stock_quantity' => 4,
			)
		);
		$this->assertSame( '7.5', $out['sale_price'] );
		$this->assertSame( '7.5', $out['price'], 'WooCommerce worked out the price' );
		$this->assertSame( 4, wc_get_product( $p->get_id() )->get_stock_quantity() );

		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( 'flareo/woo-product-update', $row['ability'] );
		$this->assertSame( '', $row['before_data']['sale_price'] );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'] ) );
		$back = wc_get_product( $p->get_id() );
		$this->assertSame( '', $back->get_sale_price() );
		$this->assertSame( '10', $back->get_price() );
		$this->assertFalse( $back->get_manage_stock() );
	}

	public function test_undo_conflicts_after_a_later_change(): void {
		$p = self::product();
		self::ability(
			'flareo/woo-product-update',
			array(
				'id'   => $p->get_id(),
				'name' => 'Big mug',
			)
		);
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$p   = wc_get_product( $p->get_id() );
		$p->set_name( 'Huge mug' );
		$p->save();
		$this->assertSame( 'conflict', Tools::undo( (int) $row['id'] )->get_error_code() );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'], true ) );
		$this->assertSame( 'Mug', wc_get_product( $p->get_id() )->get_name() );
	}

	public function test_the_checks(): void {
		$p     = self::product( array( 'sku' => 'A1' ) );
		$other = self::product( array( 'sku' => 'B1' ) );
		$bad   = static fn( array $in ): string => self::ability( 'flareo/woo-product-update', array( 'id' => $p->get_id() ) + $in )->get_error_code();
		$this->assertSame( 'bad_value', $bad( array( 'regular_price' => 'ten' ) ) );
		$this->assertSame( 'bad_value', $bad( array( 'regular_price' => '-1' ) ) );
		$this->assertSame( 'bad_value', $bad( array( 'sale_price' => '12' ) ), 'a sale above the regular price' );
		$this->assertSame( 'bad_value', $bad( array( 'sku' => 'B1' ) ), 'another product\'s SKU' );
		$this->assertSame( 'bad_value', $bad( array( 'stock_quantity' => 3 ) ), 'no stock management' );
		$this->assertSame( 'bad_value', $bad( array( 'stock_status' => 'gone' ) ) );
		$this->assertSame( 'bad_value', $bad( array( 'name' => '' ) ) );
		$this->assertSame( 'bad_value', $bad( array() ), 'nothing to change' );
		$this->assertSame( 'A1', wc_get_product( $p->get_id() )->get_sku(), 'nothing saved' );

		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Shirt' );
		$variable->save();
		$this->assertSame(
			'bad_value',
			self::ability(
				'flareo/woo-product-update',
				array(
					'id'            => $variable->get_id(),
					'regular_price' => '5',
				)
			)->get_error_code(),
			'a variable product\'s price is on its variations'
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame(
			'forbidden',
			self::ability(
				'flareo/woo-product-update',
				array(
					'id'   => $other->get_id(),
					'name' => 'x',
				)
			)->get_error_code()
		);
	}

	public function test_drafts_only(): void {
		$live  = self::product();
		$draft = self::product( array( 'status' => 'draft' ) );
		$this->assertTrue( Tools::drafts_allow( 'flareo/woo-product-update', array( 'id' => $draft->get_id() ) ) );
		$this->assertFalse( Tools::drafts_allow( 'flareo/woo-product-update', array( 'id' => $live->get_id() ) ) );
		$this->assertFalse( Tools::drafts_allow( 'flareo/woo-products-bulk-update', array( 'items' => array( array( 'id' => $draft->get_id() ), array( 'id' => $live->get_id() ) ) ) ), 'one live product in the batch' );
		$this->assertTrue( Tools::drafts_allow( 'flareo/woo-products-bulk-update', array( 'items' => array( array( 'id' => $draft->get_id() ) ) ) ) );
		$this->assertTrue( Tools::drafts_allow( 'flareo/woo-products-list', array() ) );
	}

	public function test_bulk_dry_run_then_one_approval_then_one_undo(): void {
		$a     = self::product();
		$b     = self::product(
			array(
				'name'          => 'Plate',
				'regular_price' => '20',
			)
		);
		$items = array(
			array(
				'id'         => $a->get_id(),
				'sale_price' => '8',
			),
			array(
				'id'            => $b->get_id(),
				'regular_price' => '20',
				'sale_price'    => '15',
			),
		);

		$dry = self::ability( 'flareo/woo-products-bulk-update', array( 'items' => $items ) );
		$this->assertTrue( $dry['dry_run'], 'a dry run by default' );
		$this->assertTrue( $dry['ready'] );
		$this->assertSame( 2, $dry['changing'] );
		$this->assertSame(
			array(
				'sale_price' => array(
					'from' => '',
					'to'   => '15',
				),
			),
			$dry['items'][1]['changes'],
			'the unchanged regular price isn\'t listed'
		);
		$this->assertSame( '', wc_get_product( $a->get_id() )->get_sale_price(), 'nothing saved' );
		$this->assertSame( 0, Changes::query( array() )['total'], 'nothing logged' );

		$held = self::ability(
			'flareo/woo-products-bulk-update',
			array(
				'items'   => $items,
				'dry_run' => false,
			)
		);
		$this->assertSame( 'waiting_for_approval', $held['status'] ?? null, 'one request waits for approval' );
		$this->assertSame( '', wc_get_product( $a->get_id() )->get_sale_price() );
		$pending = Changes::query( array( 'status' => Changes::PENDING ) )['items'];
		$this->assertCount( 1, $pending );
		$this->assertSame( 'Change 2 products (sale_price)', $pending[0]['summary'] );

		OAuth::set_grant( null );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$done = Approvals::approve( (int) $pending[0]['id'] );
		$this->assertNotWPError( $done );
		$this->assertSame( '8', wc_get_product( $a->get_id() )->get_sale_price() );
		$this->assertSame( '15', wc_get_product( $b->get_id() )->get_sale_price() );
		$row = Changes::get( (int) $pending[0]['id'] );
		$this->assertSame( Changes::APPLIED, $row['status'] );
		$this->assertCount( 2, $row['before_data']['items'] );

		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'] ) );
		$this->assertSame( '', wc_get_product( $a->get_id() )->get_sale_price() );
		$this->assertSame( '', wc_get_product( $b->get_id() )->get_sale_price() );
	}

	public function test_bulk_refuses_a_batch_with_an_error_and_undo_stops_on_a_later_change(): void {
		$a     = self::product();
		$items = array(
			array(
				'id'   => $a->get_id(),
				'name' => 'New',
			),
			array(
				'id'         => 999999,
				'sale_price' => '1',
			),
		);
		$dry   = self::ability( 'flareo/woo-products-bulk-update', array( 'items' => $items ) );
		$this->assertFalse( $dry['ready'] );
		$this->assertArrayHasKey( 'error', $dry['items'][1] );
		$err = self::ability(
			'flareo/woo-products-bulk-update',
			array(
				'items'   => $items,
				'dry_run' => false,
			)
		);
		$this->assertSame( 'bad_value', $err->get_error_code() );
		$this->assertSame( 0, Changes::query( array() )['total'], 'nothing held' );
		$this->assertSame(
			'bad_value',
			self::ability(
				'flareo/woo-products-bulk-update',
				array(
					'items' => array(
						array(
							'id'   => $a->get_id(),
							'name' => 'X',
						),
						array(
							'id'   => $a->get_id(),
							'name' => 'Y',
						),
					),
				)
			)['items'][1]['error'] ? 'bad_value' : '',
			'the same product twice'
		);

		Mcp_Options::update( array( 'bypass_approvals' => true ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$out = self::ability(
			'flareo/woo-products-bulk-update',
			array(
				'items'   => array( $items[0] ),
				'dry_run' => false,
			)
		);
		$this->assertSame( array( $a->get_id() ), $out['changed'], 'approvals bypassed by the site\'s setting' );
		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$p   = wc_get_product( $a->get_id() );
		$p->set_name( 'Later' );
		$p->save();
		$this->assertSame( 'conflict', Tools::undo( (int) $row['id'] )->get_error_code() );
		$this->assertSame( 'Later', wc_get_product( $a->get_id() )->get_name() );
	}
}
