<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\Admin\Admin_Page;
use P21\Flareo\Hooks;
use P21\Flareo\Knowledge\Knowledge_Base;
use P21\Flareo\Plugin;
use P21\Flareo\Schema;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;

/**
 * Flareo AI 1.0.0-alpha.1 (Stage 0): the plugin's names, pinned. Flareo AI is a fresh install base:
 * no other plugin's data is read or migrated, and nothing updates from GitHub.
 *
 * @covers \P21\Flareo\Hooks
 * @covers \P21\Flareo\Plugin
 * @covers \P21\Flareo\Schema
 */
final class Naming_Test extends Integration_Test_Case {

	public function test_the_plugin_header_names_flareo_ai_and_has_no_update_uri(): void {
		$headers = get_file_data(
			P21_FLAREO_FILE,
			array(
				'name'    => 'Plugin Name',
				'version' => 'Version',
				'domain'  => 'Text Domain',
				'wp'      => 'Requires at least',
				'php'     => 'Requires PHP',
				'uri'     => 'Update URI',
			)
		);
		$this->assertSame(
			array(
				'name'    => 'Flareo AI – AI Chatbot with Claude, ChatGPT & other AI models',
				'version' => P21_FLAREO_VERSION,
				'domain'  => 'flareo',
				'wp'      => '6.9',
				'php'     => '8.2',
				'uri'     => '',
			),
			$headers,
			'no Update URI: updates come from WordPress.org only (guideline 8)'
		);
		$this->assertSame( 'flareo.php', basename( P21_FLAREO_FILE ), 'the main file stays flareo/flareo.php' );
	}

	public function test_rest_namespace_admin_slugs_and_filters_are_prefixed(): void {
		$routes = array_keys( rest_get_server()->get_routes() );
		$this->assertContains( '/p21-flareo/v1/config', $routes );
		$this->assertSame( array( 'flareo', 'flareo-knowledge', 'flareo-conversations' ), array( Admin_Page::SLUG, Admin_Page::KNOWLEDGE, Admin_Page::CONVERSATIONS ) );

		add_filter( 'p21_flareo_product_name', static fn(): string => 'New name' );
		add_filter( 'acme_chat_product_name', static fn(): string => 'Other name' );
		$this->assertSame( 'New name', Hooks::filter( 'product_name', 'Default' ), 'only p21_flareo_* filters run' );
	}

	public function test_storage_names_are_p21_flareo(): void {
		global $wpdb;
		$this->assertSame( $wpdb->prefix . 'p21_flareo_conversations', Schema::conversations() );
		$this->assertSame( $wpdb->prefix . 'p21_flareo_messages', Schema::messages() );
		$this->assertSame( $wpdb->prefix . 'p21_flareo_counters', Schema::counters() );
		$this->assertSame( 'p21_flareo_schema_version', Schema::OPTION );
		$this->assertSame( 'p21_flareo_settings', Settings::OPTION );
		$this->assertSame( 'p21_flareo_entry', Knowledge_Base::POST_TYPE );
		$this->assertTrue( post_type_exists( 'p21_flareo_entry' ) );
		$this->assertSame( array( 'p21_flareo_view_logs', 'p21_flareo_reply' ), array( Plugin::CAP_VIEW, Plugin::CAP_REPLY ) );
		$this->assertSame( 'p21_flareo_version', Plugin::VERSION_OPTION );
	}

	public function test_no_other_plugins_settings_option_is_read(): void {
		update_option( 'acme_chat_settings', array( 'bot_name' => 'Other bot' ) );
		Settings::flush();
		$this->assertSame( 'Assistant', Settings::bot_name(), 'a fresh install: nothing is migrated from another plugin' );
	}

	public function test_no_github_updater_and_no_switch_over_are_hooked(): void {
		$this->assertFalse( class_exists( 'P21\\Flareo\\Updater', false ) );
		$this->assertFalse( class_exists( 'P21\\Flareo\\Switch_Over', false ) );
		$this->assertFalse( has_action( 'pre_uninstall_plugin' ), 'nothing watches other plugins\' uninstalls' );
		foreach ( array( 'pre_set_site_transient_update_plugins', 'plugins_api', 'upgrader_pre_download' ) as $hook ) {
			global $wp_filter;
			$callbacks = isset( $wp_filter[ $hook ] ) ? wp_json_encode( array_keys( (array) $wp_filter[ $hook ]->callbacks ) ) . print_r( $wp_filter[ $hook ]->callbacks, true ) : ''; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
			$this->assertStringNotContainsString( 'P21\\Flareo', (string) $callbacks, "{$hook}: no own updater" );
		}
	}

