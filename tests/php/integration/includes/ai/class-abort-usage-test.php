<?php
/**
 * @package P21\Flareo\Tests
 */

declare( strict_types=1 );

namespace P21\Flareo\Tests\Integration;

use P21\Flareo\AI\Answerer;
use P21\Flareo\AI\Providers;
use P21\Flareo\Conversations\Repository;
use P21\Flareo\Security\Visitor_Token;
use P21\Flareo\Settings;
use P21\Flareo\Tests\Support\Integration_Test_Case;
use P21\Flareo\Usage;

/**
 * D3: a stream the visitor aborts still costs money. What the provider reported is recorded, the
 * missing part is estimated (marked `estimated`), and it counts toward the monthly cap, for every
 * streaming adapter.
 *
 * @coversNothing
 */
final class Abort_Usage_Test extends Integration_Test_Case {

	/** The first and only piece each fake stream sends before the visitor leaves. */
	private const PIECE = 'Switch it on under Features, then save the settings page.';

	public function set_up(): void {
		parent::set_up();
		$this->doc( 'Snippets', '<p>Snippets runs small pieces of code. Switch on Snippets under Features.</p>' );
	}

	/**
	 * Per adapter: settings, the first stream event (with the usage it carries), and what the
	 * provider has reported by then.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: array{input: int, output: int}}>
	 */
	public function adapters(): array {
		$piece = self::PIECE;
		return array(
			'anthropic: input known, output comes last' => array(
				array(
					'provider'      => 'anthropic',
					'anthropic_key' => 'sk-ant-test-key-0000',
				),
				"event: message_start\ndata: " . wp_json_encode(
					array(
						'type'    => 'message_start',
						'message' => array(
							'model' => 'claude-haiku-5-5',
							'usage' => array(
								'input_tokens'            => 50,
								'cache_read_input_tokens' => 900,
								'output_tokens'           => 1,
							),
						),
					)
				) . "\n\nevent: content_block_delta\ndata: " . wp_json_encode(
					array(
						'type'  => 'content_block_delta',
						'delta' => array(
							'type' => 'text_delta',
							'text' => $piece,
						),
					)
				) . "\n\n",
				array(
					'input'  => 950,
					'output' => 1,
				),
			),
			'openai: usage comes last'                  => array(
				array(
					'provider'   => 'openai',
					'openai_key' => 'sk-test-key-0000',
				),
				'data: ' . wp_json_encode(
					array(
						'model'   => 'gpt-6-luna',
						'choices' => array( array( 'delta' => array( 'content' => $piece ) ) ),
					)
				) . "\n\n",
				array(
					'input'  => 0,
					'output' => 0,
				),
			),
			'mistral (D30 preset): usage comes last'    => array(
				array(
					'_keys'           => array( 'mistral' => 'mistral-key-0000' ), // Saved on AI API Provider first.
					'provider'        => 'mistral',
					'provider_models' => array( 'mistral' => 'mistral-small-latest' ),
					'prices'          => array(
						'mistral-small-latest' => array(
							'in'  => 0.1,
							'out' => 0.3,
						),
					),
				),
				'data: ' . wp_json_encode(
					array(
						'model'   => 'mistral-small-latest',
						'choices' => array( array( 'delta' => array( 'content' => $piece ) ) ),
					)
				) . "\n\n",
				array(
					'input'  => 0,
					'output' => 0,
				),
			),
			'google: cumulative usage on every chunk'   => array(
				array(
					'provider'   => 'google',
					'google_key' => 'AIza-test-key-0000',
				),
				'data: ' . wp_json_encode(
					array(
						'candidates'    => array(
							array(
								'content' => array(
									'role'  => 'model',
									'parts' => array( array( 'text' => $piece ) ),
								),
							),
						),
						'usageMetadata' => array(
							'promptTokenCount'     => 800,
							'candidatesTokenCount' => 30,
						),
						'modelVersion'  => 'gemini-3.5-flash-lite',
					)
				) . "\n\n",
				array(
					'input'  => 800,
					'output' => 30,
				),
			),
		);
	}

