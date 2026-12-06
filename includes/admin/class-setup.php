<?php
/**
 * Setup (D9, PLAN-MCP §18, onboarding-spec §2): the wizard's progress, and the one-time trip to it after a
 * new activation. Core: the wizard turns the modules on and off, so it runs whatever their state.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Admin;

use P21\Flareo\AI\Providers;
use P21\Flareo\Features;
use P21\Flareo\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Progress in one option for the site (every administrator sees the same wizard), and a one-time flag set
 * when one person activates the plugin by hand.
 */
final class Setup {

	/** The wizard's progress: step, skipped steps, done. */
	public const OPTION = 'p21_flareo_setup';

	/** One-time: the user who just activated Flareo AI by hand, to send once to Setup. */
	public const REDIRECT_OPTION = 'p21_flareo_setup_redirect';

	/** The wizard's steps, in order. */
	public const STEPS = array( 'features', 'mcp', 'provider', 'chatbot', 'done' );

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_action( 'activated_plugin', array( self::class, 'activated' ), 10, 2 );
	}

	/**
	 * After an activation: flag a trip to Setup for this user, only for a single activation by hand in one
	 * site's admin (never a bulk activation, the network, WP-CLI or a site already set up in 1.0).
	 *
	 * @param string $plugin       The plugin activated.
	 * @param bool   $network_wide Network activation.
	 */
	public static function activated( $plugin, $network_wide = false ): void {
		if ( plugin_basename( P21_FLAREO_FILE ) !== $plugin || $network_wide || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_ajax() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Core checked the nonce; read only to tell a bulk activation.
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( in_array( $action, array( 'activate-selected', 'activate-multi' ), true ) || ( isset( $_REQUEST['action2'] ) && 'activate-selected' === $_REQUEST['action2'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || self::done() || self::configured_1_0() ) {
			return;
		}
		update_option( self::REDIRECT_OPTION, get_current_user_id(), false );
	}

	/**
	 * On load-{hook} of the top-level page (MCP Server, the Freemius page: the SDK has handled its fs_action
	 * on admin_menu by then): the flagged user goes to Setup once, after the opt-in is answered (Allow or
	 * Skip). While the opt-in screen is open, nothing happens and the flag stays.
	 */
	public static function maybe_redirect(): void {
		$target = self::redirect_target();
		if ( null !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Where the flagged user goes now, or null. Clears the flag when it is used or no longer applies.
	 */
	public static function redirect_target(): ?string {
		$flagged = (int) get_option( self::REDIRECT_OPTION, 0 );
		if ( 0 === $flagged || is_network_admin() || get_current_user_id() !== $flagged ) {
			return null;
		}
		if ( ! current_user_can( 'manage_options' ) || self::done() || self::configured_1_0() ) {
			delete_option( self::REDIRECT_OPTION );
			return null;
		}
		if ( self::optin_open() ) {
			return null; // The opt-in is on screen; its Allow and Skip come back here.
		}
		delete_option( self::REDIRECT_OPTION );
		return Admin_Page::url( Admin_Page::SETUP );
	}

	/**
	 * Whether the Freemius opt-in still waits for an answer (Allow, Skip, or a pending email confirmation).
	 */
	private static function optin_open(): bool {
		return function_exists( 'p21_flareo_fs' ) && p21_flareo_fs()->is_activation_mode();
	}

	/**
	 * A 1.0.x site that was already set up: an AI provider with its key or connection. It gets no trip to
	 * Setup (it can still open it).
	 */
	public static function configured_1_0(): bool {
		foreach ( array_merge( Providers::ids(), array( Providers::LEGACY ) ) as $id ) {
			if ( Providers::configured( $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The stored progress.
	 *
	 * @return array{step: string, skipped: list<string>, done: bool}
	 */
	public static function progress(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$step   = (string) ( $stored['step'] ?? '' );
		return array(
			'step'    => in_array( $step, self::STEPS, true ) ? $step : self::STEPS[0],
			'skipped' => array_values( array_intersect( self::STEPS, (array) ( $stored['skipped'] ?? array() ) ) ),
			'done'    => ! empty( $stored['done'] ),
		);
	}

	/**
	 * Whether the wizard was finished.
	 */
	public static function done(): bool {
		return self::progress()['done'];
	}

	/**
	 * Save progress and/or done. "Exit setup" saves the progress only, so Setup offers Continue.
	 *
	 * @param array<string, mixed> $input progress {step, skipped}, done.
	 * @return true|\WP_Error
	 */
	public static function update( array $input ) {
		$now = self::progress();
		if ( array_key_exists( 'progress', $input ) ) {
			$progress = $input['progress'];
			if ( ! is_array( $progress ) ) {
				return self::error( 'progress', __( 'Send progress as {step, skipped}.', 'flareo' ) );
			}
			if ( array_key_exists( 'step', $progress ) ) {
				if ( ! in_array( $progress['step'], self::STEPS, true ) ) {
					return self::error( 'progress.step', __( 'Unknown setup step.', 'flareo' ) );
				}
				$now['step'] = (string) $progress['step'];
			}
			if ( array_key_exists( 'skipped', $progress ) ) {
				if ( ! is_array( $progress['skipped'] ) || array_filter( $progress['skipped'], static fn( $s ): bool => ! is_string( $s ) ) || array_diff( $progress['skipped'], self::STEPS ) ) {
					return self::error( 'progress.skipped', __( 'Unknown setup step.', 'flareo' ) );
				}
				$now['skipped'] = array_values( array_intersect( self::STEPS, $progress['skipped'] ) );
			}
		}
		if ( array_key_exists( 'done', $input ) ) {
			if ( ! is_bool( $input['done'] ) ) {
				return self::error( 'done', __( 'done is true or false.', 'flareo' ) );
			}
			$now['done'] = $input['done'];
		}
		update_option( self::OPTION, $now, false );
		if ( $now['done'] ) {
			delete_option( self::REDIRECT_OPTION );
		}
		return true;
	}

	/**
	 * What the wizard needs on its first paint (GET /admin/setup).
	 *
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$progress = self::progress();
		$user     = wp_get_current_user();
		$types    = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name || ! Settings::source_allowed( $type->name ) ) {
				continue;
			}
			$types[] = array(
				'name'  => $type->name,
				'label' => (string) $type->labels->name,
			);
		}
		return array(
			'modules'        => array(
				'mcp'     => Features::enabled( 'mcp' ),
				'chatbot' => Features::enabled( 'chatbot' ),
			),
			'progress'       => array(
				'step'    => $progress['step'],
				'skipped' => $progress['skipped'],
			),
			'done'           => $progress['done'],
			'configured_1_0' => self::configured_1_0(),
			'user'           => array(
				'login'        => (string) $user->user_login,
				'display_name' => (string) $user->display_name,
				'email'        => (string) $user->user_email,
			),
			'post_types'     => $types,
			'home_url'       => home_url( '/' ),
		);
	}

	/**
	 * A 400 naming the field.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function error( string $field, string $message ): \WP_Error {
		return new \WP_Error( 'invalid_setting', $message, array( 'status' => 400, 'field' => $field ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
	}
}
