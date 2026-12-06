<?php
/**
 * The WordPress.org MCP Adapter plugin, a soft dependency (PLAN-MCP §19, D1 amended). Core: the
 * default-server filter holds whatever the MCP module's state.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the adapter is there and new enough, and its default server off unless the admin allows it.
 * Flareo never installs, updates or removes the adapter by itself: the admin clicks Install (core's
 * POST /wp/v2/plugins), Update links to WordPress's updates screen, uninstall leaves it.
 */
final class Mcp_Adapter {

	/** The adapter's real plugin basename on WordPress.org. */
	public const BASENAME = 'mcp-adapter/mcp-adapter.php';

	/** Its wp.org slug, for core's installer. */
	public const SLUG = 'mcp-adapter';

	/** The version Flareo is tested with. Older: the endpoint stays off. Newer: a soft note. */
	public const TESTED = '0.7.2';

	/**
	 * Hooks (Core).
	 */
	public static function hooks(): void {
		// The adapter reads it on init / rest_api_init (McpAdapter::is_default_server_enabled, since 0.3.0).
		add_filter( 'mcp_adapter_create_default_server', array( self::class, 'default_server' ), 20 );
	}

	/**
	 * The adapter's default server publishes every plugin's public abilities: off unless the admin allows it
	 * on the Connect tab. Flareo can't hold it off once Flareo itself is deactivated (said in the readme).
	 *
	 * @param mixed $create The adapter's default (true).
	 */
	public static function default_server( $create ): bool {
		return (bool) $create && (bool) Mcp_Options::get( 'default_server' );
	}

	/**
	 * Tests only: pretend this adapter version is running ('' for none); null for the real one.
	 *
	 * @var string|null
	 */
	private static ?string $simulated = null;

	/**
	 * Tests only.
	 *
	 * @param string|null $version A version, '' for no adapter, null for the real state.
	 */
	public static function simulate( ?string $version ): void {
		self::$simulated = $version;
	}

	/**
	 * The running adapter's version, or '' when it isn't loaded. Cheap: no plugin header reads.
	 */
	public static function running_version(): string {
		if ( null !== self::$simulated ) {
			return self::$simulated;
		}
		if ( ! class_exists( \WP\MCP\Core\McpAdapter::class ) ) {
			return '';
		}
		$const = \WP\MCP\Core\McpAdapter::class . '::VERSION';
		return defined( $const ) ? (string) constant( $const ) : ( defined( 'WP_MCP_VERSION' ) ? (string) constant( 'WP_MCP_VERSION' ) : '' );
	}

	/**
	 * Whether Flareo's MCP endpoint may run: the adapter is loaded and at least the tested version.
	 */
	public static function ready(): bool {
		$version = self::running_version();
		return '' !== $version && version_compare( $version, self::TESTED, '>=' );
	}

	/**
	 * The adapter's state for the admin (reads plugin headers: admin screens only).
	 *
	 * @return array{status: string, version: string, tested: string, can_install: bool, can_activate: bool, file_mods: bool, update_url: string}
	 *   status: absent (not installed) · inactive · old (endpoint off, update it) · ok · newer (works, soft note).
	 */
	public static function state(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$version = isset( $plugins[ self::BASENAME ] ) ? (string) $plugins[ self::BASENAME ]['Version'] : '';
		$running = self::running_version();
		if ( '' === $version ) {
			$status = '' !== $running ? self::compare( $running ) : 'absent'; // Loaded another way (mu-plugin, Composer).
		} elseif ( ! is_plugin_active( self::BASENAME ) && '' === $running ) {
			$status = 'inactive';
		} else {
			$status = self::compare( '' !== $running ? $running : $version );
		}
		return array(
			'status'       => $status,
			'version'      => '' !== $running ? $running : $version,
			'tested'       => self::TESTED,
			'can_install'  => current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' ),
			'can_activate' => current_user_can( 'activate_plugins' ),
			// DISALLOW_FILE_MODS also takes install_plugins away: this tells "installs are off here" from "no permission".
			'file_mods'    => wp_is_file_mod_allowed( 'flareo_mcp_adapter' ),
			'update_url'   => self_admin_url( 'update-core.php' ),
		);
	}

	/**
	 * Old, ok or newer, against the tested version.
	 *
	 * @param string $version A version.
	 */
	private static function compare( string $version ): string {
		$cmp = version_compare( $version, self::TESTED );
		return $cmp < 0 ? 'old' : ( 0 === $cmp ? 'ok' : 'newer' );
	}
}
