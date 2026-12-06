<?php
/**
 * Flareo's MCP tools, as Abilities (core since WP 6.9). PR 4 ships the posts set: site info, list, read,
 * create (a draft), update, find-and-replace, trash and permanent delete. Stable argument names (S-M4):
 * content, title, excerpt, find, replace.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Every tool runs as the connected user, with that user's capabilities (D3), and is never more powerful
 * than wp-admin. Each write is logged with before and after; a permanent one waits for an administrator.
 */
final class Tools {

	public const CATEGORY = 'flareo';

	/** The posts tools' classes: view (read), edit (reversible write), permanent (destructive, needs approval). */
	public const CLASSES = array(
		'flareo/site-info'         => 'view',
		'flareo/posts-list'        => 'view',
		'flareo/post-get'          => 'view',
		'flareo/post-create'       => 'edit',
		'flareo/post-update'       => 'edit',
		'flareo/post-find-replace' => 'edit',
		'flareo/post-trash'        => 'edit',
		'flareo/post-delete'       => 'permanent',
	);

	/** The OAuth scope each class needs. */
	public const SCOPE = array(
		'view'      => 'flareo.read',
		'edit'      => 'flareo.write',
		'permanent' => 'flareo.destructive',
	);

	/** Batch tools return at most this many items per call, with a cursor (PLAN-MCP §8). */
	public const PAGE_MAX = 50;

	/**
	 * The tool groups beyond the posts set (PR 4b, PR 5), each with defs(): name => def (see def()).
	 * A group's available() decides whether its tools exist on this site (WooCommerce, the chatbot module).
	 */
	public const GROUPS = array(
		Tools\Media_Tools::class,
		Tools\Term_Tools::class,
		Tools\Menu_Tools::class,
		Tools\Comment_Tools::class,
		Tools\User_Tools::class,
		Tools\Option_Tools::class,
		Tools\Extension_Tools::class,
		Tools\Seo_Tools::class,
		Tools\Woo_Tools::class,
		Tools\Chatbot_Tools::class,
	);

	/**
	 * Every tool's definition, built once per request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $defs = null;

	/**
	 * Set while an approved request runs: its pending row becomes the applied row.
	 *
	 * @var int
	 */
	private static int $approving = 0;

