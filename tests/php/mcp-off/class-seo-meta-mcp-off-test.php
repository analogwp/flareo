<?php
/**
 * Flareo's own SEO fields keep printing with the MCP Server off (ARCH, #93 call 4): Core prints them, only
 * when no SEO plugin is active and a value was set. Runs with P21_FLAREO_DISABLE_MODULES=mcp.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\McpOff;

use P21\Flareo\Features;
use P21\Flareo\Seo_Meta;

/**
 * SEO meta with MCP off.
 */
final class Seo_Meta_Mcp_Off_Test extends \WP_UnitTestCase {

	/**
	 * Post id.
	 *
	 * @var int
	 */
	private int $post;

	/**
	 * A published post.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->post = self::factory()->post->create( array( 'post_title' => 'Plain title' ) );
	}

	/**
	 * Drops the filter.
	 */
	public function tear_down(): void {
		remove_all_filters( 'p21_flareo_seo_plugin' );
		parent::tear_down();
	}

	/**
	 * Head output.
	 */
	private function head(): string {
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	/**
	 * Sets every field.
	 */
	private function set_all(): void {
		update_post_meta( $this->post, Seo_Meta::KEYS['title'], 'Own title' );
		update_post_meta( $this->post, Seo_Meta::KEYS['description'], 'Own description & more' );
		update_post_meta( $this->post, Seo_Meta::KEYS['canonical'], 'https://example.org/canonical/' );
		update_post_meta( $this->post, Seo_Meta::KEYS['noindex'], '1' );
	}

	/**
	 * With values set and no SEO plugin, the title, description, noindex and canonical print through WordPress's hooks.
	 */
	public function test_tags_print_with_mcp_off(): void {
		$this->assertFalse( Features::loaded( 'mcp' ) );
		$this->set_all();
		$this->go_to( get_permalink( $this->post ) );

		$this->assertSame( 'Own title', wp_get_document_title() );
		$head = $this->head();
		$this->assertStringContainsString( '<meta name="description" content="Own description &amp; more" />', $head );
		$this->assertStringContainsString( 'noindex', $head );
		$this->assertStringContainsString( '<link rel="canonical" href="https://example.org/canonical/" />', $head );
	}

	/**
	 * Nothing set: WordPress's own output, no description, no noindex.
	 */
	public function test_nothing_prints_without_a_value(): void {
		$this->go_to( get_permalink( $this->post ) );
		$this->assertStringStartsWith( 'Plain title', wp_get_document_title() );
		$head = $this->head();
		$this->assertStringNotContainsString( 'name="description"', $head );
		$this->assertStringNotContainsString( 'noindex', $head );
		$this->assertStringContainsString( '<link rel="canonical" href="' . get_permalink( $this->post ) . '" />', $head );
	}

	/**
	 * With an SEO plugin active, Flareo prints none of its values.
	 */
	public function test_nothing_prints_with_an_seo_plugin(): void {
		$this->set_all();
		foreach ( array( 'yoast', 'rankmath', 'other' ) as $plugin ) {
			remove_all_filters( 'p21_flareo_seo_plugin' );
			add_filter( 'p21_flareo_seo_plugin', static fn() => $plugin );
			$this->go_to( get_permalink( $this->post ) );
			$this->assertStringStartsWith( 'Plain title', wp_get_document_title(), $plugin );
			$head = $this->head();
			$this->assertStringNotContainsString( 'Own description', $head, $plugin );
			$this->assertStringNotContainsString( 'noindex', $head, $plugin );
			$this->assertStringNotContainsString( 'example.org/canonical/', $head, $plugin );
		}
	}
}
