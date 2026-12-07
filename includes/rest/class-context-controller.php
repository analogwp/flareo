<?php
/**
 * Context → Abilities (D19): a read-only list of the abilities Flareo ships. Core route; the abilities
 * themselves are MCP Server code in 1.1, so with MCP off the list is empty (the app draws the off card).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Rest;

use P21\Flareo\Features;
use P21\Flareo\Mcp\Gateway;
use P21\Flareo\Mcp\Others;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * GET /p21-flareo/v1/admin/context/abilities.
 */
final class Context_Controller {

	/** Each tool group's area on the Abilities tab (the posts set is 'posts', except site-info). */
	public const AREAS = array(
		'Media_Tools'     => 'media',
		'Term_Tools'      => 'terms',
		'Menu_Tools'      => 'menus',
		'Comment_Tools'   => 'comments',
		'User_Tools'      => 'users',
		'Post_Meta_Tools' => 'posts',
		'Option_Tools'    => 'site',
		'Extension_Tools' => 'plugins',
		'Woo_Tools'       => 'woo',
		'Chatbot_Tools'   => 'chatbot',
		'Skill_Tools'     => 'skills', // D36: "Skills & rules".
	);

	/**
	 * Routes, from Plugin::register_routes(): manage_options and the REST nonce, as every Flareo admin route.
	 */
	public static function routes(): void {
		register_rest_route(
			Plugin::REST_NS,
			'/admin/context/abilities',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'abilities' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	/**
	 * Who may.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET: { items: [{ name, label, description, area, readonly, plugin? }], mcp, assistant }. Only the groups
	 * available on this site (WooCommerce, the chatbot) are listed, then other plugins' abilities that the
	 * site allows (area other, with their plugin: D24's sub-rows). readonly: what a Read connection can run (D22).
	 */
	public static function abilities(): \WP_REST_Response {
		$mcp = Features::loaded( 'mcp' );
		return new \WP_REST_Response(
			array(
				'items'     => $mcp ? self::items() : array(),
				'mcp'       => $mcp,
				'assistant' => Features::loaded( 'assistant' ),
			)
		);
	}

	/**
	 * The rows: Flareo's in the order the tools are defined, then other plugins' by name.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function items(): array {
		$areas = array();
		foreach ( Tools::groups() as $group ) {
			$short = substr( (string) strrchr( '\\' . $group, '\\' ), 1 );
			foreach ( array_keys( $group::defs() ) as $name ) {
				$areas[ $name ] = self::AREAS[ $short ] ?? 'other';
			}
		}
		$items = array();
		foreach ( Tools::defs() as $name => $def ) {
			$items[] = array(
				'name'        => (string) $name,
				'label'       => (string) $def['label'],
				'description' => (string) $def['description'],
				'area'        => $areas[ $name ] ?? ( 'flareo/site-info' === $name ? 'site' : 'posts' ),
				'readonly'    => 'view' === $def['class'],
			);
		}
		$plugins = array_column( Others::state()['sources'], 'label', 'id' );
		foreach ( Gateway::catalog() as $name => $class ) {
			if ( ! Others::is_other( (string) $name ) ) {
				continue;
			}
			$ability = wp_get_ability( (string) $name );
			$source  = Others::source( (string) $name );
			$items[] = array(
				'name'        => (string) $name,
				'label'       => $ability ? (string) $ability->get_label() : (string) $name,
				'description' => $ability ? (string) $ability->get_description() : '',
				'area'        => 'other',
				'readonly'    => 'view' === $class,
				'plugin'      => array(
					'id'    => $source,
					'label' => (string) ( $plugins[ $source ] ?? $source ),
				),
			);
		}
		return $items;
	}
}
