<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Bot_Icon;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;
use P21\Flareo\Widget;

/**
 * R4 (redesign, ARCH R3 decisions 1 and 2): the offsets' old default 24 becomes the new one on sites
 * that stored it, once (offset_x 0, offset_y 28); the chat box gets the one theme whatever is stored, and the stored theme stays for
 * a rollback. Also the PHP-printed marks on the new default brand colour.
 *
 * @covers \P21\Flareo\Settings
 * @covers \P21\Flareo\Plugin
 * @covers \P21\Flareo\Widget
 * @covers \P21\Flareo\Rest\Visitor_Controller
 * @covers \P21\Flareo\Admin\Bot_Icon
 */
final class Settings_Migrate_Test extends Integration_Test_Case {

	public function set_up(): void {
		parent::set_up();
		Bot_Icon::flush();
	}

	/**
	 * Store raw settings as an older release left them, with no migration run yet.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 */
	private function older_site( array $stored ): void {
		update_option( Settings::OPTION, array_merge( Settings::defaults(), $stored ) );
		delete_option( Settings::REV_OPTION );
		Settings::flush();
	}

	/**
	 * The stored option, raw.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		return (array) get_option( Settings::OPTION );
	}

	public function test_the_migration_runs_on_plugins_loaded(): void {
		$this->assertNotFalse( has_action( 'plugins_loaded', array( Settings::class, 'maybe_migrate' ) ) );
	}

	public function test_a_stored_24_becomes_0_and_the_tab_docks(): void {
		$this->older_site(
			array(
				'offset_x' => 24,
				'offset_y' => 24,
			)
		);
		Settings::maybe_migrate();
		$this->assertSame( array( 0, 28 ), array( $this->stored()['offset_x'], $this->stored()['offset_y'] ), 'x docks to the edge, y moves to the design height' );
		$this->assertSame( array( 0, 28 ), array( Settings::get( 'offset_x' ), Settings::get( 'offset_y' ) ), 'the memo was flushed' );
		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );
		$config = $this->rest( 'GET', '/config' )->get_data();
		$this->assertSame( array( 0, 28 ), array( $config['brand']['offset_x'], $config['brand']['offset_y'] ) );
	}

	public function test_custom_offsets_stay_and_only_the_24_moves(): void {
		$this->older_site(
			array(
				'offset_x' => 24,
				'offset_y' => 40,
			)
		);
		Settings::maybe_migrate();
		$this->assertSame( array( 0, 40 ), array( $this->stored()['offset_x'], $this->stored()['offset_y'] ), 'a custom y stays' );

		$this->older_site(
			array(
				'offset_x' => 10,
				'offset_y' => 200,
			)
		);
		Settings::maybe_migrate();
		$this->assertSame( array( 10, 200 ), array( $this->stored()['offset_x'], $this->stored()['offset_y'] ) );
		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );
	}

	public function test_only_a_stored_y_of_exactly_24_moves_to_28(): void {
		foreach ( array(
			array( 40, 24, 40, 28 ),
			array( 24, 0, 0, 0 ),
			array( 10, 23, 10, 23 ),
			array( 10, 25, 10, 25 ),
			array( 10, 28, 10, 28 ),
			array( 10, 200, 10, 200 ),
		) as [ $x, $y, $want_x, $want_y ] ) {
			$this->older_site(
				array(
					'offset_x' => $x,
					'offset_y' => $y,
				)
			);
			Settings::maybe_migrate();
			$this->assertSame( array( $want_x, $want_y ), array( $this->stored()['offset_x'], $this->stored()['offset_y'] ), "stored {$x}/{$y}" );
		}
	}

	public function test_it_runs_once_so_a_24_chosen_later_stays(): void {
		$this->older_site( array( 'offset_x' => 24 ) );
		Settings::maybe_migrate();
		$this->settings(
			array(
				'offset_x' => 24,
				'offset_y' => 24,
			)
		);
		Settings::maybe_migrate();
		Settings::flush();
		$this->assertSame( array( 24, 24 ), array( Settings::get( 'offset_x' ), Settings::get( 'offset_y' ) ), 'the owner chose 24 after the migration' );
	}

	public function test_the_migration_changes_nothing_else(): void {
		$this->older_site(
			array(
				'offset_x'  => 24,
				'theme'     => 'bold',
				'bot_name'  => 'Ada',
				'position'  => 'left',
				'greeting'  => 'Hi',
				'retrieval' => 'keyword',
			)
		);
		$before = $this->stored();
		Settings::maybe_migrate();
		$after = $this->stored();
		$this->assertSame( 0, $after['offset_x'] );
		unset( $before['offset_x'], $after['offset_x'] );
		$this->assertSame( $before, $after );
		$this->assertSame( 'bold', $after['theme'], 'decision 2: the stored theme stays, for rollback' );
	}

	public function test_a_fresh_site_stores_nothing_but_the_record_and_gets_0(): void {
		delete_option( Settings::OPTION );
		delete_option( Settings::REV_OPTION );
		Settings::flush();
		Settings::maybe_migrate();
		$this->assertFalse( get_option( Settings::OPTION ), 'no settings written for the site' );
		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );
		$this->assertSame( array( 0, 28 ), array( Settings::get( 'offset_x' ), Settings::get( 'offset_y' ) ) );
	}

	public function test_every_stored_theme_sends_the_one_theme(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) ); // admins_only is on by default.
		foreach ( array( 'clean', 'bold' ) as $stored ) {
			$this->older_site( array( 'theme' => $stored ) );
			Settings::maybe_migrate();
			$config = $this->rest( 'GET', '/config' )->get_data();
			$this->assertSame( array( 'soft', 'soft' ), array( $config['theme'], $config['brand']['theme'] ), $stored );

			wp_scripts()->remove( Widget::HANDLE );
			Widget::enqueue();
			$inline = implode( '', (array) wp_scripts()->get_data( Widget::HANDLE, 'before' ) );
			$this->assertSame( 1, preg_match( '/window\.FlareoWidget=(.*);$/s', $inline, $m ), "{$stored}: boot data printed" );
			$this->assertSame( 'soft', json_decode( $m[1], true )['brand']['theme'], "{$stored}: boot data" );
			$this->assertSame( $stored, Settings::get( 'theme' ), "{$stored}: kept for rollback" );
		}
	}

	public function test_the_admin_header_icon_uses_the_new_default_brand(): void {
		$this->settings( array( 'color_light' => '' ) );
		$this->assertSame( '#ffc531', Bot_Icon::brand(), 'no owner colour: the widget default yellow' );
		$this->assertSame( '#1e1c18', Bot_Icon::on_brand( '#ffc531' ), 'warm ink on yellow (D29)' );
		$svg = (string) base64_decode( substr( Bot_Icon::header_icon()['url'], 26 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$this->assertStringContainsString( 'fill="#ffc531"', $svg );
		$this->assertStringContainsString( 'fill="#1e1c18"', $svg );
		$this->assertGreaterThanOrEqual( 3.0, Bot_Icon::ratio( '#ffc531', '#1e1c18' ) );
	}

	public function test_the_solar_flare_mark_parses_as_a_fill_mark_with_its_placement(): void {
		// The paths of design/v2/final/logo/mark-mono.svg, which WAD puts in assets/icons/assistant.svg.
		$mono  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" width="128" height="128"><title>Flareo AI</title><g transform="translate(-4.5 4.5)"><path fill="currentColor" d="M94 70A36 36 0 1 1 22 70A36 36 0 1 1 94 70Z"/><path fill="currentColor" d="M58 13A57 57 0 0 1 115 70A7 7 0 0 1 101 70A43 43 0 0 0 58 27A7 7 0 0 1 58 13Z"/></g></svg>';
		$parse = new \ReflectionMethod( Bot_Icon::class, 'parse' );
		$shape = $parse->invoke( null, 'assistant', $mono );
		$this->assertSame( 'fill', $shape['type'] );
		$this->assertSame( 128.0, $shape['size'] );
		$this->assertSame( 'translate(-4.5 4.5)', $shape['transform'] );
		$this->assertCount( 2, $shape['paths'], 'the disc and the flare' );

		$shapes = new \ReflectionProperty( Bot_Icon::class, 'shapes' );
		$shapes->setValue( null, array( 'assistant' => $shape ) );
		$svg = Bot_Icon::disc_svg( 'assistant' );
		Bot_Icon::flush();
		$this->assertStringContainsString( '<g transform="scale(0.1875)" fill="', $svg, '128 units on the 24 px disc' );
		$this->assertStringContainsString( '<g transform="translate(-4.5 4.5)">', $svg );
		foreach ( $shape['paths'] as $d ) {
			$this->assertStringContainsString( 'd="' . $d . '"', $svg );
		}
		$this->assertStringNotContainsString( 'currentColor', $svg, 'an <img> data URI cannot inherit a colour' );
	}

	public function test_the_shipped_marks_are_the_solar_flare_set(): void {
		$read  = static fn( string $f ): string => (string) file_get_contents( P21_FLAREO_DIR . '/' . $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$flare = 'M58 13A57 57 0 0 1 115 70A7 7 0 0 1 101 70A43 43 0 0 0 58 27A7 7 0 0 1 58 13Z';
		foreach ( array( 'assets/menu-icon.svg', 'assets/bot-avatar.svg', 'assets/plugin-icon.svg', '.wordpress-org/icon.svg' ) as $file ) {
			if ( ! is_readable( P21_FLAREO_DIR . '/' . $file ) ) {
				continue; // .wordpress-org/ is not in the release zip.
			}
			$this->assertStringContainsString( $flare, $read( $file ), $file );
		}
		$this->assertStringContainsString( 'fill="#1E1C18"', $read( 'assets/bot-avatar.svg' ), 'the warm ink tile (D29): an <img> cannot take CSS colours' );
		foreach ( array( 'assets/bot-avatar.svg', 'assets/plugin-icon.svg' ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/#(141b3c|0d1230|182046|1f2a5c|3949ab)/i', $read( $file ), $file . ': no navy (D29)' );
		}
		$this->assertStringNotContainsString( 'var(', $read( 'assets/plugin-icon.svg' ), 'Freemius shows it as an <img>' );
	}

	public function test_d33_clears_colours_equal_to_their_1_0_default_and_keeps_the_owners(): void {
		delete_option( Settings::D33_COLOURS );
		$this->older_site(
			array(
				'color_bg_light'   => '#FFFFFF', // The 1.0 default, any case: cleared.
				'color_text_light' => '#141b3c',
				'color_bg_dark'    => '#26292a', // The owner's: kept.
				'color_text_dark'  => '#EEF0FA',
				'color_light'      => '#ffc531',
				'color_dark'       => '#ff0000',
			)
		);
		update_option( Settings::REV_OPTION, 3 ); // A site that ran D30 already.
		Settings::maybe_migrate();
		$after = $this->stored();
		$this->assertSame( '', $after['color_bg_light'] );
		$this->assertSame( '', $after['color_text_light'] );
		$this->assertSame( '#26292a', $after['color_bg_dark'] );
		$this->assertSame( '', $after['color_text_dark'] );
		$this->assertSame( '', $after['color_light'], 'the brand default too (unchanged in 1.1)' );
		$this->assertSame( '#ff0000', $after['color_dark'] );
		$this->assertSame( Settings::REV, (int) get_option( Settings::REV_OPTION ) );
		$this->assertSame( '1', get_option( Settings::D33_COLOURS ) );

		// Idempotent: a second run (even forced) changes nothing.
		update_option( Settings::REV_OPTION, 3 );
		Settings::maybe_migrate();
		Settings::migrate_d33_colours();
		$this->assertSame( $after, $this->stored() );
	}

	public function test_d33_with_only_custom_colours_changes_nothing_and_says_nothing(): void {
		delete_option( Settings::D33_COLOURS );
		$this->older_site(
			array(
				'color_bg_light'   => '#fafafa',
				'color_text_light' => '#222222',
				'color_light'      => '#ffc531', // Only the brand default: no visible change, no notice line.
			)
		);
		Settings::maybe_migrate();
		$this->assertSame( '#fafafa', $this->stored()['color_bg_light'] );
		$this->assertSame( '#222222', $this->stored()['color_text_light'] );
		$this->assertFalse( get_option( Settings::D33_COLOURS ) );
	}

	public function test_d33_line_in_the_upgrade_notice_data(): void {
		update_option( Settings::D33_COLOURS, '1' );
		update_option( \P21\Flareo\Admin\Mcp_Intro::OPTION, '1' );
		$notices = \P21\Flareo\Admin\Mcp_Intro::notices();
		if ( array() === $notices ) {
			$this->markTestSkipped( 'The upgrade notice needs the MCP Server on.' );
		}
		$this->assertSame( array( 'Chatbot colours updated to the new defaults.' ), $notices[0]['details'] );
		delete_option( Settings::D33_COLOURS );
		$this->assertSame( array(), \P21\Flareo\Admin\Mcp_Intro::notices()[0]['details'] );
	}
}
