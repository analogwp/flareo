<?php
/**
 * Skills and Rules abilities (D36): read them (any connection; only the enabled ones unless the user may
 * manage them) and, with manage_options, create, change and delete them. Every change is logged and can be
 * undone. Built-in skills can only be turned on or off here.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;
use P21\Flareo\Skills\Rules;
use P21\Flareo\Skills\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Skills and rules.
 */
final class Skill_Tools extends Group {

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$slug    = self::text( 'The skill\'s slug, from get-started or flareo/skills-list.', 200 );
		$enabled = array(
			'type'        => 'boolean',
			'description' => 'true: on (apps see it); false: off.',
		);
		$skill   = array(
			'name'        => self::text( 'Name, up to 80 characters.', Skills::MAX_NAME ),
			'when_to_use' => self::text( 'One sentence: when an app should load this skill. Up to 200 characters.', Skills::MAX_WHEN ),
			'body'        => self::text( 'The instructions, in Markdown. Up to 20 KB.', Skills::MAX_BODY ),
			'enabled'     => $enabled,
		);
		$rule_id = self::id( 'The rule\'s id, from flareo/rules-list.' );
		$at      = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => 'Position in the list, 1 = first.',
		);
		$admin   = array(
			'flareo/skill-create' => Tools::def(
				'edit',
				__( 'Create a skill', 'flareo' ),
				'Creates a custom skill: name (up to 80 characters), when_to_use (up to 200), body in Markdown (up to 20 KB), enabled. At most 100 skills per site. Undo deletes it.',
				$skill,
				array( 'name', 'when_to_use', 'body' ),
				array( self::class, 'skill_create' ),
				self::undoer( 'skill_create_undo' )
			),
			'flareo/skill-update' => Tools::def(
				'edit',
				__( 'Update a skill', 'flareo' ),
				'Changes a custom skill\'s name, when_to_use, body or enabled (send only what changes). Built-in skills can only be turned on or off. Undo puts back the earlier version.',
				array( 'slug' => $slug ) + $skill,
				array( 'slug' ),
				array( self::class, 'skill_update' ),
				self::undoer( 'skill_update_undo' )
			),
			'flareo/skill-delete' => Tools::def(
				'edit',
				__( 'Delete a skill', 'flareo' ),
				'Deletes a custom skill. Built-in skills can\'t be deleted; turn them off instead. Undo restores it.',
				array( 'slug' => $slug ),
				array( 'slug' ),
				array( self::class, 'skill_delete' ),
				self::undoer( 'skill_delete_undo' )
			),
			'flareo/rule-create'  => Tools::def(
				'edit',
				__( 'Create a rule', 'flareo' ),
				'Adds a rule (up to 1,000 characters) at the end of the list, or at position. Rules that are on can\'t total more than 6,000 characters. Undo deletes it.',
				array(
					'text'     => self::text( 'The rule, up to 1,000 characters.', Rules::MAX_TEXT ),
					'enabled'  => $enabled,
					'position' => $at,
				),
				array( 'text' ),
				array( self::class, 'rule_create' ),
				self::undoer( 'rule_create_undo' )
			),
			'flareo/rule-update'  => Tools::def(
				'edit',
				__( 'Update a rule', 'flareo' ),
				'Changes a rule\'s text, enabled or position (send only what changes). Undo puts back the earlier version.',
				array(
					'id'       => $rule_id,
					'text'     => self::text( 'The rule, up to 1,000 characters.', Rules::MAX_TEXT ),
					'enabled'  => $enabled,
					'position' => $at,
				),
				array( 'id' ),
				array( self::class, 'rule_update' ),
				self::undoer( 'rule_update_undo' )
			),
			'flareo/rule-delete'  => Tools::def(
				'edit',
				__( 'Delete a rule', 'flareo' ),
				'Deletes a rule. Undo restores it.',
				array( 'id' => $rule_id ),
				array( 'id' ),
				array( self::class, 'rule_delete' ),
				self::undoer( 'rule_delete_undo' )
			),
		);
		return array(
			'flareo/skills-list' => Tools::def(
				'view',
				__( 'List skills', 'flareo' ),
				'Lists this site\'s skills: slug, name, when to use, built-in or custom, and whether it\'s on. get-started already lists the ones that are on.',
				array(),
				array(),
				array( self::class, 'skills_list' )
			),
			'flareo/skill-get'   => Tools::def(
				'view',
				__( 'Get a skill', 'flareo' ),
				'Returns one skill\'s full instructions (Markdown) by slug. Load a skill before a task it covers, and follow it.',
				array( 'slug' => $slug ),
				array( 'slug' ),
				array( self::class, 'skill_get' )
			),
			'flareo/rules-list'  => Tools::def(
				'view',
				__( 'List rules', 'flareo' ),
				'Lists this site\'s rules in order, with whether each is on. get-started already sends the ones that are on.',
				array(),
				array(),
				array( self::class, 'rules_list' )
			),
		) + array_map( static fn( array $def ): array => self::needs( 'manage_options', $def ), $admin );
	}

	/**
	 * Whether this user may see the skills and rules that are off (and change them).
	 */
	private static function manager(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The admin right, checked again in every write and undo.
	 */
	private static function guard(): ?\WP_Error {
		return self::manager() ? null : self::forbidden( __( 'manage skills and rules', 'flareo' ) );
	}

	/* ----------------------------------------------------------------- skills */

	/**
	 * A skill as the abilities show it (when_to_use, as in the input).
	 *
	 * @param \WP_Post $post      Skill.
	 * @param bool     $with_body With its body.
	 * @return array<string, mixed>
	 */
	private static function skill_out( \WP_Post $post, bool $with_body ): array {
		$row                = Skills::to_array( $post, $with_body );
		$row['when_to_use'] = $row['when'];
		unset( $row['when'], $row['chars'] );
		return $row;
	}

	/**
	 * What undo compares and puts back.
	 *
	 * @param \WP_Post|null $post Skill.
	 * @return array<string, mixed>|null
	 */
	private static function skill_state( ?\WP_Post $post ): ?array {
		if ( null === $post ) {
			return null;
		}
		clean_post_cache( $post->ID );
		$post = get_post( $post->ID );
		return $post ? array_intersect_key( Skills::to_array( $post, true ), array_flip( array( 'slug', 'name', 'when', 'body', 'enabled' ) ) ) : null;
	}

	/**
	 * A skill this user may see, by slug.
	 *
	 * @param array<string, mixed> $input slug.
	 * @return \WP_Post|\WP_Error
	 */
	private static function skill( array $input ) {
		$post = Skills::find( (string) ( $input['slug'] ?? '' ) );
		if ( null === $post || ( 'publish' !== $post->post_status && ! self::manager() ) ) {
			return self::not_found( __( 'skill', 'flareo' ) );
		}
		return $post;
	}

	/**
	 * Input field names to the store's (when_to_use → when).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	private static function skill_fields( array $input ): array {
		if ( array_key_exists( 'when_to_use', $input ) ) {
			$input['when'] = $input['when_to_use'];
		}
		return array_intersect_key( $input, array_flip( array( 'name', 'when', 'body', 'enabled' ) ) );
	}

	/**
	 * List skills.
	 *
	 * @param array<string, mixed> $input Input (none).
	 * @return array<string, mixed>
	 */
	public static function skills_list( $input = array() ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The ability callback signature.
		$items = array();
		foreach ( Skills::posts() as $post ) {
			if ( 'publish' === $post->post_status || self::manager() ) {
				$items[] = self::skill_out( $post, false );
			}
		}
		return array(
			'items' => $items,
			'total' => count( $items ),
		);
	}

	/**
	 * Get a skill.
	 *
	 * @param array<string, mixed> $input slug.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function skill_get( $input ) {
		$post = self::skill( (array) $input );
		return is_wp_error( $post ) ? $post : self::skill_out( $post, true );
	}

	/**
	 * Create a skill.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function skill_create( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = Skills::create( self::skill_fields( (array) $input ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$after = self::skill_state( $post );
		Tools::log(
			array(
				'ability'     => 'flareo/skill-create',
				'object_type' => Skills::POST_TYPE,
				'object_id'   => $post->ID,
				/* translators: %s: a skill name. */
				'summary'     => sprintf( __( 'Create skill “%s”', 'flareo' ), $post->post_title ),
				'before'      => null,
				'after'       => $after,
			)
		);
		return self::skill_out( $post, true );
	}

	/**
	 * Undo a create: delete it, unless it changed since (then undo anyway turns it off, keeping the edits).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function skill_create_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = Skills::find( (string) ( (array) $row['after_data'] )['slug'] );
		if ( null === $post ) {
			return true; // Already gone.
		}
		$changed = self::unchanged( self::skill_state( $post ), (array) $row['after_data'], false );
		if ( is_wp_error( $changed ) ) {
			if ( ! $force ) {
				return $changed;
			}
			$off = Skills::update( $post, array( 'enabled' => false ) );
			return is_wp_error( $off ) ? $off : true;
		}
		return Skills::delete( $post );
	}

	/**
	 * Update a skill.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function skill_update( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input = (array) $input;
		$post  = self::skill( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = self::skill_fields( $input );
		$before = self::skill_state( $post );
		$done   = Skills::update( $post, $fields );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$after = self::skill_state( $done );
		if ( $after !== $before ) {
			Tools::log(
				array(
					'ability'     => 'flareo/skill-update',
					'object_type' => Skills::POST_TYPE,
					'object_id'   => $post->ID,
					/* translators: 1: field names, 2: a skill name. */
					'summary'     => sprintf( __( 'Change %1$s of skill “%2$s”', 'flareo' ), implode( ', ', array_keys( $fields ) ), $done->post_title ),
					'before'      => $before,
					'after'       => $after,
				)
			);
		}
		return self::skill_out( $done, true );
	}

	/**
	 * Undo an update: the earlier name, when to use, body and on/off (on/off only for a built-in).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function skill_update_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$before = (array) $row['before_data'];
		$post   = Skills::find( (string) ( $before['slug'] ?? '' ) );
		if ( null === $post ) {
			return self::not_found( __( 'skill', 'flareo' ) );
		}
		$ok = self::unchanged( self::skill_state( $post ), (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$fields = Skills::is_builtin( $post ) ? array( 'enabled' => (bool) $before['enabled'] ) : array_intersect_key( $before, array_flip( array( 'name', 'when', 'body', 'enabled' ) ) );
		$done   = Skills::update( $post, $fields );
		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Delete a custom skill.
	 *
	 * @param array<string, mixed> $input slug.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function skill_delete( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = self::skill( (array) $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$before = self::skill_state( $post );
		$done   = Skills::delete( $post );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		Tools::log(
			array(
				'ability'     => 'flareo/skill-delete',
				'object_type' => Skills::POST_TYPE,
				'object_id'   => $post->ID,
				/* translators: %s: a skill name. */
				'summary'     => sprintf( __( 'Delete skill “%s”', 'flareo' ), $post->post_title ),
				'before'      => $before,
				'after'       => null,
			)
		);
		return array( 'deleted' => (string) $post->post_name );
	}

	/**
	 * Undo a delete: the skill again, with its slug when it's free.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change (unused: nothing to compare).
	 * @return true|\WP_Error
	 */
	public static function skill_delete_undo( array $row, bool $force ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The undo signature.
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$before = (array) $row['before_data'];
		$post   = Skills::create( array_intersect_key( $before, array_flip( array( 'name', 'when', 'body', 'enabled' ) ) ), (string) ( $before['slug'] ?? '' ) );
		return is_wp_error( $post ) ? $post : true;
	}

	/* ----------------------------------------------------------------- rules */

	/**
	 * What undo compares and puts back: text, on/off and 1-based position.
	 *
	 * @param int $id Rule id.
	 * @return array{text: string, enabled: bool, position: int}|null
	 */
	private static function rule_state( int $id ): ?array {
		clean_post_cache( $id );
		foreach ( Rules::posts() as $i => $post ) {
			if ( (int) $post->ID === $id ) {
				return array(
					'text'     => (string) $post->post_content,
					'enabled'  => 'publish' === $post->post_status,
					'position' => $i + 1,
				);
			}
		}
		return null;
	}

	/**
	 * A rule by id, or the error.
	 *
	 * @param array<string, mixed> $input id.
	 * @return \WP_Post|\WP_Error
	 */
	private static function rule( array $input ) {
		$post = Rules::find( (int) ( $input['id'] ?? 0 ) );
		return null === $post ? self::not_found( __( 'rule', 'flareo' ) ) : $post;
	}

	/**
	 * List rules.
	 *
	 * @param array<string, mixed> $input Input (none).
	 * @return array<string, mixed>
	 */
	public static function rules_list( $input = array() ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The ability callback signature.
		$list = Rules::listing();
		if ( ! self::manager() ) {
			$list['items'] = array_values( array_filter( $list['items'], static fn( array $r ): bool => $r['enabled'] ) );
		}
		return $list;
	}

	/**
	 * Create a rule.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function rule_create( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input = (array) $input;
		$post  = Rules::create( $input['text'] ?? '', ! array_key_exists( 'enabled', $input ) || (bool) $input['enabled'], (int) ( $input['position'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$after = self::rule_state( $post->ID );
		Tools::log(
			array(
				'ability'     => 'flareo/rule-create',
				'object_type' => Rules::POST_TYPE,
				'object_id'   => $post->ID,
				/* translators: %s: the start of a rule. */
				'summary'     => sprintf( __( 'Add rule “%s”', 'flareo' ), wp_html_excerpt( (string) $post->post_content, 60, '…' ) ),
				'before'      => null,
				'after'       => $after,
			)
		);
		return Rules::to_array( $post ) + array(
			'position' => (int) ( $after['position'] ?? 0 ),
			'total'    => Rules::total(),
		);
	}

	/**
	 * Undo a create: delete it, unless it changed since (then undo anyway turns it off).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function rule_create_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = Rules::find( (int) $row['object_id'] );
		if ( null === $post ) {
			return true;
		}
		$now   = self::rule_state( $post->ID );
		$after = (array) $row['after_data'];
		// The position may move as other rules come and go: only the text and on/off count here.
		if ( ( $now['text'] ?? '' ) !== ( $after['text'] ?? '' ) || ( $now['enabled'] ?? null ) !== (bool) ( $after['enabled'] ?? false ) ) {
			if ( ! $force ) {
				return self::unchanged( $now, $after, false );
			}
			$off = Rules::update( $post, array( 'enabled' => false ) );
			return is_wp_error( $off ) ? $off : true;
		}
		return Rules::delete( $post );
	}

	/**
	 * Update a rule.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function rule_update( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$input = (array) $input;
		$post  = self::rule( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$fields = array_intersect_key( $input, array_flip( array( 'text', 'enabled', 'position' ) ) );
		$before = self::rule_state( $post->ID );
		$done   = Rules::update( $post, $fields );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$after = self::rule_state( $post->ID );
		if ( $after !== $before ) {
			Tools::log(
				array(
					'ability'     => 'flareo/rule-update',
					'object_type' => Rules::POST_TYPE,
					'object_id'   => $post->ID,
					/* translators: 1: field names, 2: the start of a rule. */
					'summary'     => sprintf( __( 'Change %1$s of rule “%2$s”', 'flareo' ), implode( ', ', array_keys( $fields ) ), wp_html_excerpt( (string) $done->post_content, 60, '…' ) ),
					'before'      => $before,
					'after'       => $after,
				)
			);
		}
		return Rules::to_array( $done ) + array(
			'position' => (int) ( $after['position'] ?? 0 ),
			'total'    => Rules::total(),
		);
	}

	/**
	 * Undo an update: the earlier text, on/off and position.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function rule_update_undo( array $row, bool $force ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = Rules::find( (int) $row['object_id'] );
		if ( null === $post ) {
			return self::not_found( __( 'rule', 'flareo' ) );
		}
		$ok = self::unchanged( self::rule_state( $post->ID ), (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$done = Rules::update( $post, (array) $row['before_data'] );
		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Delete a rule.
	 *
	 * @param array<string, mixed> $input id.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function rule_delete( $input ) {
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$post = self::rule( (array) $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$before = self::rule_state( $post->ID );
		$done   = Rules::delete( $post );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		Tools::log(
			array(
				'ability'     => 'flareo/rule-delete',
				'object_type' => Rules::POST_TYPE,
				'object_id'   => $post->ID,
				/* translators: %s: the start of a rule. */
				'summary'     => sprintf( __( 'Delete rule “%s”', 'flareo' ), wp_html_excerpt( (string) $post->post_content, 60, '…' ) ),
				'before'      => $before,
				'after'       => null,
			)
		);
		return array(
			'deleted' => (int) $post->ID,
			'total'   => Rules::total(),
		);
	}

	/**
	 * Undo a delete: the rule again, at its old position (a new id).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change (unused: nothing to compare).
	 * @return true|\WP_Error
	 */
	public static function rule_delete_undo( array $row, bool $force ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The undo signature.
		$no = self::guard();
		if ( null !== $no ) {
			return $no;
		}
		$before = (array) $row['before_data'];
		$post   = Rules::create( (string) ( $before['text'] ?? '' ), (bool) ( $before['enabled'] ?? false ), (int) ( $before['position'] ?? 0 ) );
		return is_wp_error( $post ) ? $post : true;
	}
}
