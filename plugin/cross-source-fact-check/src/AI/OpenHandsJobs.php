<?php
/**
 * The parts of the OpenHands driver that jobs with a file result need.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * A job runs in its own conversation on the sandbox of the anchor, so checks go
 * on meanwhile and no further sandbox start is used. Files travel and check
 * commands run over the agent server of that sandbox; its session key never
 * leaves WordPress.
 */
trait OpenHandsJobs {

	/**
	 * Wakes the sandbox and returns what is needed to talk to it.
	 *
	 * @return array{sandbox_id:string,base:string,key:string}
	 * @throws AiException When there is no sandbox or it does not answer.
	 */
	public function job_runtime(): array {
		$anchor = $this->ensure_running();
		$record = $this->conversation( $anchor );
		if ( null === $record ) {
			throw new AiException( esc_html__( 'OpenHands: the anchor conversation no longer exists. Please initialize again.', 'cross-source-fact-check' ) );
		}
		$runtime = self::runtime_of( $record );
		if ( null === $runtime ) {
			throw new AiException( esc_html__( 'OpenHands: the server names no address for the sandbox.', 'cross-source-fact-check' ) );
		}
		return $runtime;
	}

	/**
	 * Agent server address and session key from a conversation record.
	 *
	 * @param array<mixed> $record Conversation record.
	 * @return array{sandbox_id:string,base:string,key:string}|null
	 */
	public static function runtime_of( array $record ): ?array {
		$url  = (string) ( $record['conversation_url'] ?? '' );
		$base = (string) preg_replace( '#/api/(v1/)?conversations?/[^/]*/?$#', '', $url );
		if ( '' === $base || $base === $url || ! preg_match( '#^https?://#', $base ) ) {
			return null;
		}
		return array(
			'sandbox_id' => (string) ( $record['sandbox_id'] ?? '' ),
			'base'       => $base,
			'key'        => (string) ( $record['session_api_key'] ?? '' ),
		);
	}

