<?php
/**
 * Other plugins' abilities through Flareo's four tools (PR 4b-2). The site owner turns them on or off as a
 * whole and per plugin (by ability namespace). Read-only ones run under View; every other one is held for an
 * administrator's approval each time, whatever the bypass setting, and is refused under "Drafts only".
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in `p21_flareo_mcp_others`: { enabled: bool, off: list<namespace> }. New plugins start on.
 */
final class Others {

	public const OPTION = 'p21_flareo_mcp_others';

	/** Namespaces never passed through: Flareo's own, and the adapter's (its execute-ability would skip every gate). */
	private const NEVER = array( 'flareo', 'mcp-adapter' );

	/**
	 * Name => class for every other ability on the site, built once per request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $all = null;

	/**
	 * Hooks (Server::boot()).
	 */
	public static function hooks(): void {
		add_filter( 'p21_flareo_mcp_catalog', array( self::class, 'catalog' ) );
	}

	/**
	 * The stored choice.
	 *
	 * @return array{enabled: bool, off: list<string>}
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled' => (bool) ( $stored['enabled'] ?? true ),
			'off'     => array_values( array_filter( array_map( 'strval', (array) ( $stored['off'] ?? array() ) ), 'strlen' ) ),
		);
	}

	/**
	 * A partial update: enabled, and/or sources { namespace: bool }. Namespaces not on the site may be kept
	 * off (a plugin deactivated for a while comes back as it was).
	 *
	 * @param array<string, mixed> $input enabled, sources.
	 * @return array{enabled: bool, off: list<string>}|\WP_Error
	 */
	public static function update( array $input ) {
		$out = self::settings();
		if ( array_key_exists( 'enabled', $input ) ) {
			$out['enabled'] = (bool) $input['enabled'];
		}
		foreach ( (array) ( $input['sources'] ?? array() ) as $ns => $on ) {
			$ns = (string) $ns;
			if ( 1 !== preg_match( '/^[a-z0-9-]{1,64}$/', $ns ) || in_array( $ns, self::NEVER, true ) ) {
				return new \WP_Error(
					'invalid_setting',
					/* translators: %s: an ability namespace. */
					sprintf( __( 'Unknown plugin: %s.', 'flareo' ), $ns ),
					array(
						'status' => 400,
						'field'  => 'sources',
					)
				);
			}
			$out['off'] = array_values( array_diff( $out['off'], array( $ns ) ) );
			if ( ! $on ) {
				$out['off'][] = $ns;
			}
		}
		sort( $out['off'] );
		update_option( self::OPTION, $out, false );
		self::$all = null;
		return $out;
	}

	/**
	 * Every other plugin's ability on the site, name => class: readonly → view, destructive → permanent,
	 * anything else → edit. An ability that opts out of MCP (meta mcp.public false) is left out.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		if ( null !== self::$all ) {
			return self::$all;
		}
		$out = array();
		foreach ( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array() as $ability ) {
			$name = (string) $ability->get_name();
			if ( in_array( self::source( $name ), self::NEVER, true ) ) {
				continue;
			}
			$meta = (array) $ability->get_meta();
			if ( false === ( ( (array) ( $meta['mcp'] ?? array() ) )['public'] ?? null ) ) {
				continue;
			}
			$notes = (array) ( $meta['annotations'] ?? array() );
			// Destructive wins over readonly: an ability that says both is held, never run at once.
			$out[ $name ] = true === ( $notes['destructive'] ?? null ) ? 'permanent' : ( true === ( $notes['readonly'] ?? null ) ? 'view' : 'edit' );
		}
		ksort( $out );
		self::$all = $out;
		return $out;
	}

	/**
	 * Forget the built list (tests, or after the settings change).
	 */
	public static function reset(): void {
		self::$all = null;
	}

	/**
	 * An ability's plugin, as the checklist groups them: its namespace.
	 *
	 * @param string $name Ability name.
	 */
	public static function source( string $name ): string {
		return strtolower( (string) strstr( $name, '/', true ) );
	}

	/**
	 * The catalog filter: add the ones the site owner allows.
	 *
	 * @param array<string, string> $catalog name => class.
	 * @return array<string, string>
	 */
	public static function catalog( $catalog ): array {
		$catalog  = (array) $catalog;
		$settings = self::settings();
		if ( ! $settings['enabled'] ) {
			return $catalog;
		}
		foreach ( self::all() as $name => $class ) {
			if ( ! isset( $catalog[ $name ] ) && ! in_array( self::source( $name ), $settings['off'], true ) ) {
				$catalog[ $name ] = $class;
			}
		}
		return $catalog;
	}

	/**
	 * Whether an ability is another plugin's and allowed now (the gateway's catalog decides).
	 *
	 * @param string $name Ability name.
	 */
	public static function is_other( string $name ): bool {
		return isset( self::all()[ $name ] ) && isset( Gateway::catalog()[ $name ] );
	}

