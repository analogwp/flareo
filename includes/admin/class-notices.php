<?php
/**
 * Flareo AI's notices inside its own screens (0.2.5).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Admin;

use P21\Flareo\Conversations\Repository;
use P21\Flareo\Features;
use P21\Flareo\Hooks;
use P21\Flareo\Mail\Transport;
use P21\Flareo\Plugin;
use P21\Flareo\Security\Turnstile;
use P21\Flareo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress moves classic admin notices into the page header, where they break the app's layout. On
 * Flareo AI's screens the notices travel in the boot data instead (FlareoAdmin.notices) and the app shows
 * them in the content column. Elsewhere in wp-admin the classic notices stay.
 *
 * Every notice is dismissible. A notice about a condition is hidden for that user until the condition
 * changes (its fingerprint).
 */
final class Notices {

	/** User meta: notice id => fingerprint dismissed. */
	public const DISMISSED_META = 'p21_flareo_dismissed_notices';

	/** The notices this class knows. */
	public const IDS = array( 'build-stale', 'mail-failing', 'handoffs-failed', 'turnstile-outage', Review_Ask::ID, Mcp_Intro::ID, Mcp_Intro::ID . '-off', 'search-provider' );

	/**
	 * Notices of this request (collect() once).
	 *
	 * @var list<array<string, mixed>>|null
	 */
	private static ?array $current = null;

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Whether this request is one of Flareo AI's admin pages (the classic notices skip them).
	 */
	public static function is_flareo_screen(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which screen this is; no action.
		return in_array( $page, Admin_Page::slugs(), true );
	}

	/**
	 * The notices for a Flareo AI screen, for the current user, without those they dismissed.
	 *
	 * @param string $screen settings|knowledge|conversations.
	 * @return list<array{id: string, tone: string, text: string, dismissible: bool, action?: array{label: string, url: string}}>
	 */
	public static function for_screen( string $screen ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$dismissed = self::dismissed();
		$out       = array();
		foreach ( self::collect() as $notice ) {
			if ( isset( $dismissed[ $notice['id'] ] ) && $dismissed[ $notice['id'] ] === $notice['fingerprint'] ) {
				continue;
			}
			unset( $notice['fingerprint'] );
			$out[] = $notice;
		}
		// Per user, and only here: never in wp-admin's admin_notices.
		foreach ( Mcp_Intro::notices() as $intro ) {
			$out[] = $intro;
		}
		$review = Review_Ask::notice();
		if ( null !== $review ) {
			$out[] = $review;
		}
		/**
		 * Filters the notices shown inside a Flareo AI screen.
		 *
		 * @param array  $out    Notices: id, tone (info|success|warning|danger), text (`code` in backticks),
		 *                       dismissible, optional action {label, url}.
		 * @param string $screen settings|knowledge|conversations.
		 */
		return array_values( array_map( array( self::class, 'safe_links' ), array_filter( (array) Hooks::filter( 'admin_notices', $out, $screen ), 'is_array' ) ) );
	}

	/**
	 * Links in a notice (its action and choices) are http(s) or admin-relative only, whatever a filter added:
	 * the app puts them in href as they come.
	 *
	 * @param array<string, mixed> $notice Notice.
	 * @return array<string, mixed>
	 */
	private static function safe_links( array $notice ): array {
		$clean = static fn( $url ): string => esc_url_raw( (string) $url, array( 'http', 'https' ) );
		if ( isset( $notice['action']['url'] ) ) {
			$notice['action']['url'] = $clean( $notice['action']['url'] );
		}
		if ( isset( $notice['choices'] ) && is_array( $notice['choices'] ) ) {
			foreach ( $notice['choices'] as $i => $choice ) {
				if ( is_array( $choice ) && isset( $choice['url'] ) ) {
					$notice['choices'][ $i ]['url'] = $clean( $choice['url'] );
				}
			}
		}
		return $notice;
	}

