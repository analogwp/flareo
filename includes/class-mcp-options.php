<?php
/**
 * MCP Server settings (D3, design §1b Safety card). Core: the adapter's default-server switch must hold
 * while the MCP module is off too.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * One option, `p21_flareo_mcp`, not autoloaded except for what every request reads.
 */
final class Mcp_Options {

	public const OPTION = 'p21_flareo_mcp';

	/** Change-log retention choices, in days (design: 30 days · 90 days · 1 year). */
	public const RETENTION = array( 30, 90, 365 );

	/** The change log keeps at most this many rows, whatever the retention (PLAN-MCP D3). */
	public const MAX_ROWS = 10000;

	public const DEFAULTS = array(
		'default_server'   => false, // D1 amended: the adapter's own server stays off unless the admin allows it.
		'bypass_approvals' => false, // D3: permanent changes wait for an admin; still logged when on.
		'retention_days'   => 90,
		'rate_per_minute'  => 60, // Per connected app.
	);

	/**
	 * Every setting, stored over the defaults.
	 *
	 * @return array{default_server: bool, bypass_approvals: bool, retention_days: int, rate_per_minute: int}
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = self::DEFAULTS;
		foreach ( is_array( $stored ) ? $stored : array() as $key => $value ) {
			if ( array_key_exists( $key, $out ) ) {
				$out[ $key ] = is_bool( self::DEFAULTS[ $key ] ) ? (bool) $value : (int) $value;
			}
		}
		return $out;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key of DEFAULTS.
	 * @return bool|int
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * A partial update, validated. Unknown keys are refused, so a typo never looks saved.
	 *
	 * @param array<string, mixed> $input Fields.
	 * @return array<string, bool|int>|\WP_Error The new settings.
	 */
	public static function update( array $input ) {
		$out = self::all();
		foreach ( $input as $key => $value ) {
			if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
				return self::error( (string) $key, __( 'Unknown setting.', 'flareo' ) );
			}
			if ( is_bool( self::DEFAULTS[ $key ] ) ) {
				$bool = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null === $bool ) {
					return self::error( $key, __( 'Use true or false.', 'flareo' ) );
				}
				$out[ $key ] = $bool;
				continue;
			}
			$int = filter_var( $value, FILTER_VALIDATE_INT );
			if ( 'retention_days' === $key && ! in_array( $int, self::RETENTION, true ) ) {
				return self::error( $key, __( 'Keep the change log for 30, 90 or 365 days.', 'flareo' ) );
			}
			if ( 'rate_per_minute' === $key && ( false === $int || $int < 1 || $int > 600 ) ) {
				return self::error( $key, __( 'Requests per minute is a whole number from 1 to 600.', 'flareo' ) );
			}
			$out[ $key ] = (int) $int;
		}
		update_option( self::OPTION, $out, false );
		return $out;
	}

	/**
	 * A field error, as Settings::update() returns them.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function error( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'invalid_setting',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
