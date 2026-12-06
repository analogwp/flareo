<?php
/**
 * Plugin Name:       Flareo AI – AI Chatbot with Claude, ChatGPT & other AI models
 * Plugin URI:        https://analogwp.com/flareo/
 * Description:       A chat box for your site: AI answers drawn only from your own content and knowledge base, with links, and a "talk to a person" path that emails your support address.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            AnalogWP
 * Author URI:        https://analogwp.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       flareo
 * Domain Path:       /languages
 *
 * Needs the PHP sodium extension (bundled with PHP since 7.2).
 *
 * What it stores: three tables (`{prefix}p21_flareo_conversations`, `_messages`, `_counters`), a
 * settings option and other `p21_flareo_*` options, the docs corpus option, knowledge base entries
 * (the private post type `p21_flareo_entry`) and usage counters. What it sends off-site: the
 * visitor's chat text and the matching docs and knowledge, to the AI provider chosen in Settings
 * (Anthropic or OpenAI); never a visitor's name or email. Cloudflare Turnstile only when switched
 * on, Freemius only after the admin opts in. See readme.txt, "External services".
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( defined( 'P21_FLAREO_VERSION' ) ) {
	return;
}

define( 'P21_FLAREO_VERSION', '1.0.0' );
define( 'P21_FLAREO_FILE', __FILE__ );
define( 'P21_FLAREO_DIR', __DIR__ );

// Freemius SDK (Composer, vendor/ ships in the release zip). Opt-in only: nothing is sent until the
// admin agrees on the opt-in screen, which can be skipped.
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}
// Action Scheduler (Composer, GPL-3.0): background indexing (W1). Loads once, at the newest version any
// active plugin bundles.
if ( is_readable( __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
	require_once __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
}

if ( ! function_exists( 'p21_flareo_fs' ) && function_exists( 'fs_dynamic_init' ) ) {
	/**
	 * The Freemius SDK instance (product 22563, free, no paid plans or add-ons).
	 *
	 * @return \Freemius
	 */
	function p21_flareo_fs() {
		global $p21_flareo_fs;

		if ( ! isset( $p21_flareo_fs ) ) {
			$p21_flareo_fs = fs_dynamic_init(
				array(
					'id'             => '22563',
					'slug'           => 'flareo',
					'type'           => 'plugin',
					'public_key'     => 'pk_36cb2e42f663047bea1ddec90f019',
					'is_premium'     => false,
					'has_addons'     => false,
					'has_paid_plans' => false,
					'menu'           => array(
						'slug'           => 'flareo',
						'first-path'     => 'admin.php?page=flareo',
						// D14: Freemius takes over only its own opt-in address (connect_url below), so
						// no screen waits on the opt-in (without this Knowledge and Conversations 403).
						'override_exact' => true,
						'account'        => false,
						'support'        => false,
						'contact'        => false,
						'addons'         => false,
					),
				)
			);
		}

		return $p21_flareo_fs;
	}

	p21_flareo_fs();
	// The opt-in screen shows the bundled icon. Without one, Freemius downloads an icon on local sites
	// (api.freemius.com, then wordpress.org), which would be an outside request before the opt-in.
	p21_flareo_fs()->add_filter( 'plugin_icon', static fn(): string => __DIR__ . '/assets/plugin-icon.svg' );
	// D14 (wp.org: an opt-in never blocks a feature): the opt-in has its own address, so Freemius
	// never takes over Settings; with override_exact it shows only there.
	p21_flareo_fs()->add_filter( 'connect_url', static fn( string $url ): string => add_query_arg( 'flareo-optin', '1', $url ) );
	// The opt-in keeps the SDK's own screen and text; this adds the return-link guard and keeps its notices on Flareo screens.
	require_once __DIR__ . '/includes/admin/class-optin.php';
	\P21\Flareo\Admin\Optin::hooks( p21_flareo_fs() );
	do_action( 'p21_flareo_fs_loaded' );
}

