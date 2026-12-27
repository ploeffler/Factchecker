<?php
/**
 * OpenHands (Cloud or self-hosted) through the V1 app-server API.
 *
 * On initialisation the plugin creates one sandbox and one long-lived
 * "anchor" conversation on it. Every check is a message to that anchor
 * conversation; the plugin reads the agent's reply from the event log.
 * API shape as documented in ploeffler/GhostWriter docs/openhands-api-notes.md.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Connection;
use Factchecker\Connectors\Repository as ConnectorRepository;
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * OpenHands provider with sandbox and anchor conversation.
 */
final class OpenHands extends Base {

	use OpenHandsJobs;

	public const OPT_SANDBOX      = 'factchecker_openhands_sandbox_id';
	public const OPT_CONVERSATION = 'factchecker_openhands_conversation_id';
	public const OPT_UI_URL       = 'factchecker_openhands_ui_url';
	public const OPT_ALLOWED      = 'factchecker_openhands_allowed';
	public const OPT_STARTS       = 'factchecker_openhands_starts';
	public const OPT_CREDITS      = 'factchecker_openhands_credits';
	public const OPT_MODEL        = 'factchecker_openhands_model';

	public const OPT_PENDING = 'factchecker_openhands_pending';

	/** States of the wake-up at run start, see Warmup. */
	public const WAKE_RUNNING  = 'running';
	public const WAKE_SLEEPING = 'sleeping';
	public const WAKE_STARTING = 'starting';
	public const WAKE_MISSING  = 'missing';

	/** Most sessions that may run at the same time; a new start waits until one ends. */
	public const MAX_RUNNING = 5;
	/** Pages of the session search that are read at most (100 sessions per page). */
	private const SEARCH_PAGES = 10;

	/** Seconds the agent may stay silent after a non-JSON message before a correction is requested. */
	private const GRACE = 60;
	/** Poll intervals in seconds; the last one repeats. */
	private const INTERVALS = array( 5, 10, 30, 60 );
	private const START_MIN = 60;
	private const IDLE_MIN  = 60;
	private const IDLE_MAX  = 1800;
	/** Seconds one call of the wake-up at run start may take; it runs before the stages. */
	private const WAKE_TIMEOUT = 10;

	/**
	 * Test hooks: replace sleeping and the clock.
	 *
	 * @var callable|null
	 */
	public static $sleeper = null;
	/**
	 * Test hook: clock returning a Unix time.
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	/** {@inheritDoc} */
	public static function id(): string {
		return 'openhands';
	}

	/** {@inheritDoc} */
	public static function label(): string {
		return 'OpenHands';
	}

	/** {@inheritDoc} */
	public static function fields(): array {
		return array(
			'base_url'      => array( __( 'Server URL', 'cross-source-fact-check' ), 'url', 'https://app.all-hands.dev' ),
			'api_key'       => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'llm_model'     => array( __( 'Model as provider/model (empty = account default). A change applies at the next "Initialize"; a running base session keeps its model.', 'cross-source-fact-check' ), 'text', '' ),
			'tools'         => array(
				__( 'Tools: let the agent use the connectors set up in OpenHands (applies to the next "Initialize")', 'cross-source-fact-check' ),
				'select',
				'0',
				array(
					'0' => __( 'Off (no tools)', 'cross-source-fact-check' ),
					'1' => __( 'On', 'cross-source-fact-check' ),
				),
			),
			'start_timeout' => array(
				__( 'Waiting time for the start of sandbox and anchor conversation', 'cross-source-fact-check' ),
				'select',
				'180',
				array(
					'120' => __( '2 minutes', 'cross-source-fact-check' ),
					'180' => __( '3 minutes (default)', 'cross-source-fact-check' ),
					'300' => __( '5 minutes', 'cross-source-fact-check' ),
					'600' => __( '10 minutes', 'cross-source-fact-check' ),
				),
			),
			'idle_timeout'  => array(
				__( 'Waiting time for an answer without any sign of life in the event log (it restarts with every new event)', 'cross-source-fact-check' ),
				'select',
				'600',
				array(
					'300'  => __( '5 minutes', 'cross-source-fact-check' ),
					'600'  => __( '10 minutes (default)', 'cross-source-fact-check' ),
					'900'  => __( '15 minutes', 'cross-source-fact-check' ),
					'1800' => __( '30 minutes', 'cross-source-fact-check' ),
				),
			),
		);
	}

	/** {@inheritDoc} */
	public static function paid(): bool {
		return false;
	}

	/** {@inheritDoc} */
	public static function external_service(): array {
		return array(
			'name'        => 'OpenHands (https://app.all-hands.dev ' . __( 'or your own server', 'cross-source-fact-check' ) . ')',
			'purpose'     => __( 'Checks and grouping decisions by an agent in a sandbox conversation.', 'cross-source-fact-check' ),
			'data'        => __( 'Titles and texts of the reports of an event, sent to a sandbox conversation in your account.', 'cross-source-fact-check' ),
			'terms_url'   => 'https://openhands.dev/tos',
			'privacy_url' => 'https://openhands.dev/privacy',
		);
	}

	/** {@inheritDoc} */
	public static function legacy(): ?Connection {
		return self::legacy_connection();
	}

	/** {@inheritDoc} */
	public function status( Connection $c ): Status {
		$self = new self( $c );
		return $self->run_status(
			function () use ( $self ): array {
				$me = Http::ok( 'GET', $self->base() . '/api/v1/users/me', $self->headers(), null, 8 );
				$id = (string) get_option( self::OPT_CONVERSATION, '' );
				if ( '' === $id ) {
					throw new AiException( esc_html__( 'Key valid. Sandbox and anchor conversation are missing: click "Initialize".', 'cross-source-fact-check' ) );
				}
				$conversation = $self->conversation( $id );
				if ( null === $conversation ) {
					throw new AiException( esc_html__( 'The anchor conversation no longer exists. Please initialize again.', 'cross-source-fact-check' ) );
				}
				$self->starts();
				$own = ! str_contains( $self->base(), 'all-hands.dev' );
				if ( ! $own ) {
					$self->credits();
				}
				return array(
					'account' => is_array( $me ) ? (string) ( $me['email'] ?? $me['login'] ?? $me['name'] ?? '' ) : null,
					'model'   => '' !== $self->model() ? $self->model() : null,
					'quota'   => $own ? $self->own_quota( true ) : $self->own_quota(),
				);
			}
		);
	}

