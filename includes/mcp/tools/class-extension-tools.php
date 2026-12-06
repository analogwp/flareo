<?php
/**
 * Plugin and theme abilities: list; activate and deactivate a plugin, switch the theme (undoable); install
 * from WordPress.org and update (permanent: approval first). Never Flareo AI or the MCP Adapter themselves.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Mcp_Adapter;
use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins and themes.
 */
final class Extension_Tools extends Group {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$plugin = array( 'plugin' => self::text( 'The plugin: its slug (e.g. akismet) or file (akismet/akismet.php).', 200 ) );
		$theme  = array( 'theme' => self::text( 'The theme\'s slug (folder), e.g. twentytwentyfive.', 100 ) );
		$slug   = array( 'slug' => self::text( 'The WordPress.org slug, e.g. akismet.', 100 ) );
		return array(
			'flareo/plugins-list'      => self::needs(
				'activate_plugins',
				Tools::def(
					'view',
					__( 'List plugins', 'flareo' ),
					'List installed plugins: file, name, version, active, and whether an update is known (from WordPress\'s last update check).',
					array(),
					array(),
					array( self::class, 'plugins' )
				)
			),
			'flareo/plugin-activate'   => self::needs(
				'activate_plugins',
				Tools::def(
					'permanent',
					__( 'Activate a plugin', 'flareo' ),
					'Activate an installed plugin: its code runs from then on, and its activation step runs once. Waits for an administrator\'s approval. Undo deactivates it (what its activation did stays).',
					$plugin,
					array( 'plugin' ),
					array( self::class, 'activate' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/plugin-deactivate' => self::needs(
				'activate_plugins',
				Tools::def(
					'permanent',
					__( 'Deactivate a plugin', 'flareo' ),
					'Deactivate a plugin; its deactivation step runs (most keep their data). Waits for an administrator\'s approval. Undo activates it again. Flareo AI, the MCP Adapter and plugins others depend on can\'t be deactivated this way.',
					$plugin,
					array( 'plugin' ),
					array( self::class, 'deactivate' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/plugin-install'    => self::needs(
				'install_plugins',
				Tools::def(
					'permanent',
					__( 'Install a plugin', 'flareo' ),
					'Install a plugin from the WordPress.org directory (not activated). Waits for an administrator\'s approval.',
					$slug,
					array( 'slug' ),
					array( self::class, 'install_plugin' )
				)
			),
			'flareo/plugin-update'     => self::needs(
				'update_plugins',
				Tools::def(
					'permanent',
					__( 'Update a plugin', 'flareo' ),
					'Update an installed plugin to its latest version. Waits for an administrator\'s approval.',
					$plugin,
					array( 'plugin' ),
					array( self::class, 'update_plugin' )
				)
			),
			'flareo/themes-list'       => self::needs(
				'switch_themes',
				Tools::def(
					'view',
					__( 'List themes', 'flareo' ),
					'List installed themes: slug, name, version, active, block theme or not, and whether an update is known.',
					array(),
					array(),
					array( self::class, 'themes' )
				)
			),
			'flareo/theme-activate'    => self::needs(
				'switch_themes',
				Tools::def(
					'permanent',
					__( 'Switch the theme', 'flareo' ),
					'Switch to an installed theme. Waits for an administrator\'s approval. Undo switches back.',
					$theme,
					array( 'theme' ),
					array( self::class, 'switch_theme' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/theme-install'     => self::needs(
				'install_themes',
				Tools::def(
					'permanent',
					__( 'Install a theme', 'flareo' ),
					'Install a theme from the WordPress.org directory (not activated). Waits for an administrator\'s approval.',
					$slug,
					array( 'slug' ),
					array( self::class, 'install_theme' )
				)
			),
			'flareo/theme-update'      => self::needs(
				'update_themes',
				Tools::def(
					'permanent',
					__( 'Update a theme', 'flareo' ),
					'Update an installed theme to its latest version. Waits for an administrator\'s approval.',
					$theme,
					array( 'theme' ),
					array( self::class, 'update_theme' )
				)
			),
		);
	}

	/**
	 * Load what plugin and theme functions need.
	 */
	private static function admin_includes(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
	}

	/**
	 * The plugins that keep this connection alive.
	 *
	 * @return list<string> Plugin files.
	 */
	private static function protected_plugins(): array {
		return array( plugin_basename( P21_FLAREO_FILE ), Mcp_Adapter::BASENAME );
	}

	/**
	 * Whether a given slug or file names Flareo AI or the MCP Adapter (checked before the lookup: they may
	 * sit outside the plugins folder).
	 *
	 * @param string $given Slug or file.
	 */
	private static function is_protected( string $given ): bool {
		$given = trim( $given );
		foreach ( self::protected_plugins() as $kept ) {
			if ( $given === $kept || dirname( $kept ) === $given ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An installed plugin's file, from a slug or a file.
	 *
	 * @param string $given Slug or file.
	 * @return string|\WP_Error
	 */
	private static function plugin_file( string $given ) {
		self::admin_includes();
		$given = trim( $given );
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( $file === $given || dirname( $file ) === $given || ( '.' === dirname( $file ) && basename( $file, '.php' ) === $given ) ) {
				return $file;
			}
		}
		return self::not_found( __( 'installed plugin', 'flareo' ) );
	}

	/**
	 * Whether this site lets plugins write files (no DISALLOW_FILE_MODS, a direct filesystem).
	 *
	 * @return true|\WP_Error
	 */
	private static function file_mods() {
		self::admin_includes();
		if ( ! wp_is_file_mod_allowed( 'p21_flareo_mcp' ) ) {
			return new \WP_Error( 'file_mods_disabled', __( 'This site doesn\'t allow installing or updating plugins and themes (DISALLOW_FILE_MODS).', 'flareo' ), array( 'status' => 403 ) );
		}
		if ( 'direct' !== get_filesystem_method() ) {
			return new \WP_Error( 'filesystem', __( 'This site needs FTP details to install or update; do it in wp-admin instead.', 'flareo' ), array( 'status' => 409 ) );
		}
		return true;
	}

	/**
	 * List plugins.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plugins() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return self::forbidden( __( 'manage plugins', 'flareo' ) );
		}
		self::admin_includes();
		$updates = get_site_transient( 'update_plugins' );
		$out     = array();
		foreach ( get_plugins() as $file => $data ) {
			$out[] = array(
				'plugin'  => $file,
				'name'    => (string) $data['Name'],
				'version' => (string) $data['Version'],
				'active'  => is_plugin_active( $file ),
				'update'  => isset( $updates->response[ $file ] ) ? (string) $updates->response[ $file ]->new_version : null,
			);
		}
		return array( 'items' => $out );
	}

	/**
	 * Activate.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function activate( $input ) {
		$file = self::plugin_file( (string) ( (array) $input )['plugin'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! current_user_can( 'activate_plugin', $file ) ) {
			return self::forbidden( __( 'activate plugins', 'flareo' ) );
		}
		if ( is_plugin_active( $file ) ) {
			return array(
				'plugin' => $file,
				'active' => true,
			);
		}
		if ( is_multisite() && is_network_only_plugin( $file ) ) {
			return new \WP_Error( 'network', __( 'This plugin can only be activated for the whole network, in the network admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		/* translators: %s: a plugin name. */
		$summary = sprintf( __( 'Activate the plugin %s', 'flareo' ), (string) get_plugins()[ $file ]['Name'] );
		$held    = Tools::hold( self::held_row( 'flareo/plugin-activate', 'plugin', $summary, array( 'plugin' => $file ) ) );
		if ( null !== $held ) {
			return $held;
		}
		$done = activate_plugin( $file, '', false, false ); // Not silent: its activation step runs (tables, roles, rewrite rules).
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		Tools::log(
			array(
				'ability'     => 'flareo/plugin-activate',
				'object_type' => 'plugin',
				'object_id'   => 0,
				'summary'     => $summary,
				'args'        => array( 'plugin' => $file ),
				'before'      => array(
					'plugin' => $file,
					'active' => false,
				),
				'after'       => array(
					'plugin' => $file,
					'active' => true,
				),
			)
		);
		return array(
			'plugin' => $file,
			'active' => true,
		);
	}

	/**
	 * Deactivate.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function deactivate( $input ) {
		$given = trim( (string) ( (array) $input )['plugin'] );
		if ( self::is_protected( $given ) ) {
			return new \WP_Error( 'protected', __( 'Flareo AI and the MCP Adapter carry this connection, so they can\'t be deactivated from it. Do it in wp-admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		$file = self::plugin_file( $given );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( in_array( $file, self::protected_plugins(), true ) ) {
			return new \WP_Error( 'protected', __( 'Flareo AI and the MCP Adapter carry this connection, so they can\'t be deactivated from it. Do it in wp-admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		if ( ! current_user_can( 'deactivate_plugin', $file ) ) {
			return self::forbidden( __( 'deactivate plugins', 'flareo' ) );
		}
		if ( ! is_plugin_active( $file ) ) {
			return array(
				'plugin' => $file,
				'active' => false,
			);
		}
		if ( is_plugin_active_for_network( $file ) ) {
			return new \WP_Error( 'network', __( 'This plugin is active for the whole network; change it in the network admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		if ( class_exists( '\WP_Plugin_Dependencies' ) && \WP_Plugin_Dependencies::has_active_dependents( $file ) ) {
			return new \WP_Error( 'has_dependents', __( 'Other active plugins need this one. Deactivate them first.', 'flareo' ), array( 'status' => 409 ) );
		}
		/* translators: %s: a plugin name. */
		$summary = sprintf( __( 'Deactivate the plugin %s', 'flareo' ), (string) get_plugins()[ $file ]['Name'] );
		$held    = Tools::hold( self::held_row( 'flareo/plugin-deactivate', 'plugin', $summary, array( 'plugin' => $file ) ) );
		if ( null !== $held ) {
			return $held;
		}
		deactivate_plugins( $file, false, false );
		Tools::log(
			array(
				'ability'     => 'flareo/plugin-deactivate',
				'object_type' => 'plugin',
				'object_id'   => 0,
				'summary'     => $summary,
				'args'        => array( 'plugin' => $file ),
				'before'      => array(
					'plugin' => $file,
					'active' => true,
				),
				'after'       => array(
					'plugin' => $file,
					'active' => false,
				),
			)
		);
		return array(
			'plugin' => $file,
			'active' => false,
		);
	}

	/**
	 * Hold a permanent plugin or theme change, or say why it can't run.
	 *
	 * @param string               $ability Ability.
	 * @param string               $cap     Capability.
	 * @param string               $summary Summary.
	 * @param array<string, mixed> $input   Input.
	 * @param string               $type    plugin or theme.
	 * @return array<string, mixed>|\WP_Error|null Null: go on.
	 */
	private static function gate( string $ability, string $cap, string $summary, array $input, string $type ) {
		$mods = self::file_mods(); // First: with file changes off, WordPress also takes the capability away.
		if ( is_wp_error( $mods ) ) {
			return $mods;
		}
		if ( ! current_user_can( $cap ) ) {
			return self::forbidden( __( 'install or update plugins and themes', 'flareo' ) );
		}
		return Tools::hold( self::held_row( $ability, $type, $summary, $input ) );
	}

	/**
	 * A held request's row.
	 *
	 * @param string               $ability Ability.
	 * @param string               $type    plugin or theme.
	 * @param string               $summary Summary.
	 * @param array<string, mixed> $input   Input.
	 * @return array<string, mixed>
	 */
	private static function held_row( string $ability, string $type, string $summary, array $input ): array {
		return array(
			'ability'     => $ability,
			'object_type' => $type,
			'object_id'   => 0,
			'summary'     => $summary,
			'args'        => $input,
		);
	}

	/**
	 * Whether a package comes from WordPress.org (plugins_api and themes_api answers can be filtered).
	 *
	 * @param string $url Download link.
	 * @return true|\WP_Error
	 */
	private static function from_wporg( string $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || 'downloads.wordpress.org' !== strtolower( (string) ( $parts['host'] ?? '' ) ) ) {
			return new \WP_Error( 'not_wporg', __( 'Only packages from downloads.wordpress.org can be installed this way.', 'flareo' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Run an upgrader quietly and give its result.
	 *
	 * @param callable $run ( WP_Upgrader_Skin $skin ) => mixed.
	 * @return true|\WP_Error
	 */
	private static function upgrade( callable $run ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		self::admin_includes();
		$skin   = new \WP_Ajax_Upgrader_Skin();
		$result = $run( $skin );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return $skin->get_errors();
		}
		return $result ? true : new \WP_Error( 'failed', __( 'WordPress couldn\'t finish it. Try it in wp-admin to see why.', 'flareo' ) );
	}

	/**
	 * Install a plugin from WordPress.org (permanent).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function install_plugin( $input ) {
		$input = (array) $input;
		$slug  = sanitize_key( (string) $input['slug'] );
		/* translators: %s: a plugin slug. */
		$summary = sprintf( __( 'Install the plugin %s from WordPress.org', 'flareo' ), $slug );
		$held    = self::gate( 'flareo/plugin-install', 'install_plugins', $summary, $input, 'plugin' );
		if ( null !== $held ) {
			return $held;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array( 'sections' => false ),
			)
		);
		if ( is_wp_error( $api ) ) {
			return new \WP_Error( 'not_found', __( 'There is no plugin with that slug on WordPress.org.', 'flareo' ), array( 'status' => 404 ) );
		}
		$from = self::from_wporg( (string) ( $api->download_link ?? '' ) );
		if ( is_wp_error( $from ) ) {
			return $from;
		}
		$done = self::upgrade( static fn( $skin ) => ( new \Plugin_Upgrader( $skin ) )->install( $api->download_link ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		Tools::log(
			array(
				'ability'     => 'flareo/plugin-install',
				'object_type' => 'plugin',
				'object_id'   => 0,
				'summary'     => $summary,
				'after'       => array(
					'slug'    => $slug,
					'version' => (string) $api->version,
				),
			)
		);
		return array(
			'installed' => $slug,
			'version'   => (string) $api->version,
			'active'    => false,
		);
	}

	/**
	 * Update a plugin (permanent).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_plugin( $input ) {
		$input = (array) $input;
		$file  = self::is_protected( (string) $input['plugin'] ) ? plugin_basename( P21_FLAREO_FILE ) : self::plugin_file( (string) $input['plugin'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( self::is_protected( $file ) ) {
			return new \WP_Error( 'protected', __( 'Flareo AI and the MCP Adapter carry this connection, so they can\'t be updated from it. Update them in wp-admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		$known = get_site_transient( 'update_plugins' );
		if ( ! isset( $known->response[ $file ] ) ) {
			return new \WP_Error( 'up_to_date', __( 'WordPress knows of no update for this plugin (as of its last update check).', 'flareo' ), array( 'status' => 409 ) );
		}
		$package = (string) ( $known->response[ $file ]->package ?? '' );
		if ( '' !== $package && is_wp_error( self::from_wporg( $package ) ) ) {
			return new \WP_Error( 'not_wporg', __( 'This plugin updates from somewhere other than WordPress.org; update it in wp-admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		$before = (string) get_plugins()[ $file ]['Version'];
		/* translators: %s: a plugin name. */
		$summary = sprintf( __( 'Update the plugin %s', 'flareo' ), (string) get_plugins()[ $file ]['Name'] );
		$held    = self::gate( 'flareo/plugin-update', 'update_plugins', $summary, $input, 'plugin' );
		if ( null !== $held ) {
			return $held;
		}
		wp_update_plugins();
		$done = self::upgrade( static fn( $skin ) => ( new \Plugin_Upgrader( $skin ) )->upgrade( $file ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		wp_clean_plugins_cache();
		$after = (string) ( get_plugins()[ $file ]['Version'] ?? '' );
		Tools::log(
			array(
				'ability'     => 'flareo/plugin-update',
				'object_type' => 'plugin',
				'object_id'   => 0,
				'summary'     => $summary,
				'before'      => array( 'version' => $before ),
				'after'       => array( 'version' => $after ),
			)
		);
		return array(
			'plugin'  => $file,
			'from'    => $before,
			'version' => $after,
		);
	}

	/**
	 * List themes.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function themes() {
		if ( ! current_user_can( 'switch_themes' ) ) {
			return self::forbidden( __( 'manage themes', 'flareo' ) );
		}
		$updates = get_site_transient( 'update_themes' );
		$active  = get_stylesheet();
		$out     = array();
		foreach ( wp_get_themes() as $slug => $theme ) {
			$out[] = array(
				'theme'   => (string) $slug,
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'active'  => $active === $slug,
				'block'   => $theme->is_block_theme(),
				'update'  => isset( $updates->response[ $slug ]['new_version'] ) ? (string) $updates->response[ $slug ]['new_version'] : null,
			);
		}
		return array( 'items' => $out );
	}

	/**
	 * Switch the theme.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function switch_theme( $input ) {
		if ( ! current_user_can( 'switch_themes' ) ) {
			return self::forbidden( __( 'switch themes', 'flareo' ) );
		}
		$theme = wp_get_theme( sanitize_file_name( (string) ( (array) $input )['theme'] ) );
		if ( ! $theme->exists() || ! $theme->is_allowed() ) {
			return self::not_found( __( 'installed theme', 'flareo' ) );
		}
		if ( $theme->errors() ) {
			return new \WP_Error( 'broken_theme', __( 'That theme is broken or missing its parent.', 'flareo' ), array( 'status' => 400 ) );
		}
		$before = get_stylesheet();
		if ( $before === $theme->get_stylesheet() ) {
			return array( 'theme' => $before );
		}
		/* translators: %s: a theme name. */
		$summary = sprintf( __( 'Switch the theme to %s', 'flareo' ), (string) $theme->get( 'Name' ) );
		$held    = Tools::hold( self::held_row( 'flareo/theme-activate', 'theme', $summary, array( 'theme' => $theme->get_stylesheet() ) ) );
		if ( null !== $held ) {
			return $held;
		}
		switch_theme( $theme->get_stylesheet() );
		Tools::log(
			array(
				'ability'     => 'flareo/theme-activate',
				'object_type' => 'theme',
				'object_id'   => 0,
				'summary'     => $summary,
				'before'      => array( 'theme' => $before ),
				'after'       => array( 'theme' => $theme->get_stylesheet() ),
			)
		);
		return array( 'theme' => $theme->get_stylesheet() );
	}

	/**
	 * Install a theme from WordPress.org (permanent).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function install_theme( $input ) {
		$input = (array) $input;
		$slug  = sanitize_key( (string) $input['slug'] );
		/* translators: %s: a theme slug. */
		$summary = sprintf( __( 'Install the theme %s from WordPress.org', 'flareo' ), $slug );
		$held    = self::gate( 'flareo/theme-install', 'install_themes', $summary, $input, 'theme' );
		if ( null !== $held ) {
			return $held;
		}
		$api = themes_api(
			'theme_information',
			array(
				'slug'   => $slug,
				'fields' => array( 'sections' => false ),
			)
		);
		if ( is_wp_error( $api ) ) {
			return new \WP_Error( 'not_found', __( 'There is no theme with that slug on WordPress.org.', 'flareo' ), array( 'status' => 404 ) );
		}
		$from = self::from_wporg( (string) ( $api->download_link ?? '' ) );
		if ( is_wp_error( $from ) ) {
			return $from;
		}
		$done = self::upgrade( static fn( $skin ) => ( new \Theme_Upgrader( $skin ) )->install( $api->download_link ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		Tools::log(
			array(
				'ability'     => 'flareo/theme-install',
				'object_type' => 'theme',
				'object_id'   => 0,
				'summary'     => $summary,
				'after'       => array(
					'slug'    => $slug,
					'version' => (string) $api->version,
				),
			)
		);
		return array(
			'installed' => $slug,
			'version'   => (string) $api->version,
			'active'    => false,
		);
	}

	/**
	 * Update a theme (permanent).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_theme( $input ) {
		$input = (array) $input;
		$theme = wp_get_theme( sanitize_file_name( (string) $input['theme'] ) );
		if ( ! $theme->exists() ) {
			return self::not_found( __( 'installed theme', 'flareo' ) );
		}
		$slug  = $theme->get_stylesheet();
		$known = get_site_transient( 'update_themes' );
		if ( ! isset( $known->response[ $slug ] ) ) {
			return new \WP_Error( 'up_to_date', __( 'WordPress knows of no update for this theme (as of its last update check).', 'flareo' ), array( 'status' => 409 ) );
		}
		$package = (string) ( $known->response[ $slug ]['package'] ?? '' );
		if ( '' !== $package && is_wp_error( self::from_wporg( $package ) ) ) {
			return new \WP_Error( 'not_wporg', __( 'This theme updates from somewhere other than WordPress.org; update it in wp-admin.', 'flareo' ), array( 'status' => 403 ) );
		}
		$before = (string) $theme->get( 'Version' );
		/* translators: %s: a theme name. */
		$summary = sprintf( __( 'Update the theme %s', 'flareo' ), (string) $theme->get( 'Name' ) );
		$held    = self::gate( 'flareo/theme-update', 'update_themes', $summary, $input, 'theme' );
		if ( null !== $held ) {
			return $held;
		}
		wp_update_themes();
		$done = self::upgrade( static fn( $skin ) => ( new \Theme_Upgrader( $skin ) )->upgrade( $slug ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		wp_clean_themes_cache();
		$after = (string) wp_get_theme( $slug )->get( 'Version' );
		Tools::log(
			array(
				'ability'     => 'flareo/theme-update',
				'object_type' => 'theme',
				'object_id'   => 0,
				'summary'     => $summary,
				'before'      => array( 'version' => $before ),
				'after'       => array( 'version' => $after ),
			)
		);
		return array(
			'theme'   => $slug,
			'from'    => $before,
			'version' => $after,
		);
	}

	/**
	 * Undo an activation, a deactivation or a theme switch.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		self::admin_includes();
		$before = (array) $row['before_data'];
		$after  = (array) $row['after_data'];
		if ( 'flareo/theme-activate' === $row['ability'] ) {
			if ( ! current_user_can( 'switch_themes' ) ) {
				return self::forbidden( __( 'switch themes', 'flareo' ) );
			}
			$ok = self::unchanged( array( 'theme' => get_stylesheet() ), $after, $force );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			if ( ! wp_get_theme( (string) $before['theme'] )->exists() ) {
				return new \WP_Error( 'gone', __( 'Couldn\'t undo: the earlier theme was deleted.', 'flareo' ), array( 'status' => 410 ) );
			}
			switch_theme( (string) $before['theme'] );
			return true;
		}
		$file = (string) $before['plugin'];
		if ( ! isset( get_plugins()[ $file ] ) ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the plugin was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		$ok = self::unchanged(
			array(
				'plugin' => $file,
				'active' => is_plugin_active( $file ),
			),
			$after,
			$force
		);
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! empty( $before['active'] ) ) {
			if ( ! current_user_can( 'activate_plugin', $file ) ) {
				return self::forbidden( __( 'activate plugins', 'flareo' ) );
			}
			$done = activate_plugin( $file, '', false, false );
			return is_wp_error( $done ) ? $done : true;
		}
		if ( in_array( $file, self::protected_plugins(), true ) || ! current_user_can( 'deactivate_plugin', $file ) ) {
			return self::forbidden( __( 'deactivate this plugin', 'flareo' ) );
		}
		deactivate_plugins( $file, false, false );
		return true;
	}
}
