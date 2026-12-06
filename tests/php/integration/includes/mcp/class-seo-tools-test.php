<?php
/**
 * PR 4b-2: SEO abilities. The fields through each SEO plugin's storage (Yoast SEO, Rank Math; Flareo's own
 * meta with none, printed in the head), undo, the post checks, Drafts only, and the audit.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Changes;
use P21\Flareo\Mcp\Tools;
use P21\Flareo\Mcp\Tools\Seo_Tools;
use P21\Flareo\Seo_Meta;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * SEO tools.
 *
 * @covers \P21\Flareo\Mcp\Tools\Seo_Tools
 */
final class Seo_Tools_Test extends Integration_Test_Case {

	/**
	 * Editor.
	 *
	 * @var int
	 */
	private int $editor = 0;

	public function set_up(): void {
		parent::set_up();
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->editor );
		OAuth::set_grant(
			array(
				'id'          => '0123456789abcdef',
				'client_name' => 'Claude',
				'scope'       => OAuth::SCOPES,
			)
		);
		Tools::reset();
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		remove_all_filters( 'p21_flareo_seo_plugin' );
		parent::tear_down();
	}

	/**
	 * Run an ability's callback.
	 *
	 * @param string               $name  Ability.
	 * @param array<string, mixed> $input Input.
	 * @return mixed
	 */
	private static function ability( string $name, array $input = array() ) {
		return call_user_func( Tools::defs()[ $name ]['callback'], $input );
	}

	/**
	 * Use this SEO plugin's storage.
	 *
	 * @param string $plugin yoast|rankmath|aioseo|flareo.
	 */
	private static function plugin( string $plugin ): void {
		remove_all_filters( 'p21_flareo_seo_plugin' );
		add_filter( 'p21_flareo_seo_plugin', static fn() => $plugin );
	}

	public function test_flareo_keeps_the_fields_when_no_seo_plugin_runs_and_prints_them(): void {
		$this->assertSame( 'flareo', Seo_Tools::plugin() );
		$post = self::factory()->post->create( array( 'post_title' => 'Hello' ) );
		$out  = self::ability(
			'flareo/seo-update',
			array(
				'id'          => $post,
				'title'       => 'Hello · Shop',
				'description' => 'A short description of the hello post for search results.',
				'canonical'   => 'https://example.org/hello/',
				'noindex'     => true,
			)
		);
		$this->assertSame( 'flareo', $out['plugin'] );
		$this->assertSame( 'Hello · Shop', get_post_meta( $post, '_p21_flareo_seo_title', true ) );

		$this->go_to( get_permalink( $post ) );
		$this->assertSame( 'Hello · Shop', wp_get_document_title() );
		ob_start();
		Seo_Meta::head();
		$this->assertStringContainsString( '<meta name="description" content="A short description of the hello post for search results." />', (string) ob_get_clean() );
		$this->assertTrue( Seo_Meta::robots( array() )['noindex'] ?? false );
		$this->assertSame( 'https://example.org/hello/', wp_get_canonical_url( $post ) );

		$row = Changes::query( array( 'per_page' => 1 ) )['items'][0];
		$this->assertSame( 'flareo/seo-update', $row['ability'] );
		$this->assertSame( '', $row['before_data']['description'] );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Tools::undo( (int) $row['id'] );
		$this->assertSame(
			array(
				'title'         => '',
				'description'   => '',
				'focus_keyword' => '',
				'canonical'     => '',
				'noindex'       => false,
			),
			Seo_Tools::fields( $post ),
			'undo empties them again'
		);
		$this->assertArrayNotHasKey( 'noindex', Seo_Meta::robots( array() ) );
	}

	public function test_yoast_and_rank_math_storage(): void {
		$post = self::factory()->post->create();
		self::plugin( 'yoast' );
		self::ability(
			'flareo/seo-update',
			array(
				'id'            => $post,
				'description'   => 'Yoast description',
				'focus_keyword' => 'shoes',
				'noindex'       => true,
			)
		);
		$this->assertSame( 'Yoast description', get_post_meta( $post, '_yoast_wpseo_metadesc', true ) );
		$this->assertSame( 'shoes', get_post_meta( $post, '_yoast_wpseo_focuskw', true ) );
		$this->assertSame( '1', get_post_meta( $post, '_yoast_wpseo_meta-robots-noindex', true ) );
		self::ability(
			'flareo/seo-update',
			array(
				'id'      => $post,
				'noindex' => false,
			)
		);
		$this->assertSame( '2', get_post_meta( $post, '_yoast_wpseo_meta-robots-noindex', true ), 'Yoast: 2 is index' );
		$this->assertSame( 'Yoast description', Seo_Tools::fields( $post )['description'], 'fields left out stay' );

		self::plugin( 'rankmath' );
		$fresh = self::factory()->post->create();
		self::ability(
			'flareo/seo-update',
			array(
				'id'      => $fresh,
				'noindex' => true,
			)
		);
		$this->assertSame( array( 'noindex' ), get_post_meta( $fresh, 'rank_math_robots', true ), 'no empty entry when it had none' );
		update_post_meta( $post, 'rank_math_focus_keyword', 'old,second,third' );
		update_post_meta( $post, 'rank_math_robots', array( 'nofollow' ) );
		self::ability(
			'flareo/seo-update',
			array(
				'id'            => $post,
				'focus_keyword' => 'boots',
				'noindex'       => true,
			)
		);
		$this->assertSame( 'boots,second,third', get_post_meta( $post, 'rank_math_focus_keyword', true ), 'the secondary keywords stay' );
		$this->assertSame( array( 'noindex', 'nofollow' ), get_post_meta( $post, 'rank_math_robots', true ) );
		$this->assertSame( 'boots', Seo_Tools::fields( $post )['focus_keyword'] );
		$this->assertTrue( Seo_Tools::fields( $post )['noindex'] );

		$this->go_to( get_permalink( $post ) );
		ob_start();
		Seo_Meta::head();
		$this->assertSame( '', (string) ob_get_clean(), 'with an SEO plugin, Flareo prints nothing' );
	}

	public function test_checks_and_drafts_only(): void {
		$other = self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame(
			'forbidden',
			self::ability(
				'flareo/seo-update',
				array(
					'id'    => $other,
					'title' => 'x',
				)
			)->get_error_code(),
			'someone else\'s post'
		);
		wp_set_current_user( $this->editor );
		$this->assertSame(
			'bad_value',
			self::ability(
				'flareo/seo-update',
				array(
					'id'        => $other,
					'canonical' => 'javascript:alert(1)',
				)
			)->get_error_code()
		);
		$this->assertSame( 'bad_value', self::ability( 'flareo/seo-update', array( 'id' => $other ) )->get_error_code(), 'nothing to change' );
		$this->assertSame( 'not_found', self::ability( 'flareo/seo-get', array( 'id' => 999999 ) )->get_error_code() );

		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertTrue( Tools::drafts_allow( 'flareo/seo-update', array( 'id' => $draft ) ) );
		$this->assertFalse( Tools::drafts_allow( 'flareo/seo-update', array( 'id' => $other ) ), 'live content' );
		$this->assertTrue( Tools::drafts_allow( 'flareo/seo-audit', array() ), 'reads' );
	}

	public function test_the_audit(): void {
		$good = self::factory()->post->create(
			array(
				'post_title'   => 'A good post',
				'post_content' => str_repeat( 'word ', 320 ) . '<img src="a.png" alt="An image">',
			)
		);
		update_post_meta( $good, '_p21_flareo_seo_description', 'A description that is long enough to say something useful here.' );
		$bad = self::factory()->post->create(
			array(
				'post_title'   => str_repeat( 'Long title ', 8 ),
				'post_content' => 'Short. <img src="b.png"> <img src="c.png" alt="">',
			)
		);
		self::factory()->post->create(
			array(
				'post_title'   => str_repeat( 'Long title ', 8 ),
				'post_content' => str_repeat( 'word ', 320 ),
			)
		);
		self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Draft',
			)
		);
		$out = self::ability( 'flareo/seo-audit', array( 'per_page' => 50 ) );
		$this->assertSame( 3, $out['checked'], 'published only' );
		$ids = array_column( $out['items'], 'id' );
		$this->assertNotContains( $good, $ids, 'no problems: not listed' );
		$item = $out['items'][ array_search( $bad, $ids, true ) ];
		$this->assertContains( 'missing_description', $item['issues'] );
		$this->assertContains( 'title_too_long', $item['issues'] );
		$this->assertContains( 'thin_content', $item['issues'] );
		$this->assertContains( 'images_missing_alt', $item['issues'] );
		$this->assertSame( 2, $item['images_missing_alt'], 'no alt and an empty alt' );
		$this->assertSame( 1, $out['summary']['duplicate_title'] );
		$this->assertSame( 'not_found', self::ability( 'flareo/seo-audit', array( 'post_type' => 'nope' ) )->get_error_code() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/seo-audit' )->get_error_code() );
	}

	public function test_noindex_undo_goes_back_to_the_plugins_default(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array(
			'yoast'    => '_yoast_wpseo_meta-robots-noindex',
			'rankmath' => 'rank_math_robots',
		) as $plugin => $key ) {
			self::plugin( $plugin );
			$post = self::factory()->post->create();
			self::ability(
				'flareo/seo-update',
				array(
					'id'      => $post,
					'noindex' => true,
				)
			);
			self::ability(
				'flareo/seo-update',
				array(
					'id'      => $post,
					'noindex' => false,
				)
			);
			$this->assertTrue( metadata_exists( 'post', $post, $key ), $plugin . ': an explicit index now' );
			foreach ( Changes::query( array( 'per_page' => 2 ) )['items'] as $row ) {
				$this->assertArrayHasKey( 'undone', Tools::undo( (int) $row['id'] ), $plugin );
			}
			$this->assertFalse( metadata_exists( 'post', $post, $key ), $plugin . ': no meta, as before (the post type\'s default applies)' );
		}
	}

	public function test_other_seo_plugins_are_reported_not_written(): void {
		$post = self::factory()->post->create();
		foreach ( array( 'other', 'aioseo' ) as $forced ) { // AIOSEO without its classes counts as unknown, never a fatal.
			self::plugin( $forced );
			$this->assertSame( 'other', Seo_Tools::plugin() );
			$this->assertSame( 'unsupported', self::ability( 'flareo/seo-get', array( 'id' => $post ) )->get_error_code() );
			$this->assertSame(
				'unsupported',
				self::ability(
					'flareo/seo-update',
					array(
						'id'    => $post,
						'title' => 'x',
					)
				)->get_error_code()
			);
			$this->assertSame( 'unsupported', self::ability( 'flareo/seo-audit' )->get_error_code() );
			$this->go_to( get_permalink( $post ) );
			ob_start();
			Seo_Meta::head();
			$this->assertSame( '', (string) ob_get_clean(), 'no duplicate tags' );
		}
	}

	public function test_canonical_and_read_rights(): void {
		$post = self::factory()->post->create();
		$set  = fn( string $url ) => self::ability(
			'flareo/seo-update',
			array(
				'id'        => $post,
				'canonical' => $url,
			)
		);
		$this->assertIsArray( $set( 'http://staging.local:8888/page/' ), 'staging and intranet URLs are fine' );
		foreach ( array( 'ftp://example.org/x', 'not a url', 'https://', 'javascript:alert(1)' ) as $bad ) {
			$this->assertSame( 'bad_value', $set( $bad )->get_error_code(), $bad );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 'forbidden', self::ability( 'flareo/seo-get', array( 'id' => $post ) )->get_error_code(), 'reading SEO fields needs the right to edit the post' );
	}
}