	/**
	 * Sandbox starts today from GET /api/quota/status. The answer is kept for the tab,
	 * so the counter shows the last known value without a request of its own. The day is
	 * stored with the numbers: starts of an earlier day are never carried over.
	 *
	 * @param int $timeout Seconds.
	 * @return array{daily_limit:int,used_today:int,remaining:int,reset_at:string,fetched_at:int,day:string}|null
	 */
	public function starts( int $timeout = 8 ): ?array {
		try {
			list( $status, $data ) = Http::request( 'GET', $this->base() . '/api/quota/status', $this->headers(), null, $timeout );
		} catch ( AiException $e ) {
			return null;
		}
		if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
			return null;
		}
		$limit = isset( $data['daily_limit'] ) && is_numeric( $data['daily_limit'] ) ? (int) $data['daily_limit'] : null;
		$used  = isset( $data['used_today'] ) && is_numeric( $data['used_today'] ) ? (int) $data['used_today'] : null;
		if ( null === $limit || null === $used ) {
			return null;
		}
		$remaining = isset( $data['remaining'] ) && is_numeric( $data['remaining'] ) ? (int) $data['remaining'] : $limit - $used;
		$starts    = array(
			'daily_limit' => $limit,
			'used_today'  => $used,
			'remaining'   => max( 0, $remaining ),
			'reset_at'    => is_string( $data['reset_at'] ?? null ) ? (string) $data['reset_at'] : '',
			'fetched_at'  => self::now(),
			'day'         => gmdate( 'Y-m-d' ),
		);
		update_option( self::OPT_STARTS, $starts, false );
		return $starts;
	}

	/**
	 * Last known sandbox starts of today from the stored answer; null when the stored
	 * numbers belong to an earlier day.
	 *
	 * @return array{daily_limit:int,used_today:int,remaining:int,reset_at:string,fetched_at:int,day:string}|null
	 */
	public static function starts_stored(): ?array {
		$starts = get_option( self::OPT_STARTS, null );
		if ( ! is_array( $starts ) || ! isset( $starts['daily_limit'], $starts['used_today'], $starts['remaining'] ) ) {
			return null;
		}
		return ( $starts['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? $starts : null;
	}

	/**
	 * Credit balance in USD from GET /api/billing/credits. The last known value is kept
	 * for the tab; a failed read returns null and leaves the stored value untouched.
	 *
	 * @param int $timeout Seconds.
	 * @return array{usd:float,fetched_at:int}|null
	 */
	public function credits( int $timeout = 8 ): ?array {
		try {
			list( $status, $data ) = Http::request( 'GET', $this->base() . '/api/billing/credits', $this->headers(), null, $timeout );
		} catch ( AiException $e ) {
			return null;
		}
		if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
			return null;
		}
		// The API names the amount "credits", "balance" or "remaining" depending on the account.
		$usd = null;
		foreach ( array( 'credits', 'balance', 'remaining' ) as $field ) {
			if ( isset( $data[ $field ] ) && is_numeric( $data[ $field ] ) ) {
				$usd = (float) $data[ $field ];
				break;
			}
		}
		if ( null === $usd ) {
			return null;
		}
		$credits = array(
			'usd'        => $usd,
			'fetched_at' => self::now(),
		);
		update_option( self::OPT_CREDITS, $credits, false );
		return $credits;
	}

	/**
	 * Last known credit balance from the stored answer.
	 *
	 * @return array{usd:float,fetched_at:int}|null
	 */
	public static function credits_stored(): ?array {
		$credits = get_option( self::OPT_CREDITS, null );
		return is_array( $credits ) && isset( $credits['usd'] ) ? $credits : null;
	}

	/**
	 * Model that was handed over at the last start, or null when no start has recorded one yet.
	 * An empty string means the start used the account default.
	 */
	public static function model_started(): ?string {
		$model = get_option( self::OPT_MODEL, null );
		return is_string( $model ) ? $model : null;
	}

	/**
	 * Counts the sandbox that was just created, so the tab does not show the number from before the start.
	 */
	private static function count_start(): void {
		$starts = self::starts_stored();
		if ( null === $starts ) {
			return;
		}
		$starts['used_today'] = (int) $starts['used_today'] + 1;
		$starts['remaining']  = max( 0, (int) $starts['remaining'] - 1 );
		$starts['fetched_at'] = self::now();
		update_option( self::OPT_STARTS, $starts, false );
	}

	/**
	 * Instructions sent once when the anchor conversation starts.
	 *
	 * @param bool                                                  $tools   Tools switched on.
	 * @param array<int,array{name:string,tools:string[]}>|null     $allowed Connectors the agent may use (null = every one set up in OpenHands, empty = none).
	 */
	public static function anchor_prompt( bool $tools = false, ?array $allowed = null ): string {
		$prompt = 'You are the checking service of the WordPress plugin Factchecker. In this conversation, checking tasks arrive one after another. '
			. 'Each task starts with a task ID and contains instructions, source texts and a JSON schema. '
			. 'Answer every task with exactly one message that contains only a JSON object following the schema. ';
		if ( $tools && ( null === $allowed || $allowed ) ) {
			$prompt .= 'You may use the tools of the connected services (MCP) to look things up, but create no files and run no code. ';
			if ( $allowed ) {
				$names = array();
				foreach ( $allowed as $entry ) {
					$names[] = sprintf( '"%1$s" (tools: %2$s)', $entry['name'], implode( ', ', $entry['tools'] ) );
				}
				$prompt .= 'Use only these connected services and only these tools: ' . implode( '; ', $names ) . '. Use no other service or tool. ';
			}
			return $prompt . 'Quotes in your answer must come word for word from the source texts of the task; what you find elsewhere is only a hint and never evidence. '
				. 'Confirm these instructions now with {"ready": true}.';
		}
		return $prompt . 'Use no tools, create no files and open no web pages. Confirm these instructions now with {"ready": true}.';
	}

	/**
	 * Connectors the agent may use: the ones assigned to this connection that are switched on and allow tools.
	 * OpenHands keeps the servers and tokens itself, so this is a permission told to the agent (and shown in the
	 * backend), not a setting the plugin can enforce there. Null when none is assigned (the agent may use everything set up in OpenHands).
	 *
	 * @return array<int,array{name:string,tools:string[]}>|null
	 */
	public function allowed_connectors(): ?array {
		$assigned = ConnectorRepository::assigned( $this->connection );
		if ( ! $assigned ) {
			return null;
		}
		$out = array();
		foreach ( $assigned as $k ) {
			if ( $k->enabled && $k->allowed() ) {
				$out[] = array(
					'name'  => '' !== $k->name ? $k->name : $k->label,
					'tools' => $k->allowed(),
				);
			}
		}
		return $out;
	}

	/**
	 * Whether the permission changed since the last "Initialize" (the instructions are sent only once).
	 */
	public function permission_changed(): bool {
		if ( '' === (string) get_option( self::OPT_CONVERSATION, '' ) ) {
			return false;
		}
		return (string) get_option( self::OPT_ALLOWED, '' ) !== self::signature( $this->allowed_connectors() );
	}

	/**
	 * Short text that identifies a permission list.
	 *
	 * @param array<int,array{name:string,tools:string[]}>|null $allowed Permission.
	 */
	private static function signature( ?array $allowed ): string {
		return null === $allowed ? 'all' : md5( (string) wp_json_encode( $allowed ) );
	}

	/**
	 * API base without trailing slash.
	 */
	private function base(): string {
		return untrailingslashit( $this->setting( 'base_url' ) );
	}

	/**
	 * Request headers.
	 *
	 * @return array<string,string>
	 */
	private function headers(): array {
		return array( 'Authorization' => 'Bearer ' . $this->setting( 'api_key' ) );
	}

	/**
	 * Sessions with execution_status "running" in the account.
	 *
	 * Reads GET /api/v1/app-conversations/search page by page (100 per page, at most
	 * SEARCH_PAGES pages, sub-conversations included) because the API has no status
	 * filter. Null when the server cannot answer, so a start is not blocked for that
	 * reason alone.
	 *
	 * @return int|null
	 */
	public function running_sessions(): ?int {
		$base  = $this->base() . '/api/v1/app-conversations/search?limit=100&include_sub_conversations=true';
		$url   = $base;
		$pages = 0;
		$count = 0;
		while ( $pages < self::SEARCH_PAGES ) {
			++$pages;
			try {
				list( $status, $data ) = Http::request( 'GET', $url, $this->headers(), null, 15 );
			} catch ( AiException $e ) {
				return null;
			}
			if ( $status < 200 || $status >= 300 || ! is_array( $data ) ) {
				return null;
			}
			$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
			foreach ( $items as $item ) {
				if ( is_array( $item ) && 'running' === ( $item['execution_status'] ?? '' ) ) {
					++$count;
				}
			}
			$next = $data['next_page_id'] ?? null;
			if ( ! is_string( $next ) || '' === $next ) {
				break;
			}
			$url = $base . '&page_id=' . rawurlencode( $next );
		}
		return $count;
	}

	/**
	 * Creates the sandbox and the anchor conversation and stores their ids.
	 *
	 * @return array{sandbox_id:string,conversation_id:string}
	 * @throws AiException On failure.
	 */
	public function initialize(): array {
		$running = $this->running_sessions();
		if ( null !== $running && $running >= self::MAX_RUNNING ) {
			/* translators: 1: number of running sessions, 2: limit */
			throw new AiException( esc_html( sprintf( __( 'OpenHands: %1$d sessions are already running (limit %2$d). No new start; finish or delete a session first.', 'cross-source-fact-check' ), $running, self::MAX_RUNNING ) ) );
		}
		$starts = $this->starts();
		if ( null !== $starts && (int) $starts['remaining'] <= 0 ) {
			throw new AiException( esc_html__( 'OpenHands: no sandbox start left today. Running sessions stay usable; a new start is possible again after the reset.', 'cross-source-fact-check' ) );
		}
		$sandbox    = Http::ok( 'POST', $this->base() . '/api/v1/sandboxes', $this->headers(), array(), 60 );
		$sandbox_id = (string) ( $sandbox['id'] ?? $sandbox['sandbox_id'] ?? '' );
		if ( '' === $sandbox_id ) {
			throw new AiException( esc_html__( 'OpenHands: the sandbox was created without an ID.', 'cross-source-fact-check' ) );
		}
		self::count_start();

		$body  = array(
			'sandbox_id'      => $sandbox_id,
			'initial_message' => array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => self::anchor_prompt( '1' === $this->setting( 'tools' ), $this->allowed_connectors() ),
					),
				),
				'run'     => true,
			),
		);
		$model = trim( (string) $this->setting( 'llm_model' ) );
		if ( '' !== $model ) {
			$body['llm_model'] = $model;
		}
		$start           = Http::ok( 'POST', $this->base() . '/api/v1/app-conversations', $this->headers(), $body, 60 );
		$conversation_id = $this->await_start( is_array( $start ) ? $start : array() );

		update_option( self::OPT_SANDBOX, $sandbox_id, false );
		update_option( self::OPT_CONVERSATION, $conversation_id, false );
		update_option( self::OPT_ALLOWED, self::signature( $this->allowed_connectors() ), false );
		update_option( self::OPT_MODEL, $model, false );
		self::save_pending( null );
		$conversation = $this->conversation( $conversation_id );
		update_option( self::OPT_UI_URL, (string) ( $conversation['conversation_ui_url'] ?? '' ), false );

		return array(
			'sandbox_id'      => $sandbox_id,
			'conversation_id' => $conversation_id,
		);
	}

	/**
	 * The start call is asynchronous: it returns a start task whose
	 * app_conversation_id appears once the task is ready.
	 *
	 * @param array<mixed> $start Start response.
	 * @throws AiException When the start fails or times out.
	 */
	private function await_start( array $start ): string {
		$deadline = self::now() + $this->start_timeout();
		$task     = $start;
		while ( true ) {
			$id = self::conversation_id_from_start( $task );
			if ( '' !== $id ) {
				return $id;
			}
			$status = strtoupper( (string) ( $task['status'] ?? '' ) );
			if ( in_array( $status, array( 'ERROR', 'FAILED' ), true ) ) {
				/* translators: %s: error detail */
				throw new AiException( esc_html( sprintf( __( 'OpenHands: start failed. %s', 'cross-source-fact-check' ), $task['detail'] ?? '' ) ) );
			}
			if ( self::now() > $deadline || empty( $start['id'] ) ) {
				throw new AiException( esc_html__( 'OpenHands: the anchor conversation does not start.', 'cross-source-fact-check' ) );
			}
			self::pause( 3 );
			$tasks = Http::ok( 'GET', $this->base() . '/api/v1/app-conversations/start-tasks?ids=' . rawurlencode( (string) $start['id'] ), $this->headers(), null, 30 );
			$task  = is_array( $tasks ) && isset( $tasks[0] ) && is_array( $tasks[0] ) ? $tasks[0] : ( is_array( $tasks ) ? $tasks : array() );
		}
	}

	/**
	 * Conversation id from a start response or start task.
	 *
	 * @param array<mixed> $task Start response or task.
	 */
	public static function conversation_id_from_start( array $task ): string {
		return (string) ( $task['app_conversation_id'] ?? '' );
	}

	/**
	 * Health of the connection: one of three states with a reason in one sentence,
	 * plus notes on the session count and the model handover.
	 *
	 * Pure: reads no option and sends no request. The input is the stored result of
	 * inspect() (null when nothing was checked yet) and whether a task still waits
	 * for its answer. The sandbox state comes from the conversation record, the
	 * answers of the base session from the anchor lookup and the pending task.
	 *
	 * @param array<string,mixed>|null $probe   Stored result of inspect().
	 * @param bool                     $pending A task waits for its answer.
	 * @return array{state:string,reason:string,notes:array<int,array{0:string,1:string}>} State ready, limited or broken.
	 */
	public static function health( ?array $probe, bool $pending = false ): array {
		$health          = self::health_state( $probe, $pending );
		$health['notes'] = self::health_notes( $probe );
		return $health;
	}

	/**
	 * State and reason of the health block, without the notes.
	 *
	 * @param array<string,mixed>|null $probe   Stored result of inspect().
	 * @param bool                     $pending A task waits for its answer.
	 * @return array{state:string,reason:string}
	 */
	private static function health_state( ?array $probe, bool $pending ): array {
		if ( null === $probe ) {
			return self::verdict( 'limited', __( 'Not checked yet: press "Check key and rights" to read the state.', 'cross-source-fact-check' ) );
		}
		if ( '' !== (string) ( $probe['error'] ?? '' ) ) {
			return self::verdict( 'broken', (string) $probe['error'] );
		}
		if ( 'empty' === (string) ( $probe['kind'] ?? '' ) ) {
			return self::verdict( 'broken', __( 'No key entered.', 'cross-source-fact-check' ) );
		}
		if ( false === ( $probe['valid'] ?? null ) ) {
			/* translators: %d: HTTP status */
			return self::verdict( 'broken', sprintf( __( 'Key rejected (HTTP %d).', 'cross-source-fact-check' ), (int) ( $probe['http'] ?? 0 ) ) );
		}
		$anchor = (string) ( $probe['anchor'] ?? 'unknown' );
		if ( 'missing' === $anchor ) {
			return self::verdict( 'broken', __( 'Sandbox and anchor conversation are missing: click "Initialize".', 'cross-source-fact-check' ) );
		}
		if ( 'gone' === $anchor ) {
			return self::verdict( 'broken', __( 'The base session no longer exists: press "Rebuild".', 'cross-source-fact-check' ) );
		}
		$sandbox = strtoupper( (string) ( $probe['sandbox'] ?? '' ) );
		if ( in_array( $sandbox, array( 'MISSING', 'ERROR' ), true ) ) {
			/* translators: %s: sandbox state */
			return self::verdict( 'broken', sprintf( __( 'The sandbox is in state %s: press "Rebuild".', 'cross-source-fact-check' ), strtolower( $sandbox ) ) );
		}
		if ( $pending ) {
			return self::verdict( 'limited', __( 'The base session has not answered the last task yet: a late answer is picked up by the next run.', 'cross-source-fact-check' ) );
		}
		if ( 'PAUSED' === $sandbox ) {
			return self::verdict( 'limited', __( 'The sandbox is paused: "Resume" wakes it, the next check does too.', 'cross-source-fact-check' ) );
		}
		if ( 'RUNNING' === $sandbox ) {
			return self::verdict( 'ready', __( 'The sandbox is running and the base session answers.', 'cross-source-fact-check' ) );
		}
		$state = '' !== $sandbox ? strtolower( $sandbox ) : __( 'unknown', 'cross-source-fact-check' );
		/* translators: %s: sandbox state */
		return self::verdict( 'limited', sprintf( __( 'The sandbox is in state %s: press "Check key and rights" to read it again.', 'cross-source-fact-check' ), $state ) );
	}

	/**
	 * Notes for the health block: session count and model handover of a valid, present connection.
	 *
	 * @param array<string,mixed>|null $probe Stored result of inspect().
	 * @return array<int,array{0:string,1:string}> Pairs of [kind ok|warn|info, text].
	 */
	private static function health_notes( ?array $probe ): array {
		if ( null === $probe || '' !== (string) ( $probe['error'] ?? '' ) || 'empty' === (string) ( $probe['kind'] ?? '' ) || true !== ( $probe['valid'] ?? null ) || 'present' !== (string) ( $probe['anchor'] ?? '' ) ) {
			return array();
		}
		$notes = array();
		if ( array_key_exists( 'running', $probe ) ) {
			$session = self::session_note( $probe['running'] );
			if ( null !== $session ) {
				$notes[] = $session;
			}
		}
		$started = $probe['model_started'] ?? null;
		if ( is_string( $started ) ) {
			$model = self::model_note( $started, (string) ( $probe['model'] ?? '' ) );
			if ( null !== $model ) {
				$notes[] = $model;
			}
		}
		return $notes;
	}

	/**
	 * One line about the sessions of the account, counted against the limit of this plugin.
	 *
	 * @param mixed $running Running sessions, null when the session search did not answer.
	 * @return array{0:string,1:string}|null Pair of [kind ok|warn|info, text], null when the value is unusable.
	 */
	public static function session_note( $running ): ?array {
		if ( null === $running ) {
			return array( 'info', __( 'Sessions: not readable right now (the session search did not answer).', 'cross-source-fact-check' ) );
		}
		if ( ! is_numeric( $running ) ) {
			return null;
		}
		$count = (int) $running;
		if ( $count >= self::MAX_RUNNING ) {
			/* translators: 1: running sessions, 2: limit */
			return array( 'warn', sprintf( __( 'Sessions: %1$d of %2$d running. No new start until one ends; running sessions stay usable.', 'cross-source-fact-check' ), $count, self::MAX_RUNNING ) );
		}
		/* translators: 1: running sessions, 2: limit */
		return array( 'info', sprintf( __( 'Sessions: %1$d of %2$d running.', 'cross-source-fact-check' ), $count, self::MAX_RUNNING ) );
	}

	/**
	 * One line about the model that was handed over at the last start.
	 *
	 * The base session keeps the model it was started with. A changed setting is therefore
	 * not applied silently: the line names both models and asks for "Rebuild".
	 *
	 * @param string|null $started    Model of the last start ('' = account default), null when not recorded.
	 * @param string      $configured Model named in the setting.
	 * @return array{0:string,1:string}|null Pair of [kind ok|warn|info, text], null when nothing was recorded.
	 */
	public static function model_note( ?string $started, string $configured ): ?array {
		if ( null === $started ) {
			return null;
		}
		$started    = trim( $started );
		$configured = trim( $configured );
		if ( $started === $configured ) {
			/* translators: %s: model */
			return array( 'info', sprintf( __( 'Model: %s, handed over at the last start.', 'cross-source-fact-check' ), self::model_label( $started ) ) );
		}
		/* translators: 1: model at the last start, 2: model in the setting */
		return array( 'warn', sprintf( __( 'Model handover: the base session was started with %1$s and keeps it. The setting now names %2$s: press "Rebuild" to start a new base session with %2$s.', 'cross-source-fact-check' ), self::model_label( $started ), self::model_label( $configured ) ) );
	}

	/**
	 * Model name for a sentence; the empty model means the account default.
	 *
	 * @param string $model Model.
	 */
	private static function model_label( string $model ): string {
		return '' !== $model ? $model : __( 'the account default', 'cross-source-fact-check' );
	}

	/**
	 * One health result.
	 *
	 * @param string $state  ready, limited or broken.
	 * @param string $reason Reason in one sentence.
	 * @return array{state:string,reason:string}
	 */
	private static function verdict( string $state, string $reason ): array {
		return array(
			'state'  => $state,
			'reason' => $reason,
		);
	}

	/**
	 * Conversation record, or null when it no longer exists.
	 *
	 * @param string $id      Conversation id.
	 * @param int    $timeout Seconds the record may take.
	 * @return array<mixed>|null
	 * @throws AiException On network errors.
	 */
	private function conversation( string $id, int $timeout = 30 ): ?array {
		list( $status, $data ) = Http::request( 'GET', $this->base() . '/api/v1/app-conversations?ids=' . rawurlencode( $id ), $this->headers(), null, $timeout );
		if ( 404 === $status || 410 === $status ) {
			return null;
		}
		$item = is_array( $data ) && isset( $data[0] ) ? $data[0] : null;
		return is_array( $item ) ? $item : null;
	}

	/**
	 * Makes sure the anchor's sandbox runs; resumes it when paused.
	 *
	 * @throws AiException When the anchor is gone or does not wake up.
	 */
	private function ensure_running(): string {
		$id = (string) get_option( self::OPT_CONVERSATION, '' );
		if ( '' === $id ) {
			throw new AiException( esc_html__( 'OpenHands is not initialized yet (sandbox and anchor conversation are missing).', 'cross-source-fact-check' ) );
		}
		$deadline = self::now() + $this->start_timeout();
		$resumed  = false;
		while ( true ) {
			$conversation = $this->conversation( $id );
			if ( null === $conversation ) {
				throw new AiException( esc_html__( 'OpenHands: the anchor conversation no longer exists. Please initialize again.', 'cross-source-fact-check' ) );
			}
			$status = strtoupper( (string) ( $conversation['sandbox_status'] ?? '' ) );
			if ( 'RUNNING' === $status ) {
				return $id;
			}
			if ( in_array( $status, array( 'MISSING', 'ERROR' ), true ) ) {
				/* translators: %s: sandbox state */
				throw new AiException( esc_html( sprintf( __( 'OpenHands: sandbox is in state %s. Please initialize again.', 'cross-source-fact-check' ), $status ) ) );
			}
			if ( 'PAUSED' === $status && ! $resumed ) {
				$sandbox = (string) ( $conversation['sandbox_id'] ?? get_option( self::OPT_SANDBOX, '' ) );
				Http::ok( 'POST', $this->base() . '/api/v1/sandboxes/' . rawurlencode( $sandbox ) . '/resume', $this->headers(), array(), 30 );
				$resumed = true;
			}
			if ( self::now() > $deadline ) {
				throw new AiException( esc_html__( 'OpenHands: the sandbox does not become ready.', 'cross-source-fact-check' ) );
			}
			self::pause( 3 );
		}
	}

	/**
	 * Wakes the sandbox of the anchor conversation (POST /api/v1/sandboxes/{id}/resume).
	 *
	 * Only the "Resume" button calls this. Nothing is woken, created or deleted on its
	 * own, and a running sandbox is left untouched by the caller.
	 *
	 * @return array{sandbox_id:string,http:int}
	 * @throws AiException When there is no sandbox or the server refuses.
	 */
	public function resume(): array {
		$sandbox = (string) get_option( self::OPT_SANDBOX, '' );
		if ( '' === $sandbox ) {
			throw new AiException( esc_html__( 'OpenHands: there is no sandbox yet. Press "Rebuild" to create one.', 'cross-source-fact-check' ) );
		}
		list( $status ) = Http::request( 'POST', $this->base() . '/api/v1/sandboxes/' . rawurlencode( $sandbox ) . '/resume', $this->headers(), array(), 30 );
		if ( 404 === $status || 410 === $status ) {
			throw new AiException( esc_html__( 'OpenHands: the sandbox no longer exists. Press "Rebuild".', 'cross-source-fact-check' ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			/* translators: %d: HTTP status */
			throw new AiException( esc_html( sprintf( __( 'OpenHands: waking the sandbox failed (HTTP %d).', 'cross-source-fact-check' ), $status ) ) );
		}
		return array(
			'sandbox_id' => $sandbox,
			'http'       => $status,
		);
	}

	/**
	 * Wakes the sandbox and with it the anchor conversation, without waiting for the start.
	 *
	 * Only an existing sandbox is resumed; nothing is created and no message is sent, so
	 * no model runs and no pending task is disturbed. The actual check later finds the
	 * sandbox running or keeps using the regular wait of ensure_running().
	 *
	 * @return array{state:string,status:string,error:string} State, observed sandbox status, error text.
	 * @throws AiException When the server cannot be reached or refuses the resume.
	 */
	public function wake(): array {
		if ( '' === trim( $this->setting( 'api_key' ) ) ) {
			return array(
				'state'  => self::WAKE_MISSING,
				'status' => 'nokey',
				'error'  => '',
			);
		}
		$id = (string) get_option( self::OPT_CONVERSATION, '' );
		if ( '' === $id ) {
			return array(
				'state'  => self::WAKE_MISSING,
				'status' => 'missing',
				'error'  => '',
			);
		}
		$conversation = $this->conversation( $id, self::WAKE_TIMEOUT );
		if ( null === $conversation ) {
			return array(
				'state'  => self::WAKE_MISSING,
				'status' => 'gone',
				'error'  => '',
			);
		}
		$status = strtoupper( (string) ( $conversation['sandbox_status'] ?? '' ) );
		if ( 'RUNNING' === $status ) {
			return array(
				'state'  => self::WAKE_RUNNING,
				'status' => $status,
				'error'  => '',
			);
		}
		if ( in_array( $status, array( 'MISSING', 'ERROR' ), true ) ) {
			return array(
				'state'  => self::WAKE_MISSING,
				'status' => $status,
				'error'  => '',
			);
		}
		if ( in_array( $status, array( 'PAUSED', 'SLEEPING' ), true ) ) {
			$sandbox = (string) ( $conversation['sandbox_id'] ?? get_option( self::OPT_SANDBOX, '' ) );
			if ( '' === $sandbox ) {
				return array(
					'state'  => self::WAKE_MISSING,
					'status' => 'missing',
					'error'  => '',
				);
			}
			Http::ok( 'POST', $this->base() . '/api/v1/sandboxes/' . rawurlencode( $sandbox ) . '/resume', $this->headers(), array(), self::WAKE_TIMEOUT );
			return array(
				'state'  => self::WAKE_SLEEPING,
				'status' => $status,
				'error'  => '',
			);
		}
		return array(
			'state'  => self::WAKE_STARTING,
			'status' => $status,
			'error'  => '',
		);
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		return $this->guarded( fn(): array => array( $this->ask( $system, $user, $schema ), 0.0 ), 0.0 );
	}

	/**
	 * Current time (replaceable in tests).
	 */
	private static function now(): int {
		return null !== self::$clock ? (int) ( self::$clock )() : time();
	}

	/**
	 * Waits (replaceable in tests).
	 *
	 * @param int $seconds Seconds.
	 */
	private static function pause( int $seconds ): void {
		if ( null !== self::$sleeper ) {
			( self::$sleeper )( $seconds );
			return;
		}
		sleep( $seconds ); // phpcs:ignore WordPress.WP.AlternativeFunctions.sleep_sleep -- polling an external agent.
	}

	/**
	 * Waiting time for the start of sandbox and anchor, in seconds.
	 */
	private function start_timeout(): int {
		return max( self::START_MIN, min( 900, (int) $this->setting( 'start_timeout' ) ) );
	}

	/**
	 * Waiting time without sign of life, in seconds (60 s to 30 min).
	 */
	private function idle_timeout(): int {
		return max( self::IDLE_MIN, min( self::IDLE_MAX, (int) $this->setting( 'idle_timeout' ) ) );
	}

	/**
	 * The task that is still waiting for its answer, if any.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function pending(): ?array {
		$pending = get_option( self::OPT_PENDING, null );
		return is_array( $pending ) && ! empty( $pending['marker'] ) ? $pending : null;
	}

	/**
	 * Stores or clears the pending task.
	 *
	 * @param array<string,mixed>|null $pending Pending task.
	 */
	private static function save_pending( ?array $pending ): void {
		if ( null === $pending ) {
			delete_option( self::OPT_PENDING );
			return;
		}
		update_option( self::OPT_PENDING, $pending, false );
	}

	/**
	 * Sends one message to the anchor conversation.
	 *
	 * @param string $conversation_id Conversation.
	 * @param string $text            Text.
	 * @throws AiException On failure.
	 */
	private function send( string $conversation_id, string $text ): void {
		list( $status ) = Http::request(
			'POST',
			$this->base() . '/api/v1/app-conversations/' . rawurlencode( $conversation_id ) . '/send-message',
			$this->headers(),
			array(
				'role'    => 'user',
				'content' => array(
					array(
						'type' => 'text',
						'text' => $text,
					),
				),
				'run'     => true,
			),
			60
		);
		if ( 404 === $status || 410 === $status ) {
			delete_option( self::OPT_CONVERSATION );
			self::save_pending( null );
			throw new AiException( esc_html__( 'OpenHands: the anchor conversation is gone. Please initialize again.', 'cross-source-fact-check' ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			/* translators: %d: HTTP status */
			throw new AiException( esc_html( sprintf( __( 'OpenHands: sending failed (HTTP %d).', 'cross-source-fact-check' ), $status ) ) );
		}
	}

	/**
	 * Sends one task to the anchor conversation and reads the answer.
	 *
	 * The task is remembered while it waits. When the wait ends without an answer, the
	 * task stays pending: a later call with the same task picks up the late answer instead
	 * of sending a second one, and a different task is refused while the first one lives.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed> $schema JSON schema.
	 * @param int|null            $idle   Idle limit in seconds (default: setting).
	 * @return array<mixed>
	 * @throws AiException On failure.
	 */
	private function ask( string $system, string $user, array $schema, ?int $idle = null ): array {
		$idle = null !== $idle ? $idle : $this->idle_timeout();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $idle + $this->start_timeout() + 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- long agent wait.
		}
		$hash    = md5( $system . "\n" . $user );
		$pending = self::pending();
		if ( null !== $pending && ( $pending['hash'] ?? '' ) !== $hash ) {
			if ( self::now() - (int) ( $pending['activity'] ?? 0 ) <= $idle ) {
				/* translators: %s: time of day */
				throw new AiException( esc_html( sprintf( __( 'OpenHands: the answer to an earlier task is still pending (since %s). No second task is sent meanwhile.', 'cross-source-fact-check' ), gmdate( 'H:i', (int) ( $pending['started'] ?? 0 ) ) . ' UTC' ) ) );
			}
			self::save_pending( null );
			$pending = null;
		}

		$text = null;
		if ( null !== $pending ) {
			$conversation_id = (string) $pending['conversation'];
			$text            = (string) ( $pending['text'] ?? '' );
			$resume          = true;
		} else {
			$conversation_id = $this->ensure_running();
			$resume          = false;
			$text            = "Task ID: {{MARKER}}\n\n{$system}\n\n{$user}\n\nJSON schema of the answer:\n" . wp_json_encode( $schema );
			$pending         = $this->start_task( $conversation_id, $text, $hash );
		}

		$reinitialized = false;
		$corrected     = false;
		while ( true ) {
			$answer = $this->wait( $pending, $idle, $resume );
			$resume = false;
			$data   = Http::try_json( $answer );
			if ( null !== $data ) {
				self::save_pending( null );
				return $data;
			}
			if ( ! $corrected ) {
				$corrected = true;
				$pending   = $this->start_task( $pending['conversation'], "Task ID: {{MARKER}}\n\nYour last answer did not contain a valid JSON object. Answer the task again with exactly one message that contains only the JSON object following the schema, with no text around it.", $hash, $text );
				continue;
			}
			if ( ! $reinitialized ) {
				$reinitialized = true;
				$corrected     = true;
				self::save_pending( null );
				$ids     = $this->initialize();
				$pending = $this->start_task( $ids['conversation_id'], $text, $hash );
				continue;
			}
			self::save_pending( null );
			throw new AiException( esc_html__( 'The answer contains no valid JSON.', 'cross-source-fact-check' ) );
		}
	}

	/**
	 * Sends a task message and remembers it as pending.
	 *
	 * @param string      $conversation_id Conversation.
	 * @param string      $template        Message with {{MARKER}} in place of the marker.
	 * @param string      $hash            Hash of the original task.
	 * @param string|null $original        Original message to keep for a restart.
	 * @return array<string,mixed> Pending record.
	 * @throws AiException On failure.
	 */
	private function start_task( string $conversation_id, string $template, string $hash, ?string $original = null ): array {
		$marker = 'fc-' . wp_generate_password( 12, false );
		$this->send( $conversation_id, str_replace( '{{MARKER}}', $marker, $template ) );
		$now     = self::now();
		$pending = array(
			'marker'       => $marker,
			'conversation' => $conversation_id,
			'hash'         => $hash,
			'text'         => null !== $original ? $original : $template,
			'started'      => $now,
			'activity'     => $now,
			'sig'          => '',
		);
		self::save_pending( $pending );
		return $pending;
	}

	/**
	 * Polls the event log until a JSON answer arrives. The idle clock restarts with every
	 * new event; a non-JSON message with no further activity ends the wait after a grace period.
	 *
	 * @param array<string,mixed> $pending Pending task.
	 * @param int                 $idle    Idle limit in seconds.
	 * @param bool                $first   Poll at once (a resumed task) instead of pausing first.
	 * @return string Text of the answer message (possibly not JSON).
	 * @throws AiException On an error event or after the idle limit.
	 */
	private function wait( array &$pending, int $idle, bool $first ): string {
		$step = 0;
		while ( true ) {
			if ( ! $first ) {
				self::pause( self::INTERVALS[ min( $step, count( self::INTERVALS ) - 1 ) ] );
				++$step;
			}
			$first  = false;
			$marker = (string) $pending['marker'];
			$events = $this->events_since( (string) $pending['conversation'], $marker );
			$now    = self::now();

			$signature = self::activity_signature( $events, $marker );
			if ( $signature !== (string) $pending['sig'] ) {
				$pending['sig']      = $signature;
				$pending['activity'] = $now;
				self::save_pending( $pending );
			}
			if ( self::has_error_after_marker( $events, $marker ) ) {
				self::save_pending( null );
				throw new AiException( esc_html__( 'OpenHands: the run ended with an error (ConversationErrorEvent).', 'cross-source-fact-check' ) );
			}
			$replies = self::replies_after_marker( $events, $marker );
			foreach ( array_reverse( $replies ) as $reply ) {
				if ( null !== Http::try_json( $reply ) ) {
					return $reply;
				}
			}
			$silent = $now - (int) $pending['activity'];
			if ( $replies && $silent >= self::GRACE ) {
				return (string) end( $replies );
			}
			if ( $silent > $idle ) {
				/* translators: %d: minutes */
				throw new AiException( esc_html( sprintf( __( 'OpenHands: no answer and no sign of life for %d minutes. The task stays pending; a later run picks up a late answer.', 'cross-source-fact-check' ), (int) round( $idle / 60 ) ) ) );
			}
		}
	}

	/**
	 * The newest events back to the one that carries the marker. The log comes in
	 * pages of 100, oldest first by default, and the anchor conversation grows
	 * with every task, so it is read from its end.
	 *
	 * @param string $conversation_id Conversation.
	 * @param string $marker          Marker.
	 * @return array<int,mixed>
	 * @throws AiException On failure.
	 */
	private function events_since( string $conversation_id, string $marker ): array {
		$url   = $this->base() . '/api/v1/conversation/' . rawurlencode( $conversation_id ) . '/events/search?limit=100&sort_order=TIMESTAMP_DESC';
		$items = array();
		$next  = '';
		for ( $page = 0; $page < self::SEARCH_PAGES; $page++ ) {
			$data  = Http::ok( 'GET', $url . ( '' !== $next ? '&page_id=' . rawurlencode( $next ) : '' ), $this->headers(), null, 30 );
			$found = self::ordered( $data );
			$items = array_merge( $items, $found );
			$next  = is_array( $data ) ? (string) ( $data['next_page_id'] ?? '' ) : '';
			if ( '' === $next || self::marker_index( $found, $marker ) >= 0 ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Cheap fingerprint of the events after the marker: changes whenever something new happens.
	 *
	 * @param mixed  $events Response of events/search.
	 * @param string $marker Marker.
	 */
	public static function activity_signature( $events, string $marker ): string {
		$items = self::ordered( $events );
		$start = self::marker_index( $items, $marker );
		if ( $start < 0 ) {
			return '';
		}
		$after = array_slice( $items, $start + 1 );
		$last  = $after ? end( $after ) : array();
		return count( $after ) . '|' . (string) ( $last['id'] ?? '' ) . '|' . (string) ( $last['timestamp'] ?? '' );
	}

	/**
	 * Texts of all agent messages after the marker, oldest first.
	 *
	 * @param mixed  $events Response of events/search.
	 * @param string $marker Marker.
	 * @return array<int,string>
	 */
	public static function replies_after_marker( $events, string $marker ): array {
		$items = self::ordered( $events );
		$start = self::marker_index( $items, $marker );
		$out   = array();
		if ( $start < 0 ) {
			return $out;
		}
		foreach ( array_slice( $items, $start + 1 ) as $event ) {
			if ( 'agent' === ( $event['source'] ?? '' ) && 'MessageEvent' === ( $event['kind'] ?? 'MessageEvent' ) ) {
				$text = self::event_text( $event );
				if ( '' !== trim( $text ) ) {
					$out[] = $text;
				}
			}
		}
		return $out;
	}

	/**
	 * Plain text of an event, whatever shape the message takes.
	 *
	 * @param array<mixed> $event Event.
	 */
	public static function event_text( array $event ): string {
		$candidates = array( $event['llm_message']['content'] ?? null, $event['message']['content'] ?? null, $event['content'] ?? null, $event['message'] ?? null );
		foreach ( $candidates as $content ) {
			if ( is_string( $content ) ) {
				return $content;
			}
			if ( is_array( $content ) ) {
				$parts = array();
				foreach ( $content as $block ) {
					if ( is_array( $block ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
						$parts[] = $block['text'];
					}
				}
				if ( $parts ) {
					return implode( "\n", $parts );
				}
			}
		}
		return '';
	}

	/**
	 * Events in chronological order.
	 *
	 * @param mixed $events Response of events/search.
	 * @return array<int,array<mixed>>
	 */
	private static function ordered( $events ): array {
		$items = is_array( $events ) ? ( $events['items'] ?? $events ) : array();
		$items = array_values( array_filter( (array) $items, 'is_array' ) );
		usort( $items, static fn( array $a, array $b ): int => strcmp( (string) ( $a['timestamp'] ?? '' ), (string) ( $b['timestamp'] ?? '' ) ) );
		return $items;
	}

	/**
	 * Index of the user message carrying the marker, or -1.
	 *
	 * @param array<int,array<mixed>> $items Ordered events.
	 * @param string                  $marker Marker.
	 */
	private static function marker_index( array $items, string $marker ): int {
		foreach ( $items as $index => $event ) {
			if ( 'user' === ( $event['source'] ?? '' ) && str_contains( self::event_text( $event ), $marker ) ) {
				return $index;
			}
		}
		return -1;
	}

	/**
	 * First agent message after the user message that carries the marker.
	 *
	 * @param mixed  $events Response of events/search.
	 * @param string $marker Marker sent with the task.
	 */
	public static function reply_after_marker( $events, string $marker ): ?string {
		$items = self::ordered( $events );
		$start = self::marker_index( $items, $marker );
		if ( $start < 0 ) {
			return null;
		}
		foreach ( array_slice( $items, $start + 1 ) as $event ) {
			if ( 'agent' === ( $event['source'] ?? '' ) && 'MessageEvent' === ( $event['kind'] ?? 'MessageEvent' ) ) {
				$text = self::event_text( $event );
				if ( '' !== trim( $text ) ) {
					return $text;
				}
			}
		}
		return null;
	}

	/**
	 * Whether the run after the marker ended with an error event.
	 *
	 * @param mixed  $events Response of events/search.
	 * @param string $marker Marker.
	 */
	public static function has_error_after_marker( $events, string $marker ): bool {
		$items = self::ordered( $events );
		$start = self::marker_index( $items, $marker );
		if ( $start < 0 ) {
			return false;
		}
		foreach ( array_slice( $items, $start + 1 ) as $event ) {
			if ( 'ConversationErrorEvent' === ( $event['kind'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Asks the agent which connectors (MCP servers) it has. The REST API offers no way to
	 * read them, so the answer is the agent's own report, marked as not verified.
	 * Uses the same waiting and monitoring as a check; the question itself calls no tool.
	 *
	 * @return array<string,mixed> Result for Checks and Connectors::lines().
	 * @throws AiException When the agent does not answer.
	 */
	public function connectors(): array {
		if ( '1' !== $this->setting( 'tools' ) ) {
			return array(
				'checked' => self::now(),
				'mode'    => 'none',
				'servers' => array(),
			);
		}
		$answer = $this->ask(
			'This is a set-up question of the Factchecker plugin, not a checking task.',
			'List the connected MCP servers you can use in this conversation, with the names of their tools. Do not call any tool, create no files and look nothing up. Answer {"servers":[]} when there are none.',
			array(
				'type'       => 'object',
				'properties' => array(
					'servers' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'  => array( 'type' => 'string' ),
								'tools' => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
			),
			180
		);
		return Connectors::from_agent_report( $answer );
	}

	/**
	 * Reads what the key and the connection can do. Only read calls: no task for the agent, no
	 * sandbox is started or resumed, nothing is created. Besides the key it reads the running
	 * sessions of the account (the same search that guards a start) and the model that was handed
	 * over at the last start. OpenHands names no key prefix that can be evaluated, so the answer
	 * of the API decides; its app API offers no model list and sends no rate-limit headers that are
	 * documented, so those show up as "not queryable" unless the server sends them.
	 *
	 * @return array<string,mixed> Result, also stored by the caller (see ConnectionsPage::openhands_rights_lines()).
	 */
	public function inspect(): array {
		$tools  = '1' === $this->setting( 'tools' );
		$result = array(
			'provider'      => self::id(),
			'checked'       => time(),
			'kind'          => '' === trim( $this->setting( 'api_key' ) ) ? 'empty' : 'key',
			'cloud'         => str_contains( $this->base(), 'all-hands.dev' ),
			'valid'         => null,
			'http'          => null,
			'account'       => '',
			'anchor'        => 'unknown',
			'sandbox'       => '',
			'model'         => $this->model(),
			'tools'         => $tools,
			'rate'          => array(),
			'calls_limit'   => null,
			'starts'        => null,
			'credits'       => null,
			'credits_at'    => 0,
			'running'       => null,
			'model_started' => null,
		);
		if ( 'empty' === $result['kind'] ) {
			return $result;
		}
		try {
			list( $status, $me, $received ) = Http::request_full( 'GET', $this->base() . '/api/v1/users/me', $this->headers(), null, 15 );
		} catch ( AiException $e ) {
			$result['error'] = Base::friendly( \Factchecker\Connections\Secrets::mask( $e->getMessage(), $this->connection ) );
			return $result;
		}
		$result['http']  = $status;
		$result['valid'] = $status >= 200 && $status < 300;
		foreach ( $received as $name => $value ) {
			if ( str_starts_with( $name, 'x-ratelimit-' ) || str_starts_with( $name, 'ratelimit-' ) ) {
				$result['rate'][ $name ] = $value;
			}
		}
		if ( ! $result['valid'] ) {
			return $result;
		}
		$result['account']     = is_array( $me ) ? (string) ( $me['email'] ?? $me['login'] ?? $me['name'] ?? '' ) : '';
		$result['calls_limit'] = $this->connection->limit_calls;
		$result['running']     = $this->running_sessions();
		if ( ! empty( $result['cloud'] ) ) {
			$starts = $this->starts( 15 );
			if ( null !== $starts ) {
				$result['starts'] = $starts;
			}
			$credits = $this->credits( 15 );
			if ( null !== $credits ) {
				$result['credits']    = $credits['usd'];
				$result['credits_at'] = $credits['fetched_at'];
			}
		}
		$id = (string) get_option( self::OPT_CONVERSATION, '' );
		if ( '' === $id ) {
			$result['anchor'] = 'missing';
			return $result;
		}
		try {
			$conversation = $this->conversation( $id );
		} catch ( AiException $e ) {
			return $result;
		}
		if ( null === $conversation ) {
			$result['anchor'] = 'gone';
			return $result;
		}
		$result['anchor']        = 'present';
		$result['sandbox']       = strtoupper( (string) ( $conversation['sandbox_status'] ?? '' ) );
		$result['model_started'] = self::model_started();
		return $result;
	}

	/** {@inheritDoc} */
	public function test(): string {
		Http::ok( 'GET', $this->base() . '/api/v1/users/me', $this->headers(), null, 15 );
		$id = (string) get_option( self::OPT_CONVERSATION, '' );
		if ( '' === $id ) {
			return __( 'Key valid. Sandbox and anchor conversation are still missing: click "Initialize".', 'cross-source-fact-check' );
		}
		$conversation = $this->conversation( $id );
		if ( null === $conversation ) {
			return __( 'Key valid, but the anchor conversation no longer exists. Please initialize again.', 'cross-source-fact-check' );
		}
		// Same path as a real check: send a task and read the answer from the event log.
		$start = self::now();
		$this->ask(
			'This is a connection test of the Factchecker plugin.',
			'Answer with {"ok": true}.',
			array(
				'type'       => 'object',
				'properties' => array( 'ok' => array( 'type' => 'boolean' ) ),
			),
			180
		);
		/* translators: 1: sandbox state, 2: seconds until the answer */
		return sprintf( __( 'Key valid, anchor conversation exists, sandbox %1$s, test task answered after %2$d s.', 'cross-source-fact-check' ), strtolower( (string) ( $conversation['sandbox_status'] ?? 'unknown' ) ), max( 0, self::now() - $start ) );
	}
}
