<?php
/**
 * The four MCP tools (PLAN-MCP D14): get-started, discover-abilities, get-ability-info, execute-ability.
 * Every other capability is an Ability, found and run through these; every gate is in execute-ability.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * The gateway abilities and the catalog behind them.
 */
final class Gateway {

	/** The four abilities, by MCP tool name. */
	public const TOOLS = array(
		'get-started'        => 'flareo/get-started',
		'discover-abilities' => 'flareo/discover-abilities',
		'get-ability-info'   => 'flareo/get-ability-info',
		'execute-ability'    => 'flareo/execute-ability',
	);

	/** Class (Tools::classes()) to the word the app reads. */
	private const KIND = array(
		'view'      => 'read',
		'edit'      => 'write',
		'permanent' => 'destructive',
	);

	/**
	 * Hooks (Server::boot(), with the adapter ready).
	 */
	public static function hooks(): void {
		add_action( 'wp_abilities_api_init', array( self::class, 'register' ) );
		add_filter( 'mcp_adapter_tool_name', array( self::class, 'tool_name' ), 10, 2 );
	}

	/**
	 * The four tools keep their short names on Flareo's server ("get-started", not "flareo-get-started").
	 *
	 * @param mixed $name    The sanitized name.
	 * @param mixed $ability The ability.
	 * @return mixed
	 */
	public static function tool_name( $name, $ability ) {
		if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) ) {
			return $name;
		}
		$short = array_search( $ability->get_name(), self::TOOLS, true );
		return false === $short ? $name : $short;
	}

	/**
	 * The server's instructions (sent on initialize): what get-started says, without the per-connection part.
	 */
	public static function instructions(): string {
		return 'Flareo AI on this WordPress site. Call get-started first: it says what this connection may do. '
			. 'Then discover-abilities (search, category) to find an ability, get-ability-info for its input schema, '
			. 'and execute-ability with { ability, input } to run it. You act as the user who connected you and can do '
			. 'what they can. Every change is logged, and most can be undone by an administrator.';
	}

	/**
	 * Register the four.
	 */
	public static function register(): void {
		$connect = static fn(): bool => current_user_can( Caps::CONNECT );
		$read    = array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);
		$defs    = array(
			'flareo/get-started'        => array(
				__( 'Get started', 'flareo' ),
				'Start here. What this site is, who you act as, what this connection may do (read, edit or both), how undo works, and what to call next.',
				array(),
				array(),
				'get_started',
				$read,
			),
			'flareo/discover-abilities' => array(
				__( 'Discover abilities', 'flareo' ),
				'List the abilities this connection may run: name, label, description, category and kind (read, write, destructive). Filter with search and category. At most 50 per page; pass next_cursor as cursor for more. An ability whose permission depends on its input (e.g. a post ID) may only show up when run with it.',
				array(
					'search'   => array(
						'type'        => 'string',
						'description' => 'Words to look for in the name, label or description.',
					),
					'category' => array(
						'type'        => 'string',
						'description' => 'Only this category.',
					),
					'kind'     => array(
						'type' => 'string',
						'enum' => array( 'read', 'write', 'destructive' ),
					),
					'cursor'   => array(
						'type'        => 'string',
						'description' => 'next_cursor from the previous page.',
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => Tools::PAGE_MAX,
						'default' => 20,
					),
				),
				array(),
				'discover',
				$read,
			),
			'flareo/get-ability-info'   => array(
				__( 'Get ability info', 'flareo' ),
				'One ability\'s input schema, output schema and annotations. Call it before execute-ability.',
				array(
					'ability' => array(
						'type'        => 'string',
						'description' => 'The ability name, e.g. flareo/post-create.',
					),
				),
				array( 'ability' ),
				'info',
				$read,
			),
			'flareo/execute-ability'    => array(
				__( 'Execute ability', 'flareo' ),
				'Run one ability: { "ability": "flareo/post-create", "input": { ... } }. Only abilities that discover-abilities lists for this connection run. A connection with Read access only gets read_only_connection on a change; one with Edit access only gets edit_only_connection on a read.',
				array(
					'ability' => array(
						'type'        => 'string',
						'description' => 'The ability name.',
					),
					'input'   => array(
						'type'        => 'object',
						'description' => 'The ability\'s input, as get-ability-info describes it.',
					),
				),
				array( 'ability' ),
				'execute',
				array(
					'readonly'    => false,
					'destructive' => false, // The gate decides, per ability.
					'idempotent'  => false,
				),
			),
		);
		foreach ( $defs as $name => list( $label, $description, $properties, $required, $callback, $annotations ) ) {
			$schema = array(
				'type'                 => 'object',
				'properties'           => array() === $properties ? new \stdClass() : $properties,
				'additionalProperties' => false,
			);
			if ( array() !== $required ) {
				$schema['required'] = $required;
			}
			wp_register_ability(
				$name,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => Tools::CATEGORY,
					'input_schema'        => $schema,
					'execute_callback'    => array( self::class, $callback ),
					'permission_callback' => $connect,
					'meta'                => array(
						'annotations'  => $annotations,
						'mcp'          => array( 'public' => false ), // Only on Flareo's server.
						'show_in_rest' => false,
					),
				)
			);
		}
	}

	/**
	 * Every ability the gateway may offer, by name => class (view, edit, permanent). Filterable, so later
	 * work (more Flareo abilities, other plugins' abilities the site owner allows) only adds entries.
	 *
	 * @return array<string, string>
	 */
	public static function catalog(): array {
		$catalog = (array) apply_filters( 'p21_flareo_mcp_catalog', Tools::classes() );
		foreach ( self::TOOLS as $own ) {
			unset( $catalog[ $own ] ); // Never the gateway itself.
		}
		return array_filter( $catalog, static fn( $kind ): bool => isset( self::KIND[ $kind ] ) );
	}

	/**
	 * Whether this connection may use an ability: the app's access (D22: Read for read abilities, Edit for the
	 * rest), and the user's role (WordPress capabilities).
	 *
	 * @param string     $name  Ability name.
	 * @param array|null $input The input, at execute time: an ability whose permission depends on it (another
	 *                          plugin's, checking edit_post on input id) is judged with it. Discovery has none.
	 * @return true|\WP_Error
	 */
	public static function allowed( string $name, ?array $input = null ) {
		$catalog = self::catalog();
		$ability = isset( $catalog[ $name ] ) && function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( null === $ability ) {
			return new \WP_Error(
				'unknown_ability',
				/* translators: %s: an ability name. */
				sprintf( __( 'There is no ability named "%s" here. Call discover-abilities to see what this connection can use.', 'flareo' ), $name )
			);
		}
		$need = Tools::SCOPE[ $catalog[ $name ] ];
		if ( ! in_array( $need, Context::scopes(), true ) ) {
			// D22: SMM's wording (18 §8).
			return 'read' === $need
				? new \WP_Error( 'edit_only_connection', __( 'This app has Edit access only, so it can\'t read from this site. Ask a site administrator to tick Read for it in Flareo AI → Connections → MCP Server.', 'flareo' ), array( 'status' => 403 ) )
				: new \WP_Error( 'read_only_connection', __( 'This app has Read access only, so it can\'t change anything on this site. Ask a site administrator to tick Edit for it in Flareo AI → Connections → MCP Server.', 'flareo' ), array( 'status' => 403 ) );
		}
		if ( true !== $ability->check_permissions( null === $input || array() === $input ? null : $input ) ) {
			return new \WP_Error( 'not_allowed', __( 'Your account on this site can\'t use this ability.', 'flareo' ) );
		}
		return true;
	}

	/**
	 * Get started: the brief.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_started(): array {
		$user   = wp_get_current_user();
		$access = Context::scopes();
		$counts = array_count_values( array_map( static fn( string $c ): string => self::KIND[ $c ], self::visible() ) );
		$brief  = array(
			'site'         => array(
				'name'     => (string) get_bloginfo( 'name' ),
				'url'      => home_url( '/' ),
				'language' => get_locale(),
				'timezone' => wp_timezone_string(),
			),
			'acting_as'    => array(
				'name'  => $user->display_name,
				'roles' => array_values( $user->roles ),
			),
			'access'       => $access, // D22: read, edit or both.
			'abilities'    => $counts,
			'how_it_works' => array(
				'Find abilities with discover-abilities, read one with get-ability-info, run it with execute-ability.',
				'You act as this user: you can do what their role allows on this site, and nothing more.',
				'access read runs the read abilities; access edit runs every other one. Without read, reads return edit_only_connection; without edit, changes return read_only_connection. Do not retry: tell the user an administrator can tick it in Flareo AI → Connections → MCP Server.',
				'Every change is written to the site\'s change log, with this app\'s name. Changes apply at once; an administrator can undo most of them from the change log.',
				'Destructive abilities (kind destructive, such as deleting for good or installing a plugin) can\'t be undone. Ask the user before you run one; prefer an undoable option (such as moving to the trash).',
				'Hidden values (shown as a placeholder) can\'t be written back.',
				'Abilities from other plugins (not flareo/…) are logged, but Flareo can\'t undo their changes.',
			),
			'next'         => in_array( 'read', $access, true )
				? 'Call discover-abilities, then e.g. flareo/posts-list to see the content before you change anything.'
				: 'This connection may only change things, not read them. Call discover-abilities to see what it can run.',
		);
		return $brief + self::skills_and_rules();
	}

	/**
	 * D36: the enabled Rules in full and the enabled Skills' names and when-to-use lines; nothing when
	 * there are none. Exactly as the site's administrators wrote them.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function skills_and_rules(): array {
		$out   = array();
		$rules = Rules::enabled();
		if ( $rules ) {
			$out['rules'] = array(
				'note'  => 'Rules for this site (always follow these):',
				'items' => $rules,
			);
		}
		$skills = Skills::enabled();
		if ( $skills ) {
			$out['skills'] = array(
				'note'  => 'Skills (load one with flareo/skill-get before a task it covers):',
				'items' => array_map( static fn( array $s ): string => $s['slug'] . ': ' . $s['name'] . '. ' . $s['when'], $skills ),
			);
		}
		return $out;
	}

	/**
	 * The abilities this connection may use, name => class.
	 *
	 * @return array<string, string>
	 */
	private static function visible(): array {
		return array_filter(
			self::catalog(),
			static fn( string $kind, string $name ): bool => true === self::allowed( $name ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Discover abilities.
	 *
	 * @param array<string, mixed> $input search, category, kind, cursor, per_page.
	 * @return array<string, mixed>
	 */
	public static function discover( $input = array() ): array {
		$input    = (array) $input;
		$search   = strtolower( trim( (string) ( $input['search'] ?? '' ) ) );
		$category = (string) ( $input['category'] ?? '' );
		$kind     = (string) ( $input['kind'] ?? '' );
		$per_page = max( 1, min( Tools::PAGE_MAX, (int) ( $input['per_page'] ?? 20 ) ) );
		$offset   = max( 0, (int) ( $input['cursor'] ?? 0 ) );
		$items    = array();
		foreach ( self::visible() as $name => $class ) {
			$ability = wp_get_ability( $name );
			$item    = array(
				'name'        => $name,
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
				'category'    => (string) $ability->get_category(),
				'kind'        => self::KIND[ $class ],
			);
			if ( '' !== $category && $category !== $item['category'] ) {
				continue;
			}
			if ( '' !== $kind && $kind !== $item['kind'] ) {
				continue;
			}
			if ( '' !== $search && false === strpos( strtolower( $name . ' ' . $item['label'] . ' ' . $item['description'] ), $search ) ) {
				continue;
			}
			$items[] = $item;
		}
		$page = array_slice( $items, $offset, $per_page );
		$next = $offset + $per_page < count( $items ) ? (string) ( $offset + $per_page ) : null;
		return array(
			'abilities'   => $page,
			'total'       => count( $items ),
			'next_cursor' => $next,
		);
	}

	/**
	 * Get ability info.
	 *
	 * @param array<string, mixed> $input ability.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function info( $input ) {
		$name    = (string) ( ( (array) $input )['ability'] ?? '' );
		$allowed = self::allowed( $name );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$ability = wp_get_ability( $name );
		$meta    = (array) $ability->get_meta();
		return array(
			'name'          => $name,
			'label'         => (string) $ability->get_label(),
			'description'   => (string) $ability->get_description(),
			'category'      => (string) $ability->get_category(),
			'kind'          => self::KIND[ self::catalog()[ $name ] ],
			'input_schema'  => $ability->get_input_schema(),
			'output_schema' => $ability->get_output_schema(),
			'annotations'   => (array) ( $meta['annotations'] ?? array() ),
		);
	}

	/**
	 * Execute an ability, behind every gate: the catalog, the app's access, the user's role, no masked values.
	 * The ability itself checks each object and logs the change.
	 *
	 * @param array<string, mixed> $input ability, input.
	 * @return mixed|\WP_Error
	 */
	public static function execute( $input ) {
		$input   = (array) $input;
		$name    = (string) ( $input['ability'] ?? '' );
		$args    = $input['input'] ?? array();
		$args    = is_object( $args ) ? get_object_vars( $args ) : (array) $args;
		$allowed = self::allowed( $name, $args );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$other = Others::is_other( $name );
		if ( Mask::carries_placeholder( $args ) ) {
			return new \WP_Error( 'masked_value', __( 'The input contains a hidden value. Hidden values can\'t be written back.', 'flareo' ) );
		}
		if ( $other ) {
			return Others::execute( $name, $args ); // Reads with Read access, writes with Edit (D22).
		}
		return wp_get_ability( $name )->execute( $args );
	}
}
