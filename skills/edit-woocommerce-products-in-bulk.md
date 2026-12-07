---
name: Edit WooCommerce products in bulk
slug: edit-woocommerce-products-in-bulk
when_to_use: When asked to change prices, stock, sale prices or other fields on many WooCommerce products at once.
---

# Edit WooCommerce products in bulk

1. **Find the products.** Run `flareo/woo-products-list` with filters (`search`, `sku`, `category`, `stock_status`, `status`). It returns 20 per page by default, 50 at most, so page through when needed.
2. **Build the change list.** Each item is a product `id` plus only the fields to change, as in `flareo/woo-product-update`. Prices are decimal strings, e.g. `"19.90"`.
3. **Preview first.** Run `flareo/woo-products-bulk-preview` with `items` (up to 50). It saves nothing and returns each product's change from → to, plus any errors.
4. **Show the preview to the user** and wait for a clear yes. Fix any errors first; a batch with an error is refused as a whole.
5. **Apply.** Run `flareo/woo-products-bulk-update` with the same `items` and `dry_run: false`. For more than 50 products, repeat in batches of 50, previewing each batch.
6. **Report** how many products changed. One undo in the change log puts a whole batch back.

For a single product, use `flareo/woo-product-update` instead.