	/**
	 * Starts the conversation of a job.
	 *
	 * @param string $sandbox_id Sandbox.
	 * @param string $text       First message.
	 * @return string Conversation id.
	 * @throws AiException On failure.
	 */
	public function job_start( string $sandbox_id, string $text ): string {
		$body  = array(
			'sandbox_id'      => $sandbox_id,
			'initial_message' => array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $text,
					),
				),
				'run'     => true,
			),
		);
		$model = trim( $this->setting( 'llm_model' ) );
		if ( '' !== $model ) {
			$body['llm_model'] = $model;
		}
		$start = Http::ok( 'POST', $this->base() . '/api/v1/app-conversations', $this->headers(), $body, 60 );
		return $this->await_start( is_array( $start ) ? $start : array() );
	}

	/**
	 * Record and events of a job conversation.
	 *
	 * @param string $conversation_id Conversation.
	 * @return array{record:array<mixed>|null,events:mixed}
	 * @throws AiException On network errors.
	 */
	public function job_state( string $conversation_id ): array {
		$record = $this->conversation( $conversation_id );
		$events = array();
		if ( null !== $record ) {
			// The log is read in pages of 100: the start of a long run (with the job's message) and its end.
			$url = $this->base() . '/api/v1/conversation/' . rawurlencode( $conversation_id ) . '/events/search?limit=100&sort_order=';
			foreach ( array( 'TIMESTAMP', 'TIMESTAMP_DESC' ) as $order ) {
				$page = Http::ok( 'GET', $url . $order, $this->headers(), null, 30 );
				foreach ( (array) ( is_array( $page ) ? ( $page['items'] ?? $page ) : array() ) as $event ) {
					if ( is_array( $event ) ) {
						$events[ (string) ( $event['id'] ?? md5( (string) wp_json_encode( $event ) ) ) ] = $event;
					}
				}
			}
		}
		return array(
			'record' => $record,
			'events' => array_values( $events ),
		);
	}

	/**
	 * Whether the account has credit left; own servers and unknown balances count as yes.
	 */
	public function has_credit(): bool {
		if ( ! str_contains( $this->base(), 'all-hands.dev' ) ) {
			return true;
		}
		$credits = $this->credits();
		return null === $credits || $credits['usd'] > 0;
	}

	/**
	 * Writes a file into the sandbox.
	 *
	 * @param array{base:string,key:string} $runtime Runtime.
	 * @param string                        $path    Absolute path in the sandbox.
	 * @param string                        $bytes   Content.
	 * @throws AiException On failure.
	 */
	public static function sandbox_put( array $runtime, string $path, string $bytes ): void {
		$boundary = 'fc' . md5( $path . strlen( $bytes ) . microtime() );
		$body     = "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"upload\"\r\nContent-Type: application/octet-stream\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";
		$response = wp_remote_post(
			$runtime['base'] . '/api/file/upload?path=' . rawurlencode( $path ),
			array(
				'timeout' => 120,
				'headers' => array(
					'X-Session-API-Key' => $runtime['key'],
					'Content-Type'      => 'multipart/form-data; boundary=' . $boundary,
				),
				'body'    => $body,
			)
		);
		self::sandbox_answer( $response );
	}

	/**
	 * Copies a file of the sandbox into a local file, at most $max + 1 bytes.
	 *
	 * @param array{base:string,key:string} $runtime Runtime.
	 * @param string                        $path    Absolute path in the sandbox.
	 * @param string                        $target  Local file.
	 * @param int                           $max     Size limit in bytes.
	 * @throws AiException On failure.
	 */
	public static function sandbox_get( array $runtime, string $path, string $target, int $max ): void {
		$response = wp_remote_get(
			$runtime['base'] . '/api/file/download?path=' . rawurlencode( $path ),
			array(
				'timeout'             => 600,
				'headers'             => array( 'X-Session-API-Key' => $runtime['key'] ),
				'stream'              => true,
				'filename'            => $target,
				'limit_response_size' => $max + 1,
			)
		);
		self::sandbox_answer( $response );
	}

	/**
	 * Runs a shell command in the sandbox, without the agent.
	 *
	 * @param array{base:string,key:string} $runtime Runtime.
	 * @param string                        $command Command.
	 * @param int                           $timeout Seconds.
	 * @return array{exit_code:int,output:string}
	 * @throws AiException On failure.
	 */
	public static function sandbox_run( array $runtime, string $command, int $timeout = 60 ): array {
		$data = Http::ok(
			'POST',
			$runtime['base'] . '/api/bash/execute_bash_command',
			array( 'X-Session-API-Key' => $runtime['key'] ),
			array(
				'command' => $command,
				'timeout' => $timeout,
			),
			$timeout + 15
		);
		return array(
			'exit_code' => (int) ( is_array( $data ) ? ( $data['exit_code'] ?? -1 ) : -1 ),
			'output'    => mb_substr( (string) ( $data['stdout'] ?? '' ) . (string) ( $data['stderr'] ?? '' ), 0, 2000 ),
		);
	}

	/**
	 * Stops a running job conversation at once.
	 *
	 * @param array{base:string,key:string} $runtime         Runtime.
	 * @param string                        $conversation_id Conversation.
	 * @throws AiException On failure.
	 */
	public static function sandbox_interrupt( array $runtime, string $conversation_id ): void {
		Http::ok( 'POST', $runtime['base'] . '/api/conversations/' . rawurlencode( $conversation_id ) . '/interrupt', array( 'X-Session-API-Key' => $runtime['key'] ), array(), 30 );
	}

	/**
	 * Fails on a transport error or a status other than 2xx.
	 *
	 * @param array<mixed>|\WP_Error $response Response.
	 * @throws AiException On failure.
	 */
	private static function sandbox_answer( $response ): void {
		if ( is_wp_error( $response ) ) {
			throw new AiException( esc_html( $response->get_error_message() ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			throw new AiException( esc_html( 'HTTP ' . $status ) );
		}
	}
}
