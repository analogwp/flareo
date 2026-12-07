<?php
/**
 * Skills (D36): named how-to guides in Markdown, each with a "When to use" line. AI apps see the enabled
 * ones listed in get-started and load one with flareo/skill-get; the chatbot may draw on them (Use Skills).
 *
 * Stored as a private post type in Core (works with MCP off): title = name, post_name = slug (the id),
 * excerpt = when to use, content = the Markdown body, status publish = on, draft = off. Built-in skills ship
 * as skills/*.md with front matter and are synced into posts (meta META_BUILTIN), so an update refreshes
 * them; they can only be turned on or off, or duplicated into a custom copy.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Skills.
 */
final class Skills {

	public const POST_TYPE = 'p21_flareo_skill';

	/** Meta on a built-in skill: the hash of its file, as last synced. */
	public const META_BUILTIN = '_p21_flareo_builtin';

	/** The synced state of the built-in files (hash of their names and mtimes, and the version). */
	public const SYNC_OPTION = 'p21_flareo_skills_synced';

	public const MAX_SKILLS = 100;
	public const MAX_NAME   = 80;
	public const MAX_WHEN   = 200;
	public const MAX_BODY   = 20480; // Bytes (20 KB).

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_action( 'init', array( self::class, 'maybe_sync_builtins' ), 30 );
	}

	/**
	 * Register the post type: private, manage_options only (as the knowledge entries).
	 */
	public static function register(): void {
		self::register_type( self::POST_TYPE, __( 'Skills', 'flareo' ), array( 'title', 'editor', 'excerpt', 'revisions' ) );
	}

	/**
	 * A private post type every primitive capability of which is manage_options.
	 *
	 * @param string        $type     Post type.
	 * @param string        $label    Label.
	 * @param array<string> $supports Supports.
	 */
	public static function register_type( string $type, string $label, array $supports ): void {
		$cap = 'manage_options';
		register_post_type(
			$type,
			array(
				'label'               => $label,
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'query_var'           => false,
				'rewrite'             => false,
				'can_export'          => true,
				'hierarchical'        => false,
				'delete_with_user'    => false,
				'supports'            => $supports,
				'capability_type'     => $type,
				'map_meta_cap'        => true,
				'capabilities'        => array_fill_keys( array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'create_posts' ), $cap ),
			)
		);
	}

	/* ----------------------------------------------------------------- built-ins */

	/**
	 * The built-in skill files.
	 *
	 * @return list<string>
	 */
	private static function files(): array {
		$files = glob( P21_FLAREO_DIR . '/skills/*.md' );
		return is_array( $files ) ? array_values( $files ) : array();
	}

	/**
	 * Sync the built-ins when the files or the version changed (one glob and a stat per file).
	 */
	public static function maybe_sync_builtins(): void {
		$state = P21_FLAREO_VERSION;
		foreach ( self::files() as $file ) {
			$state .= '|' . basename( $file ) . ':' . (int) filemtime( $file );
		}
		$state = md5( $state );
		if ( get_option( self::SYNC_OPTION ) === $state ) {
			return;
		}
		self::sync_builtins();
		update_option( self::SYNC_OPTION, $state, true );
	}

	/**
	 * A skill file: front matter (name, slug, when_to_use) and the Markdown body.
	 *
	 * @param string $text File contents.
	 * @return array{slug: string, name: string, when: string, body: string}|null
	 */
	public static function parse( string $text ): ?array {
		$text = str_replace( "\r\n", "\n", $text );
		if ( ! preg_match( '/\A---\n(.*?)\n---\n?(.*)\z/s', $text, $m ) ) {
			return null;
		}
		$front = array();
		foreach ( explode( "\n", $m[1] ) as $line ) {
			if ( preg_match( '/^([a-z_]+):\s*(.*)$/', $line, $kv ) ) {
				$front[ $kv[1] ] = trim( $kv[2], " \t\"'" );
			}
		}
		$slug = sanitize_title( (string) ( $front['slug'] ?? '' ) );
		$name = (string) ( $front['name'] ?? '' );
		$when = (string) ( $front['when_to_use'] ?? '' );
		if ( '' === $slug || '' === $name || '' === $when ) {
			return null;
		}
		return array(
			'slug' => $slug,
			'name' => $name,
			'when' => $when,
			'body' => trim( $m[2] ) . "\n",
		);
	}

	/**
	 * Make the built-in posts match the files: new files are added (on), changed ones updated (their on/off
	 * kept), removed ones deleted. A custom skill that already has a built-in's slug keeps it.
	 */
	public static function sync_builtins(): void {
		$seen = array();
		foreach ( self::files() as $file ) {
			$skill = self::parse( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file shipped with the plugin.
			if ( null === $skill ) {
				continue;
			}
			$seen[ $skill['slug'] ] = true;
			$hash                   = md5( wp_json_encode( $skill ) );
			$post                   = self::find( $skill['slug'] );
			if ( $post && ! self::is_builtin( $post ) ) {
				continue;
			}
			if ( $post && get_post_meta( $post->ID, self::META_BUILTIN, true ) === $hash ) {
				continue;
			}
			$data = array(
				'post_type'    => self::POST_TYPE,
				'post_title'   => $skill['name'],
				'post_name'    => $skill['slug'],
				'post_excerpt' => $skill['when'],
				'post_content' => $skill['body'],
				'post_status'  => $post ? $post->post_status : 'publish',
			);
			if ( $post ) {
				$data['ID'] = $post->ID;
			}
			$id = self::insert( $data );
			if ( ! is_wp_error( $id ) ) {
				update_post_meta( $id, self::META_BUILTIN, $hash );
			}
		}
		foreach ( self::posts() as $post ) {
			if ( self::is_builtin( $post ) && ! isset( $seen[ $post->post_name ] ) ) {
				wp_delete_post( $post->ID, true );
			}
		}
	}

	/* ----------------------------------------------------------------- reading */

	/**
	 * Every skill post: built-ins first, then by name.
	 *
	 * @return list<\WP_Post>
	 */
	public static function posts(): array {
		$posts = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'draft' ),
				'numberposts'      => self::MAX_SKILLS * 2,
				'orderby'          => 'title',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
		usort( $posts, static fn( \WP_Post $a, \WP_Post $b ): int => array( ! self::is_builtin( $a ), strtolower( $a->post_title ) ) <=> array( ! self::is_builtin( $b ), strtolower( $b->post_title ) ) );
		return $posts;
	}

	/**
	 * The enabled skills, as get-started and the chatbot use them.
	 *
	 * @return list<array{id: int, slug: string, name: string, when: string, body: string}>
	 */
	public static function enabled(): array {
		$out = array();
		foreach ( self::posts() as $post ) {
			if ( 'publish' === $post->post_status ) {
				$out[] = array(
					'id'   => (int) $post->ID,
					'slug' => (string) $post->post_name,
					'name' => (string) $post->post_title,
					'when' => (string) $post->post_excerpt,
					'body' => (string) $post->post_content,
				);
			}
		}
		return $out;
	}

	/**
	 * What the Chatbot settings need for the "No rules or skills yet." hint: every saved rule (on or off),
	 * and the owner's own skills that are on (built-ins don't count).
	 *
	 * @return array{rules: int, skills: int}
	 */
	public static function context_counts(): array {
		$skills = 0;
		foreach ( self::posts() as $post ) {
			if ( 'publish' === $post->post_status && ! self::is_builtin( $post ) ) {
				++$skills;
			}
		}
		return array(
			'rules'  => count( Rules::posts() ),
			'skills' => $skills,
		);
	}

	/**
	 * A skill by slug.
	 *
	 * @param string $slug Slug.
	 */
	public static function find( string $slug ): ?\WP_Post {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return null;
		}
		$posts = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'draft' ),
				'name'             => $slug,
				'numberposts'      => 1,
				'suppress_filters' => true,
			)
		);
		return $posts ? $posts[0] : null;
	}

	/**
	 * Whether a skill ships with the plugin.
	 *
	 * @param \WP_Post $post Skill.
	 */
	public static function is_builtin( \WP_Post $post ): bool {
		return '' !== (string) get_post_meta( $post->ID, self::META_BUILTIN, true );
	}

	/**
	 * A skill for the admin screens and the abilities.
	 *
	 * @param \WP_Post $post      Skill.
	 * @param bool     $with_body With the Markdown body.
	 * @return array<string, mixed>
	 */
	public static function to_array( \WP_Post $post, bool $with_body = false ): array {
		$out = array(
			'slug'    => (string) $post->post_name,
			'name'    => (string) $post->post_title,
			'when'    => (string) $post->post_excerpt,
			'enabled' => 'publish' === $post->post_status,
			'source'  => self::is_builtin( $post ) ? 'builtin' : 'custom',
			'chars'   => strlen( (string) $post->post_content ),
			'updated' => substr( (string) $post->post_modified_gmt, 0, 10 ),
		);
		if ( $with_body ) {
			$out['body'] = (string) $post->post_content;
		}
		return $out;
	}

	/* ----------------------------------------------------------------- writing */

	/**
	 * Check and clean the fields given (all of them when $all).
	 *
	 * @param array<string, mixed> $input  name, when, body, enabled.
	 * @param bool                 $all    A new skill: name and when are required.
	 * @param int                  $except The skill being changed (its own name is no clash).
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function clean( array $input, bool $all, int $except = 0 ) {
		$out = array();
		if ( $all || array_key_exists( 'name', $input ) ) {
			$name = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
			if ( '' === $name ) {
				return self::invalid( 'bad_value', 'name', __( 'Give this skill a name.', 'flareo' ) );
			}
			if ( mb_strlen( $name ) > self::MAX_NAME ) {
				return self::invalid( 'too_long', 'name', __( 'A skill name can be up to 80 characters.', 'flareo' ), self::MAX_NAME );
			}
			foreach ( self::posts() as $post ) {
				if ( (int) $post->ID !== $except && 0 === strcasecmp( $post->post_title, $name ) ) {
					/* translators: %s: a skill name. */
					return self::invalid( 'name_taken', 'name', sprintf( __( 'A skill called “%s” already exists. Choose another name.', 'flareo' ), $name ) );
				}
			}
			$out['name'] = $name;
		}
		if ( $all || array_key_exists( 'when', $input ) ) {
			$when = trim( sanitize_text_field( (string) ( $input['when'] ?? '' ) ) );
			if ( '' === $when ) {
				return self::invalid( 'bad_value', 'when', __( 'Add a “When to use” line, so apps know when to load it.', 'flareo' ) );
			}
			if ( mb_strlen( $when ) > self::MAX_WHEN ) {
				return self::invalid( 'too_long', 'when', __( 'The “When to use” line can be up to 200 characters.', 'flareo' ), self::MAX_WHEN );
			}
			$out['when'] = $when;
		}
		if ( $all || array_key_exists( 'body', $input ) ) {
			$body = str_replace( array( "\r\n", "\0" ), array( "\n", '' ), (string) ( $input['body'] ?? '' ) );
			if ( strlen( $body ) > self::MAX_BODY ) {
				return self::invalid( 'too_long', 'body', __( 'This skill is over 20 KB. Shorten it or split it into two skills.', 'flareo' ), self::MAX_BODY );
			}
			if ( ! wp_check_invalid_utf8( $body ) && '' !== $body ) {
				return self::invalid( 'bad_value', 'body', __( 'The instructions must be UTF-8 text.', 'flareo' ) );
			}
			$out['body'] = $body;
		}
		if ( array_key_exists( 'enabled', $input ) ) {
			$out['enabled'] = (bool) filter_var( $input['enabled'], FILTER_VALIDATE_BOOLEAN );
		}
		return $out;
	}

	/**
	 * Add a custom skill.
	 *
	 * @param array<string, mixed> $input name, when, body, enabled (default true).
	 * @param string               $slug  The slug to use when it's free (an undone delete); else from the name.
	 * @return \WP_Post|\WP_Error
	 */
	public static function create( array $input, string $slug = '' ) {
		if ( count( self::posts() ) >= self::MAX_SKILLS ) {
			return new \WP_Error( 'skills_max', __( 'You have 100 skills, the most a site can have. Delete one to add another.', 'flareo' ), array( 'status' => 400 ) );
		}
		$fields = self::clean( $input, true );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$id = self::insert(
			array(
				'post_type'    => self::POST_TYPE,
				'post_title'   => $fields['name'],
				'post_name'    => '' !== sanitize_title( $slug ) && null === self::find( $slug ) ? sanitize_title( $slug ) : self::unique_slug( $fields['name'] ),
				'post_excerpt' => $fields['when'],
				'post_content' => $fields['body'],
				'post_status'  => ( $fields['enabled'] ?? true ) ? 'publish' : 'draft',
			)
		);
		return is_wp_error( $id ) ? $id : get_post( $id );
	}

	/**
	 * Change a skill. A built-in takes only `enabled`. The slug stays.
	 *
	 * @param \WP_Post             $post  Skill.
	 * @param array<string, mixed> $input name, when, body, enabled.
	 * @return \WP_Post|\WP_Error
	 */
	public static function update( \WP_Post $post, array $input ) {
		$input = array_intersect_key( $input, array_flip( array( 'name', 'when', 'body', 'enabled' ) ) );
		if ( array() === $input ) {
			return self::invalid( 'bad_value', '', __( 'Send at least one field to change.', 'flareo' ) );
		}
		if ( self::is_builtin( $post ) && array_diff( array_keys( $input ), array( 'enabled' ) ) ) {
			return self::builtin();
		}
		$fields = self::clean( $input, false, (int) $post->ID );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$data = array(
			'ID'        => $post->ID,
			'post_name' => $post->post_name,
		);
		$map  = array(
			'name' => 'post_title',
			'when' => 'post_excerpt',
			'body' => 'post_content',
		);
		foreach ( $map as $field => $column ) {
			if ( array_key_exists( $field, $fields ) ) {
				$data[ $column ] = $fields[ $field ];
			}
		}
		if ( array_key_exists( 'enabled', $fields ) ) {
			$data['post_status'] = $fields['enabled'] ? 'publish' : 'draft';
		}
		$id = self::insert( $data );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		clean_post_cache( $id );
		return get_post( $id );
	}

	/**
	 * Delete a custom skill for good (a built-in can only be turned off).
	 *
	 * @param \WP_Post $post Skill.
	 * @return true|\WP_Error
	 */
	public static function delete( \WP_Post $post ) {
		if ( self::is_builtin( $post ) ) {
			return self::builtin();
		}
		return wp_delete_post( $post->ID, true ) ? true : new \WP_Error( 'save_failed', __( 'WordPress couldn\'t delete that skill.', 'flareo' ), array( 'status' => 500 ) );
	}

	/**
	 * Duplicate to edit: a custom copy of a built-in ("{name} (copy)"), on, and the built-in turned off.
	 *
	 * @param \WP_Post $post Built-in skill.
	 * @return \WP_Post|\WP_Error The copy.
	 */
	public static function duplicate( \WP_Post $post ) {
		if ( ! self::is_builtin( $post ) ) {
			return self::invalid( 'bad_value', '', __( 'Only built-in skills can be duplicated. Edit this one instead.', 'flareo' ) );
		}
		$names = array_map( static fn( \WP_Post $p ): string => strtolower( $p->post_title ), self::posts() );
		$name  = '';
		for ( $i = 1; $i < 100; $i++ ) {
			/* translators: %s: a skill name. */
			$name = 1 === $i ? sprintf( __( '%s (copy)', 'flareo' ), $post->post_title ) : sprintf( /* translators: 1: a skill name, 2: a number. */ __( '%1$s (copy %2$d)', 'flareo' ), $post->post_title, $i );
			$name = mb_substr( $name, 0, self::MAX_NAME );
			if ( ! in_array( strtolower( $name ), $names, true ) ) {
				break;
			}
		}
		$copy = self::create(
			array(
				'name'    => $name,
				'when'    => $post->post_excerpt,
				'body'    => $post->post_content,
				'enabled' => true,
			)
		);
		if ( is_wp_error( $copy ) ) {
			return $copy;
		}
		$off = self::update( $post, array( 'enabled' => false ) );
		return is_wp_error( $off ) ? $off : $copy;
	}

	/**
	 * A slug from the name, unique among the skills.
	 *
	 * @param string $name Name.
	 */
	public static function unique_slug( string $name ): string {
		$base = substr( sanitize_title( $name ), 0, 60 );
		$base = '' === $base ? 'skill' : $base;
		$slug = $base;
		$i    = 2;
		while ( null !== self::find( $slug ) ) {
			$slug = $base . '-' . $i;
			++$i;
		}
		return $slug;
	}

	/**
	 * Save a post exactly as written: no kses or other content filters on the Markdown (it is never
	 * rendered as HTML).
	 *
	 * @param array<string, mixed> $data Post data.
	 * @return int|\WP_Error
	 */
	public static function insert( array $data ) {
		$kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			$id = isset( $data['ID'] ) ? wp_update_post( wp_slash( $data ), true ) : wp_insert_post( wp_slash( $data ), true );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}
		return is_wp_error( $id ) ? new \WP_Error( 'save_failed', $id->get_error_message(), array( 'status' => 500 ) ) : (int) $id;
	}

	/**
	 * The refusal for a built-in.
	 */
	public static function builtin(): \WP_Error {
		return new \WP_Error( 'builtin', __( 'Built-in skills can\'t be changed. Duplicate it to edit.', 'flareo' ), array( 'status' => 400 ) );
	}

	/**
	 * A 400 with the field (and the limit) named.
	 *
	 * @param string $code    Code.
	 * @param string $field   Field ('' = none).
	 * @param string $message Message.
	 * @param int    $max     The limit, for too_long.
	 */
	public static function invalid( string $code, string $field, string $message, int $max = 0 ): \WP_Error {
		$data = array( 'status' => 400 );
		if ( '' !== $field ) {
			$data['field'] = $field;
		}
		if ( $max > 0 ) {
			$data['max'] = $max;
		}
		return new \WP_Error( $code, $message, $data );
	}

	/**
	 * A 404.
	 */
	public static function missing(): \WP_Error {
		return new \WP_Error( 'not_found', __( 'There is no such skill.', 'flareo' ), array( 'status' => 404 ) );
	}
}
