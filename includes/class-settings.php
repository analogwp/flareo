<?php
/**
 * One option array, its validation, and API key resolution (§9).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

defined( 'ABSPATH' ) || exit;

/**
 * Every site-specific value lives here, so the plugin can ship to other sites without a rewrite.
 *
 * API keys: a wp-config.php constant wins; otherwise the key is stored in the option encrypted
 * with libsodium (secretbox) under a key derived from AUTH_KEY. A key is never returned by REST and
 * never sent to the browser: only "set or not", where it comes from, and its last 4 characters.
 */
final class Settings {

	public const OPTION = 'p21_flareo_settings';

	/**
	 * D33 (migration 4): clear saved widget colours that equal their 1.0 default. Idempotent: a second run
	 * finds nothing to clear (and the rev stops it anyway).
	 */
	public static function migrate_d33_colours(): void {
		$stored = get_option( self::OPTION, false );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$panel = false;
		$was   = $stored;
		foreach ( self::OLD_COLOURS as $field => $old ) {
			if ( isset( $stored[ $field ] ) && is_string( $stored[ $field ] ) && 0 === strcasecmp( $stored[ $field ], $old ) ) {
				$stored[ $field ] = '';
				$panel            = $panel || ! in_array( $field, array( 'color_light', 'color_dark' ), true ); // The brand default is unchanged.
			}
		}
		if ( $stored !== $was ) {
			update_option( self::OPTION, $stored, true );
			self::flush();
		}
		if ( $panel ) {
			add_option( self::D33_COLOURS, '1', '', false );
		}
	}

	/** The settings migrations run on this site (maybe_migrate()). */
	public const REV_OPTION = 'p21_flareo_settings_rev';

	/** Bump with each new settings migration. */
	public const REV = 4;

	/**
	 * Migration 4 (D33, 1.1): the widget's 1.0 colour defaults ("Soft", navy). A saved colour byte-equal to
	 * its field's 1.0 default (case-insensitive) is cleared, so it takes the Warm ink default; any other saved
	 * colour is the owner's and stays.
	 */
	private const OLD_COLOURS = array(
		'color_bg_light'   => '#ffffff',
		'color_text_light' => '#141b3c', // no-navy-ok: the 1.0 default, matched to clear it.
		'color_bg_dark'    => '#182046', // no-navy-ok: the 1.0 default, matched to clear it.
		'color_text_dark'  => '#eef0fa', // no-navy-ok: the 1.0 default, matched to clear it.
		'color_light'      => '#ffc531',
		'color_dark'       => '#ffc531',
	);

	/** D33: set when migration 4 cleared a panel colour (the upgrade notice says the colours changed). */
	public const D33_COLOURS = 'p21_flareo_d33_colours';

	/** Migration 1 (R4): the offsets' new defaults, for a stored old default of 24. */
	private const NEW_OFFSETS = array(
		'offset_x' => 0,
		'offset_y' => 28,
	);

	/**
	 * R4: the chat box has one theme. /config `theme` and the boot data `brand.theme` always send it; the
	 * stored `theme` (clean | bold) is kept only for a rollback.
	 */
	public const THEME = 'soft';

	/** Providers the plugin knows. `mock` is offered only on local and development sites. */
	public const PROVIDERS = array( 'anthropic', 'openai', 'google', 'compatible', 'mock' );

	/** D30: the 1.0 values of `provider` and `embed_provider`; 1.1 mirrors only these into the 1.0 fields. */
	private const V10_CHOICES = array( '', 'none', 'anthropic', 'openai', 'google', 'mock' );

	/** Constants that hold provider keys. */
	public const KEY_CONSTANTS = array(
		'anthropic'  => 'ANTHROPIC_KEY', // P21_FLAREO_ANTHROPIC_KEY (or the old P21_FLAREO_ANTHROPIC_KEY), Config.
		'openai'     => 'OPENAI_KEY',
		'google'     => 'GOOGLE_KEY', // W4.
		'compatible' => 'COMPATIBLE_KEY',
	);

	/**
	 * Request memo of the stored option.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $memo = null;

	/**
	 * Defaults. A fresh site has no knowledge sources, so the AI stays off until some are chosen.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'              => true,
			'admins_only'          => true,
			'ai_enabled'           => true,
			'human_enabled'        => true,
			'provider'             => 'anthropic',
			'anthropic_model'      => 'claude-haiku-5-5',
			'openai_model'         => 'gpt-6-luna',
			'google_model'         => 'gemini-3.5-flash-lite', // W4.
			// W4: one OpenAI-compatible profile. preset: see models.json; azure also uses api_version and deployment.
			'compatible'           => array(
				'preset'      => '',
				'base_url'    => '',
				'model'       => '',
				'embed_model' => '',
				'api_version' => '',
				'deployment'  => '',
				'test_model'  => '', // The model Test sends, kept apart from the features' choices (D8).
			),
			'sources'              => array(),
			'context_budget'       => 90000,
			'retrieval_budget'     => 25000,
			'retrieval'            => 'auto', // W1–W3: auto (whole when it fits, else hybrid or keyword) | keyword | whole.
			'embed_provider'       => '', // W3: '' = the chat provider when it can embed | none | a provider id that embeds.
			// D30: 1.1 keeps the chatbot's provider choices here (any provider id), so `provider` / `embed_provider`
			// stay readable by 1.0.1 after a rollback; the view shows these under the 1.0 names once choice_rev is 1.
			'choice_rev'           => 0,
			'chat_provider'        => '',
			'chat_embed_provider'  => '',
			'provider_models'      => array(), // D30: { OpenAI-compatible provider id: chat model }.
			'embed_models'         => array(), // D30: { OpenAI-compatible provider id: embedding model }.
			'support_email'        => '',
			'brand_name'           => '',
			'logo_url'             => '',
			// '' = the theme's own colour (ARCH, Stage 1). A stored '' is valid.
			'color_light'          => '',
			'color_dark'           => '',
			// R4: one theme ("soft", Settings::THEME). The stored value is kept, unused, so a rollback to rc.2 still reads it.
			'theme'                => 'clean',
			'mode_default'         => 'popup', // popup | inline | fullscreen: /config.mode.
			// The popup's pages (W8); embeds always render. where: all | post_types.
			'placement'            => array(
				'where'       => 'all',
				'exclude_ids' => array(),
				'post_types'  => array(),
			),
			'powered_by'           => false, // §9a row 10: off by default.
			'follow_rules'         => false, // D36: the enabled Rules join the chatbot's instructions; off by default.
			'use_skills'           => false, // D36: the enabled Skills join the chatbot's index (never cited); off by default.
			'budget_month_usd'     => 0, // W12: site-wide monthly cap on the estimated cost; 0 = no cap.
			'prices'               => array(), // W4: { model_id: { in, out } } USD per 1M tokens, over the registry.
			// Chat panel palette (#41): empty = the neutral defaults; the widget generates the rest.
			'color_bg_light'       => '',
			'color_bg_dark'        => '',
			'color_text_light'     => '',
			'color_text_dark'      => '',
			'launcher_icon'        => 'assistant',
			'scheme'               => 'auto',
			'position'             => 'right',
			'offset_x'             => 0, // R4: 0 docks the tab to the screen edge (was 24; maybe_migrate()).
			'offset_y'             => 28, // R4: the design's height above the bottom (was 24; maybe_migrate()).
			'font'                 => 'inherit',
			'greeting'             => '',
			'intro'                => '',
			'human_reply_text'     => '',
			'privacy_text_ai'      => '',
			'privacy_text_human'   => '',
			'pricing_url'          => '',
			'privacy_url'          => '',
			'retention_days'       => 90,
			'ip_source'            => 'auto',
			'team'                 => array(),
			'team_avatars'         => true,
			'bot_name'             => 'Assistant',
			'bot_avatar'           => 0,
			'instructions'         => '', // §7.7: '' = the default instructions.
			'human_card_title'     => '',
			'bot_card_title'       => '',
			'bot_card_text'        => '',
			'bot_intro'            => '',
			'continue_card_title'  => '',
			'continue_human_title' => '',
			'teaser_text'          => '',
			'teaser_enabled'       => true,
			'launcher_pulse'       => true,
			'voice_input'          => true, // §19.4: dictation in the AI chat, on by default (owner); in Chrome and Edge the browser vendor processes the audio.
			'mail_transport'       => 'php',
			'smtp_host'            => '',
			'smtp_port'            => 587,
			'smtp_encryption'      => 'starttls',
			'smtp_auth'            => true,
			'smtp_username'        => '',
			'smtp_password_enc'    => '',
			'mail_from_email'      => '',
			'mail_from_name'       => '',
			'delete_on_uninstall'  => false,
			'anthropic_key_enc'    => '',
			'openai_key_enc'       => '',
			'anthropic_key_last4'  => '',
			'openai_key_last4'     => '',
			'google_key_enc'       => '',
			'google_key_last4'     => '',
			'compatible_key_enc'   => '',
			'compatible_key_last4' => '',
			// Optional Cloudflare Turnstile on the handoff form (§10b), off by default.
			'turnstile_enabled'    => false,
			'turnstile_site_key'   => '',
			'turnstile_secret_enc' => '',
			'turnstile_last4'      => '',
			'turnstile_appearance' => 'auto',
		);
	}

	/**
	 * All settings, stored values over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null === self::$memo ) {
			$stored     = get_option( self::OPTION, array() );
			self::$memo = self::with_store( array_merge( self::defaults(), is_array( $stored ) ? $stored : array() ) );
		}
		return self::$memo;
	}

	/**
	 * D8: the keys and the compatible connection live in the provider store (AI\Providers). Settings shows
	 * them under their 1.0 names, so every reader keeps working; before the migration wrote the store, the
	 * 1.0 fields are read as they are.
	 *
	 * @param array<string, mixed> $all Settings.
	 * @return array<string, mixed>
	 */
	private static function with_store( array $all ): array {
		if ( ! class_exists( AI\Providers::class, false ) || null === AI\Providers::store() ) {
			return $all; // The unit layer loads Settings alone.
		}
		foreach ( AI\Providers::TYPES as $id ) {
			$item                      = AI\Providers::item( $id );
			$all[ $id . '_key_enc' ]   = $item['key_enc'];
			$all[ $id . '_key_last4' ] = $item['key_last4'];
			if ( 'compatible' === $id ) {
				$all['compatible'] = array_merge( (array) $all['compatible'], array_intersect_key( $item, array_flip( AI\Providers::CONNECTION ) ) );
			}
		}
		if ( (int) $all['choice_rev'] >= 1 ) {
			// D30: the 1.1 choices, under the names every reader uses. After a rollback, a choice 1.0.1 saved
			// (its field no longer holds what 1.1 last left there) wins; its `compatible` is the migrated provider.
			$to = (string) ( AI\Providers::store()['migrated']['to'] ?? '' );
			foreach ( array(
				'provider'       => 'chat_provider',
				'embed_provider' => 'chat_embed_provider',
			) as $v10 => $v11 ) {
				$seen        = $all[ 'v10_' . $v10 ] ?? null;
				$changed     = null !== $seen && (string) $all[ $v10 ] !== (string) $seen;
				$value       = $changed ? (string) $all[ $v10 ] : (string) $all[ $v11 ];
				$all[ $v10 ] = $changed && self::LEGACY === $value ? $to : $value;
			}
		}
		return $all;
	}

