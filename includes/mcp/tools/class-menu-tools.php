<?php
/**
 * Navigation menu abilities (classic menus): list menus and items, add, update and remove an item.
 * A removed item can be undone (it is put back as a new item with the same fields).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Menus.
 */
final class Menu_Tools extends Group {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$fields = array(
			'title'     => self::text( 'The link text.', 200 ),
			'url'       => array(
				'type'        => 'string',
				'format'      => 'uri',
				'description' => 'For a custom link: its URL.',
			),
			'object'    => self::text( 'To link a post, page or term instead of a URL: its type (page, post, category, …), with object_id.', 50 ),
			'object_id' => self::id( 'The linked post or term ID.' ),
			'parent'    => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Parent item ID (a submenu), 0 for top level.',
			),
			'position'  => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Order in the menu, from 1.',
			),
		);
		return array(
			'flareo/menus-list'       => self::needs(
				'edit_theme_options',
				Tools::def(
					'view',
					__( 'List menus', 'flareo' ),
					'List the site\'s navigation menus with their theme locations and items (id, title, url, type, parent, position). Block themes keep their navigation in the Site Editor; this covers classic menus.',
					array( 'menu' => self::id( 'Only this menu.' ) ),
					array(),
					array( self::class, 'items' )
				)
			),
			'flareo/menu-item-add'    => self::needs(
				'edit_theme_options',
				Tools::def(
					'edit',
					__( 'Add a menu item', 'flareo' ),
					'Add a link to a menu: a custom URL (title, url) or a post, page or term (object, object_id). Optional parent and position.',
					array( 'menu' => self::id( 'The menu ID.' ) ) + $fields,
					array( 'menu' ),
					array( self::class, 'add' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/menu-item-update' => self::needs(
				'edit_theme_options',
				Tools::def(
					'edit',
					__( 'Update a menu item', 'flareo' ),
					'Change a menu item\'s title, URL, parent or position.',
					array( 'id' => self::id( 'The menu item ID.' ) ) + array_intersect_key( $fields, array_flip( array( 'title', 'url', 'parent', 'position' ) ) ),
					array( 'id' ),
					array( self::class, 'update' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/menu-item-remove' => self::needs(
				'edit_theme_options',
				Tools::def(
					'edit',
					__( 'Remove a menu item', 'flareo' ),
					'Remove an item from its menu. Can be undone (it comes back with the same fields).',
					array( 'id' => self::id( 'The menu item ID.' ) ),
					array( 'id' ),
					array( self::class, 'remove' ),
					self::undoer( 'undo' )
				)
			),
		);
	}

	/**
	 * Whether the user may manage menus.
	 */
	private static function can(): bool {
		return current_user_can( 'edit_theme_options' );
	}

	/**
	 * An item, as the app reads it (and undo compares).
	 *
	 * @param \WP_Post $item Menu item (decorated by wp_setup_nav_menu_item()).
	 * @return array<string, mixed>
	 */
	private static function item( $item ): array {
		$item = wp_setup_nav_menu_item( $item );
		return array(
			'id'        => (int) $item->ID,
			'title'     => (string) $item->title,
			'url'       => (string) $item->url,
			'type'      => (string) $item->type, // custom, post_type, taxonomy.
			'object'    => (string) $item->object,
			'object_id' => (int) $item->object_id,
			'parent'    => (int) $item->menu_item_parent,
			'position'  => (int) $item->menu_order,
		);
	}

	/**
	 * The menu an item is in.
	 *
	 * @param int $item_id Item.
	 */
	private static function menu_of( int $item_id ): int {
		$menus = wp_get_object_terms( $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
		return is_array( $menus ) && $menus ? (int) $menus[0] : 0;
	}

	/**
	 * A menu item.
	 *
	 * @param int $id ID.
	 * @return \WP_Post|\WP_Error
	 */
	private static function find( int $id ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'nav_menu_item' !== $post->post_type ) {
			return self::not_found( __( 'menu item', 'flareo' ) );
		}
		return $post;
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input = array() ) {
		$input = (array) $input;
		if ( ! self::can() ) {
			return self::forbidden( __( 'manage menus', 'flareo' ) );
		}
		$locations = get_nav_menu_locations();
		$out       = array();
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( ! empty( $input['menu'] ) && (int) $input['menu'] !== (int) $menu->term_id ) {
				continue;
			}
			$items = wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'any' ) );
			$out[] = array(
				'id'        => (int) $menu->term_id,
				'name'      => $menu->name,
				'locations' => array_keys( array_filter( $locations, static fn( $m ) => (int) $m === (int) $menu->term_id ) ),
				'items'     => array_map( array( self::class, 'item' ), is_array( $items ) ? $items : array() ),
			);
		}
		return array(
			'menus'     => $out,
			'locations' => get_registered_nav_menus(),
		);
	}

	/**
	 * The wp_update_nav_menu_item() fields from the input.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function args( array $input ) {
		$args = array( 'menu-item-status' => 'publish' );
		if ( isset( $input['title'] ) ) {
			$args['menu-item-title'] = sanitize_text_field( (string) $input['title'] );
		}
		if ( isset( $input['parent'] ) ) {
			$args['menu-item-parent-id'] = (int) $input['parent'];
		}
		if ( isset( $input['position'] ) ) {
			$args['menu-item-position'] = (int) $input['position'];
		}
		if ( ! empty( $input['object'] ) ) {
			$object = sanitize_key( (string) $input['object'] );
			$id     = (int) ( $input['object_id'] ?? 0 );
			if ( post_type_exists( $object ) ) {
				$post = get_post( $id );
				if ( ! $post || $post->post_type !== $object || ! current_user_can( 'read_post', $id ) ) {
					return self::not_found( __( 'post to link', 'flareo' ) );
				}
				$args += array(
					'menu-item-type'      => 'post_type',
					'menu-item-object'    => $object,
					'menu-item-object-id' => $id,
				);
			} elseif ( taxonomy_exists( $object ) ) {
				if ( ! get_term( $id, $object ) instanceof \WP_Term ) {
					return self::not_found( __( 'term to link', 'flareo' ) );
				}
				$args += array(
					'menu-item-type'      => 'taxonomy',
					'menu-item-object'    => $object,
					'menu-item-object-id' => $id,
				);
			} else {
				return new \WP_Error( 'bad_object', __( 'object must be a post type or a taxonomy, e.g. page or category.', 'flareo' ), array( 'status' => 400 ) );
			}
		} elseif ( isset( $input['url'] ) ) {
			$url = esc_url_raw( (string) $input['url'] );
			if ( '' === $url ) {
				return new \WP_Error( 'bad_url', __( 'That URL isn\'t allowed.', 'flareo' ), array( 'status' => 400 ) );
			}
			$args += array(
				'menu-item-type' => 'custom',
				'menu-item-url'  => $url,
			);
		}
		return $args;
	}

	/**
	 * The current fields of an item, as wp_update_nav_menu_item() takes them (it resets what it isn't given).
	 *
	 * @param \WP_Post $post Item.
	 * @return array<string, mixed>
	 */
	private static function current( \WP_Post $post ): array {
		$i = self::item( $post );
		return array(
			'menu-item-title'     => $i['title'],
			'menu-item-url'       => $i['url'],
			'menu-item-type'      => $i['type'],
			'menu-item-object'    => $i['object'],
			'menu-item-object-id' => $i['object_id'],
			'menu-item-parent-id' => $i['parent'],
			'menu-item-position'  => $i['position'],
			'menu-item-status'    => 'publish',
		);
	}

	/**
	 * Add.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add( $input ) {
		$input = (array) $input;
		if ( ! self::can() ) {
			return self::forbidden( __( 'manage menus', 'flareo' ) );
		}
		$menu = wp_get_nav_menu_object( (int) $input['menu'] );
		if ( ! $menu ) {
			return self::not_found( __( 'menu', 'flareo' ) );
		}
		if ( empty( $input['object'] ) && empty( $input['url'] ) ) {
			return new \WP_Error( 'missing', __( 'Give url (with title) for a custom link, or object and object_id.', 'flareo' ), array( 'status' => 400 ) );
		}
		$args = self::args( $input );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$id = wp_update_nav_menu_item( $menu->term_id, 0, wp_slash( $args ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$item = self::item( get_post( $id ) );
		Tools::log(
			array(
				'ability'     => 'flareo/menu-item-add',
				'object_type' => 'nav_menu_item',
				'object_id'   => $id,
				/* translators: 1: a link text, 2: a menu name. */
				'summary'     => sprintf( __( 'Add “%1$s” to the menu %2$s', 'flareo' ), $item['title'], $menu->name ),
				'after'       => $item + array( 'menu' => (int) $menu->term_id ),
			)
		);
		return $item;
	}

	/**
	 * Update.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input = (array) $input;
		if ( ! self::can() ) {
			return self::forbidden( __( 'manage menus', 'flareo' ) );
		}
		$post = self::find( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$args = self::args( $input );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$menu   = self::menu_of( $post->ID );
		$before = self::item( $post );
		$done   = wp_update_nav_menu_item( $menu, $post->ID, wp_slash( array_merge( self::current( $post ), $args ) ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$after = self::item( get_post( $post->ID ) );
		Tools::log(
			array(
				'ability'     => 'flareo/menu-item-update',
				'object_type' => 'nav_menu_item',
				'object_id'   => $post->ID,
				/* translators: %s: a link text. */
				'summary'     => sprintf( __( 'Update the menu item “%s”', 'flareo' ), $after['title'] ),
				'before'      => $before + array( 'menu' => $menu ),
				'after'       => $after + array( 'menu' => $menu ),
			)
		);
		return $after;
	}

	/**
	 * Remove (undo puts it back as a new item).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function remove( $input ) {
		$input = (array) $input;
		if ( ! self::can() ) {
			return self::forbidden( __( 'manage menus', 'flareo' ) );
		}
		$post = self::find( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$before = self::item( $post ) + array( 'menu' => self::menu_of( $post->ID ) );
		if ( ! wp_delete_post( $post->ID, true ) ) {
			return new \WP_Error( 'failed', __( 'The menu item could not be removed.', 'flareo' ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/menu-item-remove',
				'object_type' => 'nav_menu_item',
				'object_id'   => $post->ID,
				/* translators: %s: a link text. */
				'summary'     => sprintf( __( 'Remove the menu item “%s”', 'flareo' ), $before['title'] ),
				'before'      => $before,
			)
		);
		return array(
			'removed' => true,
			'id'      => $post->ID,
		);
	}

	/**
	 * Undo an add (remove it), an update (put the fields back) or a removal (add it back).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later edit.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		if ( ! self::can() ) {
			return self::forbidden( __( 'manage menus', 'flareo' ) );
		}
		$before = (array) $row['before_data'];
		if ( 'flareo/menu-item-remove' === $row['ability'] ) {
			if ( ! wp_get_nav_menu_object( (int) $before['menu'] ) ) {
				return new \WP_Error( 'gone', __( 'Couldn\'t undo: the menu was deleted.', 'flareo' ), array( 'status' => 410 ) );
			}
			$id = wp_update_nav_menu_item(
				(int) $before['menu'],
				0,
				wp_slash(
					array(
						'menu-item-title'     => (string) $before['title'],
						'menu-item-url'       => (string) $before['url'],
						'menu-item-type'      => (string) $before['type'],
						'menu-item-object'    => (string) $before['object'],
						'menu-item-object-id' => (int) $before['object_id'],
						'menu-item-parent-id' => (int) $before['parent'],
						'menu-item-position'  => (int) $before['position'],
						'menu-item-status'    => 'publish',
					)
				)
			);
			return is_wp_error( $id ) ? $id : true;
		}
		$post = self::find( (int) $row['object_id'] );
		if ( is_wp_error( $post ) ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the menu item was removed.', 'flareo' ), array( 'status' => 410 ) );
		}
		$after = (array) $row['after_data'];
		unset( $after['menu'] );
		$ok = self::unchanged( self::item( $post ), $after, $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( 'flareo/menu-item-add' === $row['ability'] ) {
			return wp_delete_post( $post->ID, true ) ? true : new \WP_Error( 'failed', __( 'Couldn\'t undo: WordPress refused the change.', 'flareo' ), array( 'status' => 500 ) );
		}
		$done = wp_update_nav_menu_item(
			(int) $before['menu'],
			$post->ID,
			wp_slash(
				array(
					'menu-item-title'     => (string) $before['title'],
					'menu-item-url'       => (string) $before['url'],
					'menu-item-type'      => (string) $before['type'],
					'menu-item-object'    => (string) $before['object'],
					'menu-item-object-id' => (int) $before['object_id'],
					'menu-item-parent-id' => (int) $before['parent'],
					'menu-item-position'  => (int) $before['position'],
					'menu-item-status'    => 'publish',
				)
			)
		);
		return is_wp_error( $done ) ? $done : true;
	}
}
