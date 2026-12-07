<?php
/**
 * A group of abilities beyond the posts set (PR 4b, PR 5). Each group lists its definitions (Tools::def());
 * Tools registers them, Gateway lists and runs them (D14).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers for the groups.
 */
abstract class Group {

	/**
	 * The group's abilities: name => Tools::def().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract public static function defs(): array;

	/**
	 * Whether the group exists on this site (a plugin it needs, a module).
	 */
	public static function available(): bool {
		return true;
	}

	/**
	 * A definition whose ability needs a capability (discover lists it, and execute runs it, only for roles
	 * that have it). The object checks inside the callback still apply.
	 *
	 * @param string               $cap Capability.
	 * @param array<string, mixed> $def Tools::def().
	 * @return array<string, mixed>
	 */
	protected static function needs( string $cap, array $def ): array {
		$def['cap'] = $cap;
		return $def;
	}

	/**
	 * The paging properties every list takes.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function paging(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => Tools::PAGE_MAX,
				'default' => 20,
			),
		);
	}

	/**
	 * Page and size from the input.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{0: int, 1: int} Page, per page.
	 */
	protected static function page( array $input ): array {
		return array( max( 1, (int) ( $input['page'] ?? 1 ) ), min( Tools::PAGE_MAX, max( 1, (int) ( $input['per_page'] ?? 20 ) ) ) );
	}

	/**
	 * A list answer.
	 *
	 * @param list<array<string, mixed>> $items Items.
	 * @param int                        $total Total.
	 * @param int                        $page  Page.
	 * @param int                        $per   Per page.
	 * @return array<string, mixed>
	 */
	protected static function listing( array $items, int $total, int $page, int $per ): array {
		return array(
			'items'     => $items,
			'total'     => $total,
			'page'      => $page,
			'next_page' => $page * $per < $total ? $page + 1 : null,
		);
	}

	/**
	 * The refusal for a missing capability.
	 *
	 * @param string $what What the user can't do, e.g. "manage menus".
	 */
	protected static function forbidden( string $what ): \WP_Error {
		/* translators: %s: what the user can't do, e.g. "manage menus". */
		return new \WP_Error( 'forbidden', sprintf( __( 'Your account on this site can\'t %s.', 'flareo' ), $what ), array( 'status' => 403 ) );
	}

	/**
	 * The error for an object that isn't there.
	 *
	 * @param string $what What, e.g. "comment".
	 */
	protected static function not_found( string $what ): \WP_Error {
		/* translators: %s: what is missing, e.g. "comment". */
		return new \WP_Error( 'not_found', sprintf( __( 'That %s doesn\'t exist.', 'flareo' ), $what ), array( 'status' => 404 ) );
	}

	/**
	 * An integer property.
	 *
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	protected static function id( string $description = 'The ID.' ): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		);
	}

	/**
	 * A string property.
	 *
	 * @param string $description Description.
	 * @param int    $max         Max length.
	 * @return array<string, mixed>
	 */
	protected static function text( string $description, int $max = 0 ): array {
		$p = array(
			'type'        => 'string',
			'description' => $description,
		);
		if ( $max > 0 ) {
			$p['maxLength'] = $max;
		}
		return $p;
	}

	/**
	 * The undo for a change logged with a closure-free plan: the group's own undo callback name.
	 *
	 * @param string $method Static method on the group.
	 * @return callable
	 */
	protected static function undoer( string $method ): callable {
		return array( static::class, $method );
	}

	/**
	 * The log row's summary-only "undone" log, written by Tools::undo() when the handler returns true.
	 * A conflict check: the object's current state must equal what the change left, unless forced.
	 *
	 * @param mixed $now   Current state (comparable).
	 * @param mixed $after The state after the change.
	 * @param bool  $force Undo anyway.
	 * @return true|\WP_Error
	 */
	protected static function unchanged( $now, $after, bool $force ) {
		if ( $force || $now == $after ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Arrays from JSON vs live: same values, maybe other scalar types.
			return true;
		}
		return new \WP_Error( 'conflict', __( 'It was changed again after this change. Undo anyway to put back the earlier version.', 'flareo' ), array( 'status' => 409 ) );
	}
}
