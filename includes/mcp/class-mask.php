<?php
/**
 * Secret masking on every MCP read and in the change log (PLAN-MCP D3).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Any field whose name marks it as a password, secret, token, key, salt or session is replaced by a
 * placeholder, at any depth. A tool refuses input that carries the placeholder, so a masked value can
 * never be written back over the real one.
 */
final class Mask {

	public const PLACEHOLDER = '[hidden by Flareo AI]';

	/** Field names that hold secrets. "key" alone or as a suffix (api_key, license-key), not "keyword". */
	private const PATTERN = '/(pass(word|wd)?|secret|token|(^|[_-])key$|^key[_-]|api[_-]?key|salt|session|nonce|auth(?!or)|credential|private)/i';

	/**
	 * Whether a field name holds a secret.
	 *
	 * @param string $name Field name.
	 */
	public static function secret_name( string $name ): bool {
		return 1 === preg_match( self::PATTERN, $name );
	}

	/**
	 * A copy with every secret field replaced.
	 *
	 * @param mixed $value Data.
	 * @return mixed
	 */
	public static function value( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $k => $v ) {
			$value[ $k ] = is_string( $k ) && self::secret_name( $k ) && null !== $v && '' !== $v ? self::PLACEHOLDER : self::value( $v );
		}
		return $value;
	}

	/**
	 * Whether input carries the placeholder anywhere (a masked value being written back).
	 *
	 * @param mixed $value Input.
	 */
	public static function carries_placeholder( $value ): bool {
		if ( is_string( $value ) ) {
			return str_contains( $value, self::PLACEHOLDER );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				if ( self::carries_placeholder( $v ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
