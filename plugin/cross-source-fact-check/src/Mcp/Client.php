<?php
/**
 * Small MCP client (Streamable HTTP): initialize, tools/list, tools/call.
 *
 * Results of tools are hints, never evidence; the caller decides what to do with them.
 *
 * @package Factchecker
 */

namespace Factchecker\Mcp;

use Factchecker\AI\AiException;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to one MCP server.
 */
final class Client {

	public const PROTOCOL = '2025-03-26';

	/**
	 * Transport.
	 *
	 * @var Transport
	 */
	private Transport $transport;

	/**
	 * Session id given by the server, if any.
	 *
	 * @var string
	 */
	private string $session = '';

	/**
	 * Whether initialize ran.
	 *
	 * @var bool
	 */
	private bool $ready = false;

	/**
	 * Next JSON-RPC id.
	 *
	 * @var int
	 */
	private int $next_id = 1;

	/**
	 * Constructor.
	 *
	 * @param Transport $transport Transport.
	 */
	public function __construct( Transport $transport ) {
		$this->transport = $transport;
	}

	/**
	 * Client for an address and token.
	 *
	 * @param string $url     Address (https).
	 * @param string $token   Bearer token.
	 * @param int    $timeout Seconds per call.
	 */
	public static function for_server( string $url, string $token = '', int $timeout = 30 ): self {
		return new self( new Transport( $url, $token, $timeout ) );
	}

	/**
	 * Opens the session (initialize and notifications/initialized). Safe to call twice.
	 *
	 * @throws AiException On refusal or an unusable answer.
	 */
	public function initialize(): void {
		if ( $this->ready ) {
			return;
		}
		$this->transport->guard();
		$init = $this->transport->post(
			array(
				'jsonrpc' => '2.0',
				'id'      => $this->next_id++,
				'method'  => 'initialize',
				'params'  => array(
					'protocolVersion' => self::PROTOCOL,
					'capabilities'    => new \stdClass(),
					'clientInfo'      => array(
						'name'    => 'factchecker',
						'version' => '1',
					),
				),
			)
		);
		$this->check_status( $init['status'] );
		if ( null === $init['data'] || isset( $init['data']['error'] ) ) {
			throw new AiException( esc_html__( 'The connector did not accept the connection.', 'cross-source-fact-check' ) );
		}
		$this->session = $init['session'];
		$this->transport->post(
			array(
				'jsonrpc' => '2.0',
				'method'  => 'notifications/initialized',
			),
			$this->headers()
		);
		$this->ready = true;
	}

	/**
	 * Lists the tools of the server.
	 *
	 * @return array<int,Tool>
	 * @throws AiException On failure.
	 */
	public function list_tools(): array {
		$answer = $this->request( 'tools/list', array() );
		$tools  = array();
		foreach ( (array) ( $answer['result']['tools'] ?? array() ) as $entry ) {
			$tool = Tool::from_array( $entry );
			if ( $tool ) {
				$tools[] = $tool;
			}
		}
		if ( ! isset( $answer['result']['tools'] ) || ! is_array( $answer['result']['tools'] ) ) {
			throw new AiException( esc_html__( 'The connector returned no tool list.', 'cross-source-fact-check' ) );
		}
		return $tools;
	}

	/**
	 * Calls one tool.
	 *
	 * @param string              $name      Tool name.
	 * @param array<string,mixed> $arguments Arguments.
	 * @return array{text:string,error:bool} Text parts joined; error is the tool's own isError flag.
	 * @throws AiException On protocol failure.
	 */
	public function call_tool( string $name, array $arguments = array() ): array {
		$answer = $this->request(
			'tools/call',
			array(
				'name'      => $name,
				'arguments' => $arguments ? $arguments : new \stdClass(),
			)
		);
		$result = $answer['result'] ?? null;
		if ( ! is_array( $result ) ) {
			throw new AiException( esc_html__( 'The connector returned no result.', 'cross-source-fact-check' ) );
		}
		$parts = array();
		foreach ( (array) ( $result['content'] ?? array() ) as $part ) {
			if ( is_array( $part ) && 'text' === ( $part['type'] ?? '' ) && is_string( $part['text'] ?? null ) ) {
				$parts[] = $part['text'];
			}
		}
		return array(
			'text'  => implode( "\n", $parts ),
			'error' => ! empty( $result['isError'] ),
		);
	}

	/**
	 * One request with an id; returns the decoded JSON-RPC answer.
	 *
	 * @param string              $method Method.
	 * @param array<string,mixed> $params Parameters.
	 * @return array<string,mixed>
	 * @throws AiException On failure.
	 */
	private function request( string $method, array $params ): array {
		$this->initialize();
		$payload = array(
			'jsonrpc' => '2.0',
			'id'      => $this->next_id++,
			'method'  => $method,
		);
		if ( $params ) {
			$payload['params'] = $params;
		}
		$reply = $this->transport->post( $payload, $this->headers() );
		$this->check_status( $reply['status'] );
		if ( null === $reply['data'] ) {
			throw new AiException( esc_html__( 'The connector answer cannot be read.', 'cross-source-fact-check' ) );
		}
		if ( isset( $reply['data']['error'] ) ) {
			$message = is_array( $reply['data']['error'] ) ? (string) ( $reply['data']['error']['message'] ?? '' ) : '';
			throw new AiException( esc_html( sprintf( 'MCP %s', mb_substr( $message, 0, 200 ) ) ) );
		}
		return $reply['data'];
	}

	/**
	 * Session header, if the server gave a session.
	 *
	 * @return array<string,string>
	 */
	private function headers(): array {
		return '' !== $this->session ? array( 'Mcp-Session-Id' => $this->session ) : array();
	}

	/**
	 * Maps status codes to failures.
	 *
	 * @param int $status HTTP status.
	 * @throws AiException On anything outside 2xx.
	 */
	private function check_status( int $status ): void {
		if ( in_array( $status, array( 401, 403 ), true ) ) {
			throw new AiException( esc_html__( 'The connector rejected the token.', 'cross-source-fact-check' ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			throw new AiException( esc_html( sprintf( 'HTTP %d', $status ) ) );
		}
	}
}
