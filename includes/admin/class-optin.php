<?php
/**
 * The Freemius opt-in screen's text (Stage 0, PLAN §9): what is shared, what never is, and that AnalogWP may email opted-in admins.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces the SDK's default opt-in copy ("…educational content, and occasional offers…"). The list
 * matches what Freemius SDK 2.13 sends after an opt-in with this plugin's settings: the profile, site and
 * events permissions, plus the plugins-and-themes list only when the admin leaves that switch on.
 * Marketing email is stated in the text; the SDK's newsletter permission stays hidden (in SDK 2.13.5 the free
 * opt-in form never posts that switch, so showing it would promise a choice that isn't sent). Skip stays.
 */
final class Optin {

	/**
	 * Hook the texts into the plugin's Freemius instance.
	 *
	 * @param \Freemius $fs The SDK instance.
	 */
	public static function hooks( $fs ): void {
		$fs->add_filter( 'connect-header', array( self::class, 'header' ) );
		$fs->add_filter( 'connect-header_on-update', array( self::class, 'header' ) );
		$fs->add_filter( 'connect_message', array( self::class, 'message' ) );
		$fs->add_filter( 'connect_message_on_update', array( self::class, 'message_on_update' ) );
		$fs->add_filter( 'permission_user_tooltip', array( self::class, 'profile_tooltip' ) );
		$fs->add_filter( 'show_admin_notice', array( self::class, 'only_on_flareo_screens' ) );
		self::$fs           = $fs;
		self::$activate_new = $fs->get_unique_affix() . '_activate_new';
		// Right before the SDK, which installs from the request on admin_menu at its lowest priority
		// (class-freemius.php _prepare_admin_menu). Core fires admin_menu before admin_init, so admin_init
		// would be too late; here the guard sees the same SDK state the SDK acts on.
		$before_sdk = ( defined( 'WP_FS__LOWEST_PRIORITY' ) ? (int) WP_FS__LOWEST_PRIORITY : 999999999 ) - 1;
		add_action( 'admin_menu', array( self::class, 'guard' ), $before_sdk );
		add_action( 'network_admin_menu', array( self::class, 'guard' ), $before_sdk );
		// WAD re-audit 2, note 1: a Freemius API failure during the install ends in an SDK fatal error.
		$fs->add_action( 'after_plans_sync', array( self::class, 'plans_synced' ) );
		// A state is good only while the opt-in is open: none survives a finished opt-in or a skip.
		$fs->add_action( 'after_account_connection', array( self::class, 'clear_states' ) );
		$fs->add_filter(
			'after_skip_url',
			static function ( $url ) {
				self::clear_states();
				return $url;
			}
		);
		$fs->add_action( 'connect/after_actions', array( self::class, 'print_state' ) );
		// D14 moved the opt-in to its own address (override_exact), and the SDK installs only on that address.
		// Its return link (and the page after a successful opt-in) must carry it too, or a real opt-in
		// comes back to Settings and the SDK does nothing (WAD, re-audit 2).
		$fs->add_filter( 'after_connect_url', static fn( $url ): string => add_query_arg( 'flareo-optin', '1', (string) $url ) );
		// The notice after a refused link: inside the opt-in screen (the SDK hides admin notices there), and
		// in a Flareo screen's own notices when the site is already opted in.
		$fs->add_action( 'connect/before_message', array( self::class, 'refused_notice' ) );
		add_filter( 'p21_flareo_admin_notices', array( self::class, 'refused_screen_notice' ) );
	}

	/** User meta: the live opt-in states (hash and expiry), at most a few. */
	public const STATE_META = 'p21_flareo_optin_state';

	/** How long a state is good for: 15 minutes (ARCH, round 6). */
	public const STATE_TTL = 900;

	/**
	 * How long a state stays good once Freemius asked the admin to confirm their email: 7 days (ARCH).
	 */
	public const PENDING_TTL = 7 * DAY_IN_SECONDS;

	/** The query parameter that carries the state through Freemius and back. */
	public const STATE_PARAM = 'flareo_state';

	/**
	 * The SDK's activate-new action for this plugin.
	 *
	 * @var string
	 */
	private static string $activate_new = '';