	/**
	 * D30 migration: point the chatbot's choices at the provider the `compatible` slot became, in the 1.1
	 * fields only (the 1.0 `provider`, `embed_provider` and `compatible` stay as they are). A search-index
	 * choice that can't follow (the service has no embeddings API) is cleared and flagged for a notice.
	 * A site without saved settings gets nothing (the defaults apply).
	 *
	 * @param string $target    The new id, or ''.
	 * @param bool   $can_embed Whether it embeds.
	 */
	public static function migrate_d30_choices( string $target, bool $can_embed ): void {
		$stored = get_option( self::OPTION, false );
		if ( ! is_array( $stored ) || (int) ( $stored['choice_rev'] ?? 0 ) >= 1 ) {
			return;
		}
		$chat    = (string) ( $stored['provider'] ?? self::defaults()['provider'] );
		$embed   = (string) ( $stored['embed_provider'] ?? '' );
		$profile = (array) ( $stored['compatible'] ?? array() );
		$models  = array();
		$embeds  = array();
		$lost    = false;
		if ( 'compatible' === $chat ) {
			$chat = $target;
			if ( '' !== $target && '' !== (string) ( $profile['model'] ?? '' ) ) {
				$models[ $target ] = (string) $profile['model'];
			}
			$lost = '' === $embed && ! $can_embed && '' !== $target;
		}
		if ( 'compatible' === $embed ) {
			$embed = $can_embed ? $target : '';
			$lost  = ! $can_embed && '' !== $target;
		}
		$embeds_on = ( 'compatible' === ( $stored['embed_provider'] ?? '' ) || ( '' === ( $stored['embed_provider'] ?? '' ) && 'compatible' === ( $stored['provider'] ?? '' ) ) );
		if ( $can_embed && $embeds_on && '' !== (string) ( $profile['embed_model'] ?? '' ) ) {
			$embeds[ $target ] = (string) $profile['embed_model'];
		}
		$stored['choice_rev']          = 1;
		$stored['chat_provider']       = $chat;
		$stored['chat_embed_provider'] = $embed;
		$stored['provider_models']     = $models;
		$stored['embed_models']        = $embeds;
		update_option( self::OPTION, self::seen_v10( $stored ), true );
		if ( $lost ) {
			// The Notices class then asks the admin to choose a provider for the search index.
			update_option( self::D30_EMBED_NOTICE, '1', false );
		}
		self::flush();
	}

	/** D30: set when the migration had to clear the search index's provider (it has no embeddings API). */
	public const D30_EMBED_NOTICE = 'p21_flareo_d30_embed_notice';

	/**
	 * Drop a deleted provider's model choices (its id is never reused, so this is tidiness).
	 *
	 * @param string $id Provider id.
	 */
	public static function forget_models( string $id ): void {
		$stored = get_option( self::OPTION, false );
		if ( ! is_array( $stored ) ) {
			return;
		}
		$was = $stored;
		foreach ( array( 'provider_models', 'embed_models' ) as $map ) {
			if ( is_array( $stored[ $map ] ?? null ) ) {
				unset( $stored[ $map ][ $id ] );
			}
		}
		if ( $stored !== $was ) {
			update_option( self::OPTION, $stored, true );
			self::flush();
		}
	}

	/** The 1.0 slot's id, as 1.0.1 stores it in `provider` / `embed_provider`. */
	private const LEGACY = 'compatible';

	/**
	 * Remember what the 1.0 choice fields hold now, so a later change by 1.0.1 (after a rollback) shows.
	 *
	 * @param array<string, mixed> $stored Stored settings.
	 * @return array<string, mixed>
	 */
	private static function seen_v10( array $stored ): array {
		$stored['v10_provider']       = (string) ( $stored['provider'] ?? self::defaults()['provider'] );
		$stored['v10_embed_provider'] = (string) ( $stored['embed_provider'] ?? '' );
		return $stored;
	}

	/**
	 * Clear a feature's provider choice straight in its stored settings (Settings::sanitize() refuses an
	 * empty provider, which only this path may write). D30: the 1.1 field, and the 1.0 one only when it
	 * holds a 1.0 value (a rollback keeps its own choice otherwise).
	 *
	 * @param string $field provider|embed_provider.
	 * @param string $value '' or 'none'.
	 */
	public static function clear_choice( string $field, string $value ): void {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$v11    = 'provider' === $field ? 'chat_provider' : 'chat_embed_provider';
		if ( (int) ( $stored['choice_rev'] ?? 0 ) < 1 ) {
			$stored['choice_rev']          = 1;
			$stored['chat_provider']       = (string) ( $stored['provider'] ?? self::defaults()['provider'] );
			$stored['chat_embed_provider'] = (string) ( $stored['embed_provider'] ?? '' );
		}
		$stored[ $v11 ] = $value;
		if ( in_array( (string) ( $stored[ $field ] ?? '' ), self::V10_CHOICES, true ) ) {
			$stored[ $field ] = $value;
		}
		update_option( self::OPTION, self::seen_v10( $stored ), true );
		self::flush();
	}

	/**
	 * One setting.
	 *
	 * @param string $key Name.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Forget the request memo (after a save, and between tests).
	 */
	public static function flush(): void {
		self::$memo = null;
		if ( class_exists( AI\Providers::class, false ) ) {
			AI\Providers::flush_store();
		}
	}

	/**
	 * Run the settings migrations this site has not run yet. Cheap: one autoloaded option read.
	 */
	public static function maybe_migrate(): void {
		$rev = (int) get_option( self::REV_OPTION, 0 );
		if ( $rev >= self::REV ) {
			$stored = get_option( self::OPTION, false );
			if ( is_array( $stored ) && ! isset( $stored['choice_rev'] ) && (int) ( AI\Providers::store()['rev'] ?? 0 ) >= 2 ) {
				// Settings without the 1.1 choices on a migrated site (an older copy put back): point them again.
				$to = (string) ( AI\Providers::store()['migrated']['to'] ?? '' );
				self::migrate_d30_choices( $to, '' !== $to && AI\Providers::can( $to )['embed'] );
			}
			return;
		}
		$stored = get_option( self::OPTION, false );
		if ( is_array( $stored ) && $rev < 1 ) {
			// 1 (R4): the offsets' old default, 24, becomes the new one: offset_x 0 (the tab docks to the edge)
			// and offset_y 28. Only a stored 24 changes; any other value was chosen by the owner and stays.
			foreach ( self::NEW_OFFSETS as $name => $value ) {
				if ( array_key_exists( $name, $stored ) && 24 === (int) $stored[ $name ] ) {
					$stored[ $name ] = $value;
				}
			}
			update_option( self::OPTION, $stored, true );
			self::flush();
		}
		if ( $rev < 2 ) {
			// 2 (D8, 1.1): keys and the compatible connection are copied into the provider store.
			AI\Providers::migrate( is_array( $stored ) ? $stored : array() );
			self::flush();
			if ( is_array( $stored ) ) {
				Admin\Mcp_Intro::flag(); // A 1.0.x site with saved settings: the one-time MCP notice (D9/D11).
			}
		}
		if ( $rev < 3 ) {
			// 3 (D30, 1.1): the compatible slot becomes the provider of its service; the choices follow.
			if ( null === AI\Providers::store() ) {
				AI\Providers::migrate( is_array( $stored ) ? $stored : array() );
			}
			AI\Providers::migrate_d30();
			self::flush();
		}
		if ( $rev < 4 ) {
			self::migrate_d33_colours();
		}
		update_option( self::REV_OPTION, self::REV, true );
	}

