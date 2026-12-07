<?php
/**
 * The knowledge chunks table (W1): the only class that reads or writes it.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Knowledge;

use P21\Flareo\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * One row per chunk of a source post: its doc's URL, title and date, the chunk's heading and text,
 * a content hash, and the vector once embedded (float32, little-endian, L2-normalised).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table; every value goes through prepare().
 */
final class Chunks {

	/**
	 * Replace the chunks of one source. Vectors of chunks whose text did not change are kept, so
	 * an edit re-embeds only what changed.
	 *
	 * @param string                                                                                                                     $source_type Source type (`post`).
	 * @param int                                                                                                                        $source_id   Source id.
	 * @param list<array{post_type: string, url: string, title: string, heading: string, content: string, tokens: int, updated: string}> $rows        Chunks in order.
	 * @return int Rows written.
	 */
	public static function replace( string $source_type, int $source_id, array $rows ): int {
		global $wpdb;
		$table = Schema::chunks();
		$old   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT hash, vec, embed_model, dims FROM {$table} WHERE source_type = %s AND source_id = %d AND vec IS NOT NULL", $source_type, $source_id ), ARRAY_A ) as $row ) {
			$old[ (string) $row['hash'] ] = $row;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE source_type = %s AND source_id = %d", $source_type, $source_id ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array_values( $rows ) as $idx => $row ) {
			$hash = self::hash( $row['title'], $row['heading'], $row['content'] );
			$keep = $old[ $hash ] ?? null;
			$wpdb->insert(
				$table,
				array(
					'source_type' => $source_type,
					'source_id'   => $source_id,
					'post_type'   => substr( $row['post_type'], 0, 20 ),
					'idx'         => $idx,
					'url'         => substr( $row['url'], 0, 500 ),
					'title'       => mb_substr( $row['title'], 0, 255 ),
					'heading'     => mb_substr( $row['heading'], 0, 255 ),
					'content'     => $row['content'],
					'tokens'      => max( 0, $row['tokens'] ),
					'hash'        => $hash,
					'updated'     => '' !== $row['updated'] ? $row['updated'] : null,
					'vec'         => $keep['vec'] ?? null,
					'embed_model' => (string) ( $keep['embed_model'] ?? '' ),
					'dims'        => (int) ( $keep['dims'] ?? 0 ),
					'indexed_at'  => $now,
				),
				array( '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
			);
		}
		return count( $rows );
	}

	/**
	 * Hash of a chunk's text, with its title and heading (they are embedded with it).
	 *
	 * @param string $title   Doc title.
	 * @param string $heading Heading.
	 * @param string $content Text.
	 */
	public static function hash( string $title, string $heading, string $content ): string {
		return sha1( $title . "\n" . $heading . "\n" . $content );
	}