	public function test_freemius_is_opt_in_only_and_uses_the_bundled_icon(): void {
		$this->assertTrue( function_exists( 'p21_flareo_fs' ), 'Freemius ships in vendor/' );
		$fs = p21_flareo_fs();
		$this->assertFalse( $fs->is_registered(), 'no account before the admin opts in' );
		$icon = $fs->apply_filters( 'plugin_icon', false );
		$this->assertSame( P21_FLAREO_DIR . '/assets/plugin-icon.svg', wp_normalize_path( (string) $icon ), 'a local icon: Freemius never downloads one before the opt-in' );
		$this->assertFileExists( (string) $icon );
	}

	public function test_no_screen_waits_on_a_pending_opt_in(): void {
		// D14 (wp.org): with the opt-in neither accepted nor skipped, every screen opens; Freemius
		// takes over only its own address.
		global $submenu, $menu, $_registered_pages;
		$fs = p21_flareo_fs();
		$this->assertFalse( $fs->is_registered() );
		$this->assertFalse( $fs->is_anonymous(), 'pending: not skipped either' );
		// Freemius switches itself on once its connectivity check has run on a real admin page; here,
		// by hand, to reach the state the audit saw (activation mode).
		$on = new \ReflectionProperty( \Freemius::class, '_is_on' );
		$on->setAccessible( true ); // phpcs:ignore Generic.PHP.DeprecatedFunctions -- Needed before PHP 8.1 semantics; harmless after.
		$was_on = $on->isInitialized( $fs ) ? $on->getValue( $fs ) : null;
		$on->setValue( $fs, true );
		$this->assertTrue( $fs->is_activation_mode(), 'the state the audit saw' );
		$this->assertStringContainsString( 'flareo-optin=1', $fs->get_activation_url(), 'the opt-in has its own address' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$saved = array( $menu, $submenu, $_registered_pages, $_SERVER['REQUEST_URI'] ?? '' );
		try {
			foreach ( array( Admin_Page::SLUG, Admin_Page::KNOWLEDGE, Admin_Page::CONVERSATIONS ) as $page ) {
				$menu                   = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh admin menu per page.
				$submenu                = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$_registered_pages      = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=' . $page;
				Admin_Page::menu();
				$fs->_prepare_admin_menu(); // What Freemius runs on admin_menu.
				$this->assertSame( array( Admin_Page::SLUG, Admin_Page::KNOWLEDGE, Admin_Page::CONVERSATIONS ), array_column( (array) ( $submenu[ Admin_Page::SLUG ] ?? array() ), 2 ), "all three screens on {$page}" );
				$this->assertFalse( has_action( get_plugin_page_hookname( Admin_Page::SLUG, '' ), array( $fs, '_connect_page_render' ) ), "Settings is not replaced by the opt-in on {$page}" );
			}
		} finally {
			[ $menu, $submenu, $_registered_pages, $_SERVER['REQUEST_URI'] ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			set_current_screen( 'front' );
			$on->setValue( $fs, $was_on );
		}
	}

	/**
	 * Audit F1 (ARCH round 6): a link alone must not run the SDK's "install with new user" step (its nonce
	 * check is commented out upstream). The request needs the state this user's opt-in screen put in the
	 * return link: single use, 15 minutes, this user only; and the SDK's own nonce.
	 */
	public function test_the_opt_in_return_link_needs_this_users_state_once(): void {
		$fs     = p21_flareo_fs();
		$action = $fs->get_unique_affix() . '_activate_new';
		$optin  = \P21\Flareo\Admin\Optin::class;
		$this->assertSame( 'flareo_activate_new', $action );
		$this->assertSame( 999999998, has_action( 'admin_menu', array( $optin, 'guard' ) ), 'on admin_menu just before the SDK (core fires admin_menu before admin_init)' );
		$this->assertFalse( has_action( 'init', array( $optin, 'guard' ) ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		set_current_screen( 'dashboard' );
		$saved = $_REQUEST;
		$allow = static function ( array $request ) use ( $action, $optin ): bool {
			$_REQUEST = $request; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $optin::allows( $action );
		};
		try {
			$return = (string) $fs->get_opt_in_params()['return_url'];
			$this->assertStringContainsString( 'flareo-optin=1', $return, 'WAD re-audit 2: the return link is the opt-in address, where the SDK installs' );
			$this->assertStringContainsString( 'fs_action=' . $action, $return );

			ob_start();
			$optin::print_state();
			$script = (string) ob_get_clean();
			$this->assertStringContainsString( '"flareo_state"', $script, 'the opt-in screen adds the state to the return link' );
			preg_match( '/"([0-9a-f]{32})"/', $script, $m );
			$printed = $m[1] ?? '';
			$this->assertNotSame( '', $printed );

			$nonce = wp_create_nonce( $action );
			$keys  = array(
				'user_id'            => '1',
				'user_public_key'    => 'pk_x',
				'user_secret_key'    => 'sk_x',
				'install_id'         => '2',
				'install_public_key' => 'pk_y',
				'install_secret_key' => 'sk_y',
			);
			$ask   = static fn( string $state, string $n = '' ): array => array(
				'fs_action'    => $action,
				'_wpnonce'     => '' === $n ? $nonce : $n,
				'flareo_state' => $state,
			) + $keys;

			$this->assertTrue( $allow( array( 'fs_action' => 'flareo_skip_activation' ) ), 'other SDK actions are not touched' );
			$this->assertFalse(
				$allow(
					array(
						'fs_action' => $action,
						'_wpnonce'  => $nonce,
					) + $keys
				),
				'the audit\'s forged link: a nonce but no state'
			);
			$this->assertFalse( $allow( $ask( str_repeat( 'a', 32 ) ) ), 'a made-up state' );
			$this->assertTrue( $allow( $ask( $printed ) ), 'the state from this user\'s opt-in screen, with the SDK\'s nonce' );
			$this->assertFalse( $allow( $ask( $printed ) ), 'once' );

			$state = $optin::mint_state();
			$this->assertFalse(
				$allow(
					array(
						'action'       => $action,
						'flareo_state' => $state,
					) + $keys
				),
				'no nonce (the ?action= form)'
			);
			$this->assertFalse( $allow( $ask( $state ) ), 'a refused try uses the state up' );

			wp_set_current_user( $other );
			$theirs = $optin::mint_state();
			wp_set_current_user( $admin );
			$this->assertFalse( $allow( $ask( $theirs ) ), 'another user\'s state' );

			$late = $optin::mint_state();
			$rows = get_user_meta( $admin, $optin::STATE_META, true );
			foreach ( $rows as $i => $row ) {
				$rows[ $i ]['exp'] = time() - 1;
			}
			update_user_meta( $admin, $optin::STATE_META, $rows );
			$this->assertFalse( $allow( $ask( $late ) ), 'after 15 minutes' );
			$this->assertSame( 900, $optin::STATE_TTL );
		} finally {
			$_REQUEST = $saved; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			set_current_screen( 'front' );
		}
	}

	public function test_a_refused_link_returns_to_the_opt_in_with_a_notice_and_no_sdk_call(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		$saved    = array( $_REQUEST, $_GET );
		$http     = 0;
		$count    = static function ( $pre ) use ( &$http ) {
			++$http;
			return $pre;
		};
		$redirect = static function ( string $to ): string {
			throw new \RuntimeException( $to ); // Stops before exit.
		};
		add_filter( 'pre_http_request', $count, 0 );
		add_filter( 'wp_redirect', $redirect );
		try {
			$_REQUEST = array(
				'fs_action'       => 'flareo_activate_new',
				'user_id'         => '1',
				'user_secret_key' => 'sk_x',
			); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$to       = '';
			try {
				\P21\Flareo\Admin\Optin::guard();
			} catch ( \RuntimeException $e ) {
				$to = $e->getMessage();
			}
			$this->assertStringContainsString( 'page=flareo&flareo-optin=1&flareo-optin-refused=1', $to, 'back to the opt-in screen, without the keys' );
			$this->assertSame( 0, $http, 'no SDK call' );

			$_GET = array( 'flareo-optin-refused' => '1' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			ob_start();
			p21_flareo_fs()->do_action( 'connect/before_message', 'activation' );
			$this->assertStringContainsString( 'nothing was shared', (string) ob_get_clean(), 'inside the opt-in screen, where the SDK hides admin notices' );
			$this->assertContains( 'optin-refused', array_column( \P21\Flareo\Admin\Notices::for_screen( 'settings' ), 'id' ), 'in a Flareo screen\'s notices' );
			$_GET = array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->assertNotContains( 'optin-refused', array_column( \P21\Flareo\Admin\Notices::for_screen( 'settings' ), 'id' ) );
		} finally {
			[ $_REQUEST, $_GET ] = $saved; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			remove_filter( 'pre_http_request', $count, 0 );
			remove_filter( 'wp_redirect', $redirect );
			set_current_screen( 'front' );
		}
	}

	public function test_freemius_notices_show_only_on_flareo_screens(): void {
		$fs      = p21_flareo_fs();
		$notices = \FS_Admin_Notices::instance( 'flareo', 'Flareo AI', $fs->get_unique_affix() );
		$notices->add( 'You are just one step away - opt in', '', 'update-nag', false, 'flareo_test_nag' ); // What the SDK adds before a choice (§9a row 11).
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$saved = $_GET;
		set_current_screen( 'dashboard' );
		try {
			foreach ( array(
				''                     => false,
				'plugin-check'         => false,
				'flareo'               => true,
				'flareo-knowledge'     => true,
				'flareo-conversations' => true,
			) as $page => $shown ) {
				$_GET = '' === $page ? array() : array( 'page' => $page );
				ob_start();
				do_action( 'admin_notices' );
				$html = (string) ob_get_clean();
				$this->assertSame( $shown, str_contains( $html, 'one step away' ), '' === $page ? 'not on the dashboard' : "page={$page}" );
			}
		} finally {
			$_GET = $saved;
			$notices->remove_sticky( 'flareo_test_nag' );
			set_current_screen( 'front' );
		}
		$this->assertFalse( \P21\Flareo\Admin\Optin::only_on_flareo_screens( false ), 'never shows what the SDK hid' );
	}

	public function test_the_opt_in_says_what_is_shared_and_that_analogwp_may_email(): void {
		$fs      = p21_flareo_fs();
		$message = (string) $fs->apply_filters( 'connect_message', 'SDK default: occasional offers' );
		$this->assertSame( esc_html( \P21\Flareo\Admin\Optin::text() ), $message );
		foreach ( array( 'first and last name and email address', 'address and title', 'WordPress and PHP versions', 'Freemius SDK versions', 'deactivated or uninstalled', 'plugins and themes', 'site content, your AI provider keys and your visitors&#039; chats are never shared', 'If you opt in, AnalogWP may also email you about Flareo AI updates, tips and offers.', 'Skip shares nothing' ) as $part ) {
			$this->assertStringContainsString( $part, $message );
		}
		$this->assertStringStartsWith( 'Flareo is now Flareo AI', (string) $fs->apply_filters( 'connect_message_on_update', 'SDK default' ) );
		$this->assertStringContainsString( 'Share basic usage data with AnalogWP?', (string) $fs->apply_filters( 'connect-header', 'Never miss an important update' ) );
		$tooltip = (string) $fs->apply_filters( 'permission_user_tooltip', 'special offers' );
		$this->assertSame( 'So AnalogWP can reply if you contact us, and email you about Flareo AI updates, tips and offers.', $tooltip, 'our words, not the SDK default' );
		$this->assertStringNotContainsString( 'No offers', $message . $tooltip, 'owner, RC2: marketing email stays on, so nothing promises the opposite' );
		$this->assertStringNotContainsString( 'no marketing', strtolower( $message . $tooltip ) );
		$this->assertFalse( $fs->is_permission_requested( 'newsletter' ), 'variant A: the text states it; the switch would not be posted on a free opt-in (SDK 2.13.5)' );
	}

	/**
	 * What Flareo 0.5.0 (the confetti plugin) left on a site.
	 *
	 * @return int[] Flare post ids.
	 */
	private function confetti_site(): array {
		$ids = array();
		foreach ( array( 'publish', 'draft', 'trash' ) as $status ) {
			$id = (int) wp_insert_post(
				array(
					'post_type'   => 'p21-flareo-flare',
					'post_status' => $status,
					'post_title'  => "Flare ({$status})",
				)
			);
			update_post_meta( $id, 'p21_flareo_flare_active', 'yes' );
			update_post_meta( $id, 'p21_flareo_flare_version', '0.5.0' );
			$ids[] = $id;
		}
		update_option( 'p21_flareo_options', array( 'p21_flareo_trigger_delay' => 2 ) );
		update_option( 'p21_flareo_db_version', '0.5.0' );
		update_option( 'p21_flareo_previous_db_version', '0.4.0' );
		update_option( 'p21_flareo_queue_flush_rewrite_rules', 'yes' );
		update_option( 'default_flare_color', '#6B4DEC' );
		return $ids;
	}

	/**
	 * Run uninstall.php for this site.
	 */
	private function uninstall(): void {
		try {
			if ( ! function_exists( 'p21_flareo_uninstall_site' ) ) {
				if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
					define( 'WP_UNINSTALL_PLUGIN', 'flareo/flareo.php' );
				}
				require dirname( __DIR__, 4 ) . '/uninstall.php';
			} else {
				p21_flareo_uninstall_site();
			}
		} finally {
			get_role( 'administrator' )->add_cap( Plugin::CAP_VIEW );
			Schema::maybe_upgrade();
		}
	}

	public function test_1_0_names_never_collide_with_what_0_5_0_stored(): void {
		$ours = array_merge( array( Settings::OPTION, Schema::OPTION, Plugin::VERSION_OPTION, Knowledge_Base::POST_TYPE ) );
		foreach ( array( 'p21_flareo_options', 'p21_flareo_db_version', 'p21_flareo_previous_db_version', 'p21_flareo_queue_flush_rewrite_rules', 'p21-flareo-flare', 'default_flare_color' ) as $old ) {
			$this->assertNotContains( $old, $ours );
		}
	}

	public function test_uninstall_keeps_the_0_5_0_data_unless_delete_data_is_on(): void {
		$ids = $this->confetti_site();
		$this->settings( array( 'delete_on_uninstall' => false ) );
		$this->uninstall();
		foreach ( $ids as $id ) {
			$this->assertNotNull( get_post( $id ), 'kept with the data' );
		}
		$this->assertSame( '0.5.0', get_option( 'p21_flareo_db_version' ) );
		$this->assertSame( '#6B4DEC', get_option( 'default_flare_color' ) );
	}

	public function test_uninstall_with_delete_data_removes_the_0_5_0_flares_meta_and_options(): void {
		global $wpdb;
		$ids = $this->confetti_site();
		$this->settings( array( 'delete_on_uninstall' => true ) );
		$this->uninstall();
		foreach ( $ids as $id ) {
			$this->assertNull( get_post( $id ), 'every flare, trashed ones too' );
		}
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id IN (%d, %d, %d)", ...$ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( array( 'p21_flareo_options', 'p21_flareo_db_version', 'p21_flareo_previous_db_version', 'p21_flareo_queue_flush_rewrite_rules', 'default_flare_color' ) as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
	}

	public function test_uninstall_with_delete_data_leaves_no_flareo_options_folder_or_job_history(): void {
		global $wpdb;
		update_option( 'p21_flareo_knowledge_rev', 7 );
		update_option( 'p21_flareo_fulltext_optimized', time() );
		update_option( Settings::REV_OPTION, Settings::REV );
		$uploads = trailingslashit( (string) wp_get_upload_dir()['basedir'] ) . 'flareo';
		wp_mkdir_p( $uploads . '/avatars' );
		$done = as_schedule_single_action( time() - 60, 'p21_flareo_index_optimize', array(), 'flareo' );
		\ActionScheduler::store()->mark_complete( $done );
		$other = as_schedule_single_action( time() + 3600, 'someone_else_hook' );
		$this->settings( array( 'delete_on_uninstall' => true ) );
		$this->uninstall();
		$this->assertFalse( get_option( 'p21_flareo_knowledge_rev' ) );
		$this->assertFalse( get_option( 'p21_flareo_fulltext_optimized' ) );
		$this->assertFalse( get_option( Settings::REV_OPTION ), 'R4: the settings migration record goes too' );
		$this->assertDirectoryDoesNotExist( $uploads, 'audit L4: uploads/flareo goes too' );
		$as = $wpdb->prefix . 'actionscheduler_actions';
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$as} WHERE hook LIKE %s", 'p21\\_flareo\\_%' ) ), 'every status' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_logs WHERE action_id = %d", $done ) ), 'with its logs' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$as} WHERE action_id = %d", $other ) ), "other plugins' jobs stay" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		as_unschedule_all_actions( 'someone_else_hook' );
	}

	public function test_an_unprefixed_default_flare_color_of_another_plugin_stays(): void {
		update_option( 'default_flare_color', '#123456' ); // No p21_flareo_db_version: 0.5.0 never ran here.
		$this->settings( array( 'delete_on_uninstall' => true ) );
		$this->uninstall();
		$this->assertSame( '#123456', get_option( 'default_flare_color' ) );
	}

	public function test_an_update_from_flareo_0_5_0_installs_the_tables_and_leaves_the_confetti_data_alone(): void {
		global $wpdb;
		Schema::drop();
		update_option( 'p21_flareo_db_version', '0.5.0' ); // What 0.5.0 left behind.
		update_option( 'p21_flareo_options', array( 'p21_flareo_trigger_delay' => 2 ) );
		Schema::maybe_upgrade();
		$this->assertSame( Schema::VERSION, (int) get_option( Schema::OPTION ) );
		$this->assertSame( Schema::conversations(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::conversations() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertSame( '0.5.0', get_option( 'p21_flareo_db_version' ), 'the old option is not ours to change' );
		$this->assertSame( array( 'p21_flareo_trigger_delay' => 2 ), get_option( 'p21_flareo_options' ) );
		$this->assertSame( 'Assistant', Settings::bot_name() );
	}
}
