<?php
/**
 * The connection self-test (S-M4, design §1b "Check the server"), also in Site Health. It runs only when
 * an administrator opens the screen or clicks: loopback requests to this site, nothing goes out.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the endpoint answers, the Authorization header reaches WordPress (or the fallback header does),
 * and a firewall doesn't block block markup. Each problem names its fix.
 */
final class Self_Test {

	/** The marker around the line Flareo adds to .htaccess, only after the admin clicks. */
	public const MARKER = 'Flareo AI MCP';

	/** A well-formed access token that matches no grant: the server answers error="invalid_token" if it saw it. */
	private const DUMMY = 'fat_0_0000000000000000_000000000000000000000000000000000000000000000000';

	/**
	 * Hooks.
	 */
	public static function hooks(): void {
		add_filter( 'site_status_tests', array( self::class, 'site_health' ) );
	}

	/**
	 * Run every check.
	 *
	 * @return array{status: string, checks: array<string, array{ok: bool, code: string}>, fix: string, htaccess_fixable: bool}
	 *   status: good · fallback (the header is stripped, the fallback works) · blocked (a firewall) · unreachable · off (no adapter).
	 */
	public static function run(): array {
		$checks = array(
			'https'     => array(
				'ok'   => 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
				'code' => 'http_site',
			),
			'origin'    => array(
				'ok'   => OAuth::at_origin(),
				'code' => 'subdirectory',
			),
			'adapter'   => array(
				'ok'   => Mcp_Adapter::ready(),
				'code' => 'adapter',
			),
			'endpoint'  => array(
				'ok'   => false,
				'code' => 'unreachable',
			),
			'header'    => array(
				'ok'   => false,
				'code' => 'header_stripped',
			),
			'fallback'  => array(
				'ok'   => false,
				'code' => 'fallback_stripped',
			),
			'markup'    => array(
				'ok'   => false,
				'code' => 'waf',
			),
			'discovery' => array(
				'ok'   => false,
				'code' => 'discovery',
			),
		);
		if ( ! $checks['adapter']['ok'] ) {
			return self::result( $checks, 'off' );
		}
		$probe                    = self::post( array( 'Authorization' => 'Bearer ' . self::DUMMY ), self::rpc( 'ping' ) );
		$checks['endpoint']['ok'] = 401 === $probe['status'] && $probe['ours'];
		$checks['header']['ok']   = $checks['endpoint']['ok'] && $probe['invalid_token'];
		if ( $checks['endpoint']['ok'] && ! $checks['header']['ok'] ) {
			$fb                       = self::post( array( 'X-Flareo-Authorization' => 'Bearer ' . self::DUMMY ), self::rpc( 'ping' ) );
			$checks['fallback']['ok'] = $fb['invalid_token'];
		} else {
			$checks['fallback']['ok'] = $checks['header']['ok'];
		}
		$markup                 = self::post( array(), self::rpc( 'tools/call', '<!-- wp:paragraph --><p>Flareo AI <strong>self-test</strong>: <a href="https://example.com/">link</a></p><!-- /wp:paragraph -->' ) );
		$checks['markup']['ok'] = 401 === $markup['status'] && $markup['ours'];
		if ( OAuth::at_origin() ) {
			$meta                      = wp_remote_get( OAuth::resource_metadata_url(), self::args() );
			$body                      = json_decode( (string) wp_remote_retrieve_body( $meta ), true );
			$checks['discovery']['ok'] = is_array( $body ) && ( $body['resource'] ?? '' ) === OAuth::resource();
		}
		if ( ! $checks['endpoint']['ok'] ) {
			$status = $checks['markup']['ok'] ? 'unreachable' : ( in_array( $probe['status'], array( 403, 406, 501 ), true ) ? 'blocked' : 'unreachable' );
		} elseif ( ! $checks['markup']['ok'] ) {
			$status = 'blocked';
		} elseif ( ! $checks['header']['ok'] ) {
			$status = $checks['fallback']['ok'] ? 'fallback' : 'unreachable';
		} else {
			$status = 'good';
		}
		return self::result( $checks, $status );
	}

