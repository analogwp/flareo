<?php
/**
 * Custom fields (post meta) abilities (D31): list, get, update and delete one post's custom fields.
 * WordPress decides which keys a user may change (edit_post plus map_meta_cap's edit/add/delete_post_meta,
 * so protected `_keys` work exactly as WordPress allows). Values are JSON: stored serialized PHP is read
 * without objects, and a serialized PHP string is never written (object injection). Secret-looking values
 * are masked.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Post meta.
 */
final class Post_Meta_Tools extends Group {

	/** Keys per update or delete call (the bulk cap). */
	public const MAX_KEYS = 50;

	/** Shown for a stored PHP object: it is never rebuilt. */
	public const OBJECT = '[PHP object]';

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$key = self::text( 'The custom field\'s key (meta key).', 255 );
		return array(
			'flareo/post-meta-list'   => Tools::def(
				'view',
				__( 'List a post\'s custom fields', 'flareo' ),
				'Lists one post\'s custom fields (post meta): every key with its values as JSON. Values under keys that look secret (like api_key, token, secret or password) are masked.',
				array( 'id' => self::id( 'The post ID.' ) ) + self::paging(),
				array( 'id' ),
				array( self::class, 'items' )
			),
			'flareo/post-meta-get'    => Tools::def(
				'view',
				__( 'Get a custom field', 'flareo' ),
				'One custom field of a post: `value` when the key has one value, or `values` when it has several. Values are JSON; values under keys that look secret (like api_key, token, secret or password) are masked.',
				array(
					'id'  => self::id( 'The post ID.' ),
					'key' => $key,
				),
				array( 'id', 'key' ),
				array( self::class, 'get' )
			),
			'flareo/post-meta-update' => Tools::def(
				'edit',
				__( 'Update a custom field', 'flareo' ),
				'Sets custom fields on a post: send `values` (key → JSON value) to replace each key\'s value, or add `add: true` to add a value next to the existing ones. Values must be JSON (text, numbers, arrays, objects); serialized PHP strings are refused. WordPress decides which keys you may change, including protected keys that start with an underscore. Up to 50 keys per call. Undo puts back the earlier values, except for keys that look secret: those are masked in the change log, so their change can\'t be undone.',
				array(
					'id'     => self::id( 'The post ID.' ),
					'values' => array(
						'type'          => 'object',
						'minProperties' => 1,
						'maxProperties' => self::MAX_KEYS,
						'description'   => 'Key => value (JSON).',
					),
					'add'    => array(
						'type'        => 'boolean',
						'description' => 'Add each value next to the existing ones (default false: replace them).',
					),
				),
				array( 'id', 'values' ),
				array( self::class, 'update' ),
				self::undoer( 'undo' )
			),
			'flareo/post-meta-delete' => Tools::def(
				'edit',
				__( 'Delete a custom field', 'flareo' ),
				'Deletes custom fields from a post: send `keys` (1–50), or one key with `value` to delete only that value. WordPress decides which keys you may delete. Undo puts the deleted values back, except for keys that look secret: those are masked in the change log, so they can\'t be restored.',
				array(
					'id'    => self::id( 'The post ID.' ),
					'keys'  => array(
						'type'     => 'array',
						'items'    => $key,
						'minItems' => 1,
						'maxItems' => self::MAX_KEYS,
					),
					'value' => array( 'description' => 'Only this value (JSON), with exactly one key.' ),
				),
				array( 'id', 'keys' ),
				array( self::class, 'delete' ),
				self::undoer( 'undo' )
			),
		);
	}

	/**
	 * The post, when the current user may edit it and it is content the abilities work on.
	 *
	 * @param int $id Post.
	 * @return \WP_Post|\WP_Error
	 */
	private static function post( int $id ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, Tools::post_types(), true ) ) {
			return self::not_found( __( 'post', 'flareo' ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden( __( 'edit this post', 'flareo' ) );
		}
		return $post;
	}

	/**
	 * A stored value as JSON data: serialized PHP is read with no classes (objects never rebuilt).
	 *
	 * @param mixed $raw Stored string.
	 * @return mixed
	 */
	private static function decode( $raw ) {
		if ( ! is_string( $raw ) || ! is_serialized( $raw ) ) {
			return $raw;
		}
		$value = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- No classes: nothing is constructed; a broken string reads as itself.
		if ( false === $value && 'b:0;' !== trim( $raw ) ) {
			return $raw;
		}
		return self::plain( $value );
	}

	/**
	 * Objects (incomplete classes) out of a value.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function plain( $value ) {
		if ( is_object( $value ) ) {
			return self::OBJECT;
		}
		return is_array( $value ) ? array_map( array( self::class, 'plain' ), $value ) : $value;
	}

	/**
	 * Every key's values, read raw from the meta cache (get_post_meta() with no key doesn't unserialize).
	 *
	 * @param int $id Post.
	 * @return array<string, list<mixed>>
	 */
	private static function all( int $id ): array {
		$out = array();
		foreach ( (array) get_post_meta( $id ) as $k => $values ) {
			$out[ (string) $k ] = array_map( array( self::class, 'decode' ), array_values( (array) $values ) );
		}
		return $out;
	}

	/**
	 * Whether the current user may see a key: any public one; a protected one (`_key`) only when WordPress
	 * would let them edit it (other plugins keep private data there).
	 *
	 * @param int    $id Post.
	 * @param string $k  Key.
	 */
	private static function readable( int $id, string $k ): bool {
		return ! is_protected_meta( $k, 'post' ) || current_user_can( 'edit_post_meta', $id, $k );
	}

	/**
	 * The stored value an app's value means: the same, or the same text (JSON 5 for a stored "5").
	 *
	 * @param mixed        $value  The app's value.
	 * @param array<mixed> $stored Stored values.
	 * @return mixed|null
	 */
	private static function find( $value, array $stored ) {
		foreach ( $stored as $s ) {
			if ( $s === $value || ( is_scalar( $s ) && is_scalar( $value ) && (string) $s === (string) $value ) ) {
				return $s;
			}
		}
		return null;
	}

	/**
	 * Some keys' values ([] for a key with none).
	 *
	 * @param int      $id   Post.
	 * @param string[] $keys Keys.
	 * @return array<string, list<mixed>>
	 */
	private static function values( int $id, array $keys ): array {
		wp_cache_delete( $id, 'post_meta' );
		$all = self::all( $id );
		$out = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = $all[ $k ] ?? array();
		}
		return $out;
	}

	/**
	 * Values as an app sees them: each value of a secret-looking key replaced (the list stays a list), and
	 * secret-looking fields inside arrays masked.
	 *
	 * @param array<string, list<mixed>> $by_key Values by key.
	 * @return array<string, list<mixed>>
	 */
	private static function masked( array $by_key ): array {
		foreach ( $by_key as $k => $values ) {
			$by_key[ $k ] = Mask::secret_name( (string) $k ) ? array_fill( 0, count( $values ), Mask::PLACEHOLDER ) : Mask::value( $values );
		}
		return $by_key;
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		list( $page, $per ) = self::page( $input );
		$all                = self::masked( array_filter( self::all( $post->ID ), static fn( $k ): bool => self::readable( $post->ID, (string) $k ), ARRAY_FILTER_USE_KEY ) );
		ksort( $all );
		$items = array();
		foreach ( array_slice( $all, ( $page - 1 ) * $per, $per, true ) as $k => $values ) {
			$items[] = array(
				'key'    => (string) $k,
				'values' => $values,
			);
		}
		return self::listing( $items, count( $all ), $page, $per );
	}

	/**
	 * Get.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$k = (string) $input['key'];
		if ( ! self::readable( $post->ID, $k ) ) {
			return self::key_forbidden( $k );
		}
		$values = self::masked( self::values( $post->ID, array( $k ) ) )[ $k ];
		if ( array() === $values ) {
			return self::not_found( __( 'custom field', 'flareo' ) );
		}
		return 1 === count( $values )
			? array(
				'key'   => $k,
				'value' => $values[0],
			)
			: array(
				'key'    => $k,
				'values' => $values,
			);
	}

	/**
	 * A value an app may store: JSON data with no serialized PHP string anywhere in it.
	 *
	 * @param mixed $value Value.
	 */
	private static function safe( $value ): bool {
		if ( is_string( $value ) ) {
			return ! is_serialized( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				if ( ! self::safe( (string) $k ) || ! self::safe( $v ) ) {
					return false;
				}
			}
			return true;
		}
		return null === $value || is_scalar( $value );
	}

	/**
	 * The error for a key the user may not change.
	 *
	 * @param string $k Key.
	 */
	private static function key_forbidden( string $k ): \WP_Error {
		/* translators: %s: a custom field key. */
		return new \WP_Error( 'forbidden', sprintf( __( 'Your account on this site can\'t change the custom field %s.', 'flareo' ), $k ), array( 'status' => 403 ) );
	}

	/**
	 * Log a change of some keys.
	 *
	 * @param string                     $ability Ability.
	 * @param \WP_Post                   $post    Post.
	 * @param array<string, list<mixed>> $before  Values before.
	 * @param string                     $summary Summary.
	 */
	private static function log( string $ability, \WP_Post $post, array $before, string $summary ): void {
		Tools::log(
			array(
				'ability'     => $ability,
				'object_type' => 'post',
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'before'      => $before,
				'after'       => self::values( $post->ID, array_keys( $before ) ),
			)
		);
	}

	/**
	 * Update: replace each key's values with one, or add one next to them.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$values = (array) $input['values'];
		if ( array() === $values || count( $values ) > self::MAX_KEYS ) {
			/* translators: %d: most keys. */
			return new \WP_Error( 'bad_value', sprintf( __( 'Send 1 to %d keys.', 'flareo' ), self::MAX_KEYS ), array( 'status' => 400 ) );
		}
		$add    = true === ( $input['add'] ?? false );
		$before = self::values( $post->ID, array_map( 'strval', array_keys( $values ) ) );
		foreach ( $values as $k => $value ) {
			$k = (string) $k;
			if ( '' === trim( $k ) ) {
				return new \WP_Error( 'bad_value', __( 'A custom field needs a key.', 'flareo' ), array( 'status' => 400 ) );
			}
			if ( ! self::safe( $value ) ) {
				/* translators: %s: a custom field key. */
				return new \WP_Error( 'bad_value', sprintf( __( 'The value for %s is serialized PHP, which isn\'t accepted. Send JSON.', 'flareo' ), $k ), array( 'status' => 400 ) );
			}
			$cap = $add || array() === $before[ $k ] ? 'add_post_meta' : 'edit_post_meta';
			if ( ! current_user_can( $cap, $post->ID, $k ) || ( ! $add && array() !== $before[ $k ] && ! current_user_can( 'delete_post_meta', $post->ID, $k ) ) ) {
				return self::key_forbidden( $k );
			}
		}
		foreach ( $values as $k => $value ) {
			$k = (string) $k;
			if ( ! $add ) {
				delete_post_meta( $post->ID, wp_slash( $k ) );
			}
			add_post_meta( $post->ID, wp_slash( $k ), wp_slash( $value ) );
		}
		self::log(
			'flareo/post-meta-update',
			$post,
			$before,
			/* translators: 1: custom field keys, comma-separated, 2: a post title. */
			sprintf( __( 'Change custom fields %1$s on %2$s', 'flareo' ), implode( ', ', array_keys( $before ) ), get_the_title( $post ) )
		);
		return array(
			'id'     => $post->ID,
			'values' => self::masked( self::values( $post->ID, array_keys( $before ) ) ),
		);
	}

	/**
	 * Delete keys, or one value of one key.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$keys = array_values( array_unique( array_map( 'strval', (array) $input['keys'] ) ) );
		if ( array() === $keys || count( $keys ) > self::MAX_KEYS ) {
			/* translators: %d: most keys. */
			return new \WP_Error( 'bad_value', sprintf( __( 'Send 1 to %d keys.', 'flareo' ), self::MAX_KEYS ), array( 'status' => 400 ) );
		}
		$one = array_key_exists( 'value', $input );
		if ( $one && 1 !== count( $keys ) ) {
			return new \WP_Error( 'bad_value', __( 'value deletes one value of one key: send exactly one key with it.', 'flareo' ), array( 'status' => 400 ) );
		}
		$before = self::values( $post->ID, $keys );
		foreach ( $keys as $k ) {
			if ( array() === $before[ $k ] ) {
				/* translators: %s: a custom field key. */
				return new \WP_Error( 'not_found', sprintf( __( 'The post has no custom field %s.', 'flareo' ), $k ), array( 'status' => 404 ) );
			}
			if ( ! current_user_can( 'delete_post_meta', $post->ID, $k ) ) {
				return self::key_forbidden( $k );
			}
		}
		if ( $one ) {
			$match = self::find( $input['value'], $before[ $keys[0] ] );
			if ( null === $match ) {
				return new \WP_Error( 'not_found', __( 'The custom field has no such value.', 'flareo' ), array( 'status' => 404 ) );
			}
			delete_post_meta( $post->ID, wp_slash( $keys[0] ), wp_slash( $match ) );
		} else {
			foreach ( $keys as $k ) {
				delete_post_meta( $post->ID, wp_slash( $k ) );
			}
		}
		self::log(
			'flareo/post-meta-delete',
			$post,
			$before,
			/* translators: 1: custom field keys, comma-separated, 2: a post title. */
			sprintf( __( 'Delete custom fields %1$s on %2$s', 'flareo' ), implode( ', ', $keys ), get_the_title( $post ) )
		);
		return array(
			'id'      => $post->ID,
			'deleted' => $keys,
		);
	}

	/**
	 * Undo: each key's earlier values back, unless they changed again. A value the log had to mask (a
	 * secret-looking key) can't be put back from here.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$post = get_post( (int) $row['object_id'] );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the post was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden( __( 'edit this post', 'flareo' ) );
		}
		$before = (array) $row['before_data'];
		if ( Mask::carries_placeholder( $before ) ) {
			return new \WP_Error( 'not_undoable', __( 'These custom fields look secret, so the change log kept them hidden and can\'t put them back.', 'flareo' ), array( 'status' => 400 ) );
		}
		$now = Mask::value( self::values( $post->ID, array_map( 'strval', array_keys( $before ) ) ) );
		$ok  = self::unchanged( $now, (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		foreach ( $before as $k => $values ) {
			$k = (string) $k;
			if ( ! current_user_can( 'delete_post_meta', $post->ID, $k ) || ! current_user_can( 'add_post_meta', $post->ID, $k ) ) {
				return self::key_forbidden( $k );
			}
			if ( ! self::restorable( $values ) ) {
				/* translators: %s: a custom field key. */
				return new \WP_Error( 'not_undoable', sprintf( __( 'The earlier value of %s held a PHP object or broken serialized data, which can\'t be put back from here.', 'flareo' ), $k ), array( 'status' => 400 ) );
			}
		}
		foreach ( $before as $k => $values ) {
			delete_post_meta( $post->ID, wp_slash( (string) $k ) );
			foreach ( (array) $values as $value ) {
				add_post_meta( $post->ID, wp_slash( (string) $k ), wp_slash( $value ) );
			}
		}
		return true;
	}

	/**
	 * Whether a logged value can be written back as it was: JSON data, no object stand-in.
	 *
	 * @param mixed $value Value.
	 */
	private static function restorable( $value ): bool {
		if ( self::OBJECT === $value ) {
			return false;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				if ( ! self::restorable( $v ) ) {
					return false;
				}
			}
			return true;
		}
		return self::safe( $value );
	}
}
