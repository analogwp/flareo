<?php
/**
 * Flareo's MCP server on the WordPress.org MCP Adapter (S-M1, D1 amended), at /wp-json/flareo/v1/mcp.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the server with the adapter, and keeps each tool inside the app's access: View, Edit, Permanent.
 */
final class Server {

	public const ID    = 'flareo';
	public const NS    = 'flareo/v1';
	public const ROUTE = 'mcp';

	/**
	 * After every plugin has loaded, so the adapter (if active) is there. Without it, or too old, nothing
	 * registers: no endpoint, no OAuth (the MCP Server page shows Install or Update).
	 */
	public static function boot(): void {
		if ( ! Mcp_Adapter::ready() ) {
			return;
		}
		OAuth::hooks();
		Tools::hooks();
		add_action( 'mcp_adapter_init', array( self::class, 'register' ) );
		add_filter( 'mcp_adapter_pre_tool_call', array( self::class, 'guard' ), 10, 4 );
		add_filter( 'mcp_adapter_tools_list', array( self::class, 'visible_tools' ), 10, 2 );
	}

	/**
	 * The server: Flareo's tools only.
	 *
	 * @param \WP\MCP\Core\McpAdapter $adapter The adapter.
	 */
	public static function register( $adapter ): void {
		$adapter->create_server(
			self::ID,
			self::NS,
			self::ROUTE,
			'Flareo AI',
			__( 'Work on this WordPress site with your own AI app. Every change is logged; permanent ones wait for an administrator.', 'flareo' ),
			P21_FLAREO_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			null,
			array_keys( Tools::CLASSES ),
			array(),
			array(),
			static fn(): bool => current_user_can( Caps::CONNECT )
		);
	}

	/**
	 * Whether a call came to Flareo's server.
	 *
	 * @param mixed $server The MCP server.
	 */
	private static function ours( $server ): bool {
		return is_object( $server ) && method_exists( $server, 'get_server_id' ) && self::ID === $server->get_server_id();
	}

	/**
	 * Before a tool runs: its class within the app's access, and no masked value written back.
	 *
	 * @param mixed  $args      Tool arguments.
	 * @param string $tool_name Tool name (the ability name with "/" as "-").
	 * @param mixed  $tool      The MCP tool.
	 * @param mixed  $server    The MCP server.
	 * @return mixed The arguments, or a WP_Error that stops the call.
	 */
	public static function guard( $args, $tool_name, $tool, $server ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The hook passes it.
		if ( ! self::ours( $server ) ) {
			return $args;
		}
		$class = Tools::class_of( (string) $tool_name );
		if ( null === $class ) {
			return $args;
		}
		if ( ! in_array( Tools::SCOPE[ $class ], Context::scopes(), true ) ) {
			return new \WP_Error(
				'insufficient_scope',
				'edit' === $class
					? __( 'This connection may only read. Reconnect and allow Edit to use this tool.', 'flareo' )
					: __( 'This connection can\'t make permanent changes. Reconnect and allow Permanent to use this tool.', 'flareo' )
			);
		}
		if ( Mask::carries_placeholder( $args ) ) {
			return new \WP_Error( 'masked_value', __( 'The input contains a hidden value. Hidden values can\'t be written back.', 'flareo' ) );
		}
		return $args;
	}

	/**
	 * The tools/list answer shows only the tools this connection may use.
	 *
	 * @param mixed $tools  Tools.
	 * @param mixed $server The MCP server.
	 * @return mixed
	 */
	public static function visible_tools( $tools, $server ) {
		if ( ! self::ours( $server ) || ! is_array( $tools ) ) {
			return $tools;
		}
		$scopes = Context::scopes();
		return array_values(
			array_filter(
				$tools,
				static function ( $tool ) use ( $scopes ): bool {
					$name  = is_object( $tool ) && method_exists( $tool, 'getName' ) ? (string) $tool->getName() : ( is_array( $tool ) ? (string) ( $tool['name'] ?? '' ) : '' );
					$class = Tools::class_of( $name );
					return null === $class || in_array( Tools::SCOPE[ $class ], $scopes, true );
				}
			)
		);
	}
}
