<?php
/**
 * The 1.0.x upgrade notice (D9/D11, ARCH 2026-12-06): "New in Flareo AI 1.1: MCP Server".
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Admin;

use P21\Flareo\Features;
use P21\Flareo\Mcp\Mcp_Adapter;

defined( 'ABSPATH' ) || exit;

/**
 * A site upgraded from 1.0.x (the 1.0 → 1.1 settings migration found saved 1.0 settings) gets a flag once.
 * While it is set and MCP Server is on, each user who can manage_options sees one notice on Flareo AI's
 * screens only (Notices::for_screen(), never admin_notices), until they dismiss it, connect, or turn MCP off.
 * New installs never get the flag. Copy: SMM 18 §4.
 *
 * Its links are same-tab: "Connect your AI app" and "Turn off MCP" go through admin-post.php (nonce,
 * manage_options), which records the dismissal (and turns MCP off) and returns to a Flareo AI screen.
 * "Install MCP Adapter" opens the MCP Server tab, where the adapter card installs it (the existing path).
 */
final class Mcp_Intro {

	/** The notice id (Notices::IDS, the dismiss route). */
	public const ID = 'mcp-intro';

	/** Site option: set once by the 1.0 → 1.1 migration. */
	public const OPTION = 'p21_flareo_mcp_intro';

	/** User meta: this user has dismissed it (any way). */
	public const META = 'p21_flareo_mcp_intro_dismissed';

	/** User meta: show "MCP is off" once on the next screen. */
	public const OFF_META = 'p21_flareo_mcp_intro_off';

	/** The admin-post action. */
	public const ACTION = 'p21_flareo_mcp_intro';

	/** The admin-post choices. */
	public const CHOICES = array( 'connect', 'off' );

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'admin_post' ) );
	}

	/**
	 * Called by the 1.0 → 1.1 settings migration (Settings rev 2) when 1.0 settings were saved: the site is
	 * an upgrader. Once: a later run of the migration never happens (the rev is stored).
	 */
	public static function flag(): void {
		add_option( self::OPTION, '1', '', false );
	}

	/**
	 * The notices this class adds for the current user (the notice, or the one-time "MCP is off").
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function notices(): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}
		$user = get_current_user_id();
		if ( get_user_meta( $user, self::OFF_META, true ) ) {
			delete_user_meta( $user, self::OFF_META );
			return array(
				array(
					'id'          => self::ID . '-off',
					'tone'        => 'success',
					'text'        => __( 'MCP is off. Turn it on again in Flareo AI → Settings.', 'flareo' ),
					'dismissible' => true,
				),
			);
		}
		if ( ! self::applies( $user ) ) {
			return array();
		}
		$ready = class_exists( Mcp_Adapter::class ) && Mcp_Adapter::ready();
		return array(
			array(
				'id'          => self::ID,
				'tone'        => 'info',
				'title'       => __( 'New in Flareo AI 1.1: MCP Server', 'flareo' ),
				// D33: one more line when the upgrade moved saved 1.0 default colours to the new ones.
				'details'     => '1' === (string) get_option( \P21\Flareo\Settings::D33_COLOURS, '' ) ? array( __( 'Chatbot colours updated to the new defaults.', 'flareo' ) ) : array(),
				'text'        => __( 'Let Claude, ChatGPT, Grok Build and other AI apps work on this site, with undo, once you approve them; your chatbot works as before.', 'flareo' ),
				'dismissible' => true,
				'choices'     => array(
					$ready
						? array(
							'id'    => 'connect',
							'label' => __( 'Connect your AI app', 'flareo' ),
							'url'   => self::post_url( 'connect' ),
							'same'  => true,
						)
						: array(
							'id'    => 'install',
							'label' => __( 'Install MCP Adapter', 'flareo' ),
							'url'   => Admin_Page::url( Admin_Page::SLUG, 'mcp' ),
							'same'  => true,
						),
					array(
						'id'    => 'off',
						'label' => __( 'Turn off MCP', 'flareo' ),
						'url'   => self::post_url( 'off' ),
						'same'  => true,
					),
				),
			),
		);
	}

	/**
	 * Whether a user would see the notice now: the site flag, MCP Server on, not dismissed.
	 *
	 * @param int $user_id User.
	 */
	public static function applies( int $user_id ): bool {
		return '1' === (string) get_option( self::OPTION, '' ) && Features::loaded( 'mcp' ) && Features::enabled( 'mcp' ) && ! get_user_meta( $user_id, self::META, true );
	}

	/**
	 * Hide it for a user (the X, Connect, Turn off).
	 *
	 * @param int $user_id User.
	 */
	public static function dismiss( int $user_id ): void {
		update_user_meta( $user_id, self::META, '1' );
	}

	/**
	 * The admin-post link of a choice, with its nonce.
	 *
	 * @param string $choice One of CHOICES.
	 */
	private static function post_url( string $choice ): string {
		// Not wp_nonce_url(): it HTML-escapes the & for printing, and this goes to the app as data.
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'choice'   => $choice,
				'_wpnonce' => wp_create_nonce( self::ACTION . '_' . $choice ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * GET admin-post.php?action=p21_flareo_mcp_intro&choice=connect|off: nonce and manage_options; dismisses for
	 * this user; "off" also turns MCP Server off. Then Connections → MCP Server (connect) or back to the
	 * Flareo AI screen the user came from (off).
	 */
	public static function admin_post(): void {
		$choice = isset( $_GET['choice'] ) && is_string( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked next, against this choice.
		if ( ! in_array( $choice, self::CHOICES, true ) ) {
			wp_die( esc_html__( 'Unknown choice.', 'flareo' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( self::ACTION . '_' . $choice );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change Flareo AI features.', 'flareo' ), '', array( 'response' => 403 ) );
		}
		$user = get_current_user_id();
		self::dismiss( $user );
		if ( 'connect' === $choice ) {
			wp_safe_redirect( Admin_Page::url( Admin_Page::SLUG, 'mcp' ) );
			exit;
		}
		$result = Features::set( 'mcp', false );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
		}
		update_user_meta( $user, self::OFF_META, '1' );
		wp_safe_redirect( self::back() );
		exit;
	}

	/**
	 * The Flareo AI screen the user came from (its page and tab), else Settings.
	 */
	private static function back(): string {
		$referer = (string) wp_get_referer();
		$query   = array();
		wp_parse_str( (string) wp_parse_url( $referer, PHP_URL_QUERY ), $query );
		$page = isset( $query['page'] ) && is_string( $query['page'] ) ? sanitize_key( $query['page'] ) : '';
		if ( ! in_array( $page, Admin_Page::slugs(), true ) ) {
			return Admin_Page::url( Admin_Page::SETTINGS );
		}
		$tab = isset( $query['tab'] ) && is_string( $query['tab'] ) ? sanitize_key( $query['tab'] ) : '';
		return Admin_Page::url( $page, $tab );
	}
}
