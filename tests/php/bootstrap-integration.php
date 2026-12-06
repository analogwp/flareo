<?php
/**
 * Bootstrap for the integration layer: WordPress's own test library with Flareo AI active.
 *
 * Runs in the wp-env sandbox (`npm run test:int`) or on this machine against a local database
 * (`npm run test:int:local`, tests/bin/int-local.mjs). The library installs a fresh site on every
 * run. Outbound HTTP is refused unless a test answers it (tests/env/mu-plugins/…-http.php), so no
 * test ever reaches an AI provider.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

require_once __DIR__ . '/../vendor/autoload.php';

$p21_flareo_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $p21_flareo_tests_dir || ! is_readable( $p21_flareo_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress's test library was not found. Run npm run test:int (wp-env) or npm run test:int:local.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}
if ( getenv( 'FLAREO_TESTS_CONFIG' ) ) {
	define( 'WP_TESTS_CONFIG_FILE_PATH', getenv( 'FLAREO_TESTS_CONFIG' ) );
}
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

require_once $p21_flareo_tests_dir . '/includes/functions.php';

// D11: `npm run test:int:off` loads the plugin with these modules off, through the plugin's own
// emergency constant (tests/php/modules-off).
if ( getenv( 'FLAREO_TESTS_MODULES_OFF' ) ) {
	define( 'P21_FLAREO_DISABLE_MODULES', (string) getenv( 'FLAREO_TESTS_MODULES_OFF' ) );
}

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		// The no-HTTP guard: wp-env maps it as a mu-plugin; the local runner has no mu-plugins folder.
		if ( ! has_filter( 'pre_http_request' ) ) {
			require_once dirname( __DIR__ ) . '/env/mu-plugins/flareo-tests-http.php';
		}
		// tests/php/adapter: the real WordPress.org MCP Adapter, loaded as a plugin before Flareo
		// (npm run test:adapter fetches it into tests/.cache/mcp-adapter).
		if ( getenv( 'FLAREO_TESTS_MCP_ADAPTER' ) ) {
			$p21_flareo_adapter = dirname( __DIR__ ) . '/.cache/mcp-adapter/mcp-adapter.php';
			if ( ! file_exists( $p21_flareo_adapter ) ) {
				echo 'The MCP Adapter is missing: run npm run test:adapter:fetch.' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI.
				exit( 1 );
			}
			require_once $p21_flareo_adapter;
		}
		// tests/php/woo: WooCommerce, for the product abilities (npm run test:adapter fetches it into
		// tests/.cache/woocommerce).
		if ( getenv( 'FLAREO_TESTS_WOO' ) ) {
			$p21_flareo_woo = dirname( __DIR__ ) . '/.cache/woocommerce/woocommerce.php';
			if ( ! file_exists( $p21_flareo_woo ) ) {
				echo 'WooCommerce is missing: run node tests/bin/fetch-woocommerce.mjs.' . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI.
				exit( 1 );
			}
			require_once $p21_flareo_woo;
		}
		require_once dirname( __DIR__, 2 ) . '/flareo.php';
	}
);

require_once $p21_flareo_tests_dir . '/includes/bootstrap.php';

foreach ( glob( __DIR__ . '/support/class-integration-*.php' ) as $p21_flareo_support ) {
	require_once $p21_flareo_support;
}

// WooCommerce's tables and roles, as activating it does.
if ( getenv( 'FLAREO_TESTS_WOO' ) ) {
	\WC_Install::install();
	// It adds the shop manager's capabilities to the stored roles only: load them again (as WooCommerce's own
	// test bootstrap does). On a fresh database the roles in memory still lack them.
	$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reload the roles.
	wp_roles();
}

// What activating the plugin runs: tables, capabilities, the purge job.
\P21\Flareo\Plugin::activate();
rest_get_server();
