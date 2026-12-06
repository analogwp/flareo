<?php
/**
 * PR 5, with the real abilities registry: the chatbot's abilities reach administrators only, through the
 * gateway (discover and execute), as the chatbot's own screens do.
 *
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Adapter;

use P21\Flareo\Mcp\Gateway;
use P21\Flareo\Mcp\OAuth;
use P21\Flareo\Mcp\Others;

/**
 * Chatbot abilities through the gateway.
 *
 * @covers \P21\Flareo\Mcp\Tools\Chatbot_Tools
 */
final class Chatbot_Abilities_Test extends \WP_UnitTestCase {

	private const GRANT = '0123456789abcdef';

	public function set_up(): void {
		parent::set_up();
		Others::update( array( 'enabled' => false ) );
	}

	public function tear_down(): void {
		OAuth::set_grant( null );
		delete_option( Others::OPTION );
		Others::reset();
		parent::tear_down();
	}

	/**
	 * Act as this role's user through a connected app with every scope.
	 *
	 * @param string $role Role.
	 */
	private function as( string $role ): void {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );
		$grant = array(
			'id'          => self::GRANT,
			'client_name' => 'Claude',
			'scope'       => OAuth::SCOPES,
		);
		OAuth::set_grant( $grant );
		update_user_meta( $user, OAuth::GRANT_META . self::GRANT, $grant + array( 'created' => time() ) );
	}

	/**
	 * The chatbot's names discover lists.
	 *
	 * @return list<string>
	 */
	private static function listed(): array {
		$names = array();
		foreach ( array( 'knowledge', 'bot-settings', 'conversation' ) as $search ) {
			$names = array_merge(
				$names,
				array_column(
					Gateway::discover(
						array(
							'search'   => $search,
							'per_page' => 50,
						)
					)['abilities'],
					'name'
				)
			);
		}
		$names = array_values( array_unique( array_filter( $names, static fn( string $n ): bool => str_starts_with( $n, 'flareo/' ) ) ) );
		sort( $names );
		return $names;
	}

	public function test_administrators_see_and_run_them(): void {
		$this->as( 'administrator' );
		$this->assertSame(
			array( 'flareo/bot-settings-get', 'flareo/bot-settings-update', 'flareo/conversation-get', 'flareo/conversations-list', 'flareo/knowledge-create', 'flareo/knowledge-delete', 'flareo/knowledge-get', 'flareo/knowledge-index-status', 'flareo/knowledge-list', 'flareo/knowledge-reindex', 'flareo/knowledge-update' ),
			self::listed()
		);
		$out = Gateway::execute( array( 'ability' => 'flareo/knowledge-list' ) );
		$this->assertNotWPError( $out );
		$this->assertArrayHasKey( 'counts', $out );
	}

	public function test_an_editor_neither_sees_nor_runs_them(): void {
		$this->as( 'editor' );
		$this->assertSame( array(), self::listed() );
		$out = Gateway::execute( array( 'ability' => 'flareo/conversations-list' ) );
		$this->assertWPError( $out );
		$this->assertSame( 'not_allowed', $out->get_error_code() );
	}
}