	/**
	 * The plugin's Freemius instance.
	 *
	 * @var \Freemius|null
	 */
	private static $fs = null;

	/**
	 * Whether this request is an opt-in return that the guard let through to the SDK's install step.
	 *
	 * @var bool
	 */
	private static bool $installing = false;

	/**
	 * A new single-use state for the current user, good for STATE_TTL seconds. Only its hash is stored.
	 *
	 * @return string The state ('' without a user).
	 */
	public static function mint_state(): string {
		$user = get_current_user_id();
		if ( 0 === $user ) {
			return '';
		}
		$state  = bin2hex( random_bytes( 16 ) );
		$live   = self::live_states( $user );
		$live[] = array(
			'hash' => hash( 'sha256', $state ),
			'exp'  => time() + self::STATE_TTL,
		);
		update_user_meta( $user, self::STATE_META, array_slice( $live, -5 ) );
		return $state;
	}

	/**
	 * Uses up a state: true once, for the user it was made for, within its TTL.
	 *
	 * @param string $state The state from the request.
	 */
	public static function consume_state( string $state ): bool {
		return null !== self::take_state( $state );
	}

	/**
	 * Uses up a state and returns its record (null when there is none for this user).
	 *
	 * @param string $state The state from the request.
	 * @return array{hash: string, exp: int, pending: bool, email: string}|null
	 */
	private static function take_state( string $state ): ?array {
		$user = get_current_user_id();
		if ( 0 === $user || ! preg_match( '/^[0-9a-f]{32}$/', $state ) ) {
			return null;
		}
		$hash  = hash( 'sha256', $state );
		$live  = self::live_states( $user );
		$match = null;
		foreach ( $live as $i => $row ) {
			if ( hash_equals( $row['hash'], $hash ) ) {
				$match = $row;
				unset( $live[ $i ] );
			}
		}
		update_user_meta( $user, self::STATE_META, array_values( $live ) );
		return $match;
	}

	/**
	 * The pending return (Freemius asked the admin to confirm their email): the state stays, now good for
	 * PENDING_TTL from here, for the keyed return the confirmation email brings. It is not used up here, and
	 * a second pending return with it does not extend it again. The first one also records the email
	 * Freemius sent the confirmation to; the keyed return must come from a Freemius user with that email
	 * (1.0.1, L4).
	 *
	 * @param string $state The state from the request.
	 * @param string $email The email Freemius asked the admin to confirm.
	 * @return bool Whether this user has that state.
	 */
	private static function hold_state( string $state, string $email ): bool {
		$user = get_current_user_id();
		if ( 0 === $user || ! preg_match( '/^[0-9a-f]{32}$/', $state ) ) {
			return false;
		}
		$hash  = hash( 'sha256', $state );
		$live  = self::live_states( $user );
		$found = false;
		foreach ( $live as $i => $row ) {
			if ( hash_equals( $row['hash'], $hash ) ) {
				$found = true;
				if ( ! $row['pending'] ) {
					$live[ $i ] = array(
						'hash'    => $row['hash'],
						'exp'     => time() + self::PENDING_TTL,
						'pending' => true,
						'email'   => $email,
					);
				}
			}
		}
		update_user_meta( $user, self::STATE_META, array_values( $live ) );
		return $found;
	}

	/**
	 * Puts back a state taken for a keyed return that could not be checked (the Freemius API failed), so
	 * the same email link works once the API answers again.
	 *
	 * @param array{hash: string, exp: int, pending: bool, email: string} $row The state's record.
	 */
	private static function put_back_state( array $row ): void {
		$user = get_current_user_id();
		if ( 0 === $user ) {
			return;
		}
		$live   = self::live_states( $user );
		$live[] = $row;
		update_user_meta( $user, self::STATE_META, array_slice( $live, -5 ) );
	}

	/**
	 * Removes every user's opt-in states: after an opt-in, a skip, on deactivation.
	 */
	public static function clear_states(): void {
		delete_metadata( 'user', 0, self::STATE_META, '', true );
	}