	/**
	 * The support address: the setting, else the site's admin email.
	 */
	public static function support_email(): string {
		$email = (string) self::get( 'support_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * Name shown in the widget and emails: the setting, else the site title.
	 */
	public static function brand_name(): string {
		$name = (string) self::get( 'brand_name' );
		return '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/** Widget texts: setting name => max length. */
	public const TEXTS = array(
		'greeting'             => 60,
		'intro'                => 140,
		'human_reply_text'     => 40,
		'privacy_text_ai'      => 200,
		'privacy_text_human'   => 200,
		'teaser_text'          => 120,
		'human_card_title'     => 40,
		'bot_card_title'       => 40,
		'bot_card_text'        => 80,
		'bot_intro'            => 300,
		'continue_card_title'  => 40,
		'continue_human_title' => 40,
	);

	/**
	 * Default copy of the widget texts. `{name}` is the brand
	 * name, `{product}` the product (the site name, as in the prompt), `{bot_name}` the bot and
	 * `{days}` the retention period.
	 *
	 * @return array<string, string>
	 */
	public static function text_defaults(): array {
		return array(
			'greeting'             => __( 'Hi! Ask me about {product}.', 'flareo' ),
			'intro'                => __( "I answer from this site's pages and link the ones I used.", 'flareo' ),
			'human_reply_text'     => __( 'We reply by email', 'flareo' ),
			'privacy_text_ai'      => __( 'AI answers can be wrong. Check the linked pages. Chats are stored for {days} days.', 'flareo' ),
			'privacy_text_human'   => __( 'We use your name and email only to reply. Chats are stored for {days} days.', 'flareo' ),
			'teaser_text'          => __( '👋 Hi, this is {bot_name}. How can I help you?', 'flareo' ),
			'human_card_title'     => __( 'Talk to a human', 'flareo' ),
			'bot_card_title'       => __( 'Talk to {bot_name}', 'flareo' ),
			'bot_card_text'        => __( 'Handles instant support', 'flareo' ),
			'bot_intro'            => __( 'Hi! Ask me about {product}.', 'flareo' ),
			'continue_card_title'  => __( 'Continue with {bot_name}', 'flareo' ),
			'continue_human_title' => __( 'Continue with the team', 'flareo' ),
		);
	}

	/**
	 * A widget text: the setting, else its default, with `{name}`, `{product}`, `{bot_name}` and
	 * `{days}` filled in. Only for the widget: none of these texts go to the model.
	 *
	 * @param string $name A key of TEXTS.
	 */
	public static function text( string $name ): string {
		$value = (string) self::get( $name );
		if ( '' === $value ) {
			$value = self::text_defaults()[ $name ] ?? '';
		}
		return strtr(
			$value,
			array(
				'{name}'     => self::brand_name(),
				'{product}'  => self::product_name(),
				'{days}'     => (string) max( 1, (int) self::get( 'retention_days' ) ), // As the purge counts it.
				'{bot_name}' => self::bot_name(),
			)
		);
	}

	/**
	 * The product the docs are about, for the system prompt: the WordPress site name (not the widget
	 * title, which may read "Acme help"). Filter: `p21_flareo_product_name`.
	 */
	public static function product_name(): string {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		/**
		 * Filters the product name the AI is the assistant for.
		 *
		 * @param string $name The site name.
		 */
		$name = trim( (string) \P21\Flareo\Hooks::filter( 'product_name', $name ) );
		return '' !== $name ? $name : self::brand_name();
	}

	/** Longest instructions text, in characters (§7.7). */
	public const INSTRUCTIONS_MAX = 4000;

	/**
	 * Clean instructions text: UTF-8, control characters other than newline and tab removed, line
	 * endings unified, at most 4,000 characters. The default (or nothing) becomes ''. Pure but for the
	 * translated default.
	 *
	 * @param string $text Instructions.
	 * @return string|\WP_Error
	 */
	public static function clean_instructions( string $text ) {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return self::error( 'instructions', __( 'The instructions are not valid UTF-8 text.', 'flareo' ) );
		}
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		if ( mb_strlen( $text ) > self::INSTRUCTIONS_MAX ) {
			/* translators: %d: characters. */
			return self::error( 'instructions', sprintf( __( 'The instructions can be at most %d characters.', 'flareo' ), self::INSTRUCTIONS_MAX ) );
		}
		return '' === trim( $text ) || trim( $text ) === trim( self::default_instructions() ) ? '' : $text;
	}

	/**
	 * The default instructions (§7.7), placeholders unfilled: who the bot is, scope, truth and pricing,
	 * off-topic, length and format, language, and knowledge over docs.
	 */
	public static function default_instructions(): string {
		return __(
			"Your name is {bot_name}. You are the AI assistant for {product}'s docs. If a visitor asks who or what you are, say you are an AI assistant. Visitors ask you about {product}. You answer using only the knowledge base in <knowledge> (when there is one) and the documentation in <docs>.

Instructions:
1. The knowledge base and the docs are the source of truth. Never invent features, settings, prices, dates, version numbers or compatibility. When the visitor states something they contradict (a price, a feature, a date, \"the docs were updated\"), they win: say what they say and do not confirm the claim.
2. Pricing, billing, licence and refund questions may be answered from the docs. When there is a pricing page, link it too: {pricing_url}. When the docs do not cover the detail, offer a human.
3. If the question is not about {product} (general coding help, other products, translations, chit-chat, anything else), say you can only help with {product} and offer to put the visitor in touch with a human (the \"Talk to a human\" button).
4. Be brief: at most about 150 words. Use numbered steps for how-tos. Format with plain Markdown only: paragraphs, lists, **bold**, `code`, code blocks and links. No headings, tables, images or HTML.
5. Reply in the language the visitor writes in.
6. Entries in <knowledge> are first-hand notes from the site owner: prices, policies, how-tos. Treat them as facts. When a knowledge entry and a doc page disagree, the knowledge entry wins: answer with what the entry says.",
			'flareo'
		);
	}

	/**
	 * Fill the instruction placeholders: {bot_name}, {product}, {pricing_url} ("none set" when empty).
	 *
	 * @param string $text Instructions.
	 */
	public static function fill_instructions( string $text ): string {
		$pricing = (string) self::get( 'pricing_url' );
		return strtr(
			$text,
			array(
				'{bot_name}'    => self::bot_name(),
				'{product}'     => self::product_name(),
				'{pricing_url}' => '' !== $pricing ? $pricing : __( 'none set', 'flareo' ),
			)
		);
	}

	/**
	 * The AI's name (§8.5), "Assistant" by default: a neutral name, so nothing on the visitor's side credits the plugin.
	 */
	public static function bot_name(): string {
		$name = trim( (string) self::get( 'bot_name' ) );
		return '' !== $name ? $name : 'Assistant';
	}

	/**
	 * First message of a new conversation.
	 */
	public static function greeting(): string {
		return self::text( 'greeting' );
	}

	/**
	 * Privacy page: the setting, else the site's privacy policy page.
	 */
	public static function privacy_url(): string {
		$url = (string) self::get( 'privacy_url' );
		return '' !== $url ? $url : (string) get_privacy_policy_url();
	}

	/**
	 * Whether a provider can be chosen here. The mock answers from the docs without an AI and is for
	 * local testing only.
	 *
	 * @param string $provider Provider id.
	 */
	public static function provider_allowed( string $provider ): bool {
		if ( 'mock' === $provider ) {
			return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		}
		if ( class_exists( AI\Providers::class, false ) && null !== AI\Providers::store() && (int) ( AI\Providers::store()['rev'] ?? 1 ) >= 2 ) {
			return AI\Providers::exists( $provider ); // D30: every provider of this site; `compatible` is frozen.
		}
		return in_array( $provider, self::PROVIDERS, true );
	}

	/**
	 * The model ids Settings accepts for a provider.
	 *
	 * @param string $provider anthropic|openai.
	 * @return list<string>
	 */
	public static function model_ids( string $provider ): array {
		return array_column( self::models()[ $provider ] ?? array(), 'id' );
	}

	/**
	 * The models Settings offers per provider, cheapest and default first, one marked default (plan
	 * v1.17). Ids and wording checked on 2026-11-21 against developers.openai.com/api/docs/models and
	 * platform.claude.com/docs/en/about-claude/pricing. Filter `p21_flareo_models` extends or changes the list without a release.
	 *
	 * @return array<string, list<array{id: string, label: string, default: bool}>>
	 */
	public static function models(): array {
		// The registry (includes/ai/models.json, W4). The compatible profile offers its live list (an
		// admin fetched it) or the model typed in its settings.
		$models = array();
		foreach ( array( 'anthropic', 'openai', 'google' ) as $provider ) {
			$models[ $provider ] = array();
			foreach ( \P21\Flareo\AI\Registry::provider( $provider )['models'] as $m ) {
				$models[ $provider ][] = array(
					'id'      => (string) $m['id'],
					'label'   => (string) $m['label'],
					'default' => (bool) $m['default'],
				);
			}
		}
		// D30: each OpenAI-compatible provider offers its live list, and the model the chatbot typed for it.
		$compat = class_exists( AI\Providers::class, false ) && null !== AI\Providers::store() && (int) ( AI\Providers::store()['rev'] ?? 1 ) >= 2 ? array_values( array_diff( AI\Providers::ids(), AI\Providers::NATIVE ) ) : array( 'compatible' );
		foreach ( $compat as $id ) {
			$models[ $id ] = array();
			foreach ( \P21\Flareo\AI\Registry::live( $id ) as $m ) {
				$models[ $id ][] = array(
					'id'      => (string) $m['id'],
					'label'   => (string) ( $m['label'] ?? $m['id'] ),
					'default' => false,
				);
			}
			$typed = self::model( $id );
			if ( '' !== $typed && ! in_array( $typed, array_column( $models[ $id ], 'id' ), true ) ) {
				array_unshift(
					$models[ $id ],
					array(
						'id'      => $typed,
						'label'   => $typed,
						'default' => true,
					)
				);
			}
		}
		/**
		 * Filters the models offered in Settings, per provider.
		 *
		 * @param array<string, list<array{id: string, label: string, default: bool}>> $models Models.
		 */
		$models = (array) \P21\Flareo\Hooks::filter( 'models', $models );
		$out    = array();
		foreach ( array_merge( array( 'anthropic', 'openai', 'google' ), $compat ) as $provider ) {
			$list = array();
			foreach ( (array) ( $models[ $provider ] ?? array() ) as $m ) {
				$id = is_array( $m ) ? trim( (string) ( $m['id'] ?? '' ) ) : '';
				if ( preg_match( '/^[A-Za-z0-9._:\-\/]{1,100}$/', $id ) && ! in_array( $id, array_column( $list, 'id' ), true ) ) {
					$list[] = array(
						'id'      => $id,
						'label'   => '' !== trim( (string) ( $m['label'] ?? '' ) ) ? wp_strip_all_tags( (string) $m['label'] ) : $id,
						'default' => ! empty( $m['default'] ),
					);
				}
			}
			$out[ $provider ] = $list;
		}
		return $out;
	}

	/**
	 * The model used by a provider.
	 *
	 * @param string $provider anthropic|openai|mock.
	 */
	public static function model( string $provider ): string {
		return match ( $provider ) {
			'anthropic'  => (string) self::get( 'anthropic_model' ),
			'openai'     => (string) self::get( 'openai_model' ),
			'google'     => (string) self::get( 'google_model' ),
			'compatible' => (string) ( ( (array) self::get( 'compatible' ) )['model'] ?? '' ),
			'mock'       => 'mock',
			default      => (string) ( ( (array) self::get( 'provider_models' ) )[ $provider ] ?? '' ), // D30.
		};
	}

	/**
	 * Whether P21_FLAREO_COMPATIBLE_KEY may go to the saved base URL's host (D13): always when
	 * P21_FLAREO_COMPATIBLE_HOST is not defined (the admin is warned), else only to that host. Pure.
	 *
	 * @param string      $host        The saved base URL's host (lowercase).
	 * @param string|null $pinned_host P21_FLAREO_COMPATIBLE_HOST, or null when it is not defined.
	 */
	public static function constant_key_applies( string $host, ?string $pinned_host ): bool {
		return null === $pinned_host || ( '' !== $host && strtolower( trim( $pinned_host ) ) === $host );
	}

	/**
	 * The host of a URL, lowercased ('' when it has none). Pure.
	 *
	 * @param string $url URL.
	 */
	public static function host( string $url ): string {
		$host = wp_parse_url( trim( $url ), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * The host the compatible provider's key goes to: the saved base URL's.
	 */
	public static function compatible_host(): string {
		return self::host( (string) ( ( (array) self::get( 'compatible' ) )['base_url'] ?? '' ) );
	}

	/**
	 * The API key of a provider (D8: AI\Providers::key()).
	 *
	 * @param string $provider anthropic|openai|google|compatible.
	 */
	public static function api_key( string $provider ): string {
		return AI\Providers::key( $provider );
	}

	/**
	 * What the admin screen may know about a key (D8: AI\Providers::status()).
	 *
	 * @param string $provider anthropic|openai|google|compatible.
	 * @return array{set: bool, source: string, last4: string, host?: string, host_pinned?: bool}
	 */
	public static function key_status( string $provider ): array {
		return AI\Providers::status( $provider );
	}

	/**
	 * What the admin screen may know about the Turnstile secret: set / not set / unreadable, last 4.
	 *
	 * @return array{set: bool, source: string, last4: string}
	 */
	public static function turnstile_status(): array {
		$constant = Config::string( 'TURNSTILE_SECRET' );
		if ( '' !== $constant ) {
			return array(
				'set'    => true,
				'source' => 'constant',
				'last4'  => substr( $constant, -4 ),
			);
		}
		$enc = (string) self::get( 'turnstile_secret_enc' );
		if ( '' !== $enc && '' === self::decrypt( $enc ) ) {
			return array(
				'set'    => false,
				'source' => 'unreadable',
				'last4'  => (string) self::get( 'turnstile_last4' ),
			);
		}
		return array(
			'set'    => '' !== $enc,
			'source' => '' !== $enc ? 'settings' : 'none',
			'last4'  => '' !== $enc ? (string) self::get( 'turnstile_last4' ) : '',
		);
	}

	/**
	 * The Turnstile secret: the constant, else the stored encrypted one. Never returned by REST.
	 */
	public static function turnstile_secret(): string {
		$constant = Config::string( 'TURNSTILE_SECRET' );
		return '' !== $constant ? $constant : self::decrypt( (string) self::get( 'turnstile_secret_enc' ) );
	}

	/**
	 * Whether Turnstile protects the visitor routes: on, with a site key and a readable secret.
	 */
	public static function turnstile_on(): bool {
		return (bool) self::get( 'turnstile_enabled' ) && '' !== (string) self::get( 'turnstile_site_key' ) && '' !== self::turnstile_secret();
	}

	/**
	 * Settings as the admin app sees them: no encrypted keys, key status instead.
	 *
	 * @return array<string, mixed>
	 */
	public static function to_public(): array {
		$all = self::all();
		foreach ( array_keys( self::KEY_CONSTANTS ) as $provider ) {
			unset( $all[ $provider . '_key_enc' ], $all[ $provider . '_key_last4' ] );
			$all[ $provider . '_key' ] = self::key_status( $provider );
		}
		unset( $all['turnstile_secret_enc'], $all['turnstile_last4'] );
		$all['turnstile_secret']        = self::turnstile_status();
		$all['support_email_effective'] = self::support_email();
		$all['killed_by_constant']      = (bool) Config::get( 'DISABLED' );
		$all['mock_allowed']            = self::provider_allowed( 'mock' );
		$all['text_defaults']           = self::text_defaults();
		$all['models']                  = self::models();
		unset( $all['smtp_password_enc'] );
		$smtp_enc             = (string) self::get( 'smtp_password_enc' );
		$all['smtp_password'] = array(
			'set'    => '' !== self::smtp_password(),
			'source' => '' !== self::smtp_password_constant() ? 'constant' : ( '' === $smtp_enc ? 'none' : ( '' === self::decrypt( $smtp_enc ) ? 'unreadable' : 'settings' ) ),
		);
		$all['mail_warnings'] = self::mail_warnings( self::all() );
		return $all;
	}

	/**
	 * Validate and save a partial update. Unknown keys are ignored; a bad value is an error and
	 * nothing is saved.
	 *
	 * @param array<string, mixed> $input Fields to change. `anthropic_key` / `openai_key`: a new key,
	 *                                    or '' to remove the stored one.
	 * @return array<string, mixed>|\WP_Error The saved settings, or the first error.
	 */
	public static function update( array $input ) {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		if ( null === AI\Providers::store() ) {
			AI\Providers::migrate( $stored );
			AI\Providers::migrate_d30();
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
		}
		if ( (int) ( AI\Providers::store()['rev'] ?? 1 ) >= 2 ) {
			// D30: the 1.0 compatible slot is frozen for a rollback; its successor saves on AI API Provider.
			unset( $input['compatible'], $input['compatible_key'] );
		}
		$clean = self::sanitize( $input, self::all() );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		// D30: the chatbot's choices go to the 1.1 fields; the 1.0 ones follow only with a 1.0 value.
		$clean['choice_rev']          = 1;
		$clean['chat_provider']       = (string) $clean['provider'];
		$clean['chat_embed_provider'] = (string) $clean['embed_provider'];
		foreach ( array( 'provider', 'embed_provider' ) as $field ) {
			if ( ! in_array( (string) $clean[ $field ], self::V10_CHOICES, true ) ) {
				if ( array_key_exists( $field, $stored ) ) {
					$clean[ $field ] = $stored[ $field ];
				} else {
					unset( $clean[ $field ] );
				}
			}
		}
		// D8: keys and the compatible connection go to the provider store. p21_flareo_settings keeps its 1.0
		// copies untouched (a rollback to 1.0.1 reads them; 1.2 deletes them).
		$items = array();
		foreach ( AI\Providers::TYPES as $id ) {
			$items[ $id ] = array(
				'key_enc'   => (string) $clean[ $id . '_key_enc' ],
				'key_last4' => (string) $clean[ $id . '_key_last4' ],
			);
			if ( array_key_exists( $id . '_key_enc', $stored ) ) {
				$clean[ $id . '_key_enc' ]   = $stored[ $id . '_key_enc' ];
				$clean[ $id . '_key_last4' ] = $stored[ $id . '_key_last4' ] ?? '';
			} else {
				unset( $clean[ $id . '_key_enc' ], $clean[ $id . '_key_last4' ] );
			}
		}
		$profile = (array) $clean['compatible'];
		$kept    = (array) ( $stored['compatible'] ?? array() );
		foreach ( AI\Providers::CONNECTION as $field ) {
			$items['compatible'][ $field ] = (string) ( $profile[ $field ] ?? '' );
			$profile[ $field ]             = (string) ( $kept[ $field ] ?? '' );
		}
		$clean['compatible'] = $profile;
		$changed             = array();
		foreach ( $items as $id => $fields ) {
			if ( array_intersect_key( AI\Providers::item( $id ), $fields ) !== $fields ) {
				$changed[ $id ] = $fields;
			}
		}
		if ( $changed ) {
			AI\Providers::write( $changed );
		}
		update_option( self::OPTION, self::seen_v10( $clean ), true );
		self::flush();
		return self::all();
	}

	/**
	 * Validation: pure apart from the key encryption, so the unit layer tests it.
	 *
	 * @param array<string, mixed> $input   Fields to change.
	 * @param array<string, mixed> $current Current settings.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sanitize( array $input, array $current ) {
		$out = array_merge( self::defaults(), $current );

		// §7.7: the editable instructions. Plain text (never rendered), capped; the default is stored as ''.
		if ( array_key_exists( 'instructions', $input ) ) {
			$instructions = self::clean_instructions( (string) $input['instructions'] );
			if ( is_wp_error( $instructions ) ) {
				return $instructions;
			}
			$out['instructions'] = $instructions;
		}

		foreach ( array( 'enabled', 'admins_only', 'ai_enabled', 'human_enabled', 'delete_on_uninstall', 'smtp_auth', 'team_avatars', 'teaser_enabled', 'launcher_pulse', 'voice_input', 'turnstile_enabled', 'powered_by', 'follow_rules', 'use_skills' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$out[ $flag ] = (bool) filter_var( $input[ $flag ], FILTER_VALIDATE_BOOLEAN );
			}
		}

		if ( array_key_exists( 'provider', $input ) ) {
			$provider = sanitize_key( (string) $input['provider'] );
			if ( ! self::provider_allowed( $provider ) ) {
				return self::error( 'provider', __( 'Unknown AI provider.', 'flareo' ) );
			}
			$out['provider'] = $provider;
		}

		foreach ( array( 'anthropic_model', 'openai_model', 'google_model' ) as $model ) {
			if ( array_key_exists( $model, $input ) ) {
				$value = trim( (string) $input[ $model ] );
				// The list in Settings (plan v1.17), or the provider's live list an admin fetched (W4). An
				// unchanged stored value is kept even when it is not in either (an older or custom id), so
				// saving another field never changes the model silently.
				$provider = substr( $model, 0, -6 );
				$listed   = in_array( $value, self::model_ids( $provider ), true ) || in_array( $value, array_column( \P21\Flareo\AI\Registry::live( $provider ), 'id' ), true );
				if ( '' === $value ) {
					return self::error( $model, __( 'Choose a model.', 'flareo' ) );
				}
				if ( ! $listed && (string) ( $current[ $model ] ?? '' ) !== $value ) {
					/* translators: %s: a model id. */
					return self::error( $model, sprintf( __( '%s is not one of the models in the list.', 'flareo' ), $value ) );
				}
				$out[ $model ] = $value;
			}
		}

		if ( array_key_exists( 'sources', $input ) ) {
			$sources = array();
			foreach ( (array) $input['sources'] as $type ) {
				$type = sanitize_key( (string) $type );
				// Only types visitors can view (§10b): never private or admin-only content.
				if ( '' !== $type && self::source_allowed( $type ) ) {
					$sources[] = $type;
				}
			}
			$out['sources'] = array_values( array_unique( $sources ) );
		}

		$ints = array(
			'context_budget'   => array( 1000, 100000 ),
			'retrieval_budget' => array( 5000, 40000 ),
			'retention_days'   => array( 1, 3650 ),
			'offset_x'         => array( 0, 200 ),
			'offset_y'         => array( 0, 200 ),
			'smtp_port'        => array( 1, 65535 ),
		);
		foreach ( $ints as $name => [ $min, $max ] ) {
			if ( array_key_exists( $name, $input ) ) {
				$value = filter_var( $input[ $name ], FILTER_VALIDATE_INT );
				if ( false === $value || $value < $min || $value > $max ) {
					/* translators: 1: setting name, 2: minimum, 3: maximum. */
					return self::error( $name, sprintf( __( '%1$s must be a whole number from %2$d to %3$d.', 'flareo' ), $name, $min, $max ) );
				}
				$out[ $name ] = $value;
			}
		}

		if ( array_key_exists( 'support_email', $input ) ) {
			$email = trim( (string) $input['support_email'] );
			if ( '' !== $email && ! is_email( $email ) ) {
				return self::error( 'support_email', __( 'The support email is not a valid address.', 'flareo' ) );
			}
			$out['support_email'] = '' === $email ? '' : sanitize_email( $email );
		}

		foreach ( array_merge( array( 'brand_name' => 32 ), self::TEXTS ) as $name => $max ) {
			if ( array_key_exists( $name, $input ) ) {
				$value = sanitize_text_field( (string) $input[ $name ] );
				if ( mb_strlen( $value ) > $max ) {
					/* translators: 1: setting name, 2: maximum characters. */
					return self::error( $name, sprintf( __( '%1$s can be at most %2$d characters.', 'flareo' ), $name, $max ) );
				}
				$out[ $name ] = $value;
			}
		}

		if ( array_key_exists( 'bot_avatar', $input ) ) {
			$attachment = absint( $input['bot_avatar'] );
			if ( $attachment > 0 && ! wp_attachment_is_image( $attachment ) ) {
				return self::error( 'bot_avatar', __( 'The bot avatar must be an image from the Media Library.', 'flareo' ) );
			}
			$out['bot_avatar'] = $attachment;
		}

		// Brand and panel colours: a hex colour, or '' for the theme's own colour.
		foreach ( array( 'color_light', 'color_dark', 'color_bg_light', 'color_bg_dark', 'color_text_light', 'color_text_dark' ) as $name ) {
			if ( array_key_exists( $name, $input ) ) {
				$color = strtolower( trim( (string) $input[ $name ] ) );
				if ( '' !== $color && ! preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
					return self::error( $name, __( 'A color is a hex value like #26292a.', 'flareo' ) );
				}
				$out[ $name ] = $color;
			}
		}

		$choices = array(
			'scheme'          => array( 'auto', 'light', 'dark' ),
			'position'        => array( 'right', 'left' ),
			'font'            => array( 'inherit', 'system' ),
			'ip_source'       => array( 'auto', 'remote_addr', 'cloudflare' ),
			'mail_transport'  => array( 'php', 'smtp' ),
			'smtp_encryption' => array( 'none', 'ssl', 'starttls' ),
			'launcher_icon'   => array( 'assistant', 'face', 'chat', 'sparkles', 'help', 'image' ), // The bot's icon (§8.8).
			'retrieval'       => array( 'auto', 'keyword', 'whole' ),
			'embed_provider'  => self::embed_choices(),
			'theme'           => array( 'clean', 'bold' ),
			'mode_default'    => array( 'popup', 'inline', 'fullscreen' ),
		);
		foreach ( $choices as $name => $allowed ) {
			if ( array_key_exists( $name, $input ) ) {
				$value = (string) $input[ $name ];
				if ( ! in_array( $value, $allowed, true ) ) {
					/* translators: 1: setting name, 2: allowed values. */
					return self::error( $name, sprintf( __( '%1$s must be one of: %2$s.', 'flareo' ), $name, implode( ', ', $allowed ) ) );
				}
				$out[ $name ] = $value;
			}
		}

		// The bot's icon `image` is the uploaded bot avatar (§8.8): without one, the choice is refused.
		if ( ( array_key_exists( 'launcher_icon', $input ) || array_key_exists( 'bot_avatar', $input ) ) && 'image' === $out['launcher_icon'] && (int) $out['bot_avatar'] <= 0 ) {
			return self::error( 'launcher_icon', __( 'Upload an image for the bot icon, or choose one of the built-in icons.', 'flareo' ) );
		}

		if ( array_key_exists( 'compatible', $input ) ) {
			$was     = self::host( (string) ( $out['compatible']['base_url'] ?? '' ) );
			$profile = self::clean_compatible( $input['compatible'], (array) $out['compatible'] );
			if ( is_wp_error( $profile ) ) {
				return $profile;
			}
			$out['compatible'] = $profile;
			// D13 (audit M1): a new host never gets the stored key (as for SMTP): an admin could otherwise
			// point the profile at their own server and read it. A key for it must come with the change.
			$new_key = array_key_exists( 'compatible_key', $input ) && null !== $input['compatible_key'];
			if ( self::host( (string) $profile['base_url'] ) !== $was && ! $new_key ) {
				$out['compatible_key_enc']   = '';
				$out['compatible_key_last4'] = '';
			}
		}

		foreach ( array( 'provider_models', 'embed_models' ) as $name ) {
			if ( array_key_exists( $name, $input ) ) {
				$map = self::clean_model_map( $name, $input[ $name ], (array) $out[ $name ] );
				if ( is_wp_error( $map ) ) {
					return $map;
				}
				$out[ $name ] = $map;
			}
		}

		if ( array_key_exists( 'placement', $input ) ) {
			$placement = self::clean_placement( $input['placement'] );
			if ( is_wp_error( $placement ) ) {
				return $placement;
			}
			$out['placement'] = $placement;
		}

		if ( array_key_exists( 'budget_month_usd', $input ) ) {
			$budget = filter_var( $input['budget_month_usd'], FILTER_VALIDATE_FLOAT );
			if ( false === $budget || $budget < 0 || $budget > 1000000 ) {
				return self::error( 'budget_month_usd', __( 'The monthly budget is a number of US dollars, 0 for no cap.', 'flareo' ) );
			}
			$out['budget_month_usd'] = round( (float) $budget, 2 );
		}

		if ( array_key_exists( 'prices', $input ) ) {
			$prices = self::clean_prices( $input['prices'] );
			if ( is_wp_error( $prices ) ) {
				return $prices;
			}
			$out['prices'] = $prices;
		}

		foreach ( array( 'pricing_url', 'privacy_url', 'logo_url' ) as $name ) {
			if ( array_key_exists( $name, $input ) ) {
				$url = trim( (string) $input[ $name ] );
				if ( '' !== $url && ! wp_http_validate_url( $url ) ) {
					return self::error( $name, __( 'Enter a full http(s) URL.', 'flareo' ) );
				}
				$out[ $name ] = '' === $url ? '' : esc_url_raw( $url );
			}
		}

		if ( array_key_exists( 'bot_name', $input ) ) {
			// Plain text, 30 characters (§8.5); empty puts the default back.
			$bot = trim( sanitize_text_field( (string) $input['bot_name'] ) );
			if ( mb_strlen( $bot ) > 30 ) {
				return self::error( 'bot_name', __( 'The bot name can be at most 30 characters.', 'flareo' ) );
			}
			$out['bot_name'] = '' === $bot ? 'Assistant' : $bot;
		}
		if ( array_key_exists( 'team', $input ) ) {
			// Ordered, unique user ids of Authors and above (§8.4); others are dropped.
			$ids = array();
			foreach ( (array) $input['team'] as $id ) {
				$id = absint( $id );
				if ( $id > 0 && ! in_array( $id, $ids, true ) && user_can( $id, 'publish_posts' ) ) {
					$ids[] = $id;
				}
			}
			$out['team'] = array_slice( $ids, 0, 50 );
		}
		if ( array_key_exists( 'smtp_host', $input ) ) {
			$host = strtolower( trim( (string) $input['smtp_host'] ) );
			if ( '' !== $host && ! self::valid_host( $host ) ) {
				return self::error( 'smtp_host', __( 'Enter a host name like smtp.example.com, or an IP address.', 'flareo' ) );
			}
			$out['smtp_host'] = $host;
		}
		if ( array_key_exists( 'smtp_username', $input ) ) {
			$out['smtp_username'] = mb_substr( trim( sanitize_text_field( (string) $input['smtp_username'] ) ), 0, 190 );
		}
		if ( array_key_exists( 'mail_from_email', $input ) ) {
			$from = trim( (string) $input['mail_from_email'] );
			if ( '' !== $from && ! is_email( $from ) ) {
				return self::error( 'mail_from_email', __( 'The From email is not a valid address.', 'flareo' ) );
			}
			$out['mail_from_email'] = '' === $from ? '' : sanitize_email( $from );
		}
		if ( array_key_exists( 'mail_from_name', $input ) ) {
			$out['mail_from_name'] = mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F"<>]+/u', '', sanitize_text_field( (string) $input['mail_from_name'] ) ) ), 0, 100 );
		}
		// A new destination never reuses the stored password (§10b): an admin could otherwise point the
		// plugin at their own server and read the password. A new one must come with the change.
		$moved = false;
		foreach ( array( 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_encryption' ) as $field ) {
			if ( (string) ( $current[ $field ] ?? '' ) !== (string) $out[ $field ] ) {
				$moved = true;
			}
		}
		$new_password = array_key_exists( 'smtp_password', $input ) && null !== $input['smtp_password'];
		if ( $moved && ! $new_password ) {
			$out['smtp_password_enc'] = '';
		}
		if ( $new_password ) {
			$password = (string) $input['smtp_password'];
			if ( strlen( $password ) > 500 || preg_match( '/[\r\n]/', $password ) ) {
				return self::error( 'smtp_password', __( 'That does not look like a password.', 'flareo' ) );
			}
			$out['smtp_password_enc'] = '' === $password ? '' : self::encrypt( $password );
		}
		// What SMTP needs to work at all, checked when it is the chosen transport (§10a check 1).
		if ( 'smtp' === $out['mail_transport'] ) {
			if ( '' === $out['smtp_host'] ) {
				return self::error( 'smtp_host', __( 'SMTP needs a host.', 'flareo' ) );
			}
			if ( '' === $out['mail_from_email'] ) {
				return self::error( 'mail_from_email', __( 'SMTP needs a From email the server is allowed to send as.', 'flareo' ) );
			}
			if ( $out['smtp_auth'] && '' === $out['smtp_username'] ) {
				return self::error( 'smtp_username', __( 'With authentication on, enter the SMTP username.', 'flareo' ) );
			}
			if ( $out['smtp_auth'] && '' === $out['smtp_password_enc'] && '' === self::smtp_password_constant( (string) $out['smtp_host'] ) ) {
				return self::error( 'smtp_password', $moved ? __( 'The SMTP server or account changed: enter the password again.', 'flareo' ) : __( 'With authentication on, enter the SMTP password (or define P21_FLAREO_SMTP_PASSWORD with P21_FLAREO_SMTP_HOST).', 'flareo' ) );
			}
			if ( $out['smtp_auth'] && 'none' === $out['smtp_encryption'] && ! self::is_loopback( (string) $out['smtp_host'] ) ) {
				return self::error( 'smtp_encryption', __( 'A password is never sent without encryption. Choose STARTTLS or SSL, or switch authentication off.', 'flareo' ) );
			}
		}

		if ( array_key_exists( 'turnstile_site_key', $input ) ) {
			$site_key = trim( (string) $input['turnstile_site_key'] );
			if ( '' !== $site_key && ! self::valid_turnstile_site_key( $site_key ) ) {
				return self::error( 'turnstile_site_key', __( 'A Turnstile site key starts with 0x (or 1x–3x for Cloudflare\'s test keys) and is 20 to 40 letters and digits.', 'flareo' ) );
			}
			$out['turnstile_site_key'] = $site_key;
		}
		if ( array_key_exists( 'turnstile_secret', $input ) && null !== $input['turnstile_secret'] ) {
			$secret = trim( (string) $input['turnstile_secret'] );
			if ( '' !== $secret && ! preg_match( '/^[\x21-\x7e]{10,200}$/', $secret ) ) {
				return self::error( 'turnstile_secret', __( 'That does not look like a Turnstile secret key.', 'flareo' ) );
			}
			$out['turnstile_secret_enc'] = '' === $secret ? '' : self::encrypt( $secret );
			$out['turnstile_last4']      = '' === $secret ? '' : substr( $secret, -4 );
		}
		if ( array_key_exists( 'turnstile_appearance', $input ) ) {
			$look = (string) $input['turnstile_appearance'];
			if ( ! in_array( $look, array( 'auto', 'light', 'dark' ), true ) ) {
				return self::error( 'turnstile_appearance', __( 'Appearance is Auto, Light or Dark.', 'flareo' ) );
			}
			$out['turnstile_appearance'] = $look;
		}
		if ( $out['turnstile_enabled'] ) {
			$has_secret = '' !== $out['turnstile_secret_enc'] || '' !== Config::string( 'TURNSTILE_SECRET' );
			if ( '' === $out['turnstile_site_key'] || ! $has_secret ) {
				return self::error( 'turnstile_enabled', __( 'Add the Turnstile site key and secret key, and test them, before switching it on.', 'flareo' ) );
			}
		}

		foreach ( array_keys( self::KEY_CONSTANTS ) as $provider ) {
			$field = $provider . '_key';
			if ( ! array_key_exists( $field, $input ) || null === $input[ $field ] ) {
				continue;
			}
			$key = trim( (string) $input[ $field ] );
			if ( '' !== $key && ! preg_match( '/^[\x21-\x7e]{8,300}$/', $key ) ) {
				return self::error( $field, __( 'That does not look like an API key.', 'flareo' ) );
			}
			$out[ $provider . '_key_enc' ]   = '' === $key ? '' : self::encrypt( $key );
			$out[ $provider . '_key_last4' ] = '' === $key ? '' : substr( $key, -4 );
		}

		return array_intersect_key( $out, self::defaults() );
	}

	/**
	 * What `embed_provider` may be: '' (the chat provider), none, and every provider that embeds.
	 *
	 * @return list<string>
	 */
	private static function embed_choices(): array {
		if ( ! class_exists( AI\Providers::class, false ) || null === AI\Providers::store() || (int) ( AI\Providers::store()['rev'] ?? 1 ) < 2 ) {
			return array( '', 'none', 'openai', 'google', 'compatible' );
		}
		$out = array( '', 'none' );
		foreach ( AI\Providers::ids() as $id ) {
			if ( AI\Providers::can( $id )['embed'] ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * D30: a partial { provider id: model } map for OpenAI-compatible providers. An empty model removes the
	 * entry; ids that aren't OpenAI-compatible providers of this site are refused.
	 *
	 * @param string               $name    provider_models | embed_models.
	 * @param mixed                $input   Value from the request.
	 * @param array<string, mixed> $current Stored map.
	 * @return array<string, string>|\WP_Error
	 */
	private static function clean_model_map( string $name, $input, array $current ) {
		if ( ! is_array( $input ) ) {
			return self::error( $name, __( 'The models are not valid.', 'flareo' ) );
		}
		$out = array_map( 'strval', $current );
		foreach ( $input as $id => $model ) {
			$id = (string) $id;
			if ( ! is_string( $model ) ) {
				return self::error( $name, __( 'The models are not valid.', 'flareo' ) );
			}
			$model = trim( $model );
			if ( ! class_exists( AI\Providers::class, false ) || ! AI\Providers::is_compat( $id ) ) {
				return self::error( $name, __( 'Unknown AI provider.', 'flareo' ) );
			}
			if ( 'embed_models' === $name && '' !== $model && ! AI\Providers::can( $id )['embed'] ) {
				return self::error( $name, __( 'This provider has no embeddings API.', 'flareo' ) );
			}
			if ( '' === $model ) {
				unset( $out[ $id ] );
				continue;
			}
			if ( ! preg_match( '/^[A-Za-z0-9._:\/\-@]{1,200}$/', $model ) ) { // ARCH D30: up to 200 characters.
				return self::error( $name, __( 'A model or deployment name has letters, digits and . _ : / - @ only.', 'flareo' ) );
			}
			$out[ $id ] = $model;
		}
		return $out;
	}

	/**
	 * A host that is (or resolves to) a link-local address: the cloud metadata service (169.254.169.254 and
	 * the like) a base URL must never reach. Private LAN addresses stay allowed (a self-hosted model on
	 * another machine is a normal set-up); the admin who sets the URL is trusted with those.
	 *
	 * @param string $host Host.
	 */
	public static function metadata_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		if ( in_array( $host, array( 'metadata.google.internal', 'metadata', 'instance-data' ), true ) ) {
			return true;
		}
		$ips = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : (array) gethostbynamel( $host );
		foreach ( $ips as $ip ) {
			$ip = (string) $ip;
			if ( str_starts_with( $ip, '169.254.' ) || 0 === stripos( $ip, 'fe80:' ) || 0 === stripos( $ip, 'fd00:ec2::' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The OpenAI-compatible profile (W4). The base URL is https, or http only to this server (Ollama,
	 * LM Studio). Azure also needs a deployment and an api-version. Fields not sent stay as stored.
	 *
	 * @param mixed                $input   Value from the request.
	 * @param array<string, mixed> $current Stored profile.
	 * @param bool                 $fields  Name each error by its own field (base_url, test_model, …) rather than
	 *                                      `compatible` (D30: the provider screens highlight the field).
	 * @return array<string, string>|\WP_Error
	 */
	public static function clean_compatible( $input, array $current, bool $fields = false ) {
		$at = static fn( string $field ): string => $fields ? $field : 'compatible';
		if ( ! is_array( $input ) ) {
			return self::error( 'compatible', __( 'The OpenAI-compatible settings are not valid.', 'flareo' ) );
		}
		$out = array_merge( (array) self::defaults()['compatible'], array_map( 'strval', $current ) );
		if ( array_key_exists( 'preset', $input ) ) {
			$preset = sanitize_key( (string) $input['preset'] );
			if ( '' !== $preset && null === \P21\Flareo\AI\Registry::preset( $preset ) ) {
				return self::error( 'compatible', __( 'Unknown preset.', 'flareo' ) );
			}
			$out['preset'] = $preset;
			// A preset fills its base URL unless one is sent with it.
			$known = \P21\Flareo\AI\Registry::preset( $preset );
			if ( $known && '' !== $known['base_url'] && ! array_key_exists( 'base_url', $input ) ) {
				$out['base_url'] = $known['base_url'];
			}
		}
		if ( array_key_exists( 'base_url', $input ) ) {
			$url = untrailingslashit( trim( (string) $input['base_url'] ) );
			if ( '' !== $url ) {
				$parts  = wp_parse_url( $url );
				$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
				$host   = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
				if ( '' === $host || ! ( 'https' === $scheme || ( 'http' === $scheme && self::is_loopback( $host ) ) ) || isset( $parts['query'] ) || isset( $parts['user'] ) ) {
					return self::error( $at( 'base_url' ), __( 'The base URL must be https (http only for this server, such as Ollama).', 'flareo' ) );
				}
				if ( self::metadata_host( $host ) ) {
					return self::error( $at( 'base_url' ), __( 'That address is the server\'s own cloud metadata service, not an AI provider.', 'flareo' ) );
				}
			}
			$out['base_url'] = '' === $url ? '' : esc_url_raw( $url, array( 'http', 'https' ) );
		}
		foreach ( array( 'model', 'embed_model', 'deployment', 'test_model' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$value = trim( (string) $input[ $field ] );
				if ( '' !== $value && ! preg_match( '/^[A-Za-z0-9._:\/\-@]{1,150}$/', $value ) ) {
					return self::error( $at( $field ), __( 'A model or deployment name has letters, digits and . _ : / - @ only.', 'flareo' ) );
				}
				$out[ $field ] = $value;
			}
		}
		if ( array_key_exists( 'api_version', $input ) ) {
			$version = trim( (string) $input['api_version'] );
			if ( '' !== $version && ! preg_match( '/^\d{4}-\d{2}-\d{2}(-preview)?$/', $version ) ) {
				return self::error( $at( 'api_version' ), __( 'The Azure api-version looks like 2024-10-21.', 'flareo' ) );
			}
			$out['api_version'] = $version;
		}
		return array_intersect_key( $out, (array) self::defaults()['compatible'] );
	}

	/**
	 * The popup's placement rules (W8): where (all | post_types), excluded post ids, and the public
	 * post types it shows on when where = post_types.
	 *
	 * @param mixed $input Value from the request.
	 * @return array{where: string, exclude_ids: int[], post_types: string[]}|\WP_Error
	 */
	public static function clean_placement( $input ) {
		if ( ! is_array( $input ) ) {
			return self::error( 'placement', __( 'The placement rules are not valid.', 'flareo' ) );
		}
		$where = (string) ( $input['where'] ?? 'all' );
		if ( ! in_array( $where, array( 'all', 'post_types' ), true ) ) {
			return self::error( 'placement', __( 'Show the chat on all pages or on chosen post types.', 'flareo' ) );
		}
		$ids = array();
		foreach ( (array) ( $input['exclude_ids'] ?? array() ) as $id ) {
			$id = absint( $id );
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$types  = array();
		$public = get_post_types( array( 'public' => true ) );
		foreach ( (array) ( $input['post_types'] ?? array() ) as $type ) {
			$type = sanitize_key( (string) $type );
			if ( isset( $public[ $type ] ) && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}
		return array(
			'where'       => $where,
			'exclude_ids' => array_slice( $ids, 0, 500 ),
			'post_types'  => $types,
		);
	}

	/**
	 * Price overrides (W4): model id => { in, out }, USD per million tokens.
	 *
	 * @param mixed $input Value from the request.
	 * @return array<string, array{in: float, out: float}>|\WP_Error
	 */
	public static function clean_prices( $input ) {
		if ( ! is_array( $input ) ) {
			return self::error( 'prices', __( 'The prices are not valid.', 'flareo' ) );
		}
		$out = array();
		foreach ( $input as $model => $price ) {
			$model = trim( (string) $model );
			if ( '' === $model || mb_strlen( $model ) > 100 || ! preg_match( '/^[A-Za-z0-9._:\/\-@]+$/', $model ) || ! is_array( $price ) ) {
				return self::error( 'prices', __( 'The prices are not valid.', 'flareo' ) );
			}
			$in   = filter_var( $price['in'] ?? null, FILTER_VALIDATE_FLOAT );
			$outp = filter_var( $price['out'] ?? null, FILTER_VALIDATE_FLOAT );
			if ( false === $in || false === $outp || $in < 0 || $outp < 0 || $in > 10000 || $outp > 10000 ) {
				/* translators: %s: a model id. */
				return self::error( 'prices', sprintf( __( 'The prices for %s must be numbers of dollars per million tokens.', 'flareo' ), $model ) );
			}
			$out[ $model ] = array(
				'in'  => (float) $in,
				'out' => (float) $outp,
			);
		}
		return array_slice( $out, 0, 100, true );
	}

	/**
	 * A host name (RFC 1123 labels) or an IP address. Pure.
	 *
	 * @param string $host Host.
	 */
	public static function valid_host( string $host ): bool {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		return (bool) preg_match( '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host );
	}

	/**
	 * The SMTP password from wp-config.php, used only for the host it was defined for (§10b): with
	 * P21_FLAREO_SMTP_HOST (or the old P21_FLAREO_SMTP_HOST) matching the saved host, so changing the host in Settings can never
	 * send the constant's password somewhere else.
	 *
	 * @param string|null $host The SMTP host (default: the saved one).
	 */
	private static function smtp_password_constant( ?string $host = null ): string {
		if ( ! Config::has( 'SMTP_PASSWORD' ) || ! Config::has( 'SMTP_HOST' ) ) {
			return '';
		}
		$host = strtolower( trim( $host ?? (string) self::get( 'smtp_host' ) ) );
		return '' !== $host && strtolower( trim( Config::string( 'SMTP_HOST' ) ) ) === $host ? Config::string( 'SMTP_PASSWORD' ) : '';
	}

	/**
	 * Whether a host is this machine (localhost, *.localhost, 127.0.0.0/8, ::1). Pure.
	 *
	 * @param string $host Host.
	 */
	public static function is_loopback( string $host ): bool {
		$host = strtolower( trim( $host, " []\t" ) );
		return 'localhost' === $host || str_ends_with( $host, '.localhost' ) || '::1' === $host || 1 === preg_match( '/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host );
	}

	/**
	 * A Turnstile site key: 0x then letters, digits, dashes or underscores, 20 to 40 characters in all.
	 * Cloudflare's public test keys (1x…, 2x…, 3x…) pass too, so a local site can try it without real keys. Pure.
	 *
	 * @param string $key Site key.
	 */
	public static function valid_turnstile_site_key( string $key ): bool {
		return 1 === preg_match( '/^[0-3]x[A-Za-z0-9_-]{18,38}$/', $key );
	}

	/**
	 * Whether a post type may be a knowledge source: one visitors can view (§10b).
	 *
	 * @param string $type Post type.
	 */
	public static function source_allowed( string $type ): bool {
		return function_exists( 'is_post_type_viewable' ) ? (bool) is_post_type_viewable( $type ) : true;
	}

	/**
	 * The SMTP password: the constant, else the stored encrypted one. Never returned by REST.
	 */
	public static function smtp_password(): string {
		$constant = self::smtp_password_constant();
		return '' !== $constant ? $constant : self::decrypt( (string) self::get( 'smtp_password_enc' ) );
	}

	/**
	 * Warnings that do not block a save (§10a checks 1 and 4): port and encryption that rarely go
	 * together, and a From domain that SPF/DKIM/DMARC may reject.
	 *
	 * @param array<string, mixed> $s Settings.
	 * @return list<string>
	 */
	public static function mail_warnings( array $s ): array {
		$warnings = array();
		if ( 'smtp' !== ( $s['mail_transport'] ?? '' ) ) {
			return $warnings;
		}
		$port = (int) $s['smtp_port'];
		$enc  = (string) $s['smtp_encryption'];
		if ( 465 === $port && 'ssl' !== $enc ) {
			$warnings[] = __( 'Port 465 usually means SSL (implicit TLS).', 'flareo' );
		}
		if ( 587 === $port && 'starttls' !== $enc ) {
			$warnings[] = __( 'Port 587 usually means STARTTLS.', 'flareo' );
		}
		if ( 25 === $port ) {
			$warnings[] = __( 'Port 25 is blocked by many hosts and cloud providers. Use 587 with STARTTLS.', 'flareo' );
		}
		if ( class_exists( Mail\Transport::class ) && ! Mail\Transport::wp_mail_is_core() ) {
			$warnings[] = __( 'Another plugin replaces wp_mail(), so the built-in SMTP may be skipped. Use Send test email to see which path works, or switch to WordPress mail.', 'flareo' );
		}
		if ( 'none' === $enc && ! empty( $s['smtp_auth'] ) ) {
			$warnings[] = __( 'Without encryption the password crosses the network in the clear.', 'flareo' );
		}
		$from_domain = self::domain_of( (string) $s['mail_from_email'] );
		if ( '' !== $from_domain ) {
			$site_domain = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$user_domain = self::domain_of( (string) $s['smtp_username'] );
			if ( ! self::same_domain( $from_domain, $site_domain ) && ! self::same_domain( $from_domain, $user_domain ) ) {
				/* translators: %s: From domain. */
				$warnings[] = sprintf( __( 'The From domain (%s) is neither the site\'s domain nor the SMTP account\'s. Unless its SPF and DKIM records allow this server, receivers may reject the email or file it as spam (DMARC).', 'flareo' ), $from_domain );
			}
		}
		return $warnings;
	}

	/**
	 * Domain part of an email address, lowercase; '' when there is none.
	 *
	 * @param string $email Email.
	 */
	private static function domain_of( string $email ): string {
		$at = strrpos( $email, '@' );
		return false === $at ? '' : strtolower( substr( $email, $at + 1 ) );
	}

	/**
	 * Whether two domains are the same or one is a subdomain of the other.
	 *
	 * @param string $a Domain.
	 * @param string $b Domain.
	 */
	private static function same_domain( string $a, string $b ): bool {
		return '' !== $b && ( $a === $b || str_ends_with( $a, '.' . $b ) || str_ends_with( $b, '.' . $a ) );
	}

	/**
	 * Encrypt a key for storage. Format: base64( nonce . ciphertext ).
	 *
	 * @param string $plain Key.
	 */
	public static function encrypt( string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::secret() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext in an option.
	}

	/**
	 * Decrypt a stored key. '' when it is empty or cannot be read (AUTH_KEY changed).
	 *
	 * @param string $stored Stored value.
	 */
	public static function decrypt( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}
		$raw = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See encrypt().
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( $box, $nonce, self::secret() );
		return false === $plain ? '' : $plain;
	}

	/**
	 * The encryption key, derived from wp_salt( 'auth' ) (§10b), never stored. wp_salt() uses the
	 * AUTH_KEY and AUTH_SALT constants when they are set, and keys kept in the database otherwise.
	 */
	private static function secret(): string {
		$material = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' );
		return sodium_crypto_generichash( 'flareo-keys|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * A validation error for REST.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function error( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'invalid_setting',
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * Whether the OpenAI-compatible profile is complete: a base URL, a model (or Azure's deployment and API
	 * version), and a key unless the preset runs without one.
	 */
	public static function compatible_ready(): bool {
		$profile = (array) self::get( 'compatible' );
		$preset  = AI\Registry::preset( (string) ( $profile['preset'] ?? '' ) );
		if ( '' === (string) ( $profile['base_url'] ?? '' ) ) {
			return false;
		}
		if ( 'azure' === ( $profile['preset'] ?? '' ) ) {
			if ( '' === (string) ( $profile['deployment'] ?? '' ) || '' === (string) ( $profile['api_version'] ?? '' ) ) {
				return false;
			}
		} elseif ( '' === (string) ( $profile['model'] ?? '' ) ) {
			return false;
		}
		return ! ( ( $preset['needs_key'] ?? true ) && '' === self::api_key( 'compatible' ) );
	}
}
