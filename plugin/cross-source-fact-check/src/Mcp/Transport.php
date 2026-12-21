<?php
/**
 * HTTP side of the MCP client: one JSON-RPC post with the safety rules.
 *
 * Only https, no credentials in the address, no private or local hosts, no
 * redirects, a size limit on the answer and a time limit on the call.
 *
 * @package Factchecker
 */

namespace Factchecker\Mcp;

use Factchecker\AI\AiException;
use Factchecker\Connections\Secrets;
use Factchecker\Fetch\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Sends JSON-RPC messages to an MCP server (Streamable HTTP, Bearer token).
 */
final class Transport {

	public const MAX_BYTES = 1048576;

	/**
	 * Server address.
	 *
	 * @var string
	 */
	private string $url;

	/**
	 * Bearer token (never put into messages).
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Seconds per call.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Look up DNS and reject private addresses.
	 *
	 * @var bool
	 */
	private bool $resolve;

	/**
	 * Constructor.
	 *
	 * @param string $url     Server address (https).
	 * @param string $token   Bearer token, may be empty.
	 * @param int    $timeout Seconds per call (1 to 120).
	 * @param bool   $resolve Check the host's DNS addresses too.
	 */
	public function __construct( string $url, string $token = '', int $timeout = 30, bool $resolve = true ) {
		$this->url     = trim( $url );
		$this->token   = $token;
		$this->timeout = max( 1, min( 120, $timeout ) );
		$this->resolve = $resolve;
	}

	/**
	 * Throws unless the address may be called.
	 *
	 * @throws AiException When not https or not public.
	 */
	public function guard(): void {
		if ( 'https' !== strtolower( (string) wp_parse_url( $this->url, PHP_URL_SCHEME ) ) ) {
			throw new AiException( esc_html__( 'The connector address must use https.', 'cross-source-fact-check' ) );
		}
		if ( ! Url::allowed( $this->url, $this->resolve ) ) {
			throw new AiException( esc_html__( 'The connector address is not a public address.', 'cross-source-fact-check' ) );
		}
	}

	/**
	 * Posts one message.
	 *
	 * @param array<string,mixed>  $payload JSON-RPC message.
	 * @param array<string,string> $extra   Extra headers (e.g. Mcp-Session-Id).
	 * @return array{status:int,data:?array<mixed>,session:string}
	 * @throws AiException On unsafe addresses and network errors.
	 */
	public function post( array $payload, array $extra = array() ): array {
		$this->guard();
		$headers = array_merge(
			array(
				'Accept'       => 'application/json, text/event-stream',
				'Content-Type' => 'application/json',
			),
			$extra
		);
		if ( '' !== $this->token ) {
			$headers['Authorization'] = 'Bearer ' . $this->token;
		}
		$response = wp_remote_request(
			$this->url,
			array(
				'method'              => 'POST',
				'timeout'             => $this->timeout,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => $headers,
				'body'                => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new AiException( esc_html( Secrets::mask( $response->get_error_message() . '' ) ) );
		}
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) && '' !== $raw ) {
			$data = self::from_event_stream( $raw );
		}
		$session = '';
		foreach ( (array) ( $response['headers'] ?? array() ) as $name => $value ) {
			if ( 'mcp-session-id' === strtolower( (string) $name ) ) {
				$session = is_array( $value ) ? (string) reset( $value ) : (string) $value;
			}
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'data'    => is_array( $data ) ? $data : null,
			'session' => $session,
		);
	}

	/**
	 * The JSON message in a text/event-stream body (last "data:" line that decodes).
	 *
	 * @param string $raw Body.
	 * @return array<mixed>|null
	 */
	public static function from_event_stream( string $raw ): ?array {
		$found = null;
		foreach ( preg_split( '/\r?\n/', $raw ) ?: array() as $line ) {
			if ( str_starts_with( $line, 'data:' ) ) {
				$decoded = json_decode( trim( substr( $line, 5 ) ), true );
				if ( is_array( $decoded ) ) {
					$found = $decoded;
				}
			}
		}
		return $found;
	}
}