	/**
	 * The result with the fix to show.
	 *
	 * @param array<string, array{ok: bool, code: string}> $checks Checks.
	 * @param string                                       $status Overall.
	 * @return array<string, mixed>
	 */
	private static function result( array $checks, string $status ): array {
		$fixes = array(
			'good'        => '',
			'off'         => __( 'Install and activate the free MCP Adapter plugin from WordPress.org, then check again.', 'flareo' ),
			'fallback'    => __( 'Your host removes the Authorization header. Flareo AI uses a fallback, so apps still connect. If one fails, ask your host to pass the header through: on Apache, “CGIPassAuth On”, or WordPress\'s own .htaccess line.', 'flareo' ),
			'blocked'     => __( 'A firewall blocks requests with HTML to /wp-json/flareo/. Reads still work. Ask your host to exclude /wp-json/flareo/v1/mcp from the rule, or add the WordPress rule exclusions for ModSecurity (OWASP CRS).', 'flareo' ),
			'unreachable' => __( 'The server can\'t be reached. A security plugin or firewall may block /wp-json/. Allow /wp-json/flareo/ and check again.', 'flareo' ),
		);
		return array(
			'status'           => $status,
			'checks'           => $checks,
			'fix'              => $fixes[ $status ] ?? '',
			'htaccess_fixable' => 'fallback' === $status && self::htaccess_fixable(),
		);
	}

