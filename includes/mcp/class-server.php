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
 * Registers the server with the adapter: four tools (D14, Gateway), every capability behind them an ability.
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
		Gateway::hooks();
		Others::hooks();
		add_action( 'mcp_adapter_init', array( self::class, 'register' ) );
		add_filter( 'mcp_adapter_pre_tool_call', array( self::class, 'guard' ), 10, 4 );
	}

	/**
	 * The server: the four gateway tools only (D14).
	 *
	 * @param \WP\MCP\Core\McpAdapter $adapter The adapter.
	 */
	public static function register( $adapter ): void {
		$adapter->create_server(
			self::ID,
			self::NS,
			self::ROUTE,
			'Flareo AI',
			Gateway::instructions(), // The adapter sends the description as the server's instructions.
			P21_FLAREO_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			null,
			array_values( Gateway::TOOLS ),
			array(),
			array(),
			array( self::class, 'can_connect' )
		);
	}

	/**
	 * Whether the request was refused because of how it signed in (OAuth::challenge() makes that a 401).
	 *
	 * @var bool
	 */
	private static bool $untrusted = false;

	/**
	 * Who may use the endpoint (D18, default deny): a request signed in by a Flareo OAuth token, an Application
	 * Password or WP-CLI, by a user who may connect apps.
	 */
	public static function can_connect(): bool {
		if ( ! Context::trusted() ) {
			self::$untrusted = true;
			return false;
		}
		return current_user_can( Caps::CONNECT );
	}

	/**
	 * Whether can_connect() refused this request's sign-in.
	 */
	public static function untrusted(): bool {
		return self::$untrusted;
	}

	/**
	 * Forget it (tests).
	 */
	public static function reset(): void {
		self::$untrusted = false;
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
	 * Before a tool runs on Flareo's server: only the four gateway tools, and no masked value in the arguments.
	 * The rest of the gates (access, role, drafts only) are in execute-ability (Gateway::execute()).
	 *
	 * @param mixed  $args      Tool arguments.
	 * @param string $tool_name Tool name.
	 * @param mixed  $tool      The MCP tool.
	 * @param mixed  $server    The MCP server.
	 * @return mixed The arguments, or a WP_Error that stops the call.
	 */
	public static function guard( $args, $tool_name, $tool, $server ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The hook passes it.
		if ( ! self::ours( $server ) ) {
			return $args;
		}
		if ( ! isset( Gateway::TOOLS[ (string) $tool_name ] ) ) {
			return new \WP_Error( 'unknown_tool', __( 'This server has four tools: get-started, discover-abilities, get-ability-info and execute-ability.', 'flareo' ) );
		}
		if ( Mask::carries_placeholder( $args ) ) {
			return new \WP_Error( 'masked_value', __( 'The input contains a hidden value. Hidden values can\'t be written back.', 'flareo' ) );
		}
		return $args;
	}
}
