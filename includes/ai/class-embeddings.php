<?php
/**
 * Embeddings (W3): which embedder a site uses.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\AI;

use P21\Flareo\Pricing;
use P21\Flareo\Settings;
use P21\Flareo\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * Which embedder a site uses.
 *
 * - `embed_provider` = '' (auto): the chat provider, when it can embed (OpenAI, Google, an
 *   OpenAI-compatible profile with an embedding model). Anthropic has no embeddings API, so an
 *   Anthropic-only site has none: keyword and whole-corpus search (PLAN §6).
 * - `embed_provider` = openai|google|compatible: that one, with its own key.
 * - The mock provider (local and development sites only) embeds with a hashed bag of words, so
 *   hybrid search can be tested without a key.
 */
final class Embeddings {

	/** Vector size (PLAN §6). */
	public const DIMS = 512;

	/** Default models. */
	public const OPENAI_MODEL = 'text-embedding-3-small';
	public const GOOGLE_MODEL = 'gemini-embedding-001';

	/**
	 * The embedder for this site, or null when none is configured.
	 */
	public static function current(): ?Embedder {
		/**
		 * Filters the embedder (tests and custom setups).
		 *
		 * @param Embedder|null $embedder Null for the built-in choice.
		 */
		$custom = \P21\Flareo\Hooks::filter( 'embedder', null );
		if ( $custom instanceof Embedder ) {
			return $custom;
		}
		$chat   = (string) Settings::get( 'provider' );
		$choice = (string) Settings::get( 'embed_provider' );
		if ( '' === $choice ) {
			$choice = $chat;
		}
		switch ( $choice ) {
			case 'openai':
				$key = Settings::api_key( 'openai' );
				return '' === $key ? null : new OpenAI_Embedder( $key, self::OPENAI_MODEL, self::DIMS );
			case 'google':
				$key = Settings::api_key( 'google' );
				return '' === $key ? null : new Google_Embedder( $key, self::GOOGLE_MODEL, self::DIMS );
			case 'compatible':
				return null; // D30: the 1.0 slot is frozen; its successor is a provider of its own.
			case 'mock':
				return Settings::provider_allowed( 'mock' ) ? new Mock_Embedder() : null;
			default:
				// D30: an OpenAI-compatible provider that embeds, with the model the chatbot picked for it.
				if ( ! Providers::is_compat( $choice ) || ! Providers::can( $choice )['embed'] ) {
					return null;
				}
				$model = Providers::embed_model( $choice );
				$base  = Providers::profile( $choice )['base_url'];
				if ( '' === $model || '' === $base ) {
					return null;
				}
				return new OpenAI_Embedder( Providers::key( $choice ), $model, self::DIMS, $base, 'compatible' );
		}
	}

	/**
	 * What is embedded for a chunk: its doc title and heading give the text its topic.
	 *
	 * @param string $title   Doc title.
	 * @param string $heading Heading.
	 * @param string $content Text.
	 */
	public static function document_text( string $title, string $heading, string $content ): string {
		return trim( $title . ( '' !== $heading ? ' > ' . $heading : '' ) . "\n\n" . $content );
	}

	/**
	 * Count an embedding call in usage.
	 *
	 * @param Embedder           $embedder Embedder.
	 * @param array<string, int> $usage    Tokens (`input`).
	 */
	public static function record_usage( Embedder $embedder, array $usage ): void {
		if ( 'mock' === $embedder->provider() ) {
			return;
		}
		Usage::record( $usage, Pricing::cost( $embedder->embed_model(), $usage ), $embedder->embed_model() );
	}

	/**
	 * A failed embedding call.
	 *
	 * @param string $reason Short reason (no key, no body).
	 */
	public static function fail( string $reason ): \WP_Error {
		return new \WP_Error( 'embed_failed', __( 'The embedding request failed.', 'flareo' ), array( 'reason' => $reason ) );
	}
}