require_once __DIR__ . '/includes/class-hooks.php';
require_once __DIR__ . '/includes/class-config.php';
require_once __DIR__ . '/includes/class-schema.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-pricing.php';
require_once __DIR__ . '/includes/class-connectors.php';
require_once __DIR__ . '/includes/ai/class-registry.php';
require_once __DIR__ . '/includes/class-usage.php';
require_once __DIR__ . '/includes/conversations/class-repository.php';
require_once __DIR__ . '/includes/security/class-visitor-token.php';
require_once __DIR__ . '/includes/security/class-cloudflare.php';
require_once __DIR__ . '/includes/security/class-rate-limiter.php';
require_once __DIR__ . '/includes/security/class-ask-slots.php';
require_once __DIR__ . '/includes/security/class-turnstile.php';
require_once __DIR__ . '/includes/knowledge/class-extractor.php';
require_once __DIR__ . '/includes/knowledge/class-retriever.php';
require_once __DIR__ . '/includes/knowledge/class-corpus-text.php';
require_once __DIR__ . '/includes/knowledge/class-vectors.php';
require_once __DIR__ . '/includes/knowledge/class-chunks.php';
require_once __DIR__ . '/includes/knowledge/class-search.php';
require_once __DIR__ . '/includes/knowledge/class-index.php';
require_once __DIR__ . '/includes/knowledge/class-knowledge-base.php';
require_once __DIR__ . '/includes/ai/interface-provider.php';
require_once __DIR__ . '/includes/ai/interface-streaming-provider.php';
require_once __DIR__ . '/includes/ai/class-prompt.php';
require_once __DIR__ . '/includes/ai/class-answer.php';
require_once __DIR__ . '/includes/ai/class-sse-parser.php';
require_once __DIR__ . '/includes/ai/class-holdback.php';
require_once __DIR__ . '/includes/ai/class-stream-transport.php';
require_once __DIR__ . '/includes/ai/class-anthropic-provider.php';
require_once __DIR__ . '/includes/ai/class-openai-provider.php';
require_once __DIR__ . '/includes/ai/class-google-provider.php';
require_once __DIR__ . '/includes/ai/class-mock-provider.php';
require_once __DIR__ . '/includes/ai/class-link-filter.php';
require_once __DIR__ . '/includes/ai/class-citations.php';
require_once __DIR__ . '/includes/ai/interface-embedder.php';
require_once __DIR__ . '/includes/ai/class-embeddings.php';
require_once __DIR__ . '/includes/ai/class-openai-embedder.php';
require_once __DIR__ . '/includes/ai/class-google-embedder.php';
require_once __DIR__ . '/includes/ai/class-mock-embedder.php';
require_once __DIR__ . '/includes/ai/class-answerer.php';
require_once __DIR__ . '/includes/mail/class-transport.php';
require_once __DIR__ . '/includes/mail/class-smtp-check.php';
require_once __DIR__ . '/includes/mail/class-mailer.php';
require_once __DIR__ . '/includes/team/class-team.php';
require_once __DIR__ . '/includes/team/class-avatar-status.php';
require_once __DIR__ . '/includes/team/class-avatars.php';
require_once __DIR__ . '/includes/team/class-profile.php';
require_once __DIR__ . '/includes/privacy/class-privacy.php';
require_once __DIR__ . '/includes/rest/class-sse.php';
require_once __DIR__ . '/includes/rest/class-visitor-controller.php';
require_once __DIR__ . '/includes/rest/class-admin-controller.php';
require_once __DIR__ . '/includes/rest/class-knowledge-controller.php';
require_once __DIR__ . '/includes/rest/class-providers-controller.php';
require_once __DIR__ . '/includes/admin/class-admin-page.php';
require_once __DIR__ . '/includes/admin/class-build-check.php';
require_once __DIR__ . '/includes/admin/class-notices.php';
require_once __DIR__ . '/includes/admin/class-review-ask.php';
require_once __DIR__ . '/includes/admin/class-bot-icon.php';
require_once __DIR__ . '/includes/class-widget-strings.php';
require_once __DIR__ . '/includes/class-widget.php';
require_once __DIR__ . '/includes/class-plugin.php';
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-cli.php';
	\WP_CLI::add_command( 'p21-flareo', \P21\Flareo\CLI::class );
}

register_activation_hook( __FILE__, array( \P21\Flareo\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \P21\Flareo\Plugin::class, 'deactivate' ) );

\P21\Flareo\Plugin::boot();
