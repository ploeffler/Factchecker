<?php
/**
 * Small JSON-over-HTTP helper on top of the WordPress HTTP API.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Sends JSON requests and decodes JSON responses.
 */
final class Http {

	/**
	 * Performs a request and returns [status, decoded body].
	 *
	 * @param string              $method  GET|POST|DELETE.
	 * @param string              $url     URL.
	 * @param array<string,string> $headers Headers.
	 * @param array<mixed>|null   $body    JSON body.
	 * @param int                 $timeout Seconds.
	 * @return array{0:int,1:mixed}
	 * @throws AiException On network errors.
	 */
	public static function request( string $method, string $url, array $headers = array(), ?array $body = null, int $timeout = 120 ): array {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new AiException( esc_html( $response->get_error_message() ) );
		}
		return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	/**
	 * Like request(), but throws on any status outside 2xx.
	 *
	 * @param string              $method  Method.
	 * @param string              $url     URL.
	 * @param array<string,string> $headers Headers.
	 * @param array<mixed>|null   $body    Body.
	 * @param int                 $timeout Seconds.
	 * @return mixed Decoded body.
	 * @throws AiException On failure.
	 */
	public static function ok( string $method, string $url, array $headers = array(), ?array $body = null, int $timeout = 120 ) {
		list( $status, $data ) = self::request( $method, $url, $headers, $body, $timeout );
		if ( $status < 200 || $status >= 300 ) {
			$detail = is_array( $data ) ? (string) ( $data['error']['message'] ?? $data['message'] ?? $data['detail'] ?? $data['error'] ?? '' ) : '';
			throw new AiException( esc_html( sprintf( 'HTTP %d %s', $status, is_string( $detail ) ? $detail : '' ) ) );
		}
		return $data;
	}

	/**
	 * Decodes JSON from model text, tolerating ```json fences and text around it.
	 *
	 * @param string $text Model output.
	 * @return array<mixed>
	 * @throws AiException When no JSON object is found.
	 */
	public static function json_from_text( string $text ): array {
		$text = trim( $text );
		if ( preg_match( '/```(?:json)?\s*(.*?)```/s', $text, $m ) ) {
			$text = trim( $m[1] );
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			$start = strpos( $text, '{' );
			$end   = strrpos( $text, '}' );
			if ( false !== $start && false !== $end && $end > $start ) {
				$data = json_decode( substr( $text, $start, $end - $start + 1 ), true );
			}
		}
		if ( ! is_array( $data ) ) {
			throw new AiException( esc_html__( 'The answer contains no valid JSON.', 'cross-source-fact-check' ) );
		}
		return $data;
	}
}
