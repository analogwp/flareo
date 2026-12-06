<?php
/**
 * Media abilities: list, get, upload (from a URL or base64), update the text fields, delete (permanent).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp\Tools;

use P21\Flareo\Mcp\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Media.
 */
final class Media_Tools extends Group {

	/** File types an app may upload (D3): no SVG (scripts), no archives, no executables. */
	public const TYPES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
		'avif'         => 'image/avif',
		'pdf'          => 'application/pdf',
		'mp3'          => 'audio/mpeg',
		'm4a'          => 'audio/mp4',
		'mp4|m4v'      => 'video/mp4',
		'mov|qt'       => 'video/quicktime',
	);

	/** Base64 uploads stop here (the JSON body carries them); larger files come from a URL. */
	public const BASE64_MAX = 8 * MB_IN_BYTES;

	/**
	 * Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function defs(): array {
		$fields = array(
			'title'       => self::text( 'Title.', 200 ),
			'alt'         => self::text( 'Alternative text for images: what the image shows, for people who can\'t see it.', 500 ),
			'caption'     => self::text( 'Caption.', 1000 ),
			'description' => self::text( 'Description.', 5000 ),
		);
		return array(
			'flareo/media-list'   => self::needs(
				'upload_files',
				Tools::def(
					'view',
					__( 'List media', 'flareo' ),
					'List the media library, newest first: id, title, URL, type, alt text. Filter by search and type (image, video, audio, application).',
					array(
						'search' => self::text( 'Words in the title or file name.' ),
						'type'   => array(
							'type' => 'string',
							'enum' => array( 'image', 'video', 'audio', 'application' ),
						),
					) + self::paging(),
					array(),
					array( self::class, 'items' )
				)
			),
			'flareo/media-get'    => self::needs(
				'upload_files',
				Tools::def(
					'view',
					__( 'Get a media item', 'flareo' ),
					'One media item: URL, type, size, dimensions, title, alt text, caption, description, and the post it is attached to.',
					array( 'id' => self::id() ),
					array( 'id' ),
					array( self::class, 'get' )
				)
			),
			'flareo/media-upload' => self::needs(
				'upload_files',
				Tools::def(
					'edit',
					__( 'Upload media', 'flareo' ),
					'Add a file to the media library from a public https URL (url) or as base64 (data, with filename; up to 8 MB). Images, PDF, MP3/M4A, MP4/MOV only; SVG is refused. Optional title, alt, caption, and post (attach to a post).',
					array(
						'url'      => array(
							'type'        => 'string',
							'format'      => 'uri',
							'description' => 'A public https URL of the file.',
						),
						'data'     => self::text( 'The file, base64-encoded (instead of url).' ),
						'filename' => self::text( 'File name with extension, e.g. photo.jpg (required with data).', 200 ),
						'post'     => self::id( 'Attach to this post.' ),
					) + $fields,
					array(),
					array( self::class, 'upload' ),
					self::undoer( 'undo' ),
					// Drafts need images: new uploads are allowed under Drafts only, attached to nothing or to a draft.
					static fn( $input ): bool => empty( ( (array) $input )['post'] ) || Tools::draft_post( array( 'id' => ( (array) $input )['post'] ) )
				)
			),
			'flareo/media-update' => self::needs(
				'upload_files',
				Tools::def(
					'edit',
					__( 'Update a media item', 'flareo' ),
					'Change a media item\'s title, alt text, caption or description.',
					array( 'id' => self::id() ) + $fields,
					array( 'id' ),
					array( self::class, 'update' ),
					self::undoer( 'undo' )
				)
			),
			'flareo/media-delete' => self::needs(
				'upload_files',
				Tools::def(
					'permanent',
					__( 'Delete a media item', 'flareo' ),
					'Delete a media item and its files permanently. Waits for an administrator\'s approval.',
					array( 'id' => self::id() ),
					array( 'id' ),
					array( self::class, 'delete' )
				)
			),
		);
	}

	/**
	 * An attachment the user may act on.
	 *
	 * @param int    $id  ID.
	 * @param string $cap edit_post, delete_post or read_post.
	 * @return \WP_Post|\WP_Error
	 */
	private static function attachment( int $id, string $cap ) {
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return self::not_found( __( 'media item', 'flareo' ) );
		}
		if ( ! current_user_can( $cap, $id ) ) {
			return self::forbidden( __( 'change this media item', 'flareo' ) );
		}
		return $post;
	}

	/**
	 * An item, as the app reads it.
	 *
	 * @param \WP_Post $post Attachment.
	 * @param bool     $full With the size and the long fields.
	 * @return array<string, mixed>
	 */
	private static function item( \WP_Post $post, bool $full = false ): array {
		$item = array(
			'id'    => $post->ID,
			'title' => $post->post_title,
			'url'   => (string) wp_get_attachment_url( $post->ID ),
			'type'  => $post->post_mime_type,
			'alt'   => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'date'  => mysql_to_rfc3339( $post->post_date_gmt ),
		);
		if ( $full ) {
			$meta  = wp_get_attachment_metadata( $post->ID );
			$file  = get_attached_file( $post->ID );
			$item += array(
				'caption'     => $post->post_excerpt,
				'description' => $post->post_content,
				'width'       => (int) ( $meta['width'] ?? 0 ),
				'height'      => (int) ( $meta['height'] ?? 0 ),
				'bytes'       => $file && file_exists( $file ) ? (int) filesize( $file ) : 0,
				'attached_to' => (int) $post->post_parent,
			);
		}
		return $item;
	}

	/**
	 * The fields undo puts back.
	 *
	 * @param \WP_Post $post Attachment.
	 * @return array<string, string>
	 */
	private static function fields( \WP_Post $post ): array {
		return array(
			'title'       => $post->post_title,
			'alt'         => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'caption'     => $post->post_excerpt,
			'description' => $post->post_content,
		);
	}

	/**
	 * List.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function items( $input = array() ) {
		$input = (array) $input;
		if ( ! current_user_can( 'upload_files' ) ) {
			return self::forbidden( __( 'use the media library', 'flareo' ) );
		}
		list( $page, $per ) = self::page( $input );
		$query              = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => (string) ( $input['type'] ?? '' ),
				's'              => (string) ( $input['search'] ?? '' ),
				'posts_per_page' => $per,
				'paged'          => $page,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		return self::listing( array_map( array( self::class, 'item' ), $query->posts ), (int) $query->found_posts, $page, $per );
	}

	/**
	 * Get.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$post = self::attachment( (int) ( (array) $input )['id'], 'read_post' );
		return is_wp_error( $post ) ? $post : self::item( $post, true );
	}

	/**
	 * Whether a file name's type is on the list; its real type is checked again after download.
	 *
	 * @param string $name File name.
	 */
	public static function allowed_name( string $name ): bool {
		$check = wp_check_filetype( $name, self::TYPES );
		return false !== $check['type'];
	}

	/**
	 * Upload.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upload( $input ) {
		$input = (array) $input;
		if ( ! current_user_can( 'upload_files' ) ) {
			return self::forbidden( __( 'upload files', 'flareo' ) );
		}
		$parent = (int) ( $input['post'] ?? 0 );
		if ( $parent && ! current_user_can( 'edit_post', $parent ) ) {
			return self::forbidden( __( 'attach files to that post', 'flareo' ) );
		}
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
		if ( is_multisite() && upload_is_user_over_quota( false ) ) {
			return new \WP_Error( 'over_quota', __( 'This site has used its upload space.', 'flareo' ), array( 'status' => 413 ) );
		}
		$tmp = self::fetch( $input );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}
		list( $path, $name ) = $tmp;
		// The real content type, not the name: an SVG or a script renamed to .jpg is refused here.
		$real = wp_check_filetype_and_ext( $path, $name, self::TYPES );
		if ( ! $real['type'] || ! in_array( $real['type'], self::TYPES, true ) ) {
			wp_delete_file( $path );
			return new \WP_Error( 'file_type', __( 'This file type can\'t be uploaded here. Use an image (JPEG, PNG, GIF, WebP, AVIF), a PDF, MP3/M4A audio or MP4/MOV video.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( $real['proper_filename'] ) {
			$name = (string) $real['proper_filename'];
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$limit = static fn() => self::TYPES; // Only these, whatever the site allows otherwise.
		add_filter( 'upload_mimes', $limit, 99 );
		$id    = media_handle_sideload(
			array(
				'name'     => $name,
				'tmp_name' => $path,
			),
			$parent,
			isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : null
		);
		remove_filter( 'upload_mimes', $limit, 99 );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $path );
			return $id;
		}
		$post = get_post( $id );
		self::write( $post, $input );
		$post = get_post( $id );
		Tools::log(
			array(
				'ability'     => 'flareo/media-upload',
				'object_type' => 'attachment',
				'object_id'   => $id,
				/* translators: %s: a file name. */
				'summary'     => sprintf( __( 'Upload “%s”', 'flareo' ), $name ),
				'after'       => self::fields( $post ),
			)
		);
		return self::item( $post, true );
	}

	/**
	 * The file, in a temporary path: downloaded (SSRF-safe) or decoded.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{0: string, 1: string}|\WP_Error Path and name.
	 */
	private static function fetch( array $input ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( isset( $input['data'] ) ) {
			$name = sanitize_file_name( (string) ( $input['filename'] ?? '' ) );
			if ( '' === $name || ! self::allowed_name( $name ) ) {
				return new \WP_Error( 'file_type', __( 'Give a filename with an allowed extension (jpg, png, gif, webp, avif, pdf, mp3, m4a, mp4, mov).', 'flareo' ), array( 'status' => 400 ) );
			}
			$data = (string) $input['data'];
			$max  = min( self::BASE64_MAX, (int) wp_max_upload_size() );
			if ( strlen( $data ) > (int) ceil( $max * 4 / 3 ) + 4 ) {
				/* translators: %s: a size such as 8 MB. */
				return new \WP_Error( 'too_large', sprintf( __( 'Base64 uploads are limited to %s here. Give a URL for larger files.', 'flareo' ), size_format( $max ) ), array( 'status' => 413 ) );
			}
			$bytes = base64_decode( preg_replace( '/^data:[^,]*,/', '', $data ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The app sends the file as base64.
			if ( false === $bytes || '' === $bytes ) {
				return new \WP_Error( 'bad_data', __( 'The data isn\'t valid base64.', 'flareo' ), array( 'status' => 400 ) );
			}
			$path = wp_tempnam( $name );
			file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temp file for media_handle_sideload().
			return array( $path, $name );
		}
		$url = (string) ( $input['url'] ?? '' );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return new \WP_Error( 'bad_url', __( 'Give a public https URL, or the file as base64 in data.', 'flareo' ), array( 'status' => 400 ) );
		}
		$name = sanitize_file_name( (string) ( $input['filename'] ?? wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
		if ( '' === $name || ! self::allowed_name( $name ) ) {
			return new \WP_Error( 'file_type', __( 'The URL must end in an allowed file name (jpg, png, gif, webp, avif, pdf, mp3, m4a, mp4, mov), or give filename.', 'flareo' ), array( 'status' => 400 ) );
		}
		$max  = (int) wp_max_upload_size();
		$path = wp_tempnam( $name );
		// wp_safe_remote_get(): no private, loopback or link-local addresses, no redirects to them (SSRF, D3).
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 3,
				'stream'              => true,
				'filename'            => $path,
				'limit_response_size' => $max,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $path );
			return new \WP_Error( 'download_failed', __( 'The file couldn\'t be downloaded from that URL.', 'flareo' ), array( 'status' => 400 ) );
		}
		if ( filesize( $path ) >= $max ) {
			wp_delete_file( $path );
			return new \WP_Error( 'too_large', __( 'The file is larger than this site\'s upload limit.', 'flareo' ), array( 'status' => 413 ) );
		}
		return array( $path, $name );
	}

	/**
	 * Write the text fields given.
	 *
	 * @param \WP_Post             $post  Attachment.
	 * @param array<string, mixed> $input title, alt, caption, description.
	 */
	private static function write( \WP_Post $post, array $input ): void {
		$update = array( 'ID' => $post->ID );
		if ( isset( $input['title'] ) ) {
			$update['post_title'] = sanitize_text_field( (string) $input['title'] );
		}
		if ( isset( $input['caption'] ) ) {
			$update['post_excerpt'] = wp_kses_post( (string) $input['caption'] );
		}
		if ( isset( $input['description'] ) ) {
			$update['post_content'] = wp_kses_post( (string) $input['description'] );
		}
		if ( count( $update ) > 1 ) {
			wp_update_post( wp_slash( $update ) );
		}
		if ( isset( $input['alt'] ) ) {
			update_post_meta( $post->ID, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $input['alt'] ) ) );
		}
	}

	/**
	 * Update.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input ) {
		$input = (array) $input;
		$post  = self::attachment( (int) $input['id'], 'edit_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$before = self::fields( $post );
		self::write( $post, $input );
		$post = get_post( $post->ID );
		Tools::log(
			array(
				'ability'     => 'flareo/media-update',
				'object_type' => 'attachment',
				'object_id'   => $post->ID,
				/* translators: %s: a media title. */
				'summary'     => sprintf( __( 'Update media “%s”', 'flareo' ), $post->post_title ),
				'before'      => $before,
				'after'       => self::fields( $post ),
			)
		);
		return self::item( $post, true );
	}

	/**
	 * Delete permanently (held for approval).
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input ) {
		$input = (array) $input;
		$post  = self::attachment( (int) $input['id'], 'delete_post' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		/* translators: %s: a media title. */
		$summary = sprintf( __( 'Delete media “%s” permanently', 'flareo' ), $post->post_title );
		$held    = Tools::hold(
			array(
				'ability'     => 'flareo/media-delete',
				'object_type' => 'attachment',
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'args'        => $input,
				'before'      => self::item( $post ),
			)
		);
		if ( null !== $held ) {
			return $held;
		}
		$before = self::item( $post, true );
		if ( ! wp_delete_attachment( $post->ID, true ) ) {
			return new \WP_Error( 'failed', __( 'The media item could not be deleted.', 'flareo' ) );
		}
		Tools::log(
			array(
				'ability'     => 'flareo/media-delete',
				'object_type' => 'attachment',
				'object_id'   => $post->ID,
				'summary'     => $summary,
				'before'      => $before,
			)
		);
		return array(
			'deleted' => true,
			'id'      => $post->ID,
		);
	}

	/**
	 * Whether a post uses the file now: as its featured image, or in its content.
	 *
	 * @param \WP_Post $attachment Attachment.
	 */
	private static function used( \WP_Post $attachment ): bool {
		$query = array(
			'post_type'              => 'any',
			'post_status'            => 'any',
			'fields'                 => 'ids',
			'posts_per_page'         => 1,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
		if ( get_posts( $query + array( 'meta_query' => array( array( 'key' => '_thumbnail_id', 'value' => (string) $attachment->ID ) ) ) ) ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One row, only on undo.
			return true;
		}
		// Its path in uploads without the extension ("2026/12/dot"): the file and its resized copies ("dot-300x200.png").
		$file = (string) get_post_meta( $attachment->ID, '_wp_attached_file', true );
		$stem = '' !== $file ? preg_replace( '/\.[^.\/]+$/', '', $file ) : '';
		return '' !== $stem && (bool) get_posts( $query + array( 's' => '"' . $stem . '"', 'post__not_in' => array( $attachment->ID ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	/**
	 * Undo an upload (delete it again) or an update (put the fields back).
	 *
	 * @param array<string, mixed> $row   The change row.
	 * @param bool                 $force Over a later edit.
	 * @return true|\WP_Error
	 */
	public static function undo( array $row, bool $force ) {
		$post = get_post( (int) $row['object_id'] );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return new \WP_Error( 'gone', __( 'Couldn\'t undo: the media item was deleted.', 'flareo' ), array( 'status' => 410 ) );
		}
		$ok = self::unchanged( self::fields( $post ), (array) $row['after_data'], $force );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( 'flareo/media-upload' === $row['ability'] ) {
			if ( ! current_user_can( 'delete_post', $post->ID ) ) {
				return self::forbidden( __( 'delete this media item', 'flareo' ) );
			}
			if ( ! $force && self::used( $post ) ) {
				return new \WP_Error( 'conflict', __( 'A post uses this file now. Undo anyway to delete it.', 'flareo' ), array( 'status' => 409 ) );
			}
			return wp_delete_attachment( $post->ID, true ) ? true : new \WP_Error( 'failed', __( 'Couldn\'t undo: WordPress refused the change.', 'flareo' ), array( 'status' => 500 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden( __( 'change this media item', 'flareo' ) );
		}
		self::write( $post, (array) $row['before_data'] );
		return true;
	}
}
