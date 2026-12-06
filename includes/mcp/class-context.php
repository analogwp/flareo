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
	 * What the current request may do: the OAuth grant's scopes; View and Edit for an Application Password (D18:
	 * Permanent is off unless an administrator ticked it on a grant, and an Application Password has no grant);
	 * everything on WP-CLI (shell access is full trust) and in wp-admin itself (an admin's undo).
	 *
	 * @return list<string>
	 */
	public static function scopes(): array {
		$grant = OAuth::grant();
		if ( null !== $grant ) {
			return array_values( (array) $grant['scope'] );
		}
		return 'app-password' === self::client()['via'] ? array( 'flareo.read', 'flareo.write' ) : OAuth::SCOPES;
	}
}