	/**
	 * Remove the chunks of one source.
	 *
	 * @param string $source_type Source type.
	 * @param int    $source_id   Source id.
	 */
	public static function delete_source( string $source_type, int $source_id ): void {
		global $wpdb;
		$wpdb->delete(
			Schema::chunks(),
			array(
				'source_type' => $source_type,
				'source_id'   => $source_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Remove chunks not written since a time (a full rebuild drops what it did not see).
	 *
	 * @param string $before UTC datetime.
	 */
	public static function delete_older_than( string $before ): int {
		global $wpdb;
		$table = Schema::chunks();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE indexed_at < %s", $before ) );
	}

	/**
	 * Remove every chunk whose post type is not one of these (a source type was switched off).
	 *
	 * @param string[] $post_types Post types to keep.
	 */
	public static function delete_other_types( array $post_types ): int {
		global $wpdb;
		$table = Schema::chunks();
		if ( ! $post_types ) {
			return (int) $wpdb->query( "DELETE FROM {$table} WHERE source_type = 'post'" ); // DELETE, not TRUNCATE: no implicit commit.
		}
		$in = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE source_type = 'post' AND post_type NOT IN ({$in})", ...$post_types ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built above.
	}

	/**
	 * Remove every chunk of a source type (D36: the skills, when Use Skills is off).
	 *
	 * @param string $source_type Source type.
	 */
	public static function delete_source_type( string $source_type ): int {
		global $wpdb;
		$table = Schema::chunks();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE source_type = %s", $source_type ) );
	}

	/**
	 * The source ids of a source type that have chunks.
	 *
	 * @param string $source_type Source type.
	 * @return list<int>
	 */
	public static function source_ids( string $source_type ): array {
		global $wpdb;
		$table = Schema::chunks();
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT source_id FROM {$table} WHERE source_type = %s", $source_type ) ) );
	}

	/**
	 * Rebuild the table and its FULLTEXT index (InnoDB: recreate + analyze), which purges deleted rows
	 * from the FULLTEXT statistics. Implicit commit and a table copy: Action Scheduler only.
	 */
	public static function optimize(): void {
		global $wpdb;
		$table = Schema::chunks();
		$wpdb->query( "OPTIMIZE TABLE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema.
	}

	/**
	 * Empty the table.
	 */
	public static function truncate(): void {
		global $wpdb;
		$table = Schema::chunks();
		$wpdb->query( "DELETE FROM {$table}" ); // DELETE, not TRUNCATE: no implicit commit.
	}

	/**
	 * Counts: chunks, distinct docs, tokens, chunks embedded with a model.
	 *
	 * @param string $model Embedding model id ('' = none).
	 * @param int    $dims  Dimensions.
	 * @return array{chunks: int, docs: int, tokens: int, embedded: int}
	 */
	public static function counts( string $model = '', int $dims = 0 ): array {
		global $wpdb;
		$table = Schema::chunks();
		$row   = (array) $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS chunks, COUNT(DISTINCT source_type, source_id) AS docs, COALESCE(SUM(tokens), 0) AS tokens, COALESCE(SUM(vec IS NOT NULL AND embed_model = %s AND dims = %d), 0) AS embedded FROM {$table}",
				$model,
				$dims
			),
			ARRAY_A
		);
		return array(
			'chunks'   => (int) ( $row['chunks'] ?? 0 ),
			'docs'     => (int) ( $row['docs'] ?? 0 ),
			'tokens'   => (int) ( $row['tokens'] ?? 0 ),
			'embedded' => '' === $model ? 0 : (int) ( $row['embedded'] ?? 0 ),
		);
	}

	/**
	 * A hash of the whole index (every chunk hash in order): it changes when any text does.
	 */
	public static function fingerprint(): string {
		global $wpdb;
		$table = Schema::chunks();
		$ctx   = hash_init( 'sha256' );
		$after = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, hash FROM {$table} WHERE id > %d ORDER BY id LIMIT 2000", $after ), ARRAY_A );
			$got  = count( $rows );
			foreach ( $rows as $row ) {
				hash_update( $ctx, (string) $row['hash'] );
				$after = (int) $row['id'];
			}
		} while ( 2000 === $got );
		return hash_final( $ctx );
	}

	/**
	 * Every doc with its chunks' text, in a stable order (post type order of $types, then id): the
	 * whole-corpus prompt. Only called when the index fits the context budget.
	 *
	 * @param string[] $types Post types in the order of the sources setting.
	 * @return list<array{id: int, type: string, url: string, title: string, updated: string, text: string}>
	 */
	public static function docs( array $types ): array {
		global $wpdb;
		$table = Schema::chunks();
		$docs  = array();
		$order = array_flip( $types );
		$after = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, post_type, url, title, updated, content FROM {$table} WHERE source_type = 'post' AND id > %d ORDER BY id LIMIT 500", $after ), ARRAY_A );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$key   = (int) $row['source_id'];
				if ( ! isset( $docs[ $key ] ) ) {
					$docs[ $key ] = array(
						'id'      => $key,
						'type'    => (string) $row['post_type'],
						'url'     => (string) $row['url'],
						'title'   => (string) $row['title'],
						'updated' => (string) $row['updated'],
						'parts'   => array(),
					);
				}
				$docs[ $key ]['parts'][ $after ] = (string) $row['content'];
			}
			$got = count( $rows );
		} while ( 500 === $got );

