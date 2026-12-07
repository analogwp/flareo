<?php
/**
 * Site settings abilities: read and change an allowlist of core settings (D3). Any other option is out of
 * reach; values that look secret are masked on read.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Mask;
use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Options.
 */
final class Option_Tools extends Group {

	/** The settings an app may read and change, with their JSON type. */
	public const ALLOWED = array(
		'blogname'               => 'string',
		'blogdescription'        => 'string',
		'timezone_string'        => 'string',
		'date_format'            => 'string',
		'time_format'            => 'string',
		'start_of_week'          => 'integer',
		'posts_per_page'         => 'integer',
		'default_category'       => 'integer',
		'default_comment_status' => 'string',
		'comment_moderation'     => 'boolean',
		'comment_registration'   => 'boolean',
		'show_on_front'          => 'string',
		'page_on_front'          => 'integer',
		'page_for_posts'         => 'integer',
		'blog_public'            => 'boolean',
	);

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$names = array(
			'type' => 'string',
			'enum' => array_keys( self::ALLOWED ),
		);
		return array(
			'flareo/options-get'    => self::needs(
				'manage_options',
				Tools::def(
					'view',
					__( 'Get site settings', 'flareo' ),
					'Read site settings: title (blogname), tagline (blogdescription), timezone, date and time formats, week start, posts per page, default category, comment settings, the front page settings, search engine visibility (blog_public). Only these.',
					array(
						'names' => array(
							'type'        => 'array',
							'items'       => $names,
							'description' => 'Which; all of them when left out.',
						),
					),
					array(),
					array( self::class, 'get' )
				)
			),
			'flareo/options-update' => self::needs(
				'manage_options',
				Tools::def(
					'edit',
					__( 'Change site settings', 'flareo' ),
					'Change one or more of the settings options-get reads, e.g. { "values": { "blogdescription": "…" } }. Other options can\'t be changed. Can be undone.',
					array(
						'values' => array(
							'type'                 => 'object',
							'minProperties'        => 1,
							'additionalProperties' => false,
							'properties'           => array_map(
								static fn( string $type ): array => array( 'type' => 'boolean' === $type ? array( 'boolean', 'integer' ) : $type ),
								self::ALLOWED
							),
						),
					),
					array( 'values' ),
					array( self::class, 'update' ),
					self::undoer( 'undo' )
				)
			),
		);
	}

	/**
	 * Settings, read as the app sees them.
	 *
	 * @param string[] $names Names.
	 * @return array<string, mixed>
	 */
	private static function read( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			if ( ! isset( self::ALLOWED[ $name ] ) ) {
				continue;
			}
			$v            = get_option( $name );
			$out[ $name ] = 'integer' === self::ALLOWED[ $name ] ? (int) $v : ( 'boolean' === self::ALLOWED[ $name ] ? (bool) (int) $v : (string) $v );
		}
		return Mask::value( $out );
	}

	/**
	 * Get.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::forbidden( __( 'manage site settings', 'flareo' ) );
		}
		$names = (array) ( ( (array) $input )['names'] ?? array() );
		return self::read( array() !== $names ? array_map( 'strval', $names ) : array_keys( self::ALLOWED ) );
	}

	/**
	 * Check a value the way core's settings screens would, plus the references (pages, categories).
	 *
	 * @param string $name  Option.
	 * @param mixed  $value Value.
	 * @return mixed|\WP_Error The value to store.
	 */
	private static function clean( string $name, $value ) {
		switch ( $name ) {
			case 'timezone_string':
				if ( '' !== $value && ! in_array( $value, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true ) ) {
					return new \WP_Error( 'bad_value', __( 'timezone_string must be a timezone name such as Europe/Berlin.', 'flareo' ) );
				}
				return (string) $value;
			case 'start_of_week':
				return max( 0, min( 6, (int) $value ) );
			case 'posts_per_page':
				return max( 1, min( 100, (int) $value ) );
			case 'default_comment_status':
				return 'open' === $value ? 'open' : 'closed';
			case 'show_on_front':
				return 'page' === $value ? 'page' : 'posts';
			case 'page_on_front':
			case 'page_for_posts':
				$page = get_post( (int) $value );
				if ( 0 !== (int) $value && ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) ) {
					return new \WP_Error( 'bad_value', __( 'That must be the ID of a published page (or 0).', 'flareo' ) );
				}
				return (int) $value;
			case 'default_category':
				if ( ! get_term( (int) $value, 'category' ) instanceof \WP_Term ) {
					return new \WP_Error( 'bad_value', __( 'default_category must be a category ID.', 'flareo' ) );
				}
				return (int) $value;
			case 'comment_moderation':
			case 'comment_registration':
			case 'blog_public':
				return $value ? 1 : 0;
			default:
				return sanitize_option( $name, sanitize_text_field( (string) $value ) );
		}
	}

	/**
	 * Update.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::forbidden( __( 'manage site settings', 'flareo' ) );
		}
		$values = (array) ( (array) $input )['values'];
		$clean  = array();
		foreach ( $values as $name => $value ) {
			$name = (string) $name;
			if ( ! isset( self::ALLOWED[ $name ] ) ) {
				/* translators: %s: an option name. */
				return new \WP_Error( 'not_allowed', sprintf( __( 'The setting %s can\'t be changed here.', 'flareo' ), $name ), array( 'status' => 403 ) );
			}
			$v = self::clean( $name, $value );
			if ( is_wp_error( $v ) ) {
				return $v;
			}
			$clean[ $name ] = $v;
		}
		$before = self::read( array_keys( $clean ) );
		foreach ( $clean as $name => $v ) {
			update_option( $name, $v );
		}
		$after = self::read( array_keys( $clean ) );
		Tools::log(
			array(
				'ability'     => 'flareo/options-update',
				'object_type' => 'option',
				'object_id'   => 0,
				/* translators: %s: setting names, comma-separated. */
				'summary'     => sprintf( __( 'Change settings: %s', 'flareo' ), implode( ', ', array_keys( $clean ) ) ),
				'before'      => $before,
				'after'       => $after,
			)
		);
		return $after;
	}

	/**
	 * Undo: the earlier values back, unless they changed again.
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later change.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::forbidden( __( 'manage site settings', 'flareo' ) );
		}
		$after = (array) $row['after_data'];
		$ok    = self::unchanged( self::read( array_keys( $after ) ), $after, $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		foreach ( (array) $row['before_data'] as $name => $value ) {
			if ( ! isset( self::ALLOWED[ $name ] ) ) {
				continue;
			}
			if ( 'boolean' === self::ALLOWED[ $name ] ) {
				$value = $value ? 1 : 0;
			}
			update_option( (string) $name, $value );
		}
		return true;
	}
}