	/**
	 * A JSON-RPC body.
	 *
	 * @param string $method Method.
	 * @param string $text   Text that must pass a firewall.
	 */
	private static function rpc( string $method, string $text = '' ): string {
		$body = array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => $method,
		);
		if ( '' !== $text ) {
			$body['params'] = array(
				'name'      => 'flareo-post-create',
				'arguments' => array(
					'title'   => 'Flareo AI self-test',
					'content' => $text,
				),
			);
		}
		return (string) wp_json_encode( $body );
	}

	/**
	 * Loopback request options. Local certificates are often self-signed (core's own loopback checks do this).
	 *
	 * @return array<string, mixed>
	 */
	private static function args(): array {
		return array(
			'timeout'     => 10,
			'redirection' => 0,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's filter.
		);
	}

	/**
	 * POST to the MCP endpoint (no cookies: as an app would).
	 *
	 * @param array<string, string> $headers Extra headers.
	 * @param string                $body    Body.
	 * @return array{status: int, ours: bool, invalid_token: bool}
	 */
	private static function post( array $headers, string $body ): array {
		$response = wp_remote_post(
			OAuth::resource(),
			array(
				'headers' => $headers + array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json, text/event-stream',
				),
				'body'    => $body,
			) + self::args()
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status'        => 0,
				'ours'          => false,
				'invalid_token' => false,
			);
		}
		$challenge = (string) wp_remote_retrieve_header( $response, 'www-authenticate' );
		return array(
			'status'        => (int) wp_remote_retrieve_response_code( $response ),
			'ours'          => str_contains( $challenge, 'resource_metadata=' ),
			'invalid_token' => str_contains( $challenge, 'invalid_token' ),
		);
	}

	/**
	 * Whether Flareo can add WordPress's Authorization line to .htaccess (Apache, writable, not there yet).
	 */
	public static function htaccess_fixable(): bool {
		global $is_apache;
		if ( empty( $is_apache ) ) {
			return false;
		}
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = get_home_path() . '.htaccess';
		return file_exists( $file ) && wp_is_writable( $file ) && self::needs_block( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	/**
	 * Whether the file needs Flareo's block added or moved: nobody else passes the header on, and the block
	 * isn't already where it works (an older Flareo put it below WordPress's block, where it never runs).
	 *
	 * @param string $contents The file now.
	 */
	public static function needs_block( string $contents ): bool {
		$others = (string) preg_replace( '/^' . preg_quote( '# BEGIN ' . self::MARKER, '/' ) . '$.*?^' . preg_quote( '# END ' . self::MARKER, '/' ) . '$/ms', '', $contents );
		return ! str_contains( $others, 'E=HTTP_AUTHORIZATION' ) && self::place_block( $contents ) !== $contents;
	}

	/**
	 * Add the line, only when the admin clicks (S-M4). Between markers, so it can be found and removed, and
	 * above WordPress's own block: that block ends the rewrite for every request to index.php ([L]), so a line
	 * after it would never run.
	 */
	public static function fix_htaccess(): bool {
		if ( ! self::htaccess_fixable() ) {
			return false;
		}
		$file = get_home_path() . '.htaccess';
		$now  = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		return false !== file_put_contents( $file, self::place_block( $now ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The same file core's insert_with_markers() writes.
	}

	/**
	 * The .htaccess contents with Flareo's block right above "# BEGIN WordPress" (or at the top), any earlier
	 * copy of the block removed.
	 *
	 * @param string $contents The file now.
	 */
	public static function place_block( string $contents ): string {
		$begin    = '# BEGIN ' . self::MARKER;
		$end      = '# END ' . self::MARKER;
		$contents = (string) preg_replace( '/^' . preg_quote( $begin, '/' ) . '$.*?^' . preg_quote( $end, '/' ) . '$\R*/ms', '', $contents );
		$block    = implode(
			"\n",
			array(
				$begin,
				'<IfModule mod_rewrite.c>',
				'RewriteEngine On',
				'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
				'</IfModule>',
				$end,
			)
		) . "\n\n";
		$at       = strpos( $contents, '# BEGIN WordPress' );
		return false === $at ? $block . ltrim( $contents, "\n" ) : substr( $contents, 0, $at ) . $block . substr( $contents, $at );
	}

	/**
	 * Remove the line again (uninstall).
	 */
	public static function remove_htaccess(): void {
		global $is_apache;
		if ( empty( $is_apache ) ) {
			return;
		}
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = get_home_path() . '.htaccess';
		if ( file_exists( $file ) && wp_is_writable( $file ) && str_contains( (string) file_get_contents( $file ), '# BEGIN ' . self::MARKER ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			insert_with_markers( $file, self::MARKER, array() );
		}
	}

	/**
	 * Site Health: an async test through Flareo's REST route, so it runs only when the screen opens.
	 *
	 * @param array<string, mixed> $tests Tests.
	 * @return array<string, mixed>
	 */
	public static function site_health( $tests ): array {
		$tests          = (array) $tests;
		$tests['async'] = (array) ( $tests['async'] ?? array() );

		$tests['async']['p21_flareo_mcp'] = array(
			'label'             => __( 'Flareo AI MCP Server connection', 'flareo' ),
			'test'              => rest_url( \P21\Flareo\Plugin::REST_NS . '/admin/mcp/health' ),
			'has_rest'          => true,
			'async_direct_test' => array( self::class, 'health' ),
		);
		return $tests;
	}

	/**
	 * The Site Health result.
	 *
	 * @return array<string, mixed>
	 */
	public static function health(): array {
		$r      = self::run();
		$good   = in_array( $r['status'], array( 'good', 'off' ), true );
		$labels = array(
			'good'        => __( 'AI apps can connect to the MCP Server', 'flareo' ),
			'off'         => __( 'The MCP Server needs the MCP Adapter plugin', 'flareo' ),
			'fallback'    => __( 'Your host removes the Authorization header (Flareo AI uses a fallback)', 'flareo' ),
			'blocked'     => __( 'A firewall blocks some MCP requests', 'flareo' ),
			'unreachable' => __( 'The MCP Server can\'t be reached', 'flareo' ),
		);
		return array(
			'label'       => $labels[ $r['status'] ],
			'status'      => $good ? 'good' : ( 'fallback' === $r['status'] ? 'recommended' : 'critical' ),
			'badge'       => array(
				'label' => __( 'Flareo AI', 'flareo' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( '' !== $r['fix'] ? $r['fix'] : __( 'The endpoint answers, sign-in works, and block markup gets through.', 'flareo' ) ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( \P21\Flareo\Admin\Admin_Page::url() ) . '">' . esc_html__( 'Open MCP Server', 'flareo' ) . '</a></p>',
			'test'        => 'p21_flareo_mcp',
		);
	}
}
