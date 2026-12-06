<?php
/**
 * Visitor endpoints (§8), authenticated by the per-conversation X-Flareo-Token.
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo\Rest;

use P21\Flareo\AI\Answerer;
use P21\Flareo\Conversations\Repository;
use P21\Flareo\Mail\Mailer;
use P21\Flareo\Plugin;
use P21\Flareo\Security\Ask_Slots;
use P21\Flareo\Security\Rate_Limiter;
use P21\Flareo\Security\Turnstile;
use P21\Flareo\Security\Visitor_Token;
use P21\Flareo\Settings;
use P21\Flareo\Team\Avatars;
use P21\Flareo\Team\Team;
use P21\Flareo\Usage;

defined( 'ABSPATH' ) || exit;

/**
 * No WP nonce: the pages that load the widget are cached. While "Show to admins only" is on, the
 * widget is printed only for administrators, with a REST nonce, and these routes require it.
 */
final class Visitor_Controller {

	public const NAMESPACE = \P21\Flareo\Plugin::REST_NS;

	/** Longest visitor message (§10). */
	public const MAX_TEXT = 2000;

	private const UUID = '(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';

	/** Option with the last stream self-test result (contract §3.5): { result: ok|buffered, at }. */
	public const STREAM_TEST_OPTION = 'p21_flareo_stream_test';

	/** `no_provider` reasons (contract §1.5); other `ai_unavailable` reasons are provider failures. */
	private const NO_PROVIDER = array( 'ai_off', 'no_key', 'no_sources', 'provider_not_allowed', 'corpus_building' );

	/** Seconds a repeated request_id waits for the first request (contract §1.4, C4). */
	private const REPEAT_WAIT = 10;

	/** Microseconds between the repeat's database polls: at most 4 a second (C4). */
	private const REPEAT_POLL_US = 250000;

	/** Seconds the "being answered" mark lives if a worker dies without clearing it. */
	private const RUNNING_TTL = 90;

	/** D10: at most this many repeats of one request_id in total (replays and new answers). */
	private const REPEATS_MAX = 3;

	/**
	 * Conversations.
	 *
	 * @var Repository
	 */
	private Repository $repo;

	/**
	 * Answer slots this request holds, released before a stream exits.
	 *
	 * @var Ask_Slots|null
	 */
	private ?Ask_Slots $slots = null;

	/**
	 * Counter that marks this request's request_id as being answered ('' = none).
	 *
	 * @var string
	 */
	private string $running = '';

