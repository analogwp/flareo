<?php
/**
 * WooCommerce product abilities (PR 4b-2), only while WooCommerce runs: list, get, change one product, and
 * change many at once. A bulk change is previewed first (what each product would become, nothing saved); run
 * for real it waits for one approval for the whole batch, and one undo puts the batch back.
 *
 * Stores nothing of its own: it saves through WC_Product, so WooCommerce's own hooks, lookups and caches run.
 * The change log keeps, per product, only the fields a change touched and the ones WooCommerce changes with
 * them (stock settings, sale dates), so a 50-product undo stays within the log's size.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce products.
 */
final class Woo_Tools extends Group {

	/** The fields an app can change. */
	public const FIELDS = array( 'name', 'sku', 'regular_price', 'sale_price', 'manage_stock', 'stock_quantity', 'stock_status', 'short_description', 'description' );

	/** Products in one bulk change (one approval covers them all; the stored request stays small). */
	public const BULK_MAX = 50;

	/** Product types whose price is set on the product itself (a variable product's is on its variations). */
	private const PRICED = array( 'simple', 'external', 'variation' );

	/** What WooCommerce changes along with a field, so undo puts it back too. */
	private const WITH = array(
		'manage_stock'   => array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount' ),
		'stock_quantity' => array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount' ),
		'stock_status'   => array( 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount' ),
		'regular_price'  => array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' ),
		'sale_price'     => array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' ),
	);

	/**
	 * Only with WooCommerce.
	 */
	public static function available(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
	}

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$fields = array(
			'name'              => self::text( 'Product name.', 400 ),
			'sku'               => self::text( 'SKU (unique on the site); "" to clear.', 100 ),
			'regular_price'     => self::text( 'Regular price as a decimal string, e.g. "19.99"; "" to clear. Not for variable or grouped products (set it on each variation).', 30 ),
			'sale_price'        => self::text( 'Sale price, lower than the regular price; "" to end the sale (and its dates).', 30 ),
			'manage_stock'      => array(
				'type'        => 'boolean',
				'description' => 'true: WooCommerce counts the stock (stock_quantity) and sets stock_status from it.',
			),
			'stock_quantity'    => array(
				'type'        => 'integer',
				'description' => 'Units in stock; needs manage_stock.',
			),
			'stock_status'      => array(
				'type'        => 'string',
				'enum'        => array( 'instock', 'outofstock', 'onbackorder' ),
				'description' => 'Stock status; only with manage_stock off (with it on, WooCommerce sets it from the quantity).',
			),
			'short_description' => self::text( 'Short description (HTML allowed in posts).', 20000 ),
			'description'       => self::text( 'Full description (HTML allowed in posts).', 100000 ),
		);
		$items  = array(
			'type'     => 'array',
			'minItems' => 1,
			'maxItems' => self::BULK_MAX,
			'items'    => array(
				'type'                 => 'object',
				'properties'           => array( 'id' => self::id( 'Product or variation ID.' ) ) + $fields,
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
		);
		return array(
			'flareo/woo-products-list'         => self::needs(
				'edit_products',
				Tools::def(
					'view',
					__( 'List products', 'flareo' ),
					'WooCommerce products you can edit, newest first: id, name, type, status, sku, prices, stock. Filters: search (name and content), sku (exact), category (slug), stock_status, status (default any).',
					array(
						'search'       => self::text( 'Words to find.', 200 ),
						'sku'          => self::text( 'Exact SKU.', 100 ),
						'category'     => self::text( 'Product category slug.', 200 ),
						'stock_status' => $fields['stock_status'],
						'status'       => array(
							'type' => 'string',
							'enum' => array( 'any', 'publish', 'draft', 'pending', 'private' ),
						),
					) + self::paging(),
					array(),
					array( self::class, 'list' )
				)
			),
			'flareo/woo-product-get'           => self::needs(
				'edit_products',
				Tools::def(
					'view',
					__( 'Get a product', 'flareo' ),
					'One WooCommerce product (or variation) with its fields, categories, and for a variable product its variations\' ids.',
					array( 'id' => self::id( 'Product or variation ID.' ) ),
					array( 'id' ),
					array( self::class, 'get' )
				)
			),
			'flareo/woo-product-update'        => self::needs(
				'edit_products',
				Tools::def(
					'edit',
					__( 'Change a product', 'flareo' ),
					'Change one product\'s or variation\'s fields: ' . implode( ', ', self::FIELDS ) . '. Fields left out stay. Prices are decimal strings. Can be undone. For many products use flareo/woo-products-bulk-preview, then flareo/woo-products-bulk-update.',
					array( 'id' => self::id( 'Product or variation ID.' ) ) + $fields,
					array( 'id' ),
					array( self::class, 'update' ),
					self::undoer( 'undo' ),
					array( self::class, 'draft_product' )
				)
			),
			'flareo/woo-products-bulk-preview' => self::needs(
				'edit_products',
				Tools::def(
					'view',
					__( 'Preview a change to many products', 'flareo' ),
					'Saves nothing. For up to ' . self::BULK_MAX . ' items (an id plus the fields to change, as flareo/woo-product-update), returns each product\'s changes from → to and any errors. Show it to the user before flareo/woo-products-bulk-update.',
					array( 'items' => $items ),
					array( 'items' ),
					array( self::class, 'preview' )
				)
			),
			'flareo/woo-products-bulk-update'  => self::needs(
				'edit_products',
				Tools::def(
					'permanent',
					__( 'Change many products', 'flareo' ),
					'Change up to ' . self::BULK_MAX . ' products at once; each item is an id plus the fields to change (as flareo/woo-product-update). Preview first with flareo/woo-products-bulk-preview (or dry_run, default true here). With dry_run false the whole batch waits for one approval on the site; a batch with any error is refused whole; one undo puts it all back.',
					array(
						'items'   => $items,
						'dry_run' => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => 'true (default): only show what would change, as the preview does.',
						),
					),
					array( 'items' ),
					array( self::class, 'bulk' ),
					self::undoer( 'bulk_undo' ),
					array( self::class, 'draft_products' )
				)
			),
		);
	}