	/**
	 * Hooks into the Abilities API.
	 */
	public static function hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register' ) );
	}

	/**
	 * A tool's class, by ability name or MCP tool name.
	 *
	 * @param string $name flareo/x or flareo-x.
	 */
	public static function class_of( string $name ): ?string {
		$ability = str_starts_with( $name, 'flareo-' ) ? 'flareo/' . substr( $name, 7 ) : $name;
		return self::classes()[ $ability ] ?? null;
	}

	/**
	 * The category.
	 */
	public static function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Flareo AI', 'flareo' ),
				'description' => __( 'Site tools that Flareo AI offers to AI apps.', 'flareo' ),
			)
		);
	}

	/**
	 * A post-type list the user may work with through MCP: public, shown in REST, not attachments.
	 *
	 * @return list<string>
	 */
	public static function post_types(): array {
		$types = get_post_types(
			array(
				'show_in_rest' => true,
				'public'       => true,
			)
		);
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * One tool's definition.
	 *
	 * @param string               $kind        view|edit|permanent.
	 * @param string               $label       Label (translated).
	 * @param string               $description What the AI app reads (English, as the schema).
	 * @param array<string, mixed> $properties  Input properties (JSON Schema).
	 * @param string[]             $required    Required properties.
	 * @param callable             $callback    Runs the tool: ( array $input ) => array|WP_Error.
	 * @param callable|null        $undo        Undoes a logged change: ( array $row, bool $force ) => true|WP_Error.
	 * @param callable|null        $drafts      For a write: ( array $input ) => bool, whether it may run under "Drafts only"
	 *                                          (it touches no live content). Without it, a write is live: refused there.
	 * @return array<string, mixed>
	 */
	public static function def( string $kind, string $label, string $description, array $properties, array $required, callable $callback, ?callable $undo = null, ?callable $drafts = null ): array {
		return array(
			'class'       => $kind,
			'label'       => $label,
			'description' => $description,
			'properties'  => $properties,
			'required'    => $required,
			'callback'    => $callback,
			'undo'        => $undo,
			'drafts'      => $drafts,
			'cap'         => null, // A capability the user's role needs for this ability to be listed and run (Group::needs()).
		);
	}

	/**
	 * Under "Drafts only": a post that isn't live (not published, scheduled or private).
	 *
	 * @param array<string, mixed> $input Input with id.
	 */
	public static function draft_post( $input ): bool {
		$post = get_post( (int) ( ( (array) $input )['id'] ?? 0 ) );
		return $post instanceof \WP_Post && ! in_array( $post->post_status, array( 'publish', 'future', 'private' ), true );
	}

	/**
	 * Whether a write may run under "Drafts only" (Gateway::execute()).
	 *
	 * @param string               $ability Ability.
	 * @param array<string, mixed> $input   Input.
	 */
	public static function drafts_allow( string $ability, array $input ): bool {
		$def = self::defs()[ $ability ] ?? null;
		return null !== $def && ( 'view' === $def['class'] || ( null !== $def['drafts'] && (bool) call_user_func( $def['drafts'], $input ) ) );
	}

	/**
	 * Every tool on this site: the posts set and each available group.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		if ( null !== self::$defs ) {
			return self::$defs;
		}
		$defs = self::posts_defs();
		foreach ( self::groups() as $group ) {
			$defs += $group::defs();
		}
		self::$defs = $defs;
		return $defs;
	}

	/**
	 * The groups available on this site (filterable, so the chatbot module adds its own).
	 *
	 * @return list<class-string>
	 */
	public static function groups(): array {
		$groups = (array) apply_filters( 'p21_flareo_mcp_tool_groups', self::GROUPS );
		return array_values( array_filter( $groups, static fn( $g ): bool => is_string( $g ) && class_exists( $g ) && $g::available() ) );
	}

	/**
	 * Forget the built definitions (tests, or a group that became available).
	 */
	public static function reset(): void {
		self::$defs = null;
	}

	/**
	 * Every tool's class, by ability name (the MCP Server screen's badges, the guard).
	 *
	 * @return array<string, string>
	 */
	public static function classes(): array {
		return array_map( static fn( array $d ): string => $d['class'], self::defs() );
	}

	/**
	 * The posts set (PR 4a).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function posts_defs(): array {
		$id     = array(
			'type'        => 'integer',
			'description' => 'The post ID.',
			'minimum'     => 1,
		);
		$text   = static fn( string $desc, int $max ): array => array(
			'type'        => 'string',
			'description' => $desc,
			'maxLength'   => $max,
		);
		$types  = self::post_types();
		$tools  = array(
			'flareo/site-info'         => array(
				__( 'Site info', 'flareo' ),
				'Returns the site name, tagline, address, language, time zone, WordPress version, active theme, post counts, and the user the app acts as.',
				array(),
				array(),
				'site_info',
			),
			'flareo/posts-list'        => array(
				__( 'List posts', 'flareo' ),
				'Lists posts, pages or other public content, newest change first, 20 per page by default (at most 50). Use search to find by words.',
				array(
					'post_type' => array(
						'type'    => 'string',
						'enum'    => $types,
						'default' => 'post',
					),
					'status'    => array(
						'type'    => 'string',
						'enum'    => array( 'any', 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
						'default' => 'any',
					),
					'search'    => $text( 'Words to search for in the title and content.', 200 ),
					'page'      => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::PAGE_MAX,
						'default' => 20,
					),
				),
				array(),
				'posts_list',
			),
			'flareo/post-get'          => array(
				__( 'Read a post', 'flareo' ),
				'Returns one post with its title, raw content (block markup), excerpt, status, type, dates and links.',
				array( 'id' => $id ),
				array( 'id' ),
				'post_get',
			),
			'flareo/post-create'       => array(
				__( 'Create a draft', 'flareo' ),
				'Creates a new post or page as a draft (never published) and returns its ID and edit link. content is HTML or block markup.',
				array(
					'title'     => $text( 'The title.', 200 ) + array( 'minLength' => 1 ),
					'content'   => $text( 'The body: HTML or block markup.', 200000 ),
					'excerpt'   => $text( 'An optional excerpt.', 2000 ),
					'post_type' => array(
						'type'    => 'string',
						'enum'    => $types,
						'default' => 'post',
					),
				),
				array( 'title', 'content' ),
				'post_create',
			),
			'flareo/post-update'       => array(
				__( 'Update a post', 'flareo' ),
				'Replaces the title, content or excerpt of a post (send only what changes). WordPress keeps a revision; the change can be undone in Flareo AI.',
				array(
					'id'      => $id,
					'title'   => $text( 'The new title.', 200 ),
					'content' => $text( 'The new body: HTML or block markup.', 200000 ),
					'excerpt' => $text( 'The new excerpt.', 2000 ),
				),
				array( 'id' ),
				'post_update',
			),
			'flareo/post-find-replace' => array(
				__( 'Find and replace in a post', 'flareo' ),
				'Replaces exact text in a post\'s content, keeping the rest and its blocks as they are. Fails when find is not there; when it is there more than once, send all: true or a longer find.',
				array(
					'id'      => $id,
					'find'    => $text( 'The exact text to find (case-sensitive).', 20000 ) + array( 'minLength' => 1 ),
					'replace' => $text( 'The text to put in its place.', 20000 ),
					'all'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				array( 'id', 'find', 'replace' ),
				'post_find_replace',
			),
			'flareo/post-trash'        => array(
				__( 'Move a post to the trash', 'flareo' ),
				'Moves a post to the trash. It can be restored (undo in Flareo AI, or from the Trash).',
				array( 'id' => $id ),
				array( 'id' ),
				'post_trash',
			),
			'flareo/post-delete'       => array(
				__( 'Delete a post permanently', 'flareo' ),
				'Deletes a post for good, with its revisions and comments. This waits for an administrator to approve it in wp-admin, unless approvals are bypassed; the result says so.',
				array( 'id' => $id ),
				array( 'id' ),
				'post_delete',
			),
		);
		$out    = array();
		$undo   = array( self::class, 'undo_post' );
		$drafts = array(
			'flareo/post-create' => '__return_true', // Always a draft.
		);
		foreach ( $tools as $name => list( $label, $description, $properties, $required, $callback ) ) {
			$class        = self::CLASSES[ $name ];
			$out[ $name ] = self::def( $class, $label, $description, $properties, $required, array( self::class, $callback ), 'permanent' === $class ? null : $undo, 'view' === $class ? null : ( $drafts[ $name ] ?? array( self::class, 'draft_post' ) ) );
		}
		return $out;
	}

	/**
	 * Register the tools.
	 */
	public static function register(): void {
		foreach ( self::defs() as $name => $def ) {
			$class  = $def['class'];
			$schema = array(
				'type'                 => 'object',
				'properties'           => array() === $def['properties'] ? new \stdClass() : $def['properties'],
				'additionalProperties' => false,
			);
			if ( array() !== $def['required'] ) {
				$schema['required'] = $def['required'];
			}
			wp_register_ability(
				$name,
				array(
					'label'               => $def['label'],
					'description'         => $def['description'],
					'category'            => self::CATEGORY,
					'input_schema'        => $schema,
					'execute_callback'    => $def['callback'],
					// The app's access for this class (read, write or permanent: each on its own, as consent grants
					// them), the connect capability, and the ability's own capability when it has one.
					'permission_callback' => static fn(): bool => self::can( $class ) && ( null === $def['cap'] || current_user_can( (string) $def['cap'] ) ),
					'meta'                => array(
						'annotations'  => array(
							'readonly'    => 'view' === $class,
							'destructive' => 'permanent' === $class,
							'idempotent'  => 'view' === $class,
						),
						'mcp'          => array( 'public' => false ), // Only on Flareo's server, never the adapter's default one.
						'show_in_rest' => false,
					),
				)
			);
		}
	}

	/**
	 * Whether this connection may use a class: a connecting user, and the app's scope for that class
	 * (Permanent without Edit is a valid grant: it reaches only the permanent abilities).
	 *
	 * @param string $kind view|edit|permanent.
	 */
	public static function can( string $kind ): bool {
		return isset( self::SCOPE[ $kind ] ) && current_user_can( Caps::CONNECT ) && in_array( self::SCOPE[ $kind ], Context::scopes(), true );
	}

	/**
	 * Read tools: a connecting user; each object is checked again inside.
	 */
	public static function can_view(): bool {
		return current_user_can( Caps::CONNECT ) && in_array( self::SCOPE['view'], Context::scopes(), true );
	}

	/**
	 * Write tools: as can_view(); the object checks (edit_post, delete_post) are inside, per post.
	 */
	public static function can_edit(): bool {
		return current_user_can( Caps::CONNECT ) && in_array( self::SCOPE['edit'], Context::scopes(), true );
	}

	/* ----------------------------------------------------------------- read */

	/**
	 * Site info.
	 *
	 * @return array<string, mixed>
	 */
	public static function site_info(): array {
		$posts = wp_count_posts( 'post' );
		$user  = wp_get_current_user();
		return array(
			'name'       => (string) get_bloginfo( 'name' ),
			'tagline'    => (string) get_bloginfo( 'description' ),
			'url'        => home_url( '/' ),
			'language'   => get_locale(),
			'timezone'   => wp_timezone_string(),
			'wp_version' => (string) get_bloginfo( 'version' ),
			'theme'      => (string) wp_get_theme()->get( 'Name' ),
			'posts'      => (int) $posts->publish,
			'pages'      => (int) wp_count_posts( 'page' )->publish,
			'drafts'     => (int) $posts->draft,
			'acting_as'  => array(
				'id'    => (int) $user->ID,
				'name'  => $user->display_name,
				'roles' => array_values( $user->roles ),
			),
		);
	}

	/**
	 * List posts.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function posts_list( $input = array() ) {
		$input = (array) $input;
		$type  = (string) ( $input['post_type'] ?? 'post' );
		$obj   = get_post_type_object( $type );
		if ( ! $obj || ! in_array( $type, self::post_types(), true ) || ! current_user_can( $obj->cap->edit_posts ) ) {
			return new \WP_Error( 'forbidden', __( 'You can\'t list that content type.', 'flareo' ) );
		}
		$per   = min( self::PAGE_MAX, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
		$page  = max( 1, (int) ( $input['page'] ?? 1 ) );
		$query = new \WP_Query(
			array(
				'post_type'      => $type,
				'post_status'    => (string) ( $input['status'] ?? 'any' ),
				's'              => (string) ( $input['search'] ?? '' ),
				'posts_per_page' => $per,
				'paged'          => $page,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'perm'           => 'editable',
				'no_found_rows'  => false,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::summary( $post );
		}
		return array(
			'items'     => $items,
			'total'     => (int) $query->found_posts,
			'page'      => $page,
			'next_page' => $page < (int) $query->max_num_pages ? $page + 1 : null,
		);
	}

	/**
	 * A post in a list.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed>
	 */
	private static function summary( \WP_Post $post ): array {
		return array(
			'id'        => $post->ID,
			'type'      => $post->post_type,
			'status'    => $post->post_status,
			'title'     => $post->post_title,
			'modified'  => mysql_to_rfc3339( $post->post_modified_gmt ),
			'link'      => (string) get_permalink( $post ),
			'edit_link' => (string) get_edit_post_link( $post->ID, 'raw' ),
		);
	}

	/**
	 * Read a post. A password-protected post's content is shown only to users who can edit it.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_get( $input ) {
		$post = self::post( (int) ( (array) $input )['id'], 'read_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return self::summary( $post ) + array(
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'author'  => (int) $post->post_author,
			'date'    => mysql_to_rfc3339( $post->post_date_gmt ),
		);
	}

	/**
	 * A post the user may act on.
	 *
	 * @param int    $id  Post ID.
	 * @param string $cap read_post|edit_post|delete_post.
	 * @return \WP_Post|\WP_Error
	 */
	private static function post( int $id, string $cap ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return new \WP_Error( 'not_found', __( 'No post with that ID.', 'flareo' ) );
		}
		$need = 'read_post' === $cap ? 'edit_post' : $cap; // Reading raw content and drafts needs edit rights, as in wp-admin.
		if ( ! current_user_can( $need, $post->ID ) ) {
			return new \WP_Error( 'forbidden', __( 'You can\'t do that to this post.', 'flareo' ) );
		}
		return $post;
	}

	/* ---------------------------------------------------------------- write */

	/**
	 * The fields undo compares and restores.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_Post $post ): array {
		return array(
			'title'        => $post->post_title,
			'content'      => $post->post_content,
			'excerpt'      => $post->post_excerpt,
			'status'       => $post->post_status,
			'modified_gmt' => $post->post_modified_gmt,
		);
	}

	/**
	 * Log a write (or, for an approved request, turn its pending row into the applied one).
	 *
	 * @param array<string, mixed> $row Change row.
	 */
	public static function log( array $row ): int {
		if ( self::$approving > 0 ) {
			// The approved run's own before (what undo needs), over what the request saw when it was held.
			Changes::transition( self::$approving, Changes::RUNNING, Changes::APPLIED, array_intersect_key( $row, array_flip( array( 'before', 'after', 'note' ) ) ) + array( 'after' => null ) );
			return self::$approving;
		}
		return Changes::add( $row );
	}

	/**
	 * Create a draft.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_create( $input ) {
		$input = (array) $input;
		$type  = (string) ( $input['post_type'] ?? 'post' );
		$obj   = get_post_type_object( $type );
		if ( ! $obj || ! in_array( $type, self::post_types(), true ) || ! current_user_can( $obj->cap->create_posts ) ) {
			return new \WP_Error( 'forbidden', __( 'You can\'t create that content type.', 'flareo' ) );
		}
		$id = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_status'  => 'draft',
				'post_title'   => sanitize_text_field( (string) $input['title'] ),
				'post_content' => (string) $input['content'], // kses runs in wp_insert_post for users without unfiltered_html.
				'post_excerpt' => (string) ( $input['excerpt'] ?? '' ),
				'post_author'  => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$post = get_post( $id );
		self::log(
			array(
				'ability'     => 'flareo/post-create',
				'object_type' => $type,
				'object_id'   => $id,
				/* translators: %s: a post title. */
				'summary'     => sprintf( __( 'Created draft “%s”', 'flareo' ), $post->post_title ),
				'after'       => self::snapshot( $post ),
			)
		);
		return self::summary( $post );
	}

	/**
	 * Update title, content or excerpt.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_update( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'], 'edit_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = array_intersect_key( $input, array_flip( array( 'title', 'content', 'excerpt' ) ) );
		if ( array() === $fields ) {
			return new \WP_Error( 'nothing_to_change', __( 'Send a title, content or excerpt.', 'flareo' ) );
		}
		$update = array( 'ID' => $post->ID );
		foreach ( $fields as $field => $value ) {
			$update[ 'post_' . $field ] = 'title' === $field ? sanitize_text_field( (string) $value ) : (string) $value;
		}
		/* translators: %s: a post title. */
		return self::save( $post, $update, 'flareo/post-update', sprintf( __( 'Edited “%s”', 'flareo' ), $post->post_title ) );
	}

	/**
	 * Find and replace exact text in the content.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_find_replace( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'], 'edit_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$find  = (string) $input['find'];
		$count = '' === $find ? 0 : substr_count( $post->post_content, $find );
		if ( 0 === $count ) {
			return new \WP_Error( 'not_found', __( 'That text is not in the post. Read the post first and copy the exact text.', 'flareo' ) );
		}
		if ( $count > 1 && empty( $input['all'] ) ) {
			/* translators: %d: how many times the text is in the post. */
			return new \WP_Error( 'ambiguous', sprintf( __( 'That text is in the post %d times. Send all: true to replace every one, or a longer find.', 'flareo' ), $count ) );
		}
		$content = empty( $input['all'] ) ? self::replace_once( $post->post_content, $find, (string) $input['replace'] ) : str_replace( $find, (string) $input['replace'], $post->post_content );
		/* translators: 1: a post title, 2: how many replacements. */
		$result = self::save(
			$post,
			array(
				'ID'           => $post->ID,
				'post_content' => $content,
			),
			'flareo/post-find-replace',
			/* translators: 1: post title, 2: number of places changed. */
			sprintf( _n( 'Replaced text in “%1$s” (%2$d place)', 'Replaced text in “%1$s” (%2$d places)', empty( $input['all'] ) ? 1 : $count, 'flareo' ), $post->post_title, empty( $input['all'] ) ? 1 : $count )
		);
		if ( is_array( $result ) ) {
			$result['replaced'] = empty( $input['all'] ) ? 1 : $count;
		}
		return $result;
	}

	/**
	 * Replace the first occurrence.
	 *
	 * @param string $haystack Text.
	 * @param string $find     Find.
	 * @param string $replace  Replace.
	 */
	private static function replace_once( string $haystack, string $find, string $replace ): string {
		$pos = strpos( $haystack, $find );
		return false === $pos ? $haystack : substr_replace( $haystack, $replace, $pos, strlen( $find ) );
	}

	/**
	 * Save an update and log it.
	 *
	 * @param \WP_Post             $post    Before.
	 * @param array<string, mixed> $update  wp_update_post fields.
	 * @param string               $ability Ability name.
	 * @param string               $summary Log summary.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function save( \WP_Post $post, array $update, string $ability, string $summary ) {
		$before = self::snapshot( $post );
		$saved  = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		clean_post_cache( $post->ID );
		$after = get_post( $post->ID );
		self::log(
			array(
				'ability'     => $ability,
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'before'      => $before,
				'after'       => self::snapshot( $after ),
			)
		);
		return self::summary( $after );
	}

	/**
	 * Move to the trash.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_trash( $input ) {
		$post = self::post( (int) ( (array) $input )['id'], 'delete_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'already_trashed', __( 'That post is already in the trash.', 'flareo' ) );
		}
		$before = self::snapshot( $post );
		if ( ! wp_trash_post( $post->ID ) ) {
			return new \WP_Error( 'failed', __( 'The post could not be moved to the trash.', 'flareo' ) );
		}
		$after = get_post( $post->ID );
		self::log(
			array(
				'ability'     => 'flareo/post-trash',
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				/* translators: %s: a post title. */
				'summary'     => sprintf( __( 'Moved “%s” to the trash', 'flareo' ), $post->post_title ),
				'before'      => $before,
				'after'       => self::snapshot( $after ),
			)
		);
		return self::summary( $after );
	}

	/**
	 * Delete permanently: held for an administrator's approval unless approvals are bypassed.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_delete( $input ) {
		$input = (array) $input;
		$post  = self::post( (int) $input['id'], 'delete_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		/* translators: %s: a post title. */
		$summary = sprintf( __( 'Delete “%s” permanently', 'flareo' ), $post->post_title );
		$held    = self::hold(
			array(
				'ability'     => 'flareo/post-delete',
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'args'        => $input,
				'before'      => array(
					'title'     => $post->post_title,
					'status'    => $post->post_status,
					'revisions' => count( wp_get_post_revisions( $post->ID, array( 'fields' => 'ids' ) ) ),
					'comments'  => (int) get_comments_number( $post->ID ),
				),
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		$before = self::snapshot( $post );
		if ( ! wp_delete_post( $post->ID, true ) ) {
			return new \WP_Error( 'failed', __( 'The post could not be deleted.', 'flareo' ) );
		}
		self::log(
			array(
				'ability'     => 'flareo/post-delete',
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'before'      => $before,
				'after'       => array( 'deleted' => true ),
			)
		);
		return array(
			'id'      => $post->ID,
			'deleted' => true,
		);
	}

	/**
	 * A permanent tool's gate: the hold result to return now (pending, for an administrator), or null when
	 * it may run (an approved request running, or approvals bypassed by an administrator's setting).
	 *
	 * @param array<string, mixed> $row ability, object_type, object_id, summary, args, before.
	 * @return array<string, mixed>|null
	 */
	public static function hold( array $row ): ?array {
		if ( self::$approving > 0 || Mcp_Options::get( 'bypass_approvals' ) ) {
			return null;
		}
		return Approvals::hold( $row );
	}

	/**
	 * Run an approved request (Approvals::approve()): the tool runs again, now without holding.
	 *
	 * @param int                  $row_id The pending row.
	 * @param string               $ability Ability name.
	 * @param array<string, mixed> $args   Its input.
	 * @return mixed The tool's result.
	 */
	public static function run_approved( int $row_id, string $ability, array $args ) {
		if ( Mask::carries_placeholder( $args ) || isset( $args['_too_large'] ) ) {
			return new \WP_Error( 'cannot_run', __( 'The stored request is incomplete (a hidden or cut value), so it can\'t run.', 'flareo' ) );
		}
		$def = self::defs()[ $ability ] ?? null;
		if ( null === $def && Others::is_other( $ability ) ) {
			$run = static fn( array $a ) => Others::run( $ability, $a );
		} elseif ( null !== $def && 'permanent' === $def['class'] ) {
			$run = $def['callback'];
		} else {
			return new \WP_Error( 'unknown_ability', __( 'This request can no longer run.', 'flareo' ) );
		}
		self::$approving = $row_id;
		try {
			return call_user_func( $run, $args );
		} finally {
			self::$approving = 0;
		}
	}

	/* ----------------------------------------------------------------- undo */

	/**
	 * Undo a logged change: restore the "before" (or untrash, or trash a created draft). Refuses with
	 * `conflict` (409) when the object changed since, unless forced (design §4: "Undo anyway").
	 *
	 * @param int  $id    Change row.
	 * @param bool $force Undo over a later edit.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function undo( int $id, bool $force = false ) {
		$row = Changes::get( $id );
		if ( null === $row || Changes::APPLIED !== $row['status'] ) {
			return new \WP_Error( 'not_undoable', __( 'Only an applied change can be undone.', 'flareo' ), array( 'status' => 400 ) );
		}
		$def = self::defs()[ $row['ability'] ] ?? null;
		if ( null === $def || null === $def['undo'] ) {
			return new \WP_Error( 'not_undoable', __( 'Permanent: can\'t undo.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( is_array( $row['before_data'] ) && isset( $row['before_data']['_too_large'] ) ) {
			return new \WP_Error( 'not_undoable', __( 'The earlier version was too large to keep in the change log, so it can\'t be put back from here. Use the post\'s revisions.', 'flareo' ), array( 'status' => 400 ) );
		}
		$done = call_user_func( $def['undo'], $row, $force );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( true === $done ) {
			Changes::transition( $id, Changes::APPLIED, Changes::UNDONE );
			Changes::add(
				array(
					'ability'     => 'flareo/undo',
					'object_type' => (string) $row['object_type'],
					'object_id'   => (int) $row['object_id'],
					/* translators: %s: the summary of the change undone. */
					'summary'     => sprintf( __( 'Undid: %s', 'flareo' ), (string) $row['summary'] ),
					'note'        => (string) $id,
					'status'      => Changes::APPLIED,
				)
			);
		}
		return array( 'undone' => $id );
	}

	/**
	 * Undo a posts change. Returns null when it logged the undo itself (with the post's snapshots).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Undo over a later edit.
	 * @return true|null|\WP_Error
	 */
	public static function undo_post( array $row, bool $force ) {
		$id   = (int) $row['id'];
		$post = get_post( (int) $row['object_id'] );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the post was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'forbidden', __( 'You can\'t edit this post.', 'flareo' ), array( 'status' => 403 ) );
		}
		$after = (array) $row['after_data'];
		if ( ! $force && isset( $after['modified_gmt'] ) && $post->post_modified_gmt !== $after['modified_gmt'] ) {
			$last = (int) get_post_meta( $post->ID, '_edit_last', true );
			return new \WP_Error(
				'conflict',
				__( 'The post was edited again after this change. Undo anyway to put back the earlier version; both stay in the revisions.', 'flareo' ),
				array(
					'status'    => 409,
					'edited_by' => $last ? (string) get_the_author_meta( 'display_name', $last ) : '',
					'edited_at' => mysql_to_rfc3339( $post->post_modified_gmt ),
				)
			);
		}
		$before = (array) $row['before_data'];
		if ( in_array( $row['ability'], array( 'flareo/post-create', 'flareo/post-trash' ), true ) && ! current_user_can( 'delete_post', $post->ID ) ) {
			return new \WP_Error( 'forbidden', __( 'You can\'t move this post to or from the trash.', 'flareo' ), array( 'status' => 403 ) );
		}
		switch ( $row['ability'] ) {
			case 'flareo/post-create':
				$ok = (bool) wp_trash_post( $post->ID );
				break;
			case 'flareo/post-trash':
				$restore = static fn(): string => (string) ( $before['status'] ?? 'draft' );
				add_filter( 'wp_untrash_post_status', $restore );
				$ok      = (bool) wp_untrash_post( $post->ID );
				remove_filter( 'wp_untrash_post_status', $restore );
				break;
			default:
				if ( isset( $before['_too_large'] ) ) {
					return new \WP_Error( 'too_large', __( 'Couldn\'t undo: the earlier version was too large to keep. Restore it from the post\'s revisions.', 'flareo' ), array( 'status' => 400 ) );
				}
				$ok = ! is_wp_error(
					wp_update_post(
						wp_slash(
							array(
								'ID'           => $post->ID,
								'post_title'   => (string) $before['title'],
								'post_content' => (string) $before['content'],
								'post_excerpt' => (string) $before['excerpt'],
							)
						),
						true
					)
				);
		}
		if ( ! $ok ) {
			return new \WP_Error( 'failed', __( 'Couldn\'t undo: WordPress refused the change.', 'flareo' ), array( 'status' => 500 ) );
		}
		Changes::transition( $id, Changes::APPLIED, Changes::UNDONE );
		clean_post_cache( $post->ID );
		$now = get_post( $post->ID );
		Changes::add(
			array(
				'ability'     => 'flareo/undo',
				'object_type' => $post->post_type,
				'object_id'   => $post->ID,
				/* translators: %s: the summary of the change undone. */
				'summary'     => sprintf( __( 'Undid: %s', 'flareo' ), (string) $row['summary'] ),
				'before'      => self::snapshot( $post ),
				'after'       => $now ? self::snapshot( $now ) : null,
				'note'        => (string) $id,
				'status'      => Changes::APPLIED,
			)
		);
		return null;
	}
}