	/**
	 * The user's unexpired states.
	 *
	 * @param int $user User id.
	 * @return list<array{hash: string, exp: int, pending: bool, email: string}>
	 */
	private static function live_states( int $user ): array {
		$out = array();
		foreach ( (array) get_user_meta( $user, self::STATE_META, true ) as $row ) {
			if ( is_array( $row ) && is_string( $row['hash'] ?? null ) && (int) ( $row['exp'] ?? 0 ) > time() ) {
				$out[] = array(
					'hash'    => $row['hash'],
					'exp'     => (int) $row['exp'],
					'pending' => ! empty( $row['pending'] ),
					'email'   => is_string( $row['email'] ?? null ) ? $row['email'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * On the opt-in screen, after the SDK's buttons: mint a state and add it to the return link the
	 * "Allow & Continue" form sends to Freemius, which sends the browser back to it with the keys. The form
	 * posts straight to Freemius, so the state is minted when the screen is shown; the TTL runs from then.
	 */
	public static function print_state(): void {
		$state = self::mint_state();
		if ( '' === $state ) {
			return;
		}
		wp_print_inline_script_tag(
			sprintf(
				'(function(){document.querySelectorAll(\'form input[name="return_url"]\').forEach(function(i){try{var u=new URL(i.value);u.searchParams.set(%1$s,%2$s);i.value=u.toString();}catch(e){}});})();',
				wp_json_encode( self::STATE_PARAM ),
				wp_json_encode( $state )
			)
		);
	}

	/**
	 * On admin_menu, just before the SDK: the F1 guard. A refused request goes back to the opt-in screen
	 * with a notice, so the SDK never sees it and the keys leave the address bar.
	 */
	public static function guard(): void {
		self::$installing = false;
		if ( '' === self::$activate_new || self::allows( self::$activate_new ) ) {
			return;
		}
		self::back_to_optin( 'flareo-optin-refused' );
	}

	/**
	 * Back to the opt-in screen with a notice flag, and stop.
	 *
	 * @param string $flag The notice's query flag.
	 */
	private static function back_to_optin( string $flag ): void {
		wp_safe_redirect( admin_url( 'admin.php?page=flareo&flareo-optin=1&' . $flag . '=1' ) );
		exit;
	}

	/**
	 * Whether the SDK's install step will act on this request (class-freemius.php, SDK 2.13.5): never once
	 * the site is registered; in activation mode, with the opt-in on its own address (override_exact,
	 * D14), only on that address; otherwise on any admin screen. When unsure, it says yes, so the guard
	 * checks the request.
	 */
	private static function sdk_acts(): bool {
		$fs = self::$fs;
		if ( ! is_object( $fs ) ) {
			return true;
		}
		if ( $fs->is_registered() ) {
			return false; // _install_with_new_user() returns at once.
		}
		if ( ! $fs->is_activation_mode() || ! $fs->has_settings_menu() ) {
			return true; // add_menu_action(), or the opt-in page without a menu: any screen.
		}
		return self::on_address( (string) $fs->get_activation_url() );
	}

	/**
	 * The SDK's own address match (Freemius::is_matching_url(), private): same path, and every query
	 * argument of the opt-in address present with the same value, compared as loosely as the SDK does.
	 *
	 * @param string $address The opt-in address.
	 */
	private static function on_address( string $address ): bool {
		$url     = strtolower( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared only, as the SDK compares it.
		$address = strtolower( $address );
		if ( wp_parse_url( $address, PHP_URL_PATH ) !== wp_parse_url( $url, PHP_URL_PATH ) ) {
			return false;
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $have );
		parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $need );
		foreach ( $need as $key => $value ) {
			// Loose on purpose: the SDK uses !=, so "01" matches "1" for it, and must for the guard too.
			if ( ! isset( $have[ $key ] ) || $value != $have[ $key ] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
				return false;
			}
		}
		return true;
	}

	/**
	 * WAD re-audit 2, note 1. During an install the guard let through, if the Freemius API failed (an
	 * outage, a timeout), the SDK goes on to store the account with no plans and stops with a fatal error
	 * (`_store_plans()` counts `false`, SDK 2.13.5). The SDK fires this hook just before; with no plans,
	 * stop there and go back to the opt-in screen with a notice. Nothing is stored. No vendor change.
	 *
	 * @param mixed $plans What the SDK fetched.
	 */
	public static function plans_synced( $plans ): void {
		if ( ! self::$installing ) {
			return;
		}
		// WordPress's do_action() hands a one-object array over as the object itself.
		$plans = $plans instanceof \FS_Plugin_Plan ? array( $plans ) : $plans;
		// A list of plans is an answer, an empty one too: the free product may have none (1.0.1, L2). The
		// SDK's own check (is_array_instanceof) accepts it too. A failure is the API's error object.
		$ok = is_array( $plans );
		foreach ( $ok ? $plans : array() as $plan ) {
			$ok = $ok && $plan instanceof \FS_Plugin_Plan;
		}
		if ( ! $ok ) {
			self::$installing = false;
			// The SDK's API cache now holds the new user's and install's answers, secret keys included; they
			// are of no use after a failed opt-in (WAD re-audit 3, N-b).
			self::forget_api_answers( self::asked_id( 'user_id' ), self::asked_id( 'install_id' ) );
			self::back_to_optin( 'flareo-optin-failed' );
		}
	}

	/**
	 * A numeric id from the request (0 when there is none).
	 *
	 * @param string $key The query argument.
	 */
	private static function asked_id( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read for the guard's own check and cleanup.
		return isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? absint( wp_unslash( $_REQUEST[ $key ] ) ) : 0;
	}

	/**
	 * Removes from the SDK's API cache the answers about Flareo's product and this opt-in's user and install,
	 * and leaves every other Freemius product's answers on the site alone (1.0.1, N-c: FS_Api::clear_cache()
	 * empties them all). Cache keys are the SDK's "get:/v1/…" paths (FS_Api::get_cache_key, SDK 2.13.5).
	 *
	 * @param int $user_id    The Freemius user id from the request (0: none).
	 * @param int $install_id The Freemius install id from the request (0: none).
	 */
	private static function forget_api_answers( int $user_id, int $install_id ): void {
		$fs = self::$fs;
		if ( ! is_object( $fs ) || ! class_exists( '\FS_Option_Manager' ) || ! defined( 'WP_FS__API_CACHE_OPTION_NAME' ) ) {
			return;
		}
		$parts = array( 'plugins/' . (int) $fs->get_id() );
		if ( $user_id > 0 ) {
			$parts[] = 'users/' . $user_id;
		}
		if ( $install_id > 0 ) {
			$parts[] = 'installs/' . $install_id;
		}
		// "/users/1" must not match "/users/12": the id ends at a "/", ".", "?", "#" or the key's end.
		$pattern = '~/(?:' . implode( '|', $parts ) . ')(?:[/.?#]|$)~';
		// The same shared instance FS_Cache_Manager reads and writes (network-wide on multisite, as there).
		$cache   = \FS_Option_Manager::get_manager( WP_FS__API_CACHE_OPTION_NAME, true, true, false );
		$changed = false;
		foreach ( $cache->get_options_keys() as $key ) {
			if ( preg_match( $pattern, (string) $key ) ) {
				$cache->unset_option( (string) $key );
				$changed = true;
			}
		}
		if ( $changed ) {
			$cache->store();
		}
	}

	/**
	 * L4 (1.0.1): whether the keys in the email's return belong to the Freemius user whose email the pending
	 * return recorded. Asks Freemius with those keys, after dropping any cached answer for that user (the SDK
	 * would otherwise fall back to it when the keys are wrong).
	 *
	 * @param array{hash: string, exp: int, pending: bool, email: string} $row The pending state's record.
	 * @return bool|null True: the same email. False: another user, bad keys, or no email recorded (a state
	 *                   held before 1.0.1). Null: Freemius could not be asked.
	 */
	private static function same_email( array $row ): ?bool {
		$fs = self::$fs;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The guard's check.
		$key = static fn( string $name ): string => isset( $_REQUEST[ $name ] ) && is_string( $_REQUEST[ $name ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $name ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$id     = self::asked_id( 'user_id' );
		$public = $key( 'user_public_key' );
		$secret = $key( 'user_secret_key' );
		if ( '' === $row['email'] || 0 === $id || '' === $public || '' === $secret || ! is_object( $fs ) || ! class_exists( '\FS_Api' ) ) {
			return false;
		}
		self::forget_api_answers( $id, 0 );
		$user = \FS_Api::instance( $fs->get_id(), 'user', $id, $public, ! $fs->is_live(), $secret, $fs->get_sdk_version() )->get( '/', true );
		if ( ! is_object( $user ) || isset( $user->error ) ) {
			self::forget_api_answers( $id, 0 );
			$http = is_object( $user ) && isset( $user->error->http ) ? (int) $user->error->http : 0;
			return $http >= 400 && $http < 500 ? false : null; // Keys refused: not this user. Else: the API failed.
		}
		$same = (int) ( $user->id ?? 0 ) === $id && is_string( $user->email ?? null ) && 0 === strcasecmp( trim( $user->email ), $row['email'] );
		if ( ! $same ) {
			self::forget_api_answers( $id, 0 ); // Another user's answer, secret key included.
		}
		return $same;
	}

	/**
	 * Audit F1: the SDK's "install with new user" step reads user and install keys from the request and has
	 * its nonce check commented out upstream (SDK 2.13.5, `_install_with_new_user`), so a link alone could
	 * opt the site in to someone else's Freemius account. That request is allowed only with the state this
	 * user's opt-in screen put in the return link (single use, 15 minutes) and the SDK's own nonce. When
	 * Freemius first asks the admin to confirm their email, that pending return keeps the state for 7 days
	 * (with the nonce checked then), and the keyed return from the email uses it up while the site still
	 * waits for that confirmation.
	 *
	 * @param string $action The SDK's activate-new action (`flareo_activate_new`).
	 * @return bool False when the request must not reach the SDK.
	 */
	public static function allows( string $action ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- This is the check.
		$asked = static fn( string $key ): string => isset( $_REQUEST[ $key ] ) && is_string( $_REQUEST[ $key ] ) ? strtolower( sanitize_key( wp_unslash( $_REQUEST[ $key ] ) ) ) : '';
		// No is_admin() shortcut (WAD re-audit 3, L3): the SDK installs on admin_menu wherever that fires,
		// and the guard runs only there.
		if ( $action !== $asked( 'action' ) && $action !== $asked( 'fs_action' ) ) {
			return true;
		}
		if ( ! self::sdk_acts() ) {
			return true; // The SDK ignores this request, so its state is not used up (ARCH, re-audit 2).
		}
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		$state = $asked( self::STATE_PARAM );
		// The SDK's two kinds of return (_install_with_new_user): with the user's keys it installs; with
		// pending_activation and no keys it only records that Freemius emailed the admin a confirmation link.
		$keyed   = isset( $_REQUEST['user_secret_key'] );
		$pending = ! $keyed && isset( $_REQUEST['pending_activation'] );
		$email   = isset( $_REQUEST['user_email'] ) && is_string( $_REQUEST['user_email'] ) ? sanitize_email( wp_unslash( $_REQUEST['user_email'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$nonce_ok = '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
		if ( $pending ) {
			// The confirmation email brings the same link back later, with the keys: keep its state for that,
			// with the email Freemius sent it to.
			return $nonce_ok && self::hold_state( $state, $email );
		}
		$row = self::take_state( $state ); // Used up either way.
		if ( null === $row ) {
			return false;
		}
		if ( $row['pending'] ) {
			// The return from the confirmation email, up to 7 days later. The SDK's nonce was checked on the
			// pending return; by now it may have expired (12–24 h), so the state decides, only while this
			// site's opt-in is still waiting for that confirmation, and only for the Freemius user with the
			// email the confirmation went to (1.0.1, L4).
			$fs = self::$fs;
			if ( ! is_object( $fs ) || ! $fs->is_pending_activation() || $fs->is_registered() || $fs->is_anonymous() ) {
				return false;
			}
			$same = self::same_email( $row );
			if ( null === $same ) {
				self::put_back_state( $row ); // Not refused, just not checked: the email link works again later.
				self::back_to_optin( 'flareo-optin-failed' );
			}
			self::$installing = true === $same;
			return self::$installing;
		}
		self::$installing = $nonce_ok;
		return self::$installing;
	}

	/** The notice's text after a refused link. */
	public static function refused_text(): string {
		return __( 'That opt-in link was not valid or had expired, so nothing was shared. You can choose again.', 'flareo' );
	}

	/** The notice's text after the Freemius API failed during the opt-in. */
	public static function failed_text(): string {
		return __( 'The opt-in did not finish because Freemius could not be reached. Try again in a few minutes.', 'flareo' );
	}

	/**
	 * The notice this request came back with, if any: its id and text.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function returned_with(): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Shows a message only.
		if ( ! empty( $_GET['flareo-optin-refused'] ) ) {
			return array( 'optin-refused', self::refused_text() );
		}
		if ( ! empty( $_GET['flareo-optin-failed'] ) ) {
			return array( 'optin-failed', self::failed_text() );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return null;
	}

	/**
	 * After a refused link or a failed opt-in, inside the opt-in screen.
	 */
	public static function refused_notice(): void {
		$notice = self::returned_with();
		if ( null !== $notice ) {
			printf( '<div class="fs-error">%s</div>', esc_html( $notice[1] ) );
		}
	}

	/**
	 * The same, in a Flareo screen's notices (the site is already opted in or skipped).
	 *
	 * @param mixed $notices The screen's notices.
	 * @return array<int, mixed>
	 */
	public static function refused_screen_notice( $notices ): array {
		$notices = (array) $notices;
		$notice  = self::returned_with();
		if ( null !== $notice ) {
			$notices[] = array(
				'id'          => $notice[0],
				'tone'        => 'warning',
				'text'        => $notice[1],
				'dismissible' => true,
			);
		}
		return $notices;
	}

	/**
	 * Flareo's Freemius notices show only on Flareo's own screens (PLAN §9a row 11). Until the admin opts
	 * in or skips, the SDK puts "You are just one step away" (not dismissible) or, after an update from
	 * 0.5.0, "We made a few tweaks" on every admin screen. The opt-in stays reachable: the activation
	 * redirect, the Plugins row's "Opt In" link, and these notices on Flareo's screens.
	 *
	 * @param bool|mixed $show Whether the SDK would show the notice.
	 */
	public static function only_on_flareo_screens( $show ): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which screen this is; nothing is changed.
		return true === $show && ( 'flareo' === $page || str_starts_with( $page, 'flareo-' ) );
	}

	/**
	 * The heading, as HTML (the SDK prints it as is).
	 */
	public static function header(): string {
		return '<h2 style="text-align: center">' . esc_html__( 'Share basic usage data with AnalogWP?', 'flareo' ) . '</h2>';
	}

	/**
	 * The plain text of the message (tests and the report read this).
	 */
	public static function text(): string {
		return __( 'You can share basic usage data with AnalogWP through Freemius, the service we use for it. It helps us find and fix compatibility problems.', 'flareo' )
			. ' ' . __( 'If you allow it, Freemius receives: your WordPress user\'s first and last name and email address; this site\'s address and title, its language, and its WordPress and PHP versions; the Flareo AI and Freemius SDK versions; and whether Flareo AI is active, deactivated or uninstalled (with your reason, if you give one). The list of installed plugins and themes (names, slugs, versions, active or not) is shared only if you leave that switch on below.', 'flareo' )
			. ' ' . __( 'Your site content, your AI provider keys and your visitors\' chats are never shared. If you opt in, AnalogWP may also email you about Flareo AI updates, tips and offers.', 'flareo' )
			. ' ' . __( 'Skip shares nothing, and Flareo AI works the same either way. You can opt out at any time from the Plugins screen.', 'flareo' );
	}

	/**
	 * The message, as HTML.
	 */
	public static function message(): string {
		return esc_html( self::text() );
	}

	/**
	 * The message for sites that update from Flareo 0.5.0 (the confetti plugin), as HTML.
	 */
	public static function message_on_update(): string {
		return esc_html( __( 'Flareo is now Flareo AI, a chat box for your site.', 'flareo' ) . ' ' . self::text() );
	}

	/**
	 * The profile permission's tooltip, in our words (it names the emails plainly).
	 */
	public static function profile_tooltip(): string {
		return __( 'So AnalogWP can reply if you contact us, and email you about Flareo AI updates, tips and offers.', 'flareo' );
	}
}
