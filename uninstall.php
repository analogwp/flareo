<?php
/**
 * Uninstall: capabilities, jobs and secrets always go; tables, the other options, and what Flareo 0.5.0
 * left behind only when "Delete data on uninstall" is on (§15, §10b). On multisite, every site of the network.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-schema.php';

if ( ! function_exists( 'p21_flareo_uninstall_site' ) ) :
	/**
	 * Clean up one site. (Guarded: the test suite loads this file more than once in one process.)
	 */
	function p21_flareo_uninstall_site(): void {
		foreach ( array( 'p21_flareo_purge', 'p21_flareo_purge_more', 'p21_flareo_rebuild_corpus', 'p21_flareo_refresh_avatars', 'p21_flareo_refresh_avatars_soon', 'p21_flareo_mcp_changes_daily', 'p21_flareo_mcp_grants_daily' ) as $p21_flareo_hook ) {
			wp_clear_scheduled_hook( $p21_flareo_hook );
		}
		// Pending Action Scheduler jobs (W1 indexing). Deactivation cancels them; this catches any left.
		global $wpdb;
		$p21_flareo_as = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check of Action Scheduler's table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p21_flareo_as ) ) ) === $p21_flareo_as ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only Flareo's own pending actions.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$p21_flareo_as} WHERE hook LIKE %s AND status = 'pending'", $wpdb->esc_like( 'p21_flareo_' ) . '%' ) );
		}
		delete_transient( 'p21_flareo_avatar_heal' );
		delete_option( 'p21_flareo_avatar_lock' );
		delete_option( 'p21_flareo_schema_lock' ); // Left only by a request that died while installing (1.0.1).
		delete_option( 'p21_flareo_turnstile_tested' );
		delete_metadata( 'user', 0, 'p21_flareo_dismissed_notices', '', true );
		delete_metadata( 'user', 0, 'p21_flareo_review_ask', '', true );
		delete_option( 'p21_flareo_mcp_intro' ); // The 1.0.x upgrade notice (1.1).
		delete_option( 'p21_flareo_provider_tests' ); // D27: last tests, with a salted hash of the key: goes like the keys.
		delete_option( 'p21_flareo_d30_embed_notice' ); // D30: the search index lost its provider in the upgrade.
		delete_option( 'p21_flareo_d33_colours' ); // D33: the upgrade cleared the old default colours.
		delete_metadata( 'user', 0, 'p21_flareo_mcp_intro_dismissed', '', true );
		delete_metadata( 'user', 0, 'p21_flareo_mcp_intro_off', '', true );

		foreach ( wp_roles()->role_objects as $p21_flareo_role ) {
			$p21_flareo_role->remove_cap( 'p21_flareo_view_logs' );
			$p21_flareo_role->remove_cap( 'p21_flareo_reply' );
		}
		foreach ( get_users(
			array(
				'capability__in' => array( 'p21_flareo_view_logs', 'p21_flareo_reply' ),
				'fields'         => 'all',
			)
		) as $p21_flareo_user ) {
			$p21_flareo_user->remove_cap( 'p21_flareo_view_logs' );
			$p21_flareo_user->remove_cap( 'p21_flareo_reply' );
		}

		// MCP: the connected apps' grants hold token hashes, so they go like the keys. The adapter plugin
		// stays: the site owner installed it, and other plugins may use it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of the plugin's own user meta.
		$p21_flareo_grants = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'p21_flareo_oauth_grant_' ) . '%' ), ARRAY_A );
		$p21_flareo_used   = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'p21_flareo_oauth_used_' ) . '%' ), ARRAY_A );
		$p21_flareo_grants = array_merge( (array) $p21_flareo_grants, (array) $p21_flareo_used );
		foreach ( (array) $p21_flareo_grants as $p21_flareo_grant ) {
			delete_user_meta( (int) $p21_flareo_grant['user_id'], (string) $p21_flareo_grant['meta_key'] ); // Clears that user's cached meta on any object cache.
		}
		delete_metadata( 'user', 0, 'p21_flareo_mcp_notice_dismissed', '', true ); // Left by 1.1 development builds (D18 removed that notice).
		global $is_apache;
		if ( ! empty( $is_apache ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			$p21_flareo_htaccess = get_home_path() . '.htaccess';
			if ( file_exists( $p21_flareo_htaccess ) && wp_is_writable( $p21_flareo_htaccess ) && str_contains( (string) file_get_contents( $p21_flareo_htaccess ), '# BEGIN Flareo AI MCP' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
				insert_with_markers( $p21_flareo_htaccess, 'Flareo AI MCP', array() );
			}
		}

		$p21_flareo_settings = get_option( 'p21_flareo_settings', array() );
		if ( ! is_array( $p21_flareo_settings ) ) {
			$p21_flareo_settings = array();
		}

		// Secrets go even when the data stays (§10b): a kept install must not hold keys of a removed plugin.
		$p21_flareo_secrets = array( 'anthropic_key_enc', 'anthropic_key_last4', 'openai_key_enc', 'openai_key_last4', 'google_key_enc', 'google_key_last4', 'compatible_key_enc', 'compatible_key_last4', 'smtp_password_enc', 'turnstile_secret_enc', 'turnstile_last4' );
		if ( array_intersect_key( $p21_flareo_settings, array_flip( $p21_flareo_secrets ) ) ) {
			update_option( 'p21_flareo_settings', array_diff_key( $p21_flareo_settings, array_flip( $p21_flareo_secrets ) ) );
		}

		// D8: the provider store holds the keys since 1.1; they go even when the rest is kept.
		$p21_flareo_providers = get_option( 'p21_flareo_providers', null );
		if ( is_array( $p21_flareo_providers ) && is_array( $p21_flareo_providers['items'] ?? null ) ) {
			foreach ( $p21_flareo_providers['items'] as $p21_flareo_id => $p21_flareo_item ) {
				unset( $p21_flareo_providers['items'][ $p21_flareo_id ]['key_enc'], $p21_flareo_providers['items'][ $p21_flareo_id ]['key_last4'] );
			}
			update_option( 'p21_flareo_providers', $p21_flareo_providers, false );
		}

		if ( empty( $p21_flareo_settings['delete_on_uninstall'] ) ) {
			return;
		}
		\P21\Flareo\Schema::drop();
		// Knowledge base entries (§7.6), and D36's skills and rules, with their revisions and meta. Only here:
		// kept data keeps them.
		foreach ( get_posts(
			array(
				'post_type'   => array( 'p21_flareo_entry', 'p21_flareo_skill', 'p21_flareo_rule' ),
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		) as $p21_flareo_entry ) {
			wp_delete_post( (int) $p21_flareo_entry, true );
		}
		// Flareo 0.5.0 (the confetti plugin, same slug) left flares, their meta and these options; 1.0 never
		// reads them. With the data deleted, they go too (Stage 0, PLAN §4). `default_flare_color` is not
		// prefixed, so it goes only where 0.5.0 ran and only when it still holds a colour.
		foreach ( get_posts(
			array(
				'post_type'   => 'p21-flareo-flare',
				'post_status' => array_keys( get_post_stati() ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		) as $p21_flareo_flare ) {
			wp_delete_post( (int) $p21_flareo_flare, true );
		}
		if ( false !== get_option( 'p21_flareo_db_version' ) && preg_match( '/^#[0-9a-f]{3,8}$/i', (string) get_option( 'default_flare_color', '' ) ) ) {
			delete_option( 'default_flare_color' );
		}
		foreach ( array( 'p21_flareo_options', 'p21_flareo_db_version', 'p21_flareo_previous_db_version', 'p21_flareo_queue_flush_rewrite_rules' ) as $p21_flareo_option ) {
			delete_option( $p21_flareo_option );
		}
		foreach ( array( 'p21_flareo_settings', 'p21_flareo_corpus', 'p21_flareo_corpus_meta', 'p21_flareo_index', 'p21_flareo_index_rebuild', 'p21_flareo_kb_block', 'p21_flareo_knowledge_rev', 'p21_flareo_fulltext_optimized', 'p21_flareo_stream_test', 'p21_flareo_models_live', 'p21_flareo_cf_seen', 'p21_flareo_mail_status', 'p21_flareo_version', 'p21_flareo_bot_avatar_copy', 'p21_flareo_bot_avatar_status', 'p21_flareo_settings_rev', 'p21_flareo_features', 'p21_flareo_features_jobs_cleared', 'p21_flareo_providers', 'p21_flareo_mcp', 'p21_flareo_mcp_others', 'p21_flareo_setup', 'p21_flareo_setup_redirect', 'p21_flareo_skills_synced' ) as $p21_flareo_option ) {
			delete_option( $p21_flareo_option );
		}
		foreach ( array( 'p21_flareo_chat_name', 'p21_flareo_chat_avatar', 'p21_flareo_avatar_copy', 'p21_flareo_avatar_status', 'p21_flareo_optin_state' ) as $p21_flareo_meta ) {
			delete_metadata( 'user', 0, $p21_flareo_meta, '', true );
		}
		// SEO fields that 1.1 pre-release builds wrote (D32 removed the SEO abilities). An SEO plugin's fields stay.
		foreach ( array( 'title', 'description', 'focus_keyword', 'canonical', 'noindex' ) as $p21_flareo_seo ) {
			delete_post_meta_by_key( '_p21_flareo_seo_' . $p21_flareo_seo );
		}
		$p21_flareo_uploads = wp_get_upload_dir();
		$p21_flareo_avatars = trailingslashit( (string) $p21_flareo_uploads['basedir'] ) . 'flareo/avatars';
		foreach ( (array) glob( $p21_flareo_avatars . '/*' ) as $p21_flareo_file ) {
			wp_delete_file( (string) $p21_flareo_file );
		}
		@rmdir( $p21_flareo_avatars ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder; fine if it stays.
		@rmdir( dirname( $p21_flareo_avatars ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- uploads/flareo, only when empty (audit L4).
		// Audit L4: Flareo's Action Scheduler history too (done, failed, cancelled), with its log rows.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p21_flareo_as ) ) ) === $p21_flareo_as ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check of Action Scheduler's table.
			$p21_flareo_logs = $wpdb->prefix . 'actionscheduler_logs';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p21_flareo_logs ) ) ) === $p21_flareo_logs ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only the logs of Flareo's own actions.
				$wpdb->query( $wpdb->prepare( "DELETE l FROM {$p21_flareo_logs} l INNER JOIN {$p21_flareo_as} a ON a.action_id = l.action_id WHERE a.hook LIKE %s", $wpdb->esc_like( 'p21_flareo_' ) . '%' ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only Flareo's own actions.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$p21_flareo_as} WHERE hook LIKE %s", $wpdb->esc_like( 'p21_flareo_' ) . '%' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of the plugin's monthly usage options.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'p21_flareo_usage_' ) . '%' ) );
	}
endif;

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $p21_flareo_site ) {
		switch_to_blog( (int) $p21_flareo_site );
		p21_flareo_uninstall_site();
		restore_current_blog();
	}
} else {
	p21_flareo_uninstall_site();
}