	/**
	 * Every notice whose condition holds now, with its fingerprint.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function collect(): array {
		$out   = array();
		$build = Build_Check::check();
		if ( 'stale' === $build['problem'] ) {
			$out[] = self::notice(
				'build-stale',
				'danger',
				'' === $build['built']
					/* translators: %s: the plugin's version. */
					? sprintf( __( 'The plugin\'s built files are out of date (they have no version stamp; the plugin is %s), so Flareo AI\'s screens and chat box may not work. If you installed Flareo AI from git, run `npm run build` in the plugin folder; otherwise reinstall the plugin from its release zip.', 'flareo' ), P21_FLAREO_VERSION )
					/* translators: 1: the version (and commit) the files were built from, 2: the plugin's version. */
					: sprintf( __( 'The plugin\'s built files are out of date (built from %1$s; the plugin is %2$s), so Flareo AI\'s screens and chat box may not work. If you installed Flareo AI from git, run `npm run build` in the plugin folder; otherwise reinstall the plugin from its release zip.', 'flareo' ), $build['built'], P21_FLAREO_VERSION ),
				$build['built']
			);
		}

		if ( ! Features::loaded( 'chatbot' ) ) {
			return $out; // The rest are the chatbot's: mail, hand-offs, Turnstile.
		}

		// D30: the upgrade moved the OpenAI-compatible service to its own provider, which has no embeddings API,
		// so the search index lost its provider. Until one is chosen (or "none"), say so.
		if ( '1' === get_option( \P21\Flareo\Settings::D30_EMBED_NOTICE ) && '' === \P21\Flareo\AI\Providers::embed_provider() && 'none' !== (string) \P21\Flareo\Settings::get( 'embed_provider' ) ) {
			$out[] = self::notice(
				'search-provider',
				'warning',
				__( 'Choose a provider for the search index. The one it used before has no embeddings API, so search uses keywords only until you do.', 'flareo' ),
				'1',
				array(
					'label' => __( 'Choose a provider', 'flareo' ),
					'url'   => Admin_Page::url( Admin_Page::CHATBOT ),
				)
			);
		}

		$status = Transport::status();
		if ( (int) $status['consecutive_failures'] >= Transport::NOTICE_AFTER ) {
			$out[] = self::notice(
				'mail-failing',
				'danger',
				/* translators: %d: failures in a row. */
				sprintf( __( 'The last %d emails failed to send.', 'flareo' ), (int) $status['consecutive_failures'] ),
				(string) $status['last_error_at'],
				array(
					'label' => __( 'Check the mail settings', 'flareo' ),
					'url'   => Admin_Page::url( Admin_Page::CHATBOT ) . '#human',
				)
			);
		}

		$failed = ( new Repository() )->count_email_failed();
		if ( $failed > 0 ) {
			$out[] = self::notice(
				'handoffs-failed',
				'warning',
				/* translators: %d: conversations. */
				sprintf( _n( '%d handoff email was not sent.', '%d handoff emails were not sent.', $failed, 'flareo' ), $failed ),
				(string) $failed,
				array(
					'label' => __( 'Open Conversations to retry', 'flareo' ),
					'url'   => Admin_Page::url( Admin_Page::CHATBOT, 'conversations' ),
				)
			);
		}

		$outages = Settings::turnstile_on() ? Turnstile::unreachable_count() : 0;
		if ( $outages >= Turnstile::NOTICE_AFTER ) {
			$out[] = self::notice(
				'turnstile-outage',
				'warning',
				sprintf(
					/* translators: %d: events this hour. */
					_n(
						'Cloudflare Turnstile could not be reached %d time this hour. Messages to your team were still accepted, with a limit of 1 per hour per visitor.',
						'Cloudflare Turnstile could not be reached %d times this hour. Messages to your team were still accepted, with a limit of 1 per hour per visitor.',
						$outages,
						'flareo'
					),
					$outages
				),
				gmdate( 'YmdH' ),
				array(
					'label' => __( 'Spam protection settings', 'flareo' ),
					'url'   => Admin_Page::url( Admin_Page::CHATBOT ) . '#human',
				)
			);
		}
		return $out;
	}

	/**
	 * W10: the opening tag of a classic notice (outside Flareo AI's screens), dismissible, or '' when
	 * this user dismissed it and its condition has not changed since. A notice whose condition is gone
	 * is not printed at all (its caller checks), so it also clears itself.
	 *
	 * @param string $id   One of IDS.
	 * @param string $type error|warning|info|success.
	 */
	public static function classic_open( string $id, string $type ): string {
		$dismissed = self::dismissed();
		foreach ( self::current() as $notice ) {
			if ( $id === $notice['id'] && isset( $dismissed[ $id ] ) && $dismissed[ $id ] === $notice['fingerprint'] ) {
				return '';
			}
		}
		if ( ! has_action( 'admin_footer', array( self::class, 'dismiss_script' ) ) ) {
			add_action( 'admin_footer', array( self::class, 'dismiss_script' ) );
		}
		return sprintf( '<div class="notice notice-%1$s is-dismissible" data-flareo-notice="%2$s">', esc_attr( $type ), esc_attr( $id ) );
	}

	/**
	 * The dismiss click of a classic notice calls POST /admin/notices/{id}/dismiss (WordPress's own
	 * script adds the button and hides the notice).
	 */
	public static function dismiss_script(): void {
		$script = sprintf(
			'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-flareo-notice] .notice-dismiss");if(!b)return;var n=b.closest("[data-flareo-notice]");window.fetch(%1$s+"admin/notices/"+encodeURIComponent(n.getAttribute("data-flareo-notice"))+"/dismiss",{method:"POST",credentials:"same-origin",headers:{"X-WP-Nonce":%2$s}});});',
			wp_json_encode( esc_url_raw( rest_url( Plugin::REST_NS . '/' ) ) ),
			wp_json_encode( wp_create_nonce( 'wp_rest' ) )
		);
		wp_print_inline_script_tag( $script, array( 'id' => 'flareo-notice-dismiss' ) );
	}

	/**
	 * The notices of this request: collect(), once.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function current(): array {
		if ( null === self::$current ) {
			self::$current = self::collect();
		}
		return self::$current;
	}

	/**
	 * Forget the per-request notices (after a dismissal, and in tests).
	 */
	public static function flush(): void {
		self::$current = null;
	}

	/**
	 * POST /admin/notices/{id}/dismiss.
	 */
	public static function routes(): void {
		register_rest_route(
			Plugin::REST_NS,
			'/admin/notices/(?P<id>[a-z0-9-]{1,40})/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'dismiss' ),
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
				'args'                => array(
					'choice' => array(
						'type' => 'string',
						'enum' => Review_Ask::CHOICES,
					),
				),
			)
		);
	}

	/**
	 * Dismiss a notice for the current user until its condition changes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function dismiss( \WP_REST_Request $request ) {
		$id = (string) $request['id'];
		if ( ! in_array( $id, self::IDS, true ) ) {
			return new \WP_Error( 'rest_not_found', __( 'No such notice.', 'flareo' ), array( 'status' => 404 ) );
		}
		if ( Review_Ask::ID === $id ) {
			// The review ask: review | later | never (the X-less notice always sends one).
			if ( ! Review_Ask::choose( get_current_user_id(), (string) ( $request['choice'] ?? '' ) ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'Choose review, later or never.', 'flareo' ), array( 'status' => 400 ) );
			}
			return new \WP_REST_Response( array( 'dismissed' => true ), 200 );
		}
		if ( Mcp_Intro::ID === $id ) {
			Mcp_Intro::dismiss( get_current_user_id() );
			return new \WP_REST_Response( array( 'dismissed' => true ), 200 );
		}
		if ( Mcp_Intro::ID . '-off' === $id ) {
			return new \WP_REST_Response( array( 'dismissed' => true ), 200 ); // Shown once anyway.
		}
		foreach ( self::collect() as $notice ) {
			if ( $id === $notice['id'] ) {
				$dismissed        = self::dismissed();
				$dismissed[ $id ] = $notice['fingerprint'];
				update_user_meta( get_current_user_id(), self::DISMISSED_META, $dismissed );
			}
		}
		self::flush();
		return new \WP_REST_Response( array( 'dismissed' => true ), 200 );
	}

	/**
	 * What the current user dismissed: id => fingerprint.
	 *
	 * @return array<string, string>
	 */
	private static function dismissed(): array {
		$stored = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * One notice.
	 *
	 * @param string                                 $id          Id.
	 * @param string                                 $tone        info|success|warning|danger.
	 * @param string                                 $text        Plain text; `code` in backticks.
	 * @param string                                 $fingerprint What the condition is now (a dismissal holds until it changes).
	 * @param array{label: string, url: string}|null $action Optional link, an admin URL.
	 * @return array<string, mixed>
	 */
	private static function notice( string $id, string $tone, string $text, string $fingerprint, ?array $action = null ): array {
		$notice = array(
			'id'          => $id,
			'tone'        => $tone,
			'text'        => $text,
			'dismissible' => true,
			'fingerprint' => $fingerprint,
		);
		if ( $action ) {
			$notice['action'] = array(
				'label' => $action['label'],
				'url'   => esc_url_raw( $action['url'] ),
			);
		}
		return $notice;
	}
}