	/**
	 * Drafts only: a product that isn't live.
	 *
	 * @param mixed $input Input.
	 */
	public static function draft_product( $input ): bool {
		$product = wc_get_product( (int) ( ( (array) $input )['id'] ?? 0 ) );
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		return Tools::draft_post( array( 'id' => $id ) );
	}

	/**
	 * Drafts only, for a batch: every product isn't live.
	 *
	 * @param mixed $input Input.
	 */
	public static function draft_products( $input ): bool {
		$items = (array) ( ( (array) $input )['items'] ?? array() );
		foreach ( $items as $item ) {
			if ( ! self::draft_product( (array) $item ) ) {
				return false;
			}
		}
		return array() !== $items;
	}

	/**
	 * A product the user may edit, or the error.
	 *
	 * @param int $id Product or variation ID.
	 * @return \WC_Product|\WP_Error
	 */
	private static function product( int $id ) {
		$product = $id > 0 ? wc_get_product( $id ) : false;
		if ( ! $product instanceof \WC_Product ) {
			return self::not_found( __( 'product', 'flareo' ) );
		}
		$check = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( ! current_user_can( 'edit_post', $check ) ) {
			return self::forbidden( __( 'edit this product', 'flareo' ) );
		}
		return $product;
	}

	/**
	 * The changeable fields as saved now.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	public static function fields( \WC_Product $product ): array {
		$qty = $product->get_stock_quantity( 'edit' );
		return array(
			'name'              => $product->get_name( 'edit' ),
			'sku'               => (string) $product->get_sku( 'edit' ),
			'regular_price'     => (string) $product->get_regular_price( 'edit' ),
			'sale_price'        => (string) $product->get_sale_price( 'edit' ),
			'manage_stock'      => (bool) $product->get_manage_stock( 'edit' ),
			'stock_quantity'    => null === $qty ? null : (int) $qty,
			'stock_status'      => (string) $product->get_stock_status( 'edit' ),
			'short_description' => (string) $product->get_short_description( 'edit' ),
			'description'       => (string) $product->get_description( 'edit' ),
		);
	}

	/**
	 * What the change log keeps for these fields: them and what WooCommerce changes with them.
	 *
	 * @param \WC_Product        $product Product.
	 * @param array<int, string> $keys    Fields changed.
	 * @return array<string, mixed>
	 */
	public static function snapshot( \WC_Product $product, array $keys ): array {
		$want = array();
		foreach ( $keys as $key ) {
			foreach ( self::WITH[ $key ] ?? array( $key ) as $k ) {
				$want[ $k ] = true;
			}
		}
		$all = self::fields( $product ) + array(
			'backorders'        => (string) $product->get_backorders( 'edit' ),
			'low_stock_amount'  => $product->get_low_stock_amount( 'edit' ),
			'date_on_sale_from' => $product->get_date_on_sale_from( 'edit' ) ? $product->get_date_on_sale_from( 'edit' )->format( DATE_ATOM ) : '',
			'date_on_sale_to'   => $product->get_date_on_sale_to( 'edit' ) ? $product->get_date_on_sale_to( 'edit' )->format( DATE_ATOM ) : '',
		);
		$out = array();
		foreach ( $all as $k => $v ) {
			if ( isset( $want[ $k ] ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * A product for the app.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	private static function shape( \WC_Product $product ): array {
		$fields = self::fields( $product );
		unset( $fields['description'], $fields['short_description'] );
		return array(
			'id'        => $product->get_id(),
			'type'      => $product->get_type(),
			'status'    => $product->get_status( 'edit' ),
			'parent_id' => $product->get_parent_id( 'edit' ),
			'price'     => (string) $product->get_price( 'edit' ),
			'currency'  => get_woocommerce_currency(),
			'url'       => (string) get_permalink( $product->get_id() ),
		) + $fields;
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function list( $input = array() ) {
		$input              = (array) $input;
		list( $page, $per ) = self::page( $input );
		$status             = (string) ( $input['status'] ?? 'any' );
		$args               = array(
			'post_type'      => 'product',
			'post_status'    => in_array( $status, array( 'publish', 'draft', 'pending', 'private' ), true ) ? $status : array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $per,
			'paged'          => $page,
			'orderby'        => 'date ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
		);
		if ( ! current_user_can( get_post_type_object( 'product' )->cap->edit_others_posts ) ) {
			$args['author'] = get_current_user_id(); // Only what this user can edit, so the total is right too.
		}
		if ( '' !== (string) ( $input['search'] ?? '' ) ) {
			$args['s'] = sanitize_text_field( (string) $input['search'] );
		}
		if ( '' !== (string) ( $input['sku'] ?? '' ) ) {
			$id               = (int) wc_get_product_id_by_sku( sanitize_text_field( (string) $input['sku'] ) );
			$parent           = $id ? wp_get_post_parent_id( $id ) : 0;
			$args['post__in'] = array( $parent ? $parent : ( $id ? $id : -1 ) );
		}
		if ( '' !== (string) ( $input['category'] ?? '' ) ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One filter the app asked for.
				array(
					'taxonomy' => 'product_cat',
					'field'    => 'slug',
					'terms'    => sanitize_title( (string) $input['category'] ),
				),
			);
		}
		if ( '' !== (string) ( $input['stock_status'] ?? '' ) ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One filter the app asked for.
				array(
					'key'   => '_stock_status',
					'value' => sanitize_key( (string) $input['stock_status'] ),
				),
			);
		}
		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $id ) {
			$product = wc_get_product( (int) $id );
			if ( $product instanceof \WC_Product && current_user_can( 'edit_post', $product->get_id() ) ) {
				$items[] = self::shape( $product );
			}
		}
		return self::listing( $items, (int) $query->found_posts, $page, $per );
	}

	/**
	 * Get.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$product = self::product( (int) ( ( (array) $input )['id'] ?? 0 ) );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$out                      = self::shape( $product );
		$out['short_description'] = $product->get_short_description( 'edit' );
		$out['description']       = $product->get_description( 'edit' );
		$terms                    = get_the_terms( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(), 'product_cat' );
		$out['categories']        = is_array( $terms ) ? array_values( array_map( static fn( \WP_Term $t ): string => $t->name, $terms ) ) : array();
		if ( $product->is_type( 'variable' ) ) {
			$out['variations'] = array_map( 'intval', $product->get_children() );
		}
		return $out;
	}

	/**
	 * Check the given fields against a product: the new values, or the error.
	 *
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $input   Input.
	 * @return array<string, mixed>|\WP_Error Only the fields given (and the sale dates when a sale ends).
	 */
	private static function clean( \WC_Product $product, array $input ) {
		$out = array();
		foreach ( array( 'name', 'sku' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$out[ $field ] = sanitize_text_field( (string) $input[ $field ] );
			}
		}
		if ( isset( $out['name'] ) && '' === $out['name'] ) {
			return self::bad( __( 'name can\'t be empty.', 'flareo' ) );
		}
		foreach ( array( 'short_description', 'description' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$out[ $field ] = current_user_can( 'unfiltered_html' ) ? (string) $input[ $field ] : wp_kses_post( (string) $input[ $field ] );
			}
		}
		foreach ( array( 'regular_price', 'sale_price' ) as $field ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			if ( ! in_array( $product->get_type(), self::PRICED, true ) ) {
				/* translators: %s: product type, e.g. variable. */
				return self::bad( sprintf( __( 'A %s product has no price of its own: change its variations instead.', 'flareo' ), $product->get_type() ) );
			}
			$raw = trim( (string) $input[ $field ] );
			if ( '' !== $raw && ( ! is_numeric( $raw ) || (float) $raw < 0 ) ) {
				/* translators: %s: field name. */
				return self::bad( sprintf( __( '%s must be a decimal number like 19.99, or empty.', 'flareo' ), $field ) );
			}
			$value = '' === $raw ? '' : wc_format_decimal( $raw );
			// "10.00" for a stored "10" is no change.
			$now           = 'regular_price' === $field ? (string) $product->get_regular_price( 'edit' ) : (string) $product->get_sale_price( 'edit' );
			$out[ $field ] = '' !== $value && '' !== $now && (float) $value === (float) $now ? $now : $value;
		}
		if ( array_key_exists( 'manage_stock', $input ) ) {
			$out['manage_stock'] = (bool) $input['manage_stock'];
		}
		if ( array_key_exists( 'stock_quantity', $input ) ) {
			$out['stock_quantity'] = (int) $input['stock_quantity'];
		}
		if ( array_key_exists( 'stock_status', $input ) ) {
			$status = (string) $input['stock_status'];
			if ( ! array_key_exists( $status, wc_get_product_stock_status_options() ) ) {
				return self::bad( __( 'stock_status must be instock, outofstock or onbackorder.', 'flareo' ) );
			}
			$out['stock_status'] = $status;
		}
		if ( array() === $out ) {
			return self::bad( __( 'Give at least one field to change.', 'flareo' ) );
		}
		$merged = $out + self::fields( $product );
		if ( '' !== $merged['sale_price'] && '' !== $merged['regular_price'] && (float) $merged['sale_price'] >= (float) $merged['regular_price'] ) {
			return self::bad( __( 'The sale price must be lower than the regular price.', 'flareo' ) );
		}
		if ( array_key_exists( 'stock_quantity', $out ) && ! $merged['manage_stock'] ) {
			return self::bad( __( 'stock_quantity needs manage_stock on.', 'flareo' ) );
		}
		if ( array_key_exists( 'stock_status', $out ) && $merged['manage_stock'] ) {
			return self::bad( __( 'With manage_stock on, WooCommerce sets stock_status from stock_quantity: change the quantity instead.', 'flareo' ) );
		}
		if ( isset( $out['sku'] ) && '' !== $out['sku'] && ! wc_product_has_unique_sku( $product->get_id(), $out['sku'] ) ) {
			return self::bad( __( 'Another product already has that SKU.', 'flareo' ) );
		}
		if ( isset( $out['sale_price'] ) && '' === $out['sale_price'] && ( $product->get_date_on_sale_from( 'edit' ) || $product->get_date_on_sale_to( 'edit' ) ) ) {
			$out['date_on_sale_from'] = ''; // The sale ends: its schedule goes too.
			$out['date_on_sale_to']   = '';
		}
		return $out;
	}

	/**
	 * A bad-value error.
	 *
	 * @param string $message Message.
	 * @param mixed  $data    Extra data.
	 */
	private static function bad( string $message, $data = null ): \WP_Error {
		return new \WP_Error( 'bad_value', $message, array( 'status' => 400 ) + ( null === $data ? array() : array( 'items' => $data ) ) );
	}

	/**
	 * Save fields (and the ones that go with them) through WC_Product.
	 *
	 * @param \WC_Product          $product Product.
	 * @param array<string, mixed> $values  Fields.
	 * @return true|\WP_Error
	 */
	private static function store( \WC_Product $product, array $values ) {
		$setters = array_merge( self::FIELDS, array( 'backorders', 'low_stock_amount', 'date_on_sale_from', 'date_on_sale_to' ) );
		try {
			foreach ( $values as $field => $value ) {
				if ( ! in_array( $field, $setters, true ) ) {
					continue;
				}
				if ( in_array( $field, array( 'date_on_sale_from', 'date_on_sale_to', 'low_stock_amount' ), true ) && ( '' === $value || null === $value ) ) {
					$value = null;
				}
				$product->{'set_' . $field}( $value );
			}
			$product->save();
		} catch ( \WC_Data_Exception $e ) {
			return self::bad( $e->getMessage() );
		}
		return true;
	}

	/**
	 * Update one product.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input   = (array) $input;
		$product = self::product( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$values = self::clean( $product, $input );
		if ( is_wp_error( $values ) ) {
			return $values;
		}
		$keys   = array_keys( $values );
		$before = self::snapshot( $product, $keys );
		$saved  = self::store( $product, $values );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$product = wc_get_product( $product->get_id() );
		Tools::log(
			array(
				'ability'     => 'flareo/woo-product-update',
				'object_type' => 'product',
				'object_id'   => $product->get_id(),
				/* translators: 1: field names, 2: a product name. */
				'summary'     => sprintf( __( 'Change %1$s of “%2$s”', 'flareo' ), implode( ', ', array_intersect( $keys, self::FIELDS ) ), $product->get_name() ),
				'before'      => $before,
				'after'       => self::snapshot( $product, $keys ),
			)
		);
		return self::shape( $product );
	}

	/**
	 * Undo one product's change, unless it changed again.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$product = self::product( (int) $row['object_id'] );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$after = (array) $row['after_data'];
		$ok    = self::unchanged( self::snapshot( $product, array_keys( $after ) ), $after, $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		return self::store( $product, (array) $row['before_data'] );
	}

	/**
	 * Each item's product, new values and changes; errors by item.
	 *
	 * @param array<int, mixed> $items Items.
	 * @return array{0: list<array<string, mixed>>, 1: bool} The plan, and whether every item can run.
	 */
	private static function plan( array $items ): array {
		$plan = array();
		$ok   = true;
		$seen = array();
		$skus = array();
		foreach ( $items as $item ) {
			$item    = (array) $item;
			$id      = (int) ( $item['id'] ?? 0 );
			$product = self::product( $id );
			$values  = is_wp_error( $product ) ? $product : self::clean( $product, $item );
			if ( ! is_wp_error( $values ) && isset( $seen[ $id ] ) ) {
				$values = self::bad( __( 'This product is in the batch twice.', 'flareo' ) );
			}
			if ( ! is_wp_error( $values ) && '' !== (string) ( $values['sku'] ?? '' ) ) {
				$sku = (string) $values['sku'];
				if ( isset( $skus[ $sku ] ) ) {
					$values = self::bad( __( 'Another product in this batch gets the same SKU.', 'flareo' ) );
				}
				$skus[ $sku ] = true;
			}
			$seen[ $id ] = true;
			if ( is_wp_error( $values ) ) {
				$ok     = false;
				$plan[] = array(
					'id'    => $id,
					'error' => $values->get_error_message(),
				);
				continue;
			}
			$now     = self::snapshot( $product, array_keys( $values ) );
			$changes = array();
			foreach ( $values as $field => $value ) {
				if ( in_array( $field, self::FIELDS, true ) && $now[ $field ] !== $value ) {
					$changes[ $field ] = array(
						'from' => $now[ $field ],
						'to'   => $value,
					);
				}
			}
			$plan[] = array(
				'id'      => $id,
				'name'    => $product->get_name(),
				'changes' => $changes,
				'values'  => $values,
				'product' => $product,
			);
		}
		return array( $plan, $ok );
	}

	/**
	 * The plan as the app (and the approval card) sees it.
	 *
	 * @param list<array<string, mixed>> $plan Plan.
	 * @return list<array<string, mixed>>
	 */
	private static function visible( array $plan ): array {
		return array_map( static fn( array $p ): array => array_diff_key( $p, array_flip( array( 'values', 'product' ) ) ), $plan );
	}

	/**
	 * The items, checked.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<int, mixed>|\WP_Error
	 */
	private static function items( array $input ) {
		$items = array_values( (array) ( $input['items'] ?? array() ) );
		if ( array() === $items || count( $items ) > self::BULK_MAX ) {
			/* translators: %d: the most products in one batch. */
			return self::bad( sprintf( __( 'Give 1 to %d products.', 'flareo' ), self::BULK_MAX ) );
		}
		return $items;
	}

	/**
	 * Preview a bulk change: nothing is saved.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview( $input ) {
		$items = self::items( (array) $input );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		list( $plan, $ok ) = self::plan( $items );
		$changing          = count( array_filter( $plan, static fn( array $p ): bool => ! empty( $p['changes'] ) ) );
		$ready             = $ok && $changing > 0;
		return array(
			'dry_run'  => true,
			'items'    => self::visible( $plan ),
			'changing' => $changing,
			'ready'    => $ready,
			'next'     => $ready ? 'Show these changes to the user. To make them, call flareo/woo-products-bulk-update with the same items and dry_run false: the batch then waits for approval on the site.' : 'Fix the errors (or give changes) and preview again.',
		);
	}

	/**
	 * Bulk update: a dry run, or (held for one approval) the batch.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function bulk( $input ) {
		$input = (array) $input;
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return self::preview( $input );
		}
		$items = self::items( $input );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		list( $plan, $ok ) = self::plan( $items );
		if ( ! $ok ) {
			return self::bad( __( 'Some products can\'t change; nothing was saved. Preview to see which.', 'flareo' ), self::visible( $plan ) );
		}
		$changing = array_values( array_filter( $plan, static fn( array $p ): bool => ! empty( $p['changes'] ) ) );
		if ( array() === $changing ) {
			return self::bad( __( 'Nothing would change.', 'flareo' ) );
		}
		$fields = array_keys( array_merge( ...array_map( static fn( array $p ): array => $p['changes'], $changing ) ) );
		/* translators: 1: number of products, 2: field names. */
		$summary = sprintf( _n( 'Change %1$d product (%2$s)', 'Change %1$d products (%2$s)', count( $changing ), 'flareo' ), count( $changing ), implode( ', ', $fields ) );
		$held    = Tools::hold(
			array(
				'ability'     => 'flareo/woo-products-bulk-update',
				'object_type' => 'product',
				'object_id'   => 0,
				'summary'     => $summary,
				'args'        => array(
					'items'   => $items,
					'dry_run' => false,
				),
				// What the approver sees: each product's changes (the run re-plans from the stored items).
				'before'      => array(
					'items' => array_map(
						static fn( array $p ): array => array(
							'id'      => $p['id'],
							'name'    => $p['name'],
							'changes' => array_map( static fn( array $c ): array => array( $c['from'], $c['to'] ), $p['changes'] ),
						),
						$changing
					),
				),
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		$before = array();
		$after  = array();
		$done   = array();
		$failed = array();
		foreach ( $changing as $p ) {
			$keys  = array_keys( $p['values'] );
			$was   = self::snapshot( $p['product'], $keys );
			$saved = self::store( $p['product'], $p['values'] );
			if ( is_wp_error( $saved ) ) {
				$failed[] = array(
					'id'    => $p['id'],
					'error' => $saved->get_error_message(),
				);
				continue;
			}
			$before[] = array( 'id' => $p['id'] ) + $was;
			$after[]  = array( 'id' => $p['id'] ) + self::snapshot( wc_get_product( $p['id'] ), $keys );
			$done[]   = $p['id'];
		}
		$note = array() === $failed ? '' : implode( '; ', array_map( static fn( array $f ): string => '#' . $f['id'] . ': ' . $f['error'], $failed ) );
		if ( array() === $done ) {
			// Nothing saved: an error, so an approved request is marked failed (with why), not applied.
			return new \WP_Error( 'save_failed', __( 'No product could be saved: ', 'flareo' ) . $note, array( 'failed' => $failed ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/woo-products-bulk-update',
				'object_type' => 'product',
				'object_id'   => 0,
				'summary'     => $summary,
				'before'      => array( 'items' => $before ),
				'after'       => array( 'items' => $after ),
				/* translators: 1: number of products not saved, 2: which and why. */
				'note'        => '' === $note ? '' : sprintf( __( '%1$d not saved: %2$s', 'flareo' ), count( $failed ), $note ),
			)
		);
		return array(
			'dry_run' => false,
			'changed' => $done,
			'failed'  => $failed,
		);
	}

	/**
	 * Undo a batch: every product back, unless one changed again (then none, unless forced).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over later changes.
	 * @return true|\WP_Error
	 */
	public static function bulk_undo( array $row, bool $force ) {
		$after    = array_column( (array) ( ( (array) $row['after_data'] )['items'] ?? array() ), null, 'id' );
		$products = array();
		foreach ( (array) ( ( (array) $row['before_data'] )['items'] ?? array() ) as $was ) {
			$was     = (array) $was;
			$product = self::product( (int) ( $was['id'] ?? 0 ) );
			if ( is_wp_error( $product ) ) {
				return $product;
			}
			$then = array_diff_key( (array) ( $after[ $was['id'] ] ?? array() ), array( 'id' => 0 ) );
			$ok   = self::unchanged( self::snapshot( $product, array_keys( $then ) ), $then, $force );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$products[] = array( $product, array_diff_key( $was, array( 'id' => 0 ) ) );
		}
		foreach ( $products as list( $product, $was ) ) {
			$saved = self::store( $product, $was );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return true;
	}
}
