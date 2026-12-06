<?php
/**
 * WP-CLI: `wp flareo mcp` (PR 4c): the MCP Server's status, connected apps, and revoke.
 * Core, so `status` answers while the module is off; the rest needs it on.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Mcp_Adapter;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Gateway;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Flareo AI's MCP Server.
 */
final class Mcp_Cli {

	/**
	 * Show whether the MCP Server is on, its endpoint, the MCP Adapter, apps and waiting requests.
	 *
	 * ## OPTIONS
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
	 *     wp flareo mcp status
	 *
	 * @param string[]              $args       Positional args.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function status( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI passes both.
		$on      = Features::loaded( 'mcp' );
		$adapter = Mcp_Adapter::state();
		$row     = array(
			'mcp_server' => $on ? 'on' : 'off',
			'endpoint'   => $on ? OAuth::resource() : '',
			'adapter'    => $adapter['status'] . ( '' !== $adapter['version'] ? ' ' . $adapter['version'] : '' ),
			'apps'       => $on ? count( OAuth::grants() ) : 0,
			'pending'    => $on ? Changes::counts()[ Changes::PENDING ] : 0,
			'abilities'  => $on ? count( Gateway::catalog() ) : 0,
		);
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $row ) );
			return;
		}
		$rows = array();
		foreach ( $row as $key => $value ) {
			$rows[] = array(
				'field' => $key,
				'value' => $value,
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * List connected apps (never their tokens).
	 *
	 * ## OPTIONS
	 *
	 * [--user=<user>]
	 * : Only this user's apps (ID, login or email).
	 *
	 * [--format=<format>]
	 * : table, json, csv or ids.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp flareo mcp apps
	 *     wp flareo mcp apps --user=admin --format=json
	 *
	 * @param string[]              $args       Positional args.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function apps( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- WP-CLI passes both.
		self::need_module();
		$user_id = isset( $assoc_args['user'] ) ? self::user( (string) $assoc_args['user'] ) : 0;
		$items   = array_map(
			static fn( array $g ): array => array(
				'id'        => $g['id'],
				'user_id'   => $g['user_id'],
				'user'      => $g['user'],
				'app'       => $g['client_name'],
				'scope'     => implode( ' ', $g['scope'] ),
				'connected' => $g['created'] ? gmdate( 'Y-m-d H:i', (int) $g['created'] ) : '',
				'last_used' => $g['last_used'] ? gmdate( 'Y-m-d H:i', (int) $g['last_used'] ) : '',
			),
			OAuth::grants( $user_id )
		);
		$format  = $assoc_args['format'] ?? 'table';
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $items, 'id' ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'id', 'user_id', 'user', 'app', 'scope', 'connected', 'last_used' ) );
	}

	/**
	 * Disconnect an app, or every app (all users, or one user's with --user).
	 *
	 * ## OPTIONS
	 *
	 * [<user>]
	 * : The app's user (ID, login or email).
	 *
	 * [<id>]
	 * : The app's ID (from `wp flareo mcp apps`).
	 *
	 * [--all]
	 * : Every app: the given user's, or with no user, every user's (the kill switch).
	 *
	 * [--yes]
	 * : Skip the confirmation for --all.
	 *
	 * ## EXAMPLES
	 *
	 *     wp flareo mcp revoke admin 0123456789abcdef
	 *     wp flareo mcp revoke admin --all
	 *     wp flareo mcp revoke --all --yes
	 *
	 * @param string[]              $args       Positional args.
	 * @param array<string, string> $assoc_args Flags.
	 */
	public function revoke( array $args, array $assoc_args ): void {
		self::need_module();
		$all = isset( $assoc_args['all'] );
		if ( $all && ! isset( $args[0] ) ) {
			\WP_CLI::confirm( 'Disconnect every app of every user?', $assoc_args );
			\WP_CLI::success( sprintf( 'Disconnected %d app(s).', OAuth::revoke_all() ) );
			return;
		}
		if ( ! isset( $args[0] ) ) {
			\WP_CLI::error( 'Give a user and an app ID, or --all.' );
		}
		$user_id = self::user( (string) $args[0] );
		if ( $all ) {
			\WP_CLI::confirm( 'Disconnect every app of this user?', $assoc_args );
			$n = 0;
			foreach ( OAuth::grants( $user_id ) as $grant ) {
				$n += OAuth::revoke_grant( $user_id, (string) $grant['id'] ) ? 1 : 0;
			}
			\WP_CLI::success( sprintf( 'Disconnected %d app(s).', $n ) );
			return;
		}
		if ( ! isset( $args[1] ) ) {
			\WP_CLI::error( 'Give the app ID (wp flareo mcp apps), or --all.' );
		}
		if ( ! OAuth::revoke_grant( $user_id, strtolower( (string) $args[1] ) ) ) {
			\WP_CLI::error( 'That app is not connected.' );
		}
		\WP_CLI::success( 'Disconnected.' );
	}

	/**
	 * Stop unless the MCP Server module is on.
	 */
	private static function need_module(): void {
		if ( ! Features::loaded( 'mcp' ) ) {
			\WP_CLI::error( 'The MCP Server is turned off. Turn it on in Flareo AI first.' );
		}
	}

	/**
	 * A user by ID, login or email.
	 *
	 * @param string $who The user.
	 */
	private static function user( string $who ): int {
		$user = ctype_digit( $who ) ? get_userdata( (int) $who ) : ( get_user_by( 'login', $who ) ? get_user_by( 'login', $who ) : get_user_by( 'email', $who ) );
		if ( ! $user ) {
			\WP_CLI::error( sprintf( 'No user "%s".', $who ) );
		}
		return (int) $user->ID;
	}
}
