<?php
/**
 * The approve screen (design §2): a standalone page at /flareo-oauth/authorize, outside the wp-admin frame,
 * because the user arrives from their AI app. Who's asking, as whom, what it may do; Approve or Cancel.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Validates the authorization request, then shows the screen (GET) or answers it (POST, nonce bound to this
 * exact request). Every error in the request is shown here, never sent to the app's address: only the user's
 * own answer on this screen (Approve or Cancel) goes back to the app (RFC 9700 §4.11.2).
 */
final class Consent {

	private const FIELDS = array( 'client_id', 'redirect_uri', 'response_type', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'scope' );

	/**
	 * Handle a request to the approve screen, then stop.
	 */
	public static function handle(): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Frame-Options: DENY' );
			header( "Content-Security-Policy: frame-ancestors 'none'" );
			header( 'Referrer-Policy: no-referrer' );
		}
		$post = 'post' === sanitize_key( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ); // sanitize_key lowercases.
		$q    = self::query( $post );
		$req  = self::validate( $q );
		if ( is_string( $req ) ) {
			self::page( 'invalid', array( 'message' => $req ), 400 );
		}
		if ( isset( $req['error'] ) ) {
			// Shown here, not sent back: anyone can register a client with any https address, so redirecting
			// before the user has seen this screen would make /authorize an open redirect (RFC 9700 §4.11.2).
			self::page( 'invalid', array( 'message' => __( 'This connection request isn\'t valid. It may have expired or been changed. Start again from your AI app. Nothing was connected.', 'flareo' ) ), 400 );
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( add_query_arg( array_map( 'rawurlencode', $q ), OAuth::authorize_url() ) ) );
			exit;
		}
		if ( ! current_user_can( Caps::CONNECT ) ) {
			self::page( 'no_capability', array(), 403 );
		}
		$bind = 'p21_flareo_mcp_consent|' . hash( 'sha256', (string) wp_json_encode( $q ) );
		if ( $post ) {
			if ( ! wp_verify_nonce( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '', $bind ) ) {
				self::page( 'invalid', array( 'message' => __( 'This connection request isn\'t valid. It may have expired or been changed. Start again from your AI app. Nothing was connected.', 'flareo' ) ), 403 );
			}
			if ( ! isset( $_POST['approve'] ) ) {
				self::back(
					$req['redirect_uri'],
					array(
						'error' => 'access_denied',
						'state' => $req['state'],
					)
				);
			}
			$access = self::ticked( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
			if ( array() === $access ) {
				self::page(
					'ask',
					array(
						'req'    => $req,
						'q'      => $q,
						'bind'   => $bind,
						'error'  => __( 'Tick Read, Edit or both.', 'flareo' ),
						'ticked' => array(),
					),
					400
				);
			}
			$scope = OAuth::scope_of( $access );
			$code  = OAuth::issue_code(
				array(
					'client_id'      => $req['client_id'],
					'client_name'    => $req['client']['name'],
					'verified_host'  => $req['client']['verified_host'],
					'redirect_uri'   => $req['redirect_uri'],
					'code_challenge' => $req['code_challenge'],
					'resource'       => $req['resource'],
					'scope'          => $scope,
					'user_id'        => get_current_user_id(),
				)
			);
			self::back(
				$req['redirect_uri'],
				array(
					'code'  => $code,
					'state' => $req['state'],
				)
			);
		}
		self::page(
			'ask',
			array(
				'req'  => $req,
				'q'    => $q,
				'bind' => $bind,
			)
		);
	}

	/**
	 * What the administrator ticked (D22): read, edit or both. Empty means none: the screen asks again.
	 *
	 * @param array<string, mixed> $form The posted form.
	 * @return list<string>
	 */
	public static function ticked( array $form ): array {
		return array_keys(
			array_filter(
				array(
					'read' => ! empty( $form['read'] ),
					'edit' => ! empty( $form['edit'] ),
				)
			)
		);
	}

	/**
	 * The request's fields, from the query (GET) or the form (POST). Kept as sent: every field is validated.
	 *
	 * @param bool $post From the form.
	 * @return array<string, string>
	 */
	private static function query( bool $post ): array {
		// phpcs:disable WordPress.Security.NonceVerification -- GET shows the screen; POST is checked in handle().
		$source = $post ? $_POST : $_GET;
		$q      = array();
		foreach ( self::FIELDS as $k ) {
			if ( isset( $source[ $k ] ) && is_string( $source[ $k ] ) ) {
				$raw = wp_unslash( $source[ $k ] );
				if ( 'state' === $k ) {
					$q[ $k ] = mb_strcut( $raw, 0, 500, 'UTF-8' ); // Returned exactly as sent (RFC 6749 §4.1.2), never cut inside a character; escaped wherever it is printed.
				} else {
					$q[ $k ] = in_array( $k, array( 'redirect_uri', 'client_id' ), true ) ? trim( $raw ) : sanitize_text_field( $raw );
				}
			}
		}
		// phpcs:enable
		return $q;
	}

	/**
	 * Validate the request.
	 *
	 * @param array<string, string> $q Fields.
	 * @return array<string, mixed>|string The request; an error to send back (error, desc, redirect, state); or a message to show here.
	 */
	public static function validate( array $q ) {
		$invalid   = __( 'This connection request isn\'t valid. It may have expired or been changed. Start again from your AI app. Nothing was connected.', 'flareo' );
		$client_id = $q['client_id'] ?? '';
		$client    = '' !== $client_id ? OAuth::client( $client_id ) : null;
		if ( null === $client ) {
			return $invalid;
		}
		$redirect = $q['redirect_uri'] ?? '';
		if ( '' === $redirect || ! OAuth::redirect_matches( $redirect, $client['redirect_uris'] ) ) {
			return $invalid;
		}
		$err = static fn( string $code, string $desc ): array => array(
			'error'    => $code,
			'desc'     => $desc,
			'redirect' => $redirect,
			'state'    => $q['state'] ?? '',
		);
		if ( 'code' !== ( $q['response_type'] ?? '' ) ) {
			return $err( 'unsupported_response_type', 'Only response_type=code is supported.' );
		}
		$challenge = $q['code_challenge'] ?? '';
		if ( 'S256' !== ( $q['code_challenge_method'] ?? '' ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $challenge ) ) {
			return $err( 'invalid_request', 'PKCE with S256 is required.' );
		}
		if ( untrailingslashit( $q['resource'] ?? OAuth::resource() ) !== untrailingslashit( OAuth::resource() ) ) {
			return $err( 'invalid_target', 'This server only issues tokens for ' . OAuth::resource() );
		}
		// The scopes an app asks for don't limit the choice: the administrator ticks Read and Edit here (D22).
		return array(
			'client_id'      => $client_id,
			'client'         => $client,
			'redirect_uri'   => $redirect,
			'state'          => $q['state'] ?? '',
			'code_challenge' => $challenge,
			'resource'       => OAuth::resource(),
		);
	}

	/**
	 * Back to the app with the result and our issuer (RFC 9207). The address matched the registration.
	 *
	 * @param string               $redirect Registered redirect URI.
	 * @param array<string, mixed> $params   Result.
	 */
	private static function back( string $redirect, array $params ): void {
		$params['iss'] = OAuth::issuer();
		if ( '' === ( $params['state'] ?? '' ) ) {
			unset( $params['state'] );
		}
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The app's registered address, matched exactly.
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $params ), $redirect ) );
		exit;
	}

	/**
	 * Draw the page and stop. DSGN's markup and CSS replace the look; the structure and behaviour stay.
	 *
	 * @param string               $state  ask|invalid|no_capability.
	 * @param array<string, mixed> $data   For the state.
	 * @param int                  $status HTTP status.
	 */
	private static function page( string $state, array $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: text/html; charset=utf-8' );
		$site = (string) get_bloginfo( 'name' );
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		echo '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core's escaped attributes.
		echo '<title>' . esc_html__( 'Connect an AI app', 'flareo' ) . ' · ' . esc_html( $site ) . '</title>';
		echo '<style>body{margin:0;background:#f6f5f1;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d1d1b}.c{max-width:480px;margin:48px auto;background:#fff;border-radius:18px;box-shadow:0 8px 30px rgba(0,0,0,.12);overflow:hidden}.band{display:flex;justify-content:space-between;align-items:center;height:48px;padding:0 20px;background:#1d1d1b;color:#fff;font-weight:700}.band small{font:12px ui-monospace,monospace;opacity:.7}.b{padding:20px 24px}h1{font-size:22px;margin:0 0 16px}h1:focus{outline:none}.m{color:#5f5e5a;font-size:13px}fieldset{border:0;padding:0;margin:12px 0}label{display:block;margin:10px 0}.f{display:flex;justify-content:space-between;gap:8px;padding:16px 24px;background:#f6f5f1}button{font:inherit;padding:8px 16px;border-radius:8px;border:1px solid #c9c7bf;background:#fff;cursor:pointer}button.p{background:#1d1d1b;color:#fff;border-color:#1d1d1b}.n{padding:12px;border-radius:8px;background:#fdecea}.badge{font-size:12px;background:#fff4d6;border-radius:6px;padding:1px 6px;margin-left:6px}input[type=checkbox]{accent-color:#1E1C18}a,a:visited{color:#1E1C18;text-decoration:underline;text-underline-offset:2px}</style>';
		echo '</head><body><div class="c"><div class="band"><span>' . esc_html( $site ) . '</span><small>' . esc_html( $host ) . '</small></div><div class="b">';
		if ( 'ask' !== $state ) {
			$text = 'no_capability' === $state
				? __( 'Your account can\'t connect AI apps. Ask an administrator for access, then try again from your AI app.', 'flareo' )
				: (string) $data['message'];
			echo '<h1 tabindex="-1">' . esc_html__( 'Connect an AI app', 'flareo' ) . '</h1><p class="n" role="alert">' . esc_html( $text ) . '</p>';
			echo '</div><div class="f"><a href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Back to the dashboard', 'flareo' ) . '</a></div></div></body></html>';
			exit;
		}
		$req    = $data['req'];
		$client = $req['client'];
		$name   = '' !== $client['name'] ? $client['name'] : __( 'Unnamed app', 'flareo' );
		$rhost  = (string) wp_parse_url( $req['redirect_uri'], PHP_URL_HOST );
		$user   = wp_get_current_user();
		/* translators: 1: an app name, 2: the site name. */
		echo '<h1 tabindex="-1" id="t">' . esc_html( sprintf( __( 'Connect %1$s to %2$s?', 'flareo' ), $name, $site ) ) . '</h1>';
		echo '<p><strong>' . esc_html( $name ) . '</strong>';
		if ( null !== $client['verified_host'] ) {
			/* translators: %s: a host name such as claude.ai */
			echo ' <span class="m">' . esc_html( sprintf( __( '(verified: %s)', 'flareo' ), $client['verified_host'] ) ) . '</span>';
		}
		/* translators: %s: a host name. */
		$returns = OAuth::loopback( $rhost ) ? __( 'returns to an app on this computer', 'flareo' ) : sprintf( __( 'returns to %s', 'flareo' ), $rhost );
		echo '<br><span class="m">' . esc_html( $returns ) . '</span></p>';
		/* translators: %s: an app name. */
		echo '<p class="m">' . esc_html( sprintf( __( 'Only approve if you just asked %s to connect to this site.', 'flareo' ), $name ) ) . '</p>';
		echo '<p><strong>' . esc_html__( 'It will act as', 'flareo' ) . '</strong><br>' . esc_html( $user->display_name . ' (' . $user->user_login . ')' ) . ' · <a href="' . esc_url( wp_logout_url( add_query_arg( array_map( 'rawurlencode', $data['q'] ), OAuth::authorize_url() ) ) ) . '">' . esc_html__( 'Not you? Log out', 'flareo' ) . '</a><br><span class="m">' . esc_html__( 'It can never do more than this account can.', 'flareo' ) . '</span></p>';
		echo '<form method="post" action="' . esc_url( OAuth::authorize_url() ) . '" id="f"><fieldset><legend class="m">' . esc_html__( 'What can this app do?', 'flareo' ) . '</legend>';
		if ( isset( $data['error'] ) ) {
			echo '<p class="n" role="alert">' . esc_html( (string) $data['error'] ) . '</p>';
		}
		// D22: two independent boxes, both ticked by default (SMM 18 §8).
		// SMM 18 §8. After a refused submit, the boxes show what was posted (none), not the defaults.
		$ticked = (array) ( $data['ticked'] ?? array( 'read', 'edit' ) );
		echo '<label><input type="checkbox" name="read" value="1"' . checked( in_array( 'read', $ticked, true ), true, false ) . '> ' . esc_html__( 'Read: can look at this site, but not change anything.', 'flareo' ) . '</label>';
		echo '<label><input type="checkbox" name="edit" value="1"' . checked( in_array( 'edit', $ticked, true ), true, false ) . '> ' . esc_html__( 'Edit: can change anything you can change on this site.', 'flareo' ) . '</label>';
		echo '<p class="m">' . esc_html__( 'This app can do anything you can do on this site.', 'flareo' ) . '</p>';
		echo '</fieldset>';
		wp_nonce_field( $data['bind'] );
		foreach ( $data['q'] as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		echo '</div><div class="f"><button type="submit" name="cancel" value="1">' . esc_html__( 'Cancel', 'flareo' ) . '</button><button type="submit" name="approve" value="1" class="p" id="a">' . esc_html__( 'Approve', 'flareo' ) . '</button></div>';
		echo '<p class="m" style="padding:0 24px 16px">' . esc_html__( 'Every change is logged, and most can be undone. You can revoke it any time in Flareo AI → Connections → MCP Server.', 'flareo' ) . '</p></form></div>';
		// Focus the title, not Approve (a stray Enter can't approve), and ignore Approve for the first 500 ms.
		wp_print_inline_script_tag( '(function(){var t=document.getElementById("t"),a=document.getElementById("a"),s=Date.now();t&&t.focus();a&&a.addEventListener("click",function(e){if(Date.now()-s<500){e.preventDefault();}});})();' );
		echo '</body></html>';
		exit;
	}
}