	/**
	 * Run one through the gateway (its gates already passed): a read runs now, anything else is held.
	 *
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $args Input.
	 * @return mixed|\WP_Error
	 */
	public static function execute( string $name, array $args ) {
		if ( 'view' === self::all()[ $name ] ) {
			$result = wp_get_ability( $name )->execute( self::input( $name, $args ) );
			return is_wp_error( $result ) ? $result : Mask::value( $result );
		}
		$ability = wp_get_ability( $name );
		return Approvals::hold(
			array(
				'ability'     => $name,
				'object_type' => 'ability',
				'object_id'   => 0,
				/* translators: 1: an ability label, 2: its name. */
				'summary'     => sprintf( __( 'Run “%1$s” (%2$s)', 'flareo' ), (string) $ability->get_label(), $name ),
				'args'        => $args,
				'before'      => array(
					'plugin'       => self::source( $name ),
					'plugin_label' => self::names()[ self::source( $name ) ] ?? self::source( $name ),
					'kind'         => 'permanent' === self::all()[ $name ] ? 'destructive' : 'write',
				),
			)
		);
	}

	/**
	 * Run an approved request (Tools::run_approved()), as the user who asked; the ability checks its own
	 * permissions again. Logged in place of the pending row; it can't be undone from Flareo.
	 *
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $args Input.
	 * @return mixed|\WP_Error
	 */
	public static function run( string $name, array $args ) {
		if ( ! self::is_other( $name ) || 'view' === self::all()[ $name ] ) {
			return new \WP_Error( 'unknown_ability', __( 'This request can no longer run.', 'flareo' ) );
		}
		if ( Mask::carries_placeholder( $args ) || isset( $args['_too_large'] ) ) {
			return new \WP_Error( 'cannot_run', __( 'The stored request is incomplete (a hidden or cut value), so it can\'t run.', 'flareo' ) );
		}
		$ability = wp_get_ability( $name );
		$result  = $ability->execute( self::input( $name, $args ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = Mask::value( $result );
		Tools::log(
			array(
				'ability'     => $name,
				'object_type' => 'ability',
				'object_id'   => 0,
				/* translators: 1: an ability label, 2: its name. */
				'summary'     => sprintf( __( 'Run “%1$s” (%2$s)', 'flareo' ), (string) $ability->get_label(), $name ),
				'after'       => is_array( $result ) ? $result : array( 'result' => $result ),
			)
		);
		return $result;
	}

	/**
	 * Input as the ability expects it: null when empty and the ability has no input schema (core refuses any
	 * input there), so its schema default applies.
	 *
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $args Input.
	 * @return array<string, mixed>|null
	 */
	private static function input( string $name, array $args ): ?array {
		return array() === $args && array() === (array) wp_get_ability( $name )->get_input_schema() ? null : $args;
	}

	/**
	 * The checklist (GET /admin/mcp/others): the switch, and each plugin with its abilities.
	 *
	 * @return array{enabled: bool, sources: list<array<string, mixed>>}
	 */
	public static function state(): array {
		$settings = self::settings();
		$names    = self::names();
		$sources  = array();
		foreach ( self::all() as $name => $class ) {
			$ns = self::source( $name );
			if ( ! isset( $sources[ $ns ] ) ) {
				$sources[ $ns ] = array(
					'id'        => $ns,
					'label'     => $names[ $ns ] ?? $ns,
					'on'        => ! in_array( $ns, $settings['off'], true ),
					'counts'    => array(
						'read'        => 0,
						'write'       => 0,
						'destructive' => 0,
					),
					'abilities' => array(),
				);
			}
			$ability = wp_get_ability( $name );
			$kind    = array(
				'view'      => 'read',
				'edit'      => 'write',
				'permanent' => 'destructive',
			)[ $class ];
			++$sources[ $ns ]['counts'][ $kind ];
			$sources[ $ns ]['abilities'][] = array(
				'name'        => $name,
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
				'kind'        => $kind,
			);
		}
		return array(
			'enabled' => $settings['enabled'],
			'sources' => array_values( $sources ),
		);
	}

	/**
	 * Plugin names by the namespace their abilities likely use: the plugin's folder or text domain.
	 *
	 * @return array<string, string>
	 */
	private static function names(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array( 'core' => 'WordPress' );
		foreach ( get_plugins() as $file => $data ) {
			foreach ( array( dirname( (string) $file ), (string) ( $data['TextDomain'] ?? '' ) ) as $key ) {
				$key = strtolower( $key );
				if ( '' !== $key && '.' !== $key && ! isset( $out[ $key ] ) ) {
					$out[ $key ] = (string) $data['Name'];
				}
			}
		}
		return $out;
	}
}
