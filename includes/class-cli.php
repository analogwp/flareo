<?php
/**
 * WP-CLI: `wp p21-flareo index` (W1).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

use P21\Flareo\Knowledge\Index;

defined( 'ABSPATH' ) || exit;

/**
 * Manage the Flareo AI knowledge index.
 */
final class CLI {

	/**
	 * Show the knowledge index, or rebuild it.
	 *
	 * ## OPTIONS
	 *
	 * [--rebuild]
	 * : Rebuild the whole index now, in this process (and embed, when an embedding provider is set).
	 *
	 * [--queue]
	 * : With --rebuild: queue the rebuild in Action Scheduler instead of running it here.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp p21-flareo index
	 *     wp p21-flareo index --rebuild
	 *     wp p21-flareo index --format=json
	 *
	 * @param string[]              $args       Positional args.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function index( array $args, array $assoc_args ): void {
		if ( ! class_exists( Index::class ) ) {
			\WP_CLI::error( 'The AI Chatbot is turned off, so it has no index. Turn it on in Flareo AI first.' );
		}
		if ( isset( $assoc_args['rebuild'] ) ) {
			if ( isset( $assoc_args['queue'] ) ) {
				Index::queue_rebuild();
				\WP_CLI::success( 'Rebuild queued in Action Scheduler.' );
			} else {
				Index::rebuild_now( static fn( string $line ) => \WP_CLI::log( $line ) );
				if ( \P21\Flareo\Schema::has_fulltext() ) {
					Index::optimize(); // Here, not queued: a CLI rebuild is ready for search when it returns.
				}
				\WP_CLI::success( 'Index rebuilt.' );
			}
		}
		$status = Index::status();
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $status, JSON_PRETTY_PRINT ) );
			return;
		}
		$rows = array();
		foreach ( $status as $key => $value ) {
			$rows[] = array(
				'field' => $key,
				'value' => is_scalar( $value ) || null === $value ? var_export( $value, true ) : (string) wp_json_encode( $value ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- CLI output.
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
	}
}
