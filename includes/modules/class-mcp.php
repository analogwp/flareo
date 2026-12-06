<?php
/**
 * The MCP Server module (D11). Its server, OAuth and tools land with PR 4; until then the switch is
 * stored and the module loads nothing else.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Loaded by Features::boot() only while MCP Server is on.
 */
final class Mcp {

	/**
	 * The module's hooks (none yet).
	 */
	public static function boot(): void {
	}

	/**
	 * Stop every job (none yet). PR 4: decline pending approvals, end sessions.
	 */
	public static function stop(): void {
	}
}
