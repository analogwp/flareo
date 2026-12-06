<?php
/**
 * MCP capabilities (PLAN-MCP §6): connect an app; manage every app and the change log.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Meta capabilities mapped at check time, never stored in roles (nothing to clean up on uninstall). A
 * site can change who may do what with the `map_meta_cap` filter.
 */
final class Caps {

	/** Connect an AI app that acts as you: anyone who can write posts. */
	public const CONNECT = 'p21_flareo_mcp_connect';

	/** See and revoke every app, the whole change log and the MCP settings: administrators. */
	public const MANAGE = 'p21_flareo_mcp_manage';

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map' ), 10, 2 );
	}

	/**
	 * Map the two capabilities onto core ones.
	 *
	 * @param string[] $caps Primitive caps.
	 * @param string   $cap  The capability checked.
	 * @return string[]
	 */
	public static function map( $caps, $cap ): array {
		if ( self::CONNECT === $cap ) {
			return array( 'edit_posts' );
		}
		if ( self::MANAGE === $cap ) {
			return array( 'manage_options' );
		}
		return (array) $caps;
	}
}
