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
use Factchecker\Connections\Status;

defined( 'ABSPATH' ) || exit;

/**
 * OpenHands provider with sandbox and anchor conversation.
 */
final class OpenHands extends Base {

	public const OPT_SANDBOX      = 'factchecker_openhands_sandbox_id';
	public const OPT_CONVERSATION = 'factchecker_openhands_conversation_id';
	public const OPT_UI_URL       = 'factchecker_openhands_ui_url';

	private const REPLY_TIMEOUT = 300;
	private const WAKE_TIMEOUT  = 120;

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
			'base_url'  => array( __( 'Server URL', 'cross-source-fact-check' ), 'url', 'https://app.all-hands.dev' ),
			'api_key'   => array( __( 'API key', 'cross-source-fact-check' ), 'password', '' ),
			'llm_model' => array( __( 'Model as provider/model (empty = account default)', 'cross-source-fact-check' ), 'text', '' ),
			'tools'     => array(
				__( 'Tools: let the agent use the connectors set up in OpenHands (applies to the next "Initialize")', 'cross-source-fact-check' ),
				'select',
				'0',
				array(
					'0' => __( 'Off (no tools)', 'cross-source-fact-check' ),
					'1' => __( 'On', 'cross-source-fact-check' ),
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
				$own = ! str_contains( $self->base(), 'all-hands.dev' );
				return array(
					'account' => is_array( $me ) ? (string) ( $me['email'] ?? $me['login'] ?? $me['name'] ?? '' ) : null,
					'model'   => '' !== $self->model() ? $self->model() : null,
					'quota'   => $own ? $self->own_quota( true ) : $self->own_quota(),
				);
			}
		);
	}

	/**
	 * Instructions sent once when the anchor conversation starts.
	 */
	public static function anchor_prompt( bool $tools = false ): string {
		$prompt = 'You are the checking service of the WordPress plugin Factchecker. In this conversation, checking tasks arrive one after another. '
			. 'Each task starts with a task ID and contains instructions, source texts and a JSON schema. '
			. 'Answer every task with exactly one message that contains only a JSON object following the schema. ';
		if ( $tools ) {
			return $prompt . 'You may use the tools of the connected services (MCP) to look things up, but create no files and run no code. '
				. 'Quotes in your answer must come word for word from the source texts of the task; what you find elsewhere is only a hint and never evidence. '
				. 'Confirm these instructions now with {"ready": true}.';
		}
		return $prompt . 'Use no tools, create no files and open no web pages. Confirm these instructions now with {"ready": true}.';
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
	 * Creates the sandbox and the anchor conversation and stores their ids.
	 *
	 * @return array{sandbox_id:string,conversation_id:string}
	 * @throws AiException On failure.
	 */
	public function initialize(): array {
		$sandbox    = Http::ok( 'POST', $this->base() . '/api/v1/sandboxes', $this->headers(), array(), 60 );
		$sandbox_id = (string) ( $sandbox['id'] ?? $sandbox['sandbox_id'] ?? '' );
		if ( '' === $sandbox_id ) {
			throw new AiException( esc_html__( 'OpenHands: the sandbox was created without an ID.', 'cross-source-fact-check' ) );
		}

		$body  = array(
			'sandbox_id'      => $sandbox_id,
			'initial_message' => array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => self::anchor_prompt( '1' === $this->setting( 'tools' ) ),
					),
				),
				'run'     => true,
			),
		);
		$model = $this->setting( 'llm_model' );
		if ( '' !== $model ) {
			$body['llm_model'] = $model;
		}
		$start           = Http::ok( 'POST', $this->base() . '/api/v1/app-conversations', $this->headers(), $body, 60 );
		$conversation_id = $this->await_start( is_array( $start ) ? $start : array() );

		update_option( self::OPT_SANDBOX, $sandbox_id, false );
		update_option( self::OPT_CONVERSATION, $conversation_id, false );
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
		$deadline = time() + self::WAKE_TIMEOUT;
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
			if ( time() > $deadline || empty( $start['id'] ) ) {
				throw new AiException( esc_html__( 'OpenHands: the anchor conversation does not start.', 'cross-source-fact-check' ) );
			}
			sleep( 3 );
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
	 * Conversation record, or null when it no longer exists.
	 *
	 * @param string $id Conversation id.
	 * @return array<mixed>|null
	 * @throws AiException On network errors.
	 */
	private function conversation( string $id ): ?array {
		list( $status, $data ) = Http::request( 'GET', $this->base() . '/api/v1/app-conversations?ids=' . rawurlencode( $id ), $this->headers(), null, 30 );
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
		$deadline = time() + self::WAKE_TIMEOUT;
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
			if ( time() > $deadline ) {
				throw new AiException( esc_html__( 'OpenHands: the sandbox does not become ready.', 'cross-source-fact-check' ) );
			}
			sleep( 3 );
		}
	}

	/** {@inheritDoc} */
	public function complete( string $system, string $user, array $schema ): array {
		return $this->guarded( fn(): array => array( $this->ask( $system, $user, $schema ), 0.0 ), 0.0 );
	}

	/**
	 * Sends one task to the anchor conversation and reads the answer.
	 *
	 * @param string              $system System prompt.
	 * @param string              $user   User prompt.
	 * @param array<string,mixed> $schema JSON schema.
	 * @return array<mixed>
	 * @throws AiException On failure.
	 */
	private function ask( string $system, string $user, array $schema ): array {
		$conversation_id = $this->ensure_running();
		$marker          = 'fc-' . wp_generate_password( 12, false );
		$text            = "Task ID: {$marker}\n\n{$system}\n\n{$user}\n\nJSON schema of the answer:\n" . wp_json_encode( $schema );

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
			throw new AiException( esc_html__( 'OpenHands: the anchor conversation is gone. Please initialize again.', 'cross-source-fact-check' ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			/* translators: %d: HTTP status */
			throw new AiException( esc_html( sprintf( __( 'OpenHands: sending failed (HTTP %d).', 'cross-source-fact-check' ), $status ) ) );
		}

		$deadline = time() + self::REPLY_TIMEOUT;
		while ( time() <= $deadline ) {
			sleep( 5 );
			$events = Http::ok( 'GET', $this->base() . '/api/v1/conversation/' . rawurlencode( $conversation_id ) . '/events/search?limit=100', $this->headers(), null, 30 );
			$reply  = self::reply_after_marker( $events, $marker );
			if ( null !== $reply ) {
				return Http::json_from_text( $reply );
			}
			if ( self::has_error_after_marker( $events, $marker ) ) {
				throw new AiException( esc_html__( 'OpenHands: the run ended with an error (ConversationErrorEvent).', 'cross-source-fact-check' ) );
			}
		}
		throw new AiException( esc_html__( 'OpenHands: no answer within the time limit.', 'cross-source-fact-check' ) );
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

	/** {@inheritDoc} */
	public function test(): string {
		Http::ok( 'GET', $this->base() . '/api/v1/users/me', $this->headers(), null, 15 );
		$id = (string) get_option( self::OPT_CONVERSATION, '' );
		if ( '' === $id ) {
			return __( 'Key valid. Sandbox and anchor conversation are still missing: click "Initialize".', 'cross-source-fact-check' );
		}
		$conversation = $this->conversation( $id );
		return null === $conversation
			? __( 'Key valid, but the anchor conversation no longer exists. Please initialize again.', 'cross-source-fact-check' )
			: sprintf( /* translators: %s: sandbox state */ __( 'Key valid, anchor conversation exists, sandbox %s.', 'cross-source-fact-check' ), strtolower( (string) ( $conversation['sandbox_status'] ?? 'unknown' ) ) );
	}
}
