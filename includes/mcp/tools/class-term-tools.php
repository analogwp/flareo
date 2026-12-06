<?php
/**
 * Category, tag and other taxonomy abilities: list, create, update, set a post's terms, delete (permanent).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Terms.
 */
final class Term_Tools extends Group {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$taxonomy = array(
			'type'        => 'string',
			'description' => 'The taxonomy: category, post_tag, or another public one. Default category.',
			'default'     => 'category',
		);
		$fields   = array(
			'name'        => self::text( 'Name.', 200 ),
			'slug'        => self::text( 'Slug (URL part).', 200 ),
			'description' => self::text( 'Description.', 2000 ),
			'parent'      => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Parent term ID (hierarchical taxonomies), 0 for none.',
			),
		);
		return array(
			'flareo/terms-list'     => Tools::def(
				'view',
				__( 'List terms', 'flareo' ),
				'List a taxonomy\'s terms (categories, tags, …) by name: id, name, slug, parent, post count. Also lists the taxonomies you can use.',
				array(
					'taxonomy' => $taxonomy,
					'search'   => self::text( 'Words in the name.' ),
				) + self::paging(),
				array(),
				array( self::class, 'items' )
			),
			'flareo/term-create'    => self::needs(
				'manage_categories',
				Tools::def(
					'edit',
					__( 'Create a term', 'flareo' ),
					'Create a category, tag or other term.',
					array( 'taxonomy' => $taxonomy ) + $fields,
					array( 'name' ),
					array( self::class, 'create' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/term-update'    => self::needs(
				'manage_categories',
				Tools::def(
					'edit',
					__( 'Update a term', 'flareo' ),
					'Change a term\'s name, slug, description or parent.',
					array( 'id' => self::id() ) + $fields,
					array( 'id' ),
					array( self::class, 'update' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/post-terms-set' => Tools::def(
				'edit',
				__( 'Set a post\'s terms', 'flareo' ),
				'Set the categories, tags or other terms of a post. terms: IDs or names (names that don\'t exist are created in non-hierarchical taxonomies such as tags). append adds instead of replacing.',
				array(
					'id'       => self::id( 'The post ID.' ),
					'taxonomy' => $taxonomy,
					'terms'    => array(
						'type'        => 'array',
						'items'       => array( 'type' => array( 'integer', 'string' ) ),
						'maxItems'    => 100,
						'description' => 'Term IDs (numbers) or names (strings; "2024" is a name). New tag names are created; category names must exist.',
					),
					'append'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				array( 'id', 'terms' ),
				array( self::class, 'set_post_terms' ),
				self::undoer( 'undo' ),
				array( self::class, 'drafts_terms' )
			),
			'flareo/term-delete'    => self::needs(
				'manage_categories',
				Tools::def(
					'permanent',
					__( 'Delete a term', 'flareo' ),
					'Delete a term permanently; its posts lose it. Waits for an administrator\'s approval.',
					array( 'id' => self::id() ),
					array( 'id' ),
					array( self::class, 'delete' )
				)
			),
		);
	}

	/**
	 * The taxonomies an app may use: public and in REST.
	 *
	 * @return list<string>
	 */
	public static function taxonomies(): array {
		return array_values(
			get_taxonomies(
				array(
					'public'       => true,
					'show_in_rest' => true,
				)
			)
		);
	}

	/**
	 * A usable taxonomy.
	 *
	 * @param string $name Taxonomy.
	 * @return \WP_Taxonomy|\WP_Error
	 */
	private static function taxonomy( string $name ) {
		$tax = get_taxonomy( '' !== $name ? $name : 'category' );
		if ( ! $tax instanceof \WP_Taxonomy || ! in_array( $tax->name, self::taxonomies(), true ) ) {
			return new \WP_Error( 'bad_taxonomy', __( 'That taxonomy isn\'t available. Call flareo/terms-list to see the ones you can use.', 'flareo' ), array( 'status' => 400 ) );
		}
		return $tax;
	}

	/**
	 * A term the user may act on.
	 *
	 * @param int    $id  ID.
	 * @param string $cap edit_term or delete_term.
	 * @return \WP_Term|\WP_Error
	 */
	private static function term( int $id, string $cap ) {
		$term = get_term( $id );
		if ( ! $term instanceof \WP_Term || ! in_array( $term->taxonomy, self::taxonomies(), true ) ) {
			return self::not_found( __( 'term', 'flareo' ) );
		}
		if ( ! current_user_can( $cap, $term->term_id ) ) {
			return self::forbidden( __( 'change this term', 'flareo' ) );
		}
		return $term;
	}

	/**
	 * A term, as the app reads it (and as undo compares it).
	 *
	 * @param \WP_Term $term Term.
	 * @return array<string, mixed>
	 */
	private static function item( \WP_Term $term ): array {
		return array(
			'id'          => $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => html_entity_decode( $term->name, ENT_QUOTES ),
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => (int) $term->parent,
			'count'       => (int) $term->count,
		);
	}

	/**
	 * The fields an update writes.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	private static function args( array $input ): array {
		$args = array();
		foreach ( array( 'name', 'slug', 'description', 'parent' ) as $k ) {
			if ( isset( $input[ $k ] ) ) {
				$args[ $k ] = 'parent' === $k ? (int) $input[ $k ] : ( 'description' === $k ? wp_kses_post( (string) $input[ $k ] ) : sanitize_text_field( (string) $input[ $k ] ) );
			}
		}
		return $args;
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input = array() ) {
		$input = (array) $input;
		$tax   = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		if ( ! current_user_can( $tax->cap->assign_terms ) ) {
			return self::forbidden( __( 'use these terms', 'flareo' ) );
		}
		list( $page, $per ) = self::page( $input );
		$args               = array(
			'taxonomy'   => $tax->name,
			'hide_empty' => false,
			'search'     => (string) ( $input['search'] ?? '' ),
			'orderby'    => 'name',
		);
		$total              = (int) wp_count_terms( $args );
		$terms              = get_terms(
			$args + array(
				'number' => $per,
				'offset' => ( $page - 1 ) * $per,
			)
		);
		$out                = self::listing( array_map( array( self::class, 'item' ), is_array( $terms ) ? $terms : array() ), $total, $page, $per );
		$out['taxonomies']  = self::taxonomies();
		return $out;
	}

	/**
	 * Create.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input ) {
		$input = (array) $input;
		$tax   = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		if ( ! current_user_can( $tax->cap->edit_terms ) ) {
			return self::forbidden( __( 'create terms here', 'flareo' ) );
		}
		$args = self::args( $input );
		$made = wp_insert_term( wp_slash( (string) $args['name'] ), $tax->name, wp_slash( array_diff_key( $args, array( 'name' => 1 ) ) ) );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$term = get_term( (int) $made['term_id'] );
		Tools::log(
			array(
				'ability'     => 'flareo/term-create',
				'object_type' => 'term',
				'object_id'   => $term->term_id,
				/* translators: 1: a term name, 2: a taxonomy name. */
				'summary'     => sprintf( __( 'Create “%1$s” in %2$s', 'flareo' ), $term->name, $tax->labels->singular_name ),
				'after'       => self::item( $term ),
			)
		);
		return self::item( $term );
	}

	/**
	 * Update.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input = (array) $input;
		$term  = self::term( (int) $input['id'], 'edit_term' );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$before = self::item( $term );
		$done   = wp_update_term( $term->term_id, $term->taxonomy, wp_slash( self::args( $input ) ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$term = get_term( $term->term_id );
		Tools::log(
			array(
				'ability'     => 'flareo/term-update',
				'object_type' => 'term',
				'object_id'   => $term->term_id,
				/* translators: %s: a term name. */
				'summary'     => sprintf( __( 'Update the term “%s”', 'flareo' ), $term->name ),
				'before'      => $before,
				'after'       => self::item( $term ),
			)
		);
		return self::item( $term );
	}

	/**
	 * Set a post's terms.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_post_terms( $input ) {
		$input = (array) $input;
		$post  = get_post( (int) $input['id'] );
		$tax   = self::taxonomy( (string) ( $input['taxonomy'] ?? 'category' ) );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, Tools::post_types(), true ) || ! is_object_in_taxonomy( $post->post_type, $tax->name ) ) {
			return self::not_found( __( 'post in this taxonomy', 'flareo' ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( $tax->cap->assign_terms ) ) {
			return self::forbidden( __( 'set terms on this post', 'flareo' ) );
		}
		$terms = array();
		$new   = array();
		foreach ( (array) $input['terms'] as $t ) {
			if ( is_int( $t ) ) { // A number is an ID; "2024" (a string) is a name.
				$terms[] = $t;
			} elseif ( $tax->hierarchical ) {
				$found = get_term_by( 'name', (string) $t, $tax->name );
				if ( ! $found ) {
					/* translators: %s: a term name. */
					return new \WP_Error( 'unknown_term', sprintf( __( 'There is no term named “%s”. Create it first with flareo/term-create.', 'flareo' ), (string) $t ), array( 'status' => 400 ) );
				}
				$terms[] = (int) $found->term_id;
			} else {
				$name = sanitize_text_field( (string) $t );
				if ( ! get_term_by( 'name', $name, $tax->name ) ) {
					if ( ! current_user_can( $tax->cap->edit_terms ) ) {
						return self::forbidden( __( 'create new terms', 'flareo' ) );
					}
					$new[] = $name;
				}
				$terms[] = $name;
			}
		}
		$before = wp_get_object_terms( $post->ID, $tax->name, array( 'fields' => 'ids' ) );
		$done   = wp_set_post_terms( $post->ID, $terms, $tax->name, ! empty( $input['append'] ) );
		if ( is_wp_error( $done ) || false === $done ) {
			return is_wp_error( $done ) ? $done : new \WP_Error( 'failed', __( 'The terms could not be set.', 'flareo' ) );
		}
		$after   = wp_get_object_terms( $post->ID, $tax->name, array( 'fields' => 'ids' ) );
		$created = array();
		foreach ( $new as $name ) {
			$made = get_term_by( 'name', $name, $tax->name );
			if ( $made instanceof \WP_Term ) {
				$created[] = (int) $made->term_id;
			}
		}
		Tools::log(
			array(
				'ability'     => 'flareo/post-terms-set',
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				/* translators: 1: a taxonomy name, 2: a post title. */
				'summary'     => sprintf( __( 'Set %1$s on “%2$s”', 'flareo' ), $tax->labels->name, $post->post_title ),
				'args'        => array( 'taxonomy' => $tax->name ),
				'before'      => array(
					'taxonomy' => $tax->name,
					'terms'    => array_map( 'intval', is_array( $before ) ? $before : array() ),
				),
				'after'       => array(
					'taxonomy' => $tax->name,
					'terms'    => array_map( 'intval', is_array( $after ) ? $after : array() ),
					'created'  => $created, // New tags this made; undo deletes the ones no post uses then.
				),
			)
		);
		return array(
			'id'       => $post->ID,
			'taxonomy' => $tax->name,
			'terms'    => array_map( 'intval', is_array( $after ) ? $after : array() ),
		);
	}

	/**
	 * Under "Drafts only": a draft post, and only terms that exist (no new site-wide tags).
	 *
	 * @param array<string, mixed> $input Input.
	 */
	public static function drafts_terms( $input ): bool {
		$input = (array) $input;
		if ( ! Tools::draft_post( $input ) ) {
			return false;
		}
		$tax = get_taxonomy( sanitize_key( (string) ( $input['taxonomy'] ?? 'category' ) ) );
		if ( ! $tax ) {
			return false;
		}
		foreach ( (array) ( $input['terms'] ?? array() ) as $t ) {
			if ( ! is_int( $t ) && ! get_term_by( 'name', sanitize_text_field( (string) $t ), $tax->name ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Delete permanently (held for approval).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input ) {
		$input = (array) $input;
		$term  = self::term( (int) $input['id'], 'delete_term' );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		/* translators: %s: a term name. */
		$summary = sprintf( __( 'Delete the term “%s” permanently', 'flareo' ), $term->name );
		$before  = self::item( $term );
		$held    = Tools::hold(
			array(
				'ability'     => 'flareo/term-delete',
				'object_type' => 'term',
				'object_id'   => $term->term_id,
				'summary'     => $summary,
				'args'        => $input,
				'before'      => $before,
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		$done = wp_delete_term( $term->term_id, $term->taxonomy );
		if ( true !== $done ) {
			return is_wp_error( $done ) ? $done : new \WP_Error( 'failed', __( 'The term could not be deleted (the default category can\'t be).', 'flareo' ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/term-delete',
				'object_type' => 'term',
				'object_id'   => $term->term_id,
				'summary'     => $summary,
				'before'      => $before,
			)
		);
		return array(
			'deleted' => true,
			'id'      => $term->term_id,
		);
	}

	/**
	 * Undo a create (delete it), an update (put the fields back) or a post's terms (put them back).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later edit.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$before = (array) $row['before_data'];
		$after  = (array) $row['after_data'];
		if ( 'flareo/post-terms-set' === $row['ability'] ) {
			$post = get_post( (int) $row['object_id'] );
			if ( ! $post instanceof \WP_Post ) {
				return new \WP_Error( 'gone', __( 'Couldn\'t undo: the post was deleted.', 'flareo' ), array( 'status' => 410 ) );
			}
			$tax    = (string) $before['taxonomy'];
			$object = get_taxonomy( $tax );
			if ( ! $object || ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( $object->cap->assign_terms ) ) {
				return self::forbidden( __( 'set terms on this post', 'flareo' ) );
			}
			$now = wp_get_object_terms( $post->ID, $tax, array( 'fields' => 'ids' ) );
			$now = array_map( 'intval', is_array( $now ) ? $now : array() );
			sort( $now );
			$was = array_map( 'intval', (array) $after['terms'] );
			sort( $was );
			$ok = self::unchanged( $now, $was, $force );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$done = wp_set_object_terms( $post->ID, array_map( 'intval', (array) $before['terms'] ), $tax );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			foreach ( array_map( 'intval', (array) ( $after['created'] ?? array() ) ) as $made ) {
				$term = get_term( $made, $tax );
				if ( $term instanceof \WP_Term && 0 === (int) $term->count && current_user_can( $object->cap->delete_terms ) ) {
					wp_delete_term( $made, $tax );
				}
			}
			return true;
		}
		$term = get_term( (int) $row['object_id'] );
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the term was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		$now = self::item( $term );
		unset( $now['count'], $after['count'] );
		$ok = self::unchanged( $now, $after, $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( 'flareo/term-create' === $row['ability'] ) {
			if ( ! current_user_can( 'delete_term', $term->term_id ) ) {
				return self::forbidden( __( 'delete this term', 'flareo' ) );
			}
			$done = wp_delete_term( $term->term_id, $term->taxonomy );
			return true === $done ? true : new \WP_Error( 'failed', __( 'Couldn\'t undo: WordPress refused the change.', 'flareo' ), array( 'status' => 500 ) );
		}
		if ( ! current_user_can( 'edit_term', $term->term_id ) ) {
			return self::forbidden( __( 'change this term', 'flareo' ) );
		}
		$done = wp_update_term( $term->term_id, $term->taxonomy, wp_slash( self::args( $before ) ) );
		return is_wp_error( $done ) ? $done : true;
	}
}
