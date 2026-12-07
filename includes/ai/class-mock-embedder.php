<?php
/**
 * Mock embeddings for local sites and tests (W3).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Local and development sites: a deterministic hashed bag of words (64 dims), so hybrid search runs
 * in tests without a key or a network call. Words that share a stem share a dimension.
 */
final class Mock_Embedder implements Embedder {

	/**
	 * Provider id.
	 */
	public function provider(): string {
		return 'mock';
	}

	/**
	 * Model id.
	 */
	public function embed_model(): string {
		return 'mock-embed';
	}

	/**
	 * Dimensions.
	 */
	public function dims(): int {
		return 64;
	}

	/**
	 * Embed texts.
	 *
	 * @param string[] $texts Texts.
	 * @param string   $kind  document|query.
	 * @return array{vectors: list<list<float>>, usage: array<string, int>}
	 */
	public function embed( array $texts, string $kind ): array {
		$vectors = array();
		foreach ( $texts as $text ) {
			$vec = array_fill( 0, 64, 0.0 );
			// The chatbot's tokenizer when it's loaded; a plain word split otherwise (nothing to search then).
			$terms = class_exists( \P21\Flareo\Knowledge\Retriever::class ) ? \P21\Flareo\Knowledge\Retriever::terms( $text ) : (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY );
			foreach ( $terms as $term ) {
				$vec[ crc32( $term ) % 64 ] += 1.0;
			}
			$vectors[] = $vec;
		}
		return array(
			'vectors' => $vectors,
			'usage'   => array( 'input' => 0 ),
		);
	}
}
