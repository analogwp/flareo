<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Tests\Support\Integration_Test_Case;
use P21\Flareo\Widget;
use P21\Flareo\Widget_Strings;

/**
 * Translations (§19.3 item 3): the chat box's strings travel as FlareoWidget.i18n, only those that differ from English;
 * the admin app loads wp-i18n and its JSON translations; the widget strings file is in sync with the widget.
 *
 * @covers \P21\Flareo\Widget_Strings
 * @covers \P21\Flareo\Widget
 * @covers \P21\Flareo\Admin\Admin_Page
 */
final class Translations_Test extends Integration_Test_Case {

	/** A test translation through WordPress's own gettext filter, as a loaded .mo would give. */
	private static function translate_some(): void {
		add_filter(
			'gettext_flareo',
			static fn( string $translation, string $text ): string => array(
				'Ask a question…' => 'Stellen Sie eine Frage',
				'Talk to %s'      => 'Mit %s sprechen',
				'Open chat'       => 'Chat öffnen',
			)[ $text ] ?? $translation,
			10,
			2
		);
	}

	public function test_on_an_english_site_nothing_is_sent(): void {
		$this->assertSame( array(), Widget_Strings::translated() );
		$this->assertArrayHasKey( 'Ask a question…', Widget_Strings::all() );
		$this->assertGreaterThan( 50, count( Widget_Strings::all() ), 'every t( … ) string of the widget' );
	}

	public function test_only_the_translated_strings_are_sent(): void {
		self::translate_some();
		$this->assertSame(
			array(
				'Ask a question…' => 'Stellen Sie eine Frage',
				'Open chat'       => 'Chat öffnen',
				'Talk to %s'      => 'Mit %s sprechen',
			),
			Widget_Strings::translated()
		);
	}

	public function test_the_inline_data_carries_the_translations(): void {
		if ( ! is_readable( P21_FLAREO_DIR . '/' . Widget::script_path() ) ) {
			$this->markTestSkipped( 'The inline data needs the built widget (npm run build:widget).' );
		}
		wp_set_current_user( 0 );
		wp_scripts()->registered = array();
		Widget::enqueue();
		$english = implode( '', (array) wp_scripts()->get_data( Widget::HANDLE, 'before' ) );
		$this->assertStringNotContainsString( '"i18n"', $english, 'nothing to send on an English site' );

		self::translate_some();
		wp_scripts()->registered = array();
		Widget::enqueue();
		$inline = implode( '', (array) wp_scripts()->get_data( Widget::HANDLE, 'before' ) );
		$this->assertStringContainsString( '"i18n":{', $inline );
		$this->assertStringContainsString( '"Ask a question\\u2026":"Stellen Sie eine Frage"', $inline );
	}

	public function test_the_admin_app_loads_wp_i18n_and_its_translations(): void {
		if ( ! is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
			$this->markTestSkipped( 'Needs the built admin app (npm run build:admin).' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Admin_Page::menu();
		wp_scripts()->registered = array();
		Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		$script = wp_scripts()->registered['flareo-admin'] ?? null;
		$this->assertNotNull( $script );
		$this->assertContains( 'wp-i18n', $script->deps );
		$this->assertSame( 'flareo', $script->textdomain );
		$this->assertSame( P21_FLAREO_DIR . '/languages', $script->translations_path );
	}

	public function test_the_skills_chunk_translations_are_merged_on_the_context_page_only(): void {
		if ( ! is_readable( P21_FLAREO_DIR . '/build/admin/admin.js' ) ) {
			$this->markTestSkipped( 'Needs the built admin app (npm run build:admin).' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Admin_Page::menu();
		$json = '{"domain":"messages","locale_data":{"messages":{"":{"domain":"messages","lang":"de"},"Add rule":["Regel hinzufügen"]}}}';
		add_filter( 'pre_load_script_translations', static fn( $found, $file, $handle ) => 'flareo-admin-skills' === $handle ? $json : $found, 10, 3 );

		wp_scripts()->registered = array();
		Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CHATBOT, Admin_Page::SLUG ) );
		$this->assertArrayNotHasKey( 'flareo-admin-skills', wp_scripts()->registered, 'not on other pages' );

		wp_scripts()->registered = array();
		wp_scripts()->queue      = array();
		Admin_Page::enqueue( get_plugin_page_hookname( Admin_Page::CONTEXT, Admin_Page::SLUG ) );
		$chunk = wp_scripts()->registered['flareo-admin-skills'] ?? null;
		$this->assertNotNull( $chunk, 'registered' );
		$this->assertStringEndsWith( '/build/admin-skills/skills.js', $chunk->src );
		$this->assertSame( wp_scripts()->registered['flareo-admin']->ver, $chunk->ver, 'the same ?ver as admin.js' );
		$this->assertNotContains( 'flareo-admin-skills', wp_scripts()->queue, 'never enqueued' );
		$before = implode( '', (array) wp_scripts()->get_data( 'flareo-admin', 'before' ) );
		$this->assertStringContainsString( "wp.i18n.setLocaleData( localeData, domain ); } )( 'flareo', {$json} );", $before );
	}

	public function test_the_widget_strings_file_matches_the_widget_source(): void {
		if ( ! is_dir( P21_FLAREO_DIR . '/apps/widget/src' ) ) {
			$this->markTestSkipped( 'Needs the source tree.' );
		}
		exec( 'command -v node', $found, $missing ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Test only.
		if ( 0 !== $missing ) {
			$this->markTestSkipped( 'Needs Node (the wp-env PHP image has none). CI checks this in the front-end job.' );
		}
		exec( 'node ' . escapeshellarg( P21_FLAREO_DIR . '/scripts/widget-strings.mjs' ) . ' --check 2>&1', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Test only.
		$this->assertSame( 0, $code, implode( "\n", $out ) );
	}
}
