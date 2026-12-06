<?php
/**
 * Who is calling: which app, through which path, with which access (D2, D3).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * The app behind the current request: an OAuth grant, an Application Password, WP-CLI, or wp-admin itself
 * (an admin's undo).
 */
final class Context {

	/**
	 * The calling app.
	 *
	 * @return array{id: string, name: string, via: string}
	 */
	public static function client(): array {
		$grant = OAuth::grant();
		if ( null !== $grant ) {
			return array(
				'id'   => (string) $grant['id'],
				'name' => (string) $grant['client_name'],
				'via'  => 'oauth',
			);
		}
		if ( did_action( 'application_password_did_authenticate' ) ) {
			return array(
				'id'   => 'app-password',
				'name' => __( 'Application Password', 'flareo' ),
				'via'  => 'app-password',
			);
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return array(
				'id'   => 'wp-cli',
				'name' => 'WP-CLI',
				'via'  => 'wp-cli',
			);
		}
		return array(
			'id'   => 'wp-admin',
			'name' => __( 'wp-admin', 'flareo' ),
			'via'  => 'wp-admin',
		);
	}

	/**
	 * Whether the request signed in a way the MCP route accepts (D18, default deny): a Flareo OAuth token, an
	 * Application Password or WP-CLI. Anything else (a JWT or Basic Auth plugin, a bare cookie, a user set through
	 * a filter) is refused with 401 (Server::can_connect()).
	 */
	public static function trusted(): bool {
		return null !== OAuth::grant() || in_array( self::client()['via'], array( 'app-password', 'wp-cli' ), true );
	}

	/**
	 * What the current request may do, from how it signed in (D18): a Flareo OAuth token gets exactly its granted
	 * scopes; an Application Password View and Edit; WP-CLI everything (shell access is full trust); anything else
	 * none. Permanent needs an administrator's tick on a grant.
	 *
	 * @return list<string>
	 */
	public static function scopes(): array {
		$grant = OAuth::grant();
		if ( null !== $grant ) {
			return array_values( (array) $grant['scope'] );
		}
		return self::scopes_for( self::client()['via'] );
	}

	/**
	 * The scopes of a sign-in without an OAuth grant.
	 *
	 * @param string $via wp-cli|app-password|wp-admin (Context::client()).
	 * @return list<string>
	 */
	public static function scopes_for( string $via ): array {
		return match ( $via ) {
			'wp-cli'       => OAuth::SCOPES,
			'app-password' => array( 'flareo.read', 'flareo.write' ),
			default        => array(),
		};
	}
}