		$out = array();
		foreach ( $docs as $doc ) {
			ksort( $doc['parts'] );
			$doc['text'] = implode( "\n\n", $doc['parts'] );
			unset( $doc['parts'] );
			$out[] = $doc;
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => array( $order[ $a['type'] ] ?? PHP_INT_MAX, $a['id'] ) <=> array( $order[ $b['type'] ] ?? PHP_INT_MAX, $b['id'] )
		);
		return $out;
	}

	/**
	 * Docs (URL and title), at most $limit, in post type then id order: the doc map and link checks.
	 *
	 * @param int $limit Max docs.
	 * @return list<array{id: int, type: string, url: string, title: string}>
	 */
	public static function doc_list( int $limit = 5000 ): array {
		global $wpdb;
		$table = Schema::chunks();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id AS id, post_type AS type, url, title FROM {$table} WHERE source_type = 'post' AND idx = 0 ORDER BY id LIMIT %d", $limit ), ARRAY_A );
		return array_map(
			static fn( array $r ): array => array(
				'id'    => (int) $r['id'],
				'type'  => (string) $r['type'],
				'url'   => (string) $r['url'],
				'title' => (string) $r['title'],
			),
			$rows
		);
	}

	/**
	 * Titles of indexed docs by URL, for the given URLs only.
	 *
	 * @param string[] $urls URLs.
	 * @return array<string, string> Title by URL.
	 */
	public static function titles_for( array $urls ): array {
		global $wpdb;
		$urls = array_values( array_unique( array_filter( array_map( 'strval', $urls ) ) ) );
		if ( ! $urls ) {
			return array();
		}
		$table = Schema::chunks();
		$in    = implode( ', ', array_fill( 0, count( $urls ), '%s' ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT url, title FROM {$table} WHERE idx = 0 AND url IN ({$in})", ...$urls ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built above.
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['url'] ] = (string) $row['title'];
		}
		return $out;
	}

	/**
	 * Chunks by id, with their doc fields (no vectors).
	 *
	 * @param int[] $ids Ids.
	 * @return array<int, array<string, mixed>> Row by id.
	 */
	public static function get( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$table = Schema::chunks();
		$in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source_type, source_id, post_type, idx, url, title, heading, content, tokens, updated FROM {$table} WHERE id IN ({$in})", ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders built above.
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Keyword search with FULLTEXT (W2): title ×3, heading ×2, content ×1, natural language mode.
	 * One sub-query per index, so each MATCH() uses its own FULLTEXT index.
	 *
	 * @param string $query Search words.
	 * @param int    $limit Max rows.
	 * @return array<int, float> Score by chunk id, best first.
	 */
	public static function fulltext( string $query, int $limit ): array {
		global $wpdb;
		$query = trim( (string) preg_replace( '/[^\p{L}\p{N}\s\'_-]+/u', ' ', $query ) );
		if ( '' === $query ) {
			return array();
		}
		$table = Schema::chunks();
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, SUM(s) AS score FROM (
					SELECT id, MATCH(title) AGAINST (%s IN NATURAL LANGUAGE MODE) * 3 AS s FROM {$table} WHERE MATCH(title) AGAINST (%s IN NATURAL LANGUAGE MODE)
					UNION ALL
					SELECT id, MATCH(heading) AGAINST (%s IN NATURAL LANGUAGE MODE) * 2 AS s FROM {$table} WHERE MATCH(heading) AGAINST (%s IN NATURAL LANGUAGE MODE)
					UNION ALL
					SELECT id, MATCH(content) AGAINST (%s IN NATURAL LANGUAGE MODE) AS s FROM {$table} WHERE MATCH(content) AGAINST (%s IN NATURAL LANGUAGE MODE)
				) AS m GROUP BY id ORDER BY score DESC, id ASC LIMIT %d",
				$query,
				$query,
				$query,
				$query,
				$query,
				$query,
				$limit
			),
			ARRAY_A
		);
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = (float) $row['score'];
		}
		return $out;
	}

	/**
	 * Chunks whose title has a word starting with one of these terms (audit N1): `LIKE 'term%'` for the
	 * title's first word and `LIKE '% term%'` for the others ("Using AI" as well as "AI tools"). The
	 * bounded candidate set for a large site's short-term fallback; SQL reads only the title column.
	 *
	 * @param string[] $terms Lowercase terms (letters, digits, `_`, `-`).
	 * @param int      $limit Max rows.
	 * @return int[] Chunk ids.
	 */
	public static function title_prefix( array $terms, int $limit ): array {
		global $wpdb;
		$terms = array_slice( array_values( array_unique( array_filter( array_map( static fn( $t ): string => (string) preg_replace( '/[^\p{L}\p{N}_-]+/u', '', (string) $t ), $terms ) ) ) ), 0, 8 );
		if ( ! $terms ) {
			return array();
		}
		$table = Schema::chunks();
		$or    = array();
		$args  = array();
		foreach ( $terms as $term ) {
			$like   = $wpdb->esc_like( $term );
			$or[]   = '(title LIKE %s OR title LIKE %s)';
			$args[] = $like . '%';
			$args[] = '% ' . $like . '%';
		}
		$args[] = $limit;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE " . implode( ' OR ', $or ) . ' ORDER BY id LIMIT %d', ...$args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder pair per term.
	}

	/**
	 * Walk the table in keyset batches (S4): never more than $size rows in memory.
	 *
	 * @param callable                          $each    Gets each batch.
	 * @param string                            $columns Columns to read (fixed list from the caller).
	 * @param int                               $size    Batch size.
	 * @param array{model?: string, dims?: int} $where   Only rows embedded with this model and dims.
	 * @param int[]|null                        $only    Only these ids (prefilter), or null for all.
	 */
	public static function scan( callable $each, string $columns, int $size = 500, array $where = array(), ?array $only = null ): void {
		global $wpdb;
		$table   = Schema::chunks();
		$allowed = array( 'id', 'source_id', 'post_type', 'title', 'heading', 'content', 'tokens', 'vec', 'url' );
		$cols    = array_values( array_intersect( array_map( 'trim', explode( ',', $columns ) ), $allowed ) );
		if ( ! in_array( 'id', $cols, true ) ) {
			array_unshift( $cols, 'id' );
		}
		$select = implode( ', ', $cols );
		$filter = '';
		$args   = array();
		if ( isset( $where['model'] ) ) {
			$filter .= ' AND vec IS NOT NULL AND embed_model = %s AND dims = %d';
			$args[]  = (string) $where['model'];
			$args[]  = (int) ( $where['dims'] ?? 0 );
		}
		if ( null !== $only ) {
			$only = array_values( array_unique( array_map( 'intval', $only ) ) );
			if ( ! $only ) {
				return;
			}
			sort( $only );
		}
		$after = 0;
		do {
			$in = '';
			if ( null !== $only ) {
				$slice = array_slice( array_values( array_filter( $only, static fn( int $id ): bool => $id > $after ) ), 0, $size );
				if ( ! $slice ) {
					return;
				}
				$in = ' AND id IN (' . implode( ', ', $slice ) . ')'; // Integers only (intval above).
			}
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM {$table} WHERE id > %d{$filter}{$in} ORDER BY id LIMIT %d", $after, ...array_merge( $args, array( $size ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Columns from an allowlist, ids are ints.
			if ( ! $rows ) {
				return;
			}
			$got   = count( $rows );
			$after = (int) $rows[ $got - 1 ]['id'];
			$each( $rows );
		} while ( $got === $size );
	}

	/**
	 * Chunks that need a vector for this model: none yet, another model, or other dimensions.
	 *
	 * @param string $model Embedding model.
	 * @param int    $dims  Dimensions.
	 * @param int    $limit Max rows.
	 * @return list<array{id: int, title: string, heading: string, content: string}>
	 */
	public static function unembedded( string $model, int $dims, int $limit ): array {
		global $wpdb;
		$table = Schema::chunks();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, title, heading, content FROM {$table} WHERE vec IS NULL OR embed_model <> %s OR dims <> %d ORDER BY id LIMIT %d", $model, $dims, $limit ), ARRAY_A );
		return array_map(
			static fn( array $r ): array => array(
				'id'      => (int) $r['id'],
				'title'   => (string) $r['title'],
				'heading' => (string) $r['heading'],
				'content' => (string) $r['content'],
			),
			$rows
		);
	}

	/**
	 * Store a chunk's vector.
	 *
	 * @param int     $id    Chunk id.
	 * @param float[] $vec   Vector.
	 * @param string  $model Embedding model.
	 */
	public static function set_vector( int $id, array $vec, string $model ): void {
		global $wpdb;
		$wpdb->update(
			Schema::chunks(),
			array(
				'vec'         => Vectors::pack( $vec ),
				'embed_model' => $model,
				'dims'        => count( $vec ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%d' ),
			array( '%d' )
		);
	}
}