	/**
	 * Create the controller.
	 *
	 * @param Repository|null $repo Conversations.
	 */
	public function __construct( ?Repository $repo = null ) {
		$this->repo = $repo ?? new Repository();
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/config',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'config' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/conversations',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'gate' ),
				'args'                => array(
					'page_url'        => array(
						'type'    => 'string',
						'default' => '',
					),
					'locale'          => array(
						'type'    => 'string',
						'default' => '',
					),
					'turnstile_token' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/conversations/' . self::UUID . '/ask',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'ask' ),
				'permission_callback' => array( $this, 'owner' ),
				'args'                => array(
					'text'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'request_id' => array(
						'type'    => 'string',
						'default' => '',
					),
					'page_url'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'locale'     => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/conversations/' . self::UUID . '/handoff',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handoff' ),
				'permission_callback' => array( $this, 'owner' ),
				'args'                => array(
					'name'            => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'           => array(
						'type'     => 'string',
						'required' => true,
					),
					'text'            => array(
						'type'     => 'string',
						'required' => true,
					),
					'website'         => array(
						'type'    => 'string',
						'default' => '',
					),
					'idempotency_key' => array(
						'type'    => 'string',
						'default' => '',
					),
					'turnstile_token' => array(
						'type'    => 'string',
						'default' => '',
					),
					'page_url'        => array(
						'type'    => 'string',
						'default' => '',
					),
					'locale'          => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * GET /config: what the widget needs once it opens.
	 */
	public function config(): \WP_REST_Response {
		$enabled  = true === $this->gate();
		$ai       = $enabled && '' === Answerer::unavailable_reason();
		$logo     = (string) Settings::get( 'logo_url' );
		$response = self::response(
			array(
				'enabled'              => $enabled,
				'ai_enabled'           => $ai,
				'human_enabled'        => $enabled && (bool) Settings::get( 'human_enabled' ),
				'confirmation_email'   => false,
				'bot_name'             => Settings::bot_name(), // Owner, v1.6: no visitor email; the chat confirms.
				'greeting'             => Settings::text( 'greeting' ),
				'intro'                => Settings::text( 'intro' ),
				'human_card_title'     => Settings::text( 'human_card_title' ),
				'human_reply_text'     => Settings::text( 'human_reply_text' ),
				'bot_avatar_url'       => Avatars::bot_url(),
				'bot_card_title'       => Settings::text( 'bot_card_title' ),
				'bot_card_text'        => Settings::text( 'bot_card_text' ),
				'bot_intro'            => Settings::text( 'bot_intro' ), // Rendered by the widget; never sent to the model or stored.
				'continue_card_title'  => Settings::text( 'continue_card_title' ),
				'continue_human_title' => Settings::text( 'continue_human_title' ),
				'privacy_text_ai'      => Settings::text( 'privacy_text_ai' ),
				'privacy_text_human'   => Settings::text( 'privacy_text_human' ),
				'privacy_url'          => Settings::privacy_url(),
				'retention_days'       => (int) Settings::get( 'retention_days' ),
				'voice_input'          => (bool) Settings::get( 'voice_input' ), // §19.4: dictation in the AI chat, by the browser.
				'brand'                => array(
					'name'          => Settings::brand_name(),
					'logo_url'      => '' !== $logo ? $logo : null,
					'color_light'   => (string) Settings::get( 'color_light' ),
					'color_dark'    => (string) Settings::get( 'color_dark' ),
					// Panel palette and launcher icon (#41); empty colours = the defaults.
					'bg_light'      => (string) Settings::get( 'color_bg_light' ),
					'bg_dark'       => (string) Settings::get( 'color_bg_dark' ),
					'text_light'    => (string) Settings::get( 'color_text_light' ),
					'text_dark'     => (string) Settings::get( 'color_text_dark' ),
					'launcher_icon' => (string) Settings::get( 'launcher_icon' ),
					'scheme'        => (string) Settings::get( 'scheme' ),
					'position'      => (string) Settings::get( 'position' ),
					'offset_x'      => (int) Settings::get( 'offset_x' ),
					'offset_y'      => (int) Settings::get( 'offset_y' ),
					'font'          => (string) Settings::get( 'font' ),
					'theme'         => Settings::THEME,
				),
				'agents_online'        => 0,
				// §10b: links to this host stay clickable in the widget; Turnstile's site key ('' = off).
				'site_host'            => self::site_host(),
				'turnstile_site_key'   => Settings::turnstile_on() ? (string) Settings::get( 'turnstile_site_key' ) : '',
				'turnstile_theme'      => (string) Settings::get( 'turnstile_appearance' ),
				// Contract §1.2 (Stage 1).
				'theme'                => Settings::THEME,
				'mode'                 => (string) Settings::get( 'mode_default' ),
				'streaming'            => self::streaming(),
				'poweredBy'            => (bool) Settings::get( 'powered_by' ),
			) + Team::public_config()
		);
		// The browser may keep it 5 minutes (§8.1); `private` keeps Cloudflare and other shared caches out.
		$response->header( 'Cache-Control', 'private, max-age=300' );
		return $response;
	}

	/**
	 * The last stream self-test result (contract §1.2): ok | buffered | unknown (never run).
	 */
	public static function streaming(): string {
		$stored = get_option( self::STREAM_TEST_OPTION, array() );
		$result = is_array( $stored ) ? (string) ( $stored['result'] ?? '' ) : '';
		return in_array( $result, array( 'ok', 'buffered' ), true ) ? $result : 'unknown';
	}

	/**
	 * Whether the visitor API is open: not killed, and the visitor is an admin while "admins only"
	 * is on.
	 *
	 * @return true|\WP_Error
	 */
	public function gate() {
		if ( Plugin::killed() ) {
			return new \WP_Error( 'disabled', __( 'The help chat is switched off.', 'flareo' ), array( 'status' => 503 ) );
		}
		if ( Settings::get( 'admins_only' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'not_available', __( 'The help chat is not available.', 'flareo' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Permission for a conversation route: the gate, then the token of that conversation.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function owner( \WP_REST_Request $request ) {
		$gate = $this->gate();
		if ( true !== $gate ) {
			return $gate;
		}
		$uuid         = strtolower( (string) $request['uuid'] );
		$token        = (string) $request->get_header( 'x_flareo_token' );
		$conversation = $this->repo->find_by_uuid( $uuid );
		if ( $conversation ) {
			if ( ! Visitor_Token::verify( $token, (string) $conversation['token_hash'] ) ) {
				return self::forbidden();
			}
			$request->set_param( '_conversation', $conversation );
			return true;
		}
		// Lazy conversation (§10b): no row yet. The token must be this uuid's HMAC; the row is created by
		// the route itself, only when it gets that far.
		if ( ! Visitor_Token::matches_uuid( $token, $uuid ) ) {
			return self::forbidden();
		}
		$request->set_param( '_conversation', null );
		$request->set_param( '_lazy_token', $token );
		return true;
	}

	/**
	 * POST /conversations.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$ip   = Rate_Limiter::client_ip();
		$hits = array_merge( Rate_Limiter::ip_hits( 'conversation_ip', $ip ), Rate_Limiter::ip_hits( 'conversation_ip_day', $ip ) );
		$hit  = Rate_Limiter::hit_all( $hits );
		if ( $hit['wait'] > 0 ) {
			return self::rate_limited( $hit['wait'], str_ends_with( $hit['name'], '_day' ) ? 'day' : 'hour' );
		}
		// Past half of the site-wide question breaker, a new conversation needs a Turnstile token (§10b).
		[ $global_max ] = Rate_Limiter::limits()['ask_global_hour'] ?? array( 600 );
		$checked        = Turnstile::check( (string) $request['turnstile_token'], $ip, Repository::counter_get( 'rl:ask_global_hour:global' ) * 2 > (int) $global_max );
		if ( is_wp_error( $checked ) ) {
			Rate_Limiter::refund_all( $hits );
			return $checked;
		}
		// Cloudflare unreachable: the conversation starts; its questions keep every other limit (§10b).
		// Lazy (§10b): nothing is stored here. The first ask or handoff makes the row.
		$uuid = wp_generate_uuid4();
		return self::response(
			array(
				'uuid'     => $uuid,
				'token'    => Visitor_Token::for_uuid( $uuid ),
				'greeting' => Settings::greeting(),
			),
			201
		);
	}

	/**
	 * The conversation of a request, created now for a lazy uuid (first ask or handoff, §10b).
	 *
	 * @param \WP_REST_Request $request Request (after owner()).
	 * @return array<string, mixed>|\WP_Error
	 */
	private function conversation_for( \WP_REST_Request $request ) {
		$conversation = $request['_conversation'];
		if ( is_array( $conversation ) ) {
			return $conversation;
		}
		// The page the chat started on: the widget's page_url, else the Referer (older widget builds), and
		// only on this site's host (www or not), so a stored page link can never point elsewhere.
		$page_url = (string) $request['page_url'];
		if ( ! self::on_site( $page_url ) ) {
			$page_url = (string) $request->get_header( 'referer' );
		}
		if ( ! self::on_site( $page_url ) ) {
			$page_url = '';
		}
		$row = $this->repo->create_with_uuid(
			strtolower( (string) $request['uuid'] ),
			Visitor_Token::hash( (string) $request['_lazy_token'] ),
			esc_url_raw( mb_substr( $page_url, 0, 500 ) ),
			(string) preg_replace( '/[^A-Za-z0-9_\-]/', '', mb_substr( (string) $request['locale'], 0, 20 ) )
		);
		if ( ! $row || ! Visitor_Token::verify( (string) $request['_lazy_token'], (string) $row['token_hash'] ) ) {
			return self::forbidden();
		}
		return $row;
	}

	/**
	 * POST /conversations/{uuid}/ask (contract §1.4).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ask( \WP_REST_Request $request ) {
		$text  = self::clean_text( (string) $request['text'] );
		$error = self::check_text( $text );
		if ( $error ) {
			return $error;
		}
		$existing = $request['_conversation'];
		if ( is_array( $existing ) && 'closed' === $existing['status'] ) {
			return new \WP_Error( 'closed', __( 'This conversation is closed. Start a new one.', 'flareo' ), array( 'status' => 409 ) );
		}
		// request_id (contract §1.4): the widget sends one per question; an older build gets one made here.
		$request_id  = strtolower( trim( (string) $request['request_id'] ) );
		$from_client = '' !== $request_id;
		if ( ! $from_client ) {
			$request_id = wp_generate_uuid4();
		} elseif ( ! self::is_uuid4( $request_id ) ) {
			return self::invalid( 'request_id', __( 'The request id is not valid.', 'flareo' ) );
		}
		$request->set_param( '_request_id', $request_id );
		if ( is_array( $existing ) ) {
			$prior = $this->repo->by_request( (int) $existing['id'], $request_id, 'visitor' );
			if ( $prior ) {
				return $this->repeat( $request, $existing, $prior );
			}
		}

		// One answer in flight per conversation, 2 per IP, 4 on the site (§10b), before anything else:
		// `busy` stores and counts nothing.
		$uuid  = strtolower( (string) $request['uuid'] );
		$ip    = Rate_Limiter::client_ip();
		$slots = new Ask_Slots();
		if ( ! $slots->acquire( $uuid, Rate_Limiter::ip_keys( $ip ) ) ) {
			return self::busy();
		}
		$this->slots = $slots;
		try {
			// W12: the monthly budget, before anything is counted.
			$budget = Usage::budget_wait();
			if ( $budget > 0 ) {
				return self::budget_reached( $budget );
			}
			// Counted before the call (§10b): per conversation, per IP (/64 and /48), then the site breaker.
			$hits = self::ask_hits( $uuid, $ip );
			$hit  = Rate_Limiter::hit_all( $hits );
			if ( $hit['wait'] > 0 ) {
				return self::rate_limited( $hit['wait'], str_ends_with( $hit['name'], '_day' ) ? 'day' : 'hour' );
			}
			$conversation = $this->conversation_for( $request );
			if ( is_wp_error( $conversation ) ) {
				Rate_Limiter::refund_all( $hits );
				return $conversation;
			}
			$question = $this->repo->add_message_once( (int) $conversation['id'], 'visitor', $text, $request_id );
			if ( null === $question ) {
				// The same request_id got here first through another worker: answer as a repeat.
				Rate_Limiter::refund_all( $hits );
				$slots->release();
				$prior = $this->repo->by_request( (int) $conversation['id'], $request_id, 'visitor' );
				return $prior ? $this->repeat( $request, $conversation, $prior ) : self::busy();
			}
			return $this->generate(
				$request,
				$conversation,
				$question,
				fn( Answerer $answerer ) => $this->after_failure( $question, $hits, $from_client, $answerer )
			);
		} finally {
			$this->cleanup();
		}
	}

	/**
	 * The ask limits one question counts against (§10b): per conversation, per IP (/64 and /48), then
	 * the site breaker.
	 *
	 * @param string $uuid Conversation uuid.
	 * @param string $ip   Client IP.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function ask_hits( string $uuid, string $ip ): array {
		return array_merge(
			array( array( 'ask_day', 'c:' . $uuid ), array( 'ask_hour', 'c:' . $uuid ) ),
			Rate_Limiter::ip_hits( 'ask_ip_day', $ip ),
			Rate_Limiter::ip_hits( 'ask_ip_hour', $ip ),
			array( array( 'ask_global_hour', 'global' ) )
		);
	}

	/**
	 * A repeated request_id (contract §1.4 rule 2): the stored answer with no AI call; or, while the
	 * first request still runs, a wait of up to 10 s for it; or, when the first was cut or failed after
	 * reaching the provider, a new answer.
	 *
	 * Bounds (D10, D12, audit H1): every repeat counts against its own limit (repeat_minute, 20 a
	 * minute per conversation and per IP); at most REPEATS_MAX repeats per request_id; one waiter per
	 * request_id (a second concurrent repeat is `busy` at once). Returning the stored answer or waiting
	 * is free; a repeat that calls the AI counts as a full ask: the budget, the ask limits and the site
	 * breaker (refunded when the provider is never reached).
	 *
	 * @param \WP_REST_Request     $request      Request.
	 * @param array<string, mixed> $conversation Conversation row.
	 * @param array<string, mixed> $question     The visitor message the first request stored.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function repeat( \WP_REST_Request $request, array $conversation, array $question ) {
		$id         = (int) $conversation['id'];
		$request_id = (string) $request['_request_id'];
		$uuid       = strtolower( (string) $request['uuid'] );
		$ip         = Rate_Limiter::client_ip();
		$hit        = Rate_Limiter::hit_all( array_merge( array( array( 'repeat_minute', 'c:' . $uuid ) ), Rate_Limiter::ip_hits( 'repeat_ip_minute', $ip ) ) );
		if ( $hit['wait'] > 0 ) {
			return self::rate_limited( $hit['wait'], 'busy' );
		}
		if ( Repository::counter_add( 'repeat:' . $request_id, DAY_IN_SECONDS )['n'] > self::REPEATS_MAX ) {
			return self::busy();
		}
		$answer = $this->repo->by_request( $id, $request_id, 'ai' );
		$waited = false;
		if ( ! $answer && Repository::counter_get( self::running( $request_id ) ) > 0 ) {
			$waiter = 'repeat_wait:' . $request_id;
			if ( Repository::counter_add( $waiter, self::REPEAT_WAIT + 5 )['n'] > 1 ) {
				Repository::counter_refund( $waiter );
				return self::busy(); // D10: one waiter per request_id holds a worker, not one per repeat.
			}
			try {
				/**
				 * Filters how long a repeated request waits for the first one, in seconds (tests use less).
				 *
				 * @param float $seconds Seconds (contract: 10).
				 */
				$deadline = microtime( true ) + (float) \P21\Flareo\Hooks::filter( 'repeat_wait', (float) self::REPEAT_WAIT );
				do {
					usleep( self::REPEAT_POLL_US ); // At most 4 polls a second (C4).
					$answer = $this->repo->by_request( $id, $request_id, 'ai' );
				} while ( ! $answer && microtime( true ) < $deadline && Repository::counter_get( self::running( $request_id ) ) > 0 );
				$waited = ! $answer && Repository::counter_get( self::running( $request_id ) ) > 0;
			} finally {
				Repository::counter_refund( $waiter );
			}
		}
		if ( $answer ) {
			return $this->replay( $request, $conversation, $answer );
		}
		// Generate again. A timed-out wait takes its own conversation slot (the first still holds one);
		// the IP and site slots still bound it.
		$slots = new Ask_Slots();
		if ( ! $slots->acquire( $uuid . ( $waited ? ':' . $request_id : '' ), Rate_Limiter::ip_keys( $ip ) ) ) {
			return self::busy();
		}
		$this->slots = $slots;
		try {
			$budget = Usage::budget_wait();
			if ( $budget > 0 ) {
				return self::budget_reached( $budget );
			}
			// D12 (audit H1): a repeat that calls the AI counts as a full ask, so a cut stream never
			// gives free answers.
			$hits = self::ask_hits( $uuid, $ip );
			$hit  = Rate_Limiter::hit_all( $hits );
			if ( $hit['wait'] > 0 ) {
				return self::rate_limited( $hit['wait'], str_ends_with( $hit['name'], '_day' ) ? 'day' : 'hour' );
			}
			return $this->generate(
				$request,
				$conversation,
				$question,
				static function ( Answerer $answerer ) use ( $hits ): void {
					if ( ! $answerer->aborted() && ! $answerer->reached_provider() ) {
						Rate_Limiter::refund_all( $hits );
					}
				}
			);
		} finally {
			$this->cleanup();
		}
	}

	/**
	 * Answer a stored question, as a stream or as JSON, and store the answer once per request_id.
	 *
	 * @param \WP_REST_Request     $request      Request.
	 * @param array<string, mixed> $conversation Conversation row.
	 * @param array<string, mixed> $question     The stored visitor message.
	 * @param callable|null        $on_fail      Gets the Answerer when no answer came (before a stream ends).
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function generate( \WP_REST_Request $request, array $conversation, array $question, ?callable $on_fail ) {
		$this->running = self::running( (string) $request['_request_id'] );
		Repository::counter_add( $this->running, self::RUNNING_TTL ); // Lets a repeat know to wait.
		try {
			$conversation['question_id'] = (int) $question['id'];
			$answerer                    = new Answerer( $this->repo );
			if ( self::wants_stream( $request ) ) {
				return $this->ask_stream( $request, $conversation, $answerer, $on_fail );
			}
			$answer = $answerer->answer( $conversation );
			if ( is_wp_error( $answer ) ) {
				if ( $on_fail ) {
					$on_fail( $answerer );
				}
				return self::ask_error( $answer );
			}
			return self::response( $this->store_answer( $conversation, (string) $request['_request_id'], $answer ) );
		} finally {
			$this->cleanup();
		}
	}

	/**
	 * Release the answer slots and the "being answered" mark. A stream calls it before it exits
	 * (exit skips `finally`); it is safe to call twice.
	 */
	private function cleanup(): void {
		if ( '' !== $this->running ) {
			Repository::counter_delete( $this->running );
			$this->running = '';
		}
		if ( $this->slots ) {
			$this->slots->release();
			$this->slots = null;
		}
	}

	/**
	 * After a failed first answer: a question that never reached the provider is forgotten and its
	 * limits refunded (§10b), so "Try again" starts clean. One that reached it (it was counted) stays,
	 * so a retry with the same request_id neither stores nor counts it again; without a client
	 * request_id (an older widget) it is forgotten as before, so a retry does not repeat it. A cut
	 * stream keeps it too: its tokens were used.
	 *
	 * @param array<string, mixed>              $question    The stored visitor message.
	 * @param list<array{0: string, 1: string}> $hits        The limit hits of this request.
	 * @param bool                              $from_client Whether the widget sent the request_id.
	 * @param Answerer                          $answerer    The answerer that failed.
	 */
	private function after_failure( array $question, array $hits, bool $from_client, Answerer $answerer ): void {
		if ( $answerer->aborted() ) {
			return;
		}
		if ( ! $answerer->reached_provider() ) {
			$this->repo->delete_message( (int) $question['id'] );
			Rate_Limiter::refund_all( $hits );
			return;
		}
		if ( ! $from_client ) {
			$this->repo->delete_message( (int) $question['id'] );
		}
	}

	/**
	 * Whether the client asked for a stream (§8.3): `Accept: text/event-stream`.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private static function wants_stream( \WP_REST_Request $request ): bool {
		return str_contains( strtolower( (string) $request->get_header( 'accept' ) ), 'text/event-stream' );
	}

	/**
	 * /ask as a stream (contract §1.4.1): start, sources, delta…, then done (the JSON answer's shape) or
	 * error. Checks that fail before the provider call stay normal JSON errors. When the visitor leaves
	 * (`connection_aborted()` after a flush), the provider stream is cut, the tokens used are recorded
	 * and no answer is stored (rule 3).
	 *
	 * @param \WP_REST_Request     $request      Request.
	 * @param array<string, mixed> $conversation Conversation row (with question_id).
	 * @param Answerer             $answerer     The answerer.
	 * @param callable|null        $on_fail      Gets the Answerer when no answer came.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function ask_stream( \WP_REST_Request $request, array $conversation, Answerer $answerer, ?callable $on_fail ) {
		$sse        = new Sse();
		$opened     = false;
		$request_id = (string) $request['_request_id'];
		$answer     = $answerer->stream(
			$conversation,
			static function () use ( $sse, &$opened, $conversation, $request_id ): void {
				$sse->open();
				$opened = true;
				$sse->event(
					'start',
					array(
						'conversation' => (string) $conversation['uuid'],
						'request_id'   => $request_id,
					)
				);
			},
			static function ( string $text ) use ( $sse ): void {
				$sse->event( 'delta', array( 'text' => $text ) );
			},
			static function () use ( $sse ): void {
				$sse->maybe_ping();
			},
			static function ( array $sources ) use ( $sse ): void {
				$sse->event( 'sources', array( 'items' => $sources ) ); // W7: before the first delta.
			},
			static fn(): bool => $sse->aborted()
		);

		if ( is_wp_error( $answer ) ) {
			if ( $on_fail ) {
				$on_fail( $answerer );
			}
			if ( ! $opened ) {
				return self::ask_error( $answer ); // Before the stream: a normal JSON error.
			}
			if ( 'aborted' !== $answer->get_error_code() ) {
				$error = self::ask_error( $answer );
				$data  = (array) $error->get_error_data();
				unset( $data['status'] );
				$sse->event(
					'error',
					array(
						'code'    => $error->get_error_code(),
						'message' => $error->get_error_message(),
						'data'    => $data + array( 'retryable' => true ),
					)
				);
			}
			$this->cleanup();
			$sse->close();
			return new \WP_REST_Response( null, 200 ); // Only reached when a test captures the stream.
		}
		$sse->event( 'done', $this->store_answer( $conversation, $request_id, $answer ) );
		$this->cleanup();
		$sse->close();
		return new \WP_REST_Response( null, 200 ); // Only reached when a test captures the stream.
	}

	/**
	 * A stored answer again (rule 2): JSON, or a one-shot stream (start, sources, one delta, done).
	 *
	 * @param \WP_REST_Request     $request      Request.
	 * @param array<string, mixed> $conversation Conversation row.
	 * @param array<string, mixed> $message      The stored AI message.
	 * @return \WP_REST_Response
	 */
	private function replay( \WP_REST_Request $request, array $conversation, array $message ): \WP_REST_Response {
		$reply = $this->reply( $conversation, (string) $request['_request_id'], $message );
		if ( ! self::wants_stream( $request ) ) {
			return self::response( $reply );
		}
		$sse = new Sse();
		$sse->open();
		$sse->event(
			'start',
			array(
				'conversation' => $reply['conversation'],
				'request_id'   => $reply['request_id'],
			)
		);
		$sse->event( 'sources', array( 'items' => $reply['sources'] ) );
		$sse->event( 'delta', array( 'text' => $reply['text'] ) );
		$sse->event( 'done', $reply );
		$this->cleanup();
		$sse->close();
		return new \WP_REST_Response( null, 200 ); // Only reached when a test captures the stream.
	}

	/**
	 * Store an AI answer once per request_id (rule 4) and shape the reply. When another request for
	 * the same id stored first, this answer is dropped (its usage was recorded) and that one returned.
	 *
	 * @param array<string, mixed> $conversation Conversation row.
	 * @param string               $request_id   Request id.
	 * @param array<string, mixed> $answer       From Answerer.
	 * @return array<string, mixed>
	 */
	private function store_answer( array $conversation, string $request_id, array $answer ): array {
		$id      = (int) $conversation['id'];
		$message = $this->repo->add_message_once(
			$id,
			'ai',
			$answer['body'],
			$request_id,
			$answer['meta'] + array(
				'answered'          => $answer['answered'],
				'handoff_requested' => (bool) ( $answer['handoff'] ?? false ),
				// What a repeat of this request_id returns without an AI call.
				'reply'             => array(
					'links'   => $answer['links'],
					'sources' => (array) ( $answer['sources'] ?? array() ),
					'cited'   => (array) ( $answer['cited'] ?? array() ),
					'usage'   => (array) ( $answer['usage'] ?? array() ),
				),
			)
		);
		$message = $message ?? $this->repo->by_request( $id, $request_id, 'ai' );
		return $this->reply( $conversation, $request_id, (array) $message );
	}

	/**
	 * The JSON reply (contract §1.4.2), also the stream's `done`.
	 *
	 * @param array<string, mixed> $conversation Conversation row.
	 * @param string               $request_id   Request id.
	 * @param array<string, mixed> $message      The stored AI message.
	 * @return array<string, mixed>
	 */
	private function reply( array $conversation, string $request_id, array $message ): array {
		$meta  = (array) ( $message['meta'] ?? array() );
		$reply = (array) ( $meta['reply'] ?? array() );
		$usage = (array) ( $reply['usage'] ?? array() );
		return array(
			'conversation'      => (string) $conversation['uuid'],
			'request_id'        => $request_id,
			'text'              => (string) ( $message['body'] ?? '' ),
			'sources'           => array_values( (array) ( $reply['sources'] ?? array() ) ),
			'cited'             => array_values( (array) ( $reply['cited'] ?? array() ) ),
			'message'           => array(
				'id'     => (int) ( $message['id'] ?? 0 ),
				'sender' => 'ai',
				'body'   => (string) ( $message['body'] ?? '' ),
				'links'  => array_values( (array) ( $reply['links'] ?? array() ) ),
			),
			'answered'          => (bool) ( $meta['answered'] ?? false ),
			'handoff_requested' => (bool) ( $meta['handoff_requested'] ?? false ), // §8.7: offer a human under this reply.
			'can_handoff'       => (bool) Settings::get( 'human_enabled' ),
			'usage'             => array(
				'tokens_in'  => (int) ( $usage['tokens_in'] ?? 0 ),
				'tokens_out' => (int) ( $usage['tokens_out'] ?? 0 ),
				'cost_est'   => (float) ( $usage['cost_est'] ?? 0 ),
			),
		);
	}

	/**
	 * An Answerer error as one of the fixed /ask codes (contract §1.5).
	 *
	 * @param \WP_Error $error From Answerer or a provider.
	 */
	public static function ask_error( \WP_Error $error ): \WP_Error {
		$code   = $error->get_error_code();
		$data   = (array) $error->get_error_data();
		$reason = (string) ( $data['reason'] ?? '' );
		if ( 'ai_unavailable' === $code && in_array( $reason, self::NO_PROVIDER, true ) ) {
			return new \WP_Error(
				'no_provider',
				__( 'The AI cannot answer right now. You can still reach the team.', 'flareo' ),
				array(
					'status' => 503,
					'reason' => $reason,
				)
			);
		}
		if ( 'ai_refused' === $code ) {
			return new \WP_Error(
				'blocked',
				__( "I can't help with that here.", 'flareo' ),
				array(
					'status' => 403,
					'reason' => 'ai_refused',
				)
			);
		}
		if ( in_array( $code, array( 'no_provider', 'blocked', 'provider_error', 'aborted', 'no_question' ), true ) ) {
			return $error;
		}
		// A key the provider refuses, a bad request, or a redirect (never followed with the key, D13)
		// will fail again the same way.
		$fatal = (bool) preg_match( '/^status_(400|401|403|404|3\d\d)$/', $reason );
		return new \WP_Error(
			'provider_error',
			__( 'The AI could not answer. Please try again.', 'flareo' ),
			array(
				'status'    => 502,
				'retryable' => ! $fatal,
				'provider'  => (string) Settings::get( 'provider' ),
				'reason'    => '' !== $reason ? $reason : $code,
			)
		);
	}

	/**
	 * Counter name that marks a request_id as being answered.
	 *
	 * @param string $request_id Request id.
	 */
	private static function running( string $request_id ): string {
		return 'ask_run:' . $request_id;
	}

	/**
	 * Whether a string is a lowercase UUID v4.
	 *
	 * @param string $id Id.
	 */
	private static function is_uuid4( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id );
	}

	/**
	 * POST /conversations/{uuid}/handoff (release 1: email only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handoff( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'human_enabled' ) ) {
			return new \WP_Error( 'human_unavailable', __( 'Contact by email is switched off.', 'flareo' ), array( 'status' => 403 ) );
		}
		// Honeypot (§10): a bot that fills every field gets the normal answer and nothing is sent.
		if ( '' !== trim( (string) $request['website'] ) ) {
			return self::response( array( 'status' => 'emailed' ) );
		}

		$existing = $request['_conversation'];
		if ( is_array( $existing ) && 'closed' === $existing['status'] ) {
			return new \WP_Error( 'closed', __( 'This conversation is closed. Start a new one.', 'flareo' ), array( 'status' => 409 ) );
		}
		$name  = Mailer::clean_name( sanitize_text_field( (string) $request['name'] ) );
		$email = sanitize_email( Mailer::clean_line( (string) $request['email'] ) );
		$text  = self::clean_text( (string) $request['text'] );
		if ( '' === $name ) {
			return self::invalid( 'name', __( 'Please enter your name.', 'flareo' ) );
		}
		if ( ! is_email( $email ) ) {
			return self::invalid( 'email', __( 'Please enter a valid email address.', 'flareo' ) );
		}
		$error = self::check_text( $text );
		if ( $error ) {
			return $error;
		}
		// Idempotency (§8, v1.7.1). A widget without a key (older build) gets one made here: it still
		// sends once, and a second handoff on the conversation answers 409.
		$key = strtolower( trim( (string) $request['idempotency_key'] ) );
		if ( '' === $key ) {
			$key = wp_generate_uuid4();
		} elseif ( ! wp_is_uuid( $key ) ) {
			return self::invalid( 'idempotency_key', __( 'The request key is not valid.', 'flareo' ) );
		}
		if ( is_array( $existing ) ) {
			$prior = $this->handoff_result( (int) $existing['id'], $key );
			if ( $prior ) {
				return $prior;
			}
		}
		$ip      = Rate_Limiter::client_ip();
		$checked = Turnstile::check( (string) $request['turnstile_token'], $ip );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$outage  = Turnstile::UNREACHABLE === $checked;
		$ip_hits = Rate_Limiter::ip_hits( 'handoff_ip', $ip );
		if ( $outage ) {
			// Cloudflare is down (§10b): the handoff is accepted, but with 1 per hour per IP.
			$ip_hits = array_merge( $ip_hits, Rate_Limiter::ip_hits( 'handoff_ip_unreachable', $ip ) );
		}
		$hit = Rate_Limiter::hit_all( $ip_hits );
		if ( $hit['wait'] > 0 ) {
			return self::rate_limited( $hit['wait'] );
		}
		// Site-wide cap (§10b): a flood from many IPs can't fill the support inbox.
		if ( Rate_Limiter::hit( 'handoff_global_hour', 'global' ) > 0 ) {
			Rate_Limiter::refund_all( $ip_hits );
			return new \WP_Error( 'handoff_busy', __( 'Our inbox is busy, try again later.', 'flareo' ), array( 'status' => 503 ) );
		}
		$conversation = $this->conversation_for( $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		$id = (int) $conversation['id'];

		// Check and claim in one statement: only one request per conversation gets past this line.
		$now = Repository::now();
		if ( ! $this->repo->claim_handoff(
			$id,
			$key,
			array(
				'mode'          => 'human',
				'status'        => 'emailed',
				'visitor_name'  => $name,
				'visitor_email' => $email,
				'handoff_at'    => $now,
				'email_status'  => 'sending',
			)
		) ) {
			return $this->handoff_result( $id, $key ) ?? new \WP_Error( 'handoff_failed', __( 'Please try again.', 'flareo' ), array( 'status' => 500 ) );
		}

		$this->repo->add_message(
			$id,
			'visitor',
			$text,
			$outage ? array(
				'handoff'   => true,
				'turnstile' => 'unreachable',
			) : array( 'handoff' => true )
		);
		$sent = ( new Mailer() )->send_handoff( $conversation, $name, $email, $text, $this->repo->messages( $id ) );
		// Stored either way (§10a): a failed email is marked, shown in Conversations with Retry send
		// and an admin notice; the visitor's message is safe, so "we got your message" stays true.
		$this->repo->update(
			$id,
			array(
				'emailed_at'   => $sent ? Repository::now() : null,
				'email_status' => $sent ? 'sent' : 'failed',
			)
		);
		$this->repo->add_message(
			$id,
			'system',
			sprintf(
			/* translators: %s: the visitor's email address. */
				__( 'Sent. The site team has your message, and any reply will go to %s.', 'flareo' ),
				$email
			)
		);

		return self::response(
			array(
				'status'       => 'emailed',
				'email_status' => $sent ? 'sent' : 'failed',
			)
		);
	}

	/**
	 * The stored handoff result when this conversation already handed off: the same key gets it back
	 * (200, nothing sent again), another key gets 409 already_handed_off with it. Null when the
	 * conversation has not handed off yet.
	 *
	 * @param int    $id  Conversation id.
	 * @param string $key Idempotency key of this request.
	 * @return \WP_REST_Response|\WP_Error|null
	 */
	private function handoff_result( int $id, string $key ) {
		$this->repo->fail_stale_sending();
		$row = $this->repo->find( $id );
		if ( ! $row || ( empty( $row['handoff_key'] ) && empty( $row['handoff_at'] ) ) ) {
			return null;
		}
		$stored = array(
			'status'       => (string) $row['status'],
			'email_status' => (string) ( $row['email_status'] ?? '' ),
		);
		// A handoff from before the key existed (schema v2) has no key: any new key is a second handoff.
		if ( '' !== (string) $row['handoff_key'] && hash_equals( (string) $row['handoff_key'], $key ) ) {
			return self::response( $stored );
		}
		// data.status is the HTTP code (WordPress), so the stored result goes under data.result.
		return new \WP_Error(
			'already_handed_off',
			__( 'This conversation was already sent to the team.', 'flareo' ),
			array(
				'status' => 409,
				'result' => $stored,
			)
		);
	}

	/**
	 * Visitor text: plain, trimmed, line breaks kept.
	 *
	 * @param string $text Text.
	 */
	private static function clean_text( string $text ): string {
		return trim( sanitize_textarea_field( $text ) );
	}

	/**
	 * Empty or too long text is a 400.
	 *
	 * @param string $text Clean text.
	 */
	private static function check_text( string $text ): ?\WP_Error {
		if ( '' === $text ) {
			return self::invalid( 'text', __( 'Please type a message.', 'flareo' ) );
		}
		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			return new \WP_Error(
				'too_long',
				/* translators: %d: maximum characters. */
				sprintf( __( 'Please keep your message under %d characters.', 'flareo' ), self::MAX_TEXT ),
				array(
					'status' => 400,
					'max'    => self::MAX_TEXT,
				)
			);
		}
		return null;
	}

	/**
	 * A 400 for a field.
	 *
	 * @param string $field   Field.
	 * @param string $message Message.
	 */
	private static function invalid( string $field, string $message ): \WP_Error {
		return new \WP_Error(
			'invalid_' . $field,
			$message,
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * A 429 with retry_after (seconds, also sent as a Retry-After header) and scope (§8.1).
	 *
	 * @param int    $seconds Seconds to wait.
	 * @param string $scope   hour|day: which window is full.
	 */
	private static function rate_limited( int $seconds, string $scope = 'hour' ): \WP_Error {
		return new \WP_Error(
			'rate_limited',
			__( 'Too many messages. Please wait a moment.', 'flareo' ),
			array(
				'status'      => 429,
				'retry_after' => max( 1, $seconds ),
				'scope'       => $scope,
			)
		);
	}

	/**
	 * A 403 for a wrong token (also for an unknown uuid: never says whether it exists).
	 */
	private static function forbidden(): \WP_Error {
		return new \WP_Error( 'bad_token', __( 'This conversation belongs to someone else.', 'flareo' ), array( 'status' => 403 ) );
	}

	/**
	 * A 429 busy (contract §1.5, Q2): no answer slot free right now (§10b). Nothing was stored or
	 * counted; the widget retries once after 5 s with the same request_id.
	 */
	private static function busy(): \WP_Error {
		return new \WP_Error(
			'rate_limited',
			__( 'The chatbot is busy. Try again in a few seconds.', 'flareo' ),
			array(
				'status'      => 429,
				'retry_after' => 5,
				'scope'       => 'busy',
			)
		);
	}

	/**
	 * A 429 budget_reached (W12): this month's estimated cost reached the owner's cap.
	 *
	 * @param int $seconds Seconds until the 1st of next month, UTC.
	 */
	private static function budget_reached( int $seconds ): \WP_Error {
		return new \WP_Error(
			'budget_reached',
			__( 'The chatbot has reached its limit for this month. You can still reach the team.', 'flareo' ),
			array(
				'status'      => 429,
				'retry_after' => $seconds,
				'scope'       => 'site_month',
			)
		);
	}

	/**
	 * Whether a URL is an http(s) page of this site: its host is the home URL's host, with or without
	 * a leading "www.".
	 *
	 * @param string $url URL.
	 */
	public static function on_site( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$bare = static fn( string $host ): string => (string) preg_replace( '/^www\./', '', strtolower( $host ) );
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return '' !== $home && $bare( (string) ( $parts['host'] ?? '' ) ) === $bare( $home );
	}

	/**
	 * The site's host for the widget's link check (§10b): bare host, with the port only when it is
	 * not the default one.
	 */
	public static function site_host(): string {
		$parts = wp_parse_url( home_url() );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port  = (int) ( $parts['port'] ?? 0 );
		$https = 'https' === ( $parts['scheme'] ?? '' );
		return ( $port > 0 && ( $https ? 443 : 80 ) !== $port ) ? $host . ':' . $port : $host;
	}

	/**
	 * A JSON response that no cache keeps.
	 *
	 * @param array<string, mixed> $data   Data.
	 * @param int                  $status Status.
	 */
	private static function response( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Hooks for every response of the namespace, errors included: no caching, Retry-After on 429.
	 */
	public static function hooks(): void {
		add_filter(
			'rest_post_dispatch',
			static function ( $response, $server, $request ) {
				if ( $response instanceof \WP_REST_Response && $request instanceof \WP_REST_Request && str_starts_with( $request->get_route(), '/' . self::NAMESPACE . '/' ) ) {
					if ( ! isset( $response->get_headers()['Cache-Control'] ) ) {
						$response->header( 'Cache-Control', 'no-store, private' );
					}
					$data = $response->get_data();
					if ( 429 === $response->get_status() && is_array( $data ) && isset( $data['data']['retry_after'] ) ) {
						$response->header( 'Retry-After', (string) (int) $data['data']['retry_after'] );
					}
				}
				return $response;
			},
			10,
			3
		);
	}
}