	/**
	 * @dataProvider adapters
	 *
	 * @param array<string, mixed>           $settings Settings.
	 * @param string                         $first    The first stream bytes.
	 * @param array{input: int, output: int} $reported What the provider reported before the cut.
	 */
	public function test_an_aborted_stream_records_its_usage_and_counts_toward_the_cap( array $settings, string $first, array $reported ): void {
		foreach ( (array) ( $settings['_keys'] ?? array() ) as $id => $key ) {
			$this->assertTrue( Providers::save( (string) $id, array( 'key' => $key ) ) );
		}
		unset( $settings['_keys'] );
		// A 1-cent cap with 1 micro-dollar of room left: only the aborted answer's cost can reach it.
		$this->settings(
			array(
				'sources'          => array( 'post' ),
				'budget_month_usd' => 0.01,
			) + $settings
		);
		Repository::counter_add( 'usage:' . gmdate( 'Ym' ) . ':cost_micro', DAY_IN_SECONDS, 9999 );
		Settings::flush();
		\P21\Flareo\Knowledge\Index::rebuild_now();
		$cut       = 0;
		$transport = static function ( $url, $headers, $body, $on_chunk, $on_tick ) use ( $first, &$cut ) {
			$on_chunk( $first );
			if ( true === $on_tick() ) {
				++$cut;
				return new \WP_Error( 'stream_aborted', 'Callback aborted', array( 'errno' => 42 ) );
			}
			return array(
				'status'     => 200,
				'error_body' => '',
			);
		};
		add_filter( 'p21_flareo_stream_transport', static fn() => $transport );
		$this->assertSame( 0, Usage::month()['calls'] );
		$this->assertSame( 0, Usage::budget_wait(), 'under the cap before' );

		$repo         = new Repository();
		$conversation = $repo->create( Visitor_Token::hash( Visitor_Token::generate() ), home_url( '/' ), 'en_US' );
		$repo->add_message( (int) $conversation['id'], 'visitor', 'How do I switch on snippets?' );
		$answerer = new Answerer( $repo );
		$result   = $answerer->stream( $conversation, static function (): void {}, static function (): void {}, static function (): void {}, null, static fn(): bool => true );

		$this->assertSame( 1, $cut, 'the visitor left during the stream: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ' ' . wp_json_encode( $result->get_error_data() ) : 'answered' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'aborted', $result->get_error_code() );
		$month = Usage::month();
		$this->assertSame( 1, $month['calls'] );
		$input = $month['input'] + $month['cache_write'] + $month['cache_read'];
		if ( $reported['input'] > 0 ) {
			$this->assertSame( $reported['input'], $input, 'reported input is kept, not replaced' );
		} else {
			$this->assertGreaterThan( 100, $input, 'no input reported: the prompt estimate' );
		}
		$this->assertSame( max( $reported['output'], (int) ceil( mb_strlen( self::PIECE ) / 4 ) ), $month['output'], 'output: reported, or characters ÷ 4 when that is more' );
		$estimated = 0 === $reported['input'] || $reported['output'] < (int) ceil( mb_strlen( self::PIECE ) / 4 );
		$this->assertSame( $estimated ? 1 : 0, $month['estimated'] );
		$this->assertSame( $estimated ? 1 : 0, Usage::report( gmdate( 'Y-m-d' ), gmdate( 'Y-m-d' ) )['total']['estimated'], 'the usage row says it is an estimate' );

		$this->assertGreaterThan( 0.01, Usage::month_cost() );
		$this->assertGreaterThan( 0, Usage::budget_wait(), 'the aborted answer counts toward the monthly cap' );
	}

	public function test_the_estimate_fills_only_what_is_missing(): void {
		[ $usage, $estimated ] = Answerer::abort_usage( array(), str_repeat( 'x', 2800 ), 40 );
		$this->assertTrue( $estimated );
		$this->assertEqualsWithDelta( 1000, $usage['input'], 1, 'about 2.8 characters a token' );
		$this->assertSame( 10, $usage['output'], '40 characters ÷ 4' );

		[ $usage, $estimated ] = Answerer::abort_usage(
			array(
				'input'  => 700,
				'output' => 50,
			),
			str_repeat( 'x', 2800 ),
			40
		);
		$this->assertFalse( $estimated, 'everything reported' );
		$this->assertSame( 700, $usage['input'] );
		$this->assertSame( 50, $usage['output'] );
	}
}
