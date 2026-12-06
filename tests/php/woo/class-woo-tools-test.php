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

	/**
	 * Approve the one pending request as an administrator.
	 *
	 * @return array<string, mixed> The row after.
	 */
	private static function approve_pending(): array {
		$pending = Changes::query( array( 'status' => Changes::PENDING ) )['items'];
		OAuth::set_grant( null );
		$asker = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Approvals::approve( (int) $pending[0]['id'] );
		wp_set_current_user( $asker );
		return Changes::get( (int) $pending[0]['id'] );
	}

	/**
	 * Hold a batch (as the shop manager).
	 *
	 * @param list<array<string, mixed>> $items Items.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function hold( array $items ) {
		return self::ability(
			'flareo/woo-products-bulk-update',
			array(
				'items'   => $items,
				'dry_run' => false,
			)
		);
	}

	public function test_a_batch_of_50_with_long_descriptions_keeps_only_what_changed_and_undoes(): void {
		$items = array();
		for ( $i = 0; $i < Woo_Tools::BULK_MAX; $i++ ) {
			$items[] = array(
				'id'            => self::product( array( 'description' => str_repeat( 'Long text. ', 600 ) ) )->get_id(),
				'regular_price' => '12',
			);
		}
		$this->assertSame( 'waiting_for_approval', self::hold( $items )['status'] );
		$pending = Changes::query( array( 'status' => Changes::PENDING ) )['items'][0];
		$this->assertSame( array( '10', '12' ), $pending['before_data']['items'][0]['changes']['regular_price'], 'the approver sees from → to per product' );
		$row = self::approve_pending();
		$this->assertSame( Changes::APPLIED, $row['status'] );
		$this->assertArrayNotHasKey( '_too_large', $row['before_data'] );
		$this->assertArrayNotHasKey( 'description', $row['before_data']['items'][0], 'only what changed (and what goes with it)' );
		$this->assertSame( '12', wc_get_product( $items[49]['id'] )->get_regular_price() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'] ) );
		$this->assertSame( '10', wc_get_product( $items[49]['id'] )->get_regular_price() );
	}

	public function test_an_approved_batch_that_saves_nothing_fails_and_a_partial_one_says_so(): void {
		$a    = self::product();
		$b    = self::product();
		$fail = array();
		add_action(
			'woocommerce_before_product_object_save',
			static function ( $product ) use ( &$fail ): void {
				if ( in_array( $product->get_id(), $fail, true ) ) {
					throw new \WC_Data_Exception( 'test_fail', 'Saving is blocked.' );
				}
			}
		);
		$items = array(
			array(
				'id'   => $a->get_id(),
				'name' => 'A2',
			),
			array(
				'id'   => $b->get_id(),
				'name' => 'B2',
			),
		);
		$fail  = array( $a->get_id(), $b->get_id() );
		self::hold( $items );
		$row = self::approve_pending();
		$this->assertSame( Changes::FAILED, $row['status'], 'nothing saved: failed, not applied' );
		$this->assertStringContainsString( 'Saving is blocked.', $row['note'] );

		$fail = array( $b->get_id() );
		self::hold( $items );
		$row = self::approve_pending();
		$this->assertSame( Changes::APPLIED, $row['status'] );
		$this->assertStringContainsString( '1 not saved: #' . $b->get_id(), $row['note'] );
		$this->assertSame( 'A2', wc_get_product( $a->get_id() )->get_name() );
		$this->assertCount( 1, $row['before_data']['items'], 'undo covers only what was saved' );
	}

	public function test_a_product_changed_between_hold_and_approval_is_checked_again(): void {
		$a = self::product();
		self::hold(
			array(
				array(
					'id'  => $a->get_id(),
					'sku' => 'NEW-1',
				),
			)
		);
		self::product( array( 'sku' => 'NEW-1' ) ); // Someone took the SKU meanwhile.
		$row = self::approve_pending();
		$this->assertSame( Changes::FAILED, $row['status'] );
		$this->assertSame( '', wc_get_product( $a->get_id() )->get_sku() );
	}

	public function test_a_batch_with_a_product_the_user_cannot_edit_is_refused_whole(): void {
		add_role( 'product_writer', 'Product writer', array( 'read' => true, 'edit_products' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$theirs = self::product();
		$writer = self::factory()->user->create( array( 'role' => 'product_writer' ) );
		wp_set_current_user( $writer );
		$mine = self::product( array( 'status' => 'draft' ) );
		wp_update_post(
			array(
				'ID'          => $mine->get_id(),
				'post_author' => $writer,
			)
		);
		$items = array(
			array(
				'id'   => $mine->get_id(),
				'name' => 'Mine',
			),
			array(
				'id'   => $theirs->get_id(),
				'name' => 'Theirs',
			),
		);
		$this->assertStringContainsString( 'can\'t edit this product', self::ability( 'flareo/woo-products-bulk-preview', array( 'items' => $items ) )['items'][1]['error'] );
		$this->assertSame( 'bad_value', self::hold( $items )->get_error_code() );
		$this->assertSame( 'Mug', wc_get_product( $mine->get_id() )->get_name() );
		$this->assertSame( array( $mine->get_id() ), array_column( self::ability( 'flareo/woo-products-list' )['items'], 'id' ), 'the list (and its total) holds only what they can edit' );
		remove_role( 'product_writer' );
	}

	public function test_variations_have_their_own_price(): void {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '20' );
		$variation->save();
		self::ability(
			'flareo/woo-product-update',
			array(
				'id'            => $variation->get_id(),
				'regular_price' => '25',
			)
		);
		$this->assertSame( '25', wc_get_product( $variation->get_id() )->get_regular_price() );
		$this->assertSame( array( $variation->get_id() ), self::ability( 'flareo/woo-product-get', array( 'id' => $parent->get_id() ) )['variations'] );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) Changes::query( array( 'per_page' => 1 ) )['items'][0]['id'] ) );
		$this->assertSame( '20', wc_get_product( $variation->get_id() )->get_regular_price() );
	}

	public function test_undo_puts_back_the_stock_settings_and_the_sale_dates(): void {
		$p = self::product(
			array(
				'manage_stock'      => true,
				'stock_quantity'    => 5,
				'backorders'        => 'notify',
				'low_stock_amount'  => 3,
				'sale_price'        => '8',
				'date_on_sale_from' => '2030-01-01',
				'date_on_sale_to'   => '2030-02-01',
			)
		);
		self::ability(
			'flareo/woo-product-update',
			array(
				'id'           => $p->get_id(),
				'manage_stock' => false,
				'sale_price'   => '',
			)
		);
		$now = wc_get_product( $p->get_id() );
		$this->assertSame( 'no', $now->get_backorders(), 'WooCommerce resets it with stock management off' );
		$this->assertNull( $now->get_date_on_sale_from(), 'ending a sale ends its schedule' );
		$this->assertArrayHasKey( 'undone', Tools::undo( (int) Changes::query( array( 'per_page' => 1 ) )['items'][0]['id'] ) );
		$back = wc_get_product( $p->get_id() );
		$this->assertTrue( $back->get_manage_stock() );
		$this->assertSame( 5, $back->get_stock_quantity() );
		$this->assertSame( 'notify', $back->get_backorders() );
		$this->assertSame( 3, (int) $back->get_low_stock_amount() );
		$this->assertSame( '8', $back->get_sale_price() );
		$this->assertSame( '2030-01-01', $back->get_date_on_sale_from()->date( 'Y-m-d' ) );
	}

	public function test_preview_details(): void {
		$a   = self::product();
		$b   = self::product();
		$out = self::ability(
			'flareo/woo-products-bulk-preview',
			array(
				'items' => array(
					array(
						'id'            => $a->get_id(),
						'sku'           => 'SAME',
						'regular_price' => '10.00',
					),
					array(
						'id'  => $b->get_id(),
						'sku' => 'SAME',
					),
				),
			)
		);
		$this->assertSame( array( 'sku' ), array_keys( $out['items'][0]['changes'] ), '"10.00" for a stored "10" is no change' );
		$this->assertSame( 'Another product in this batch gets the same SKU.', $out['items'][1]['error'] );
		$this->assertFalse( $out['ready'] );
		$this->assertSame( 'view', Tools::defs()['flareo/woo-products-bulk-preview']['class'], 'a preview needs only read access (and works under Drafts only)' );
		$c = self::product( array( 'manage_stock' => true ) );
		$this->assertSame(
			'bad_value',
			self::ability(
				'flareo/woo-product-update',
				array(
					'id'           => $c->get_id(),
					'stock_status' => 'outofstock',
				)
			)->get_error_code(),
			'with stock managed, the quantity sets the status'
		);
	}
}
