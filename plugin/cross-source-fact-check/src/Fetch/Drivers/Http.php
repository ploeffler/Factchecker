<?php
/**
 * Small JSON HTTP helper shared by the fetch drivers.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch\Drivers;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one request and returns the decoded answer or throws a short error.
 */
final class Http {

	/**
	 * Sends a request.
	 *
	 * @param string              $method  GET or POST.
	 * @param string              $url     Endpoint (https).
	 * @param string              $key     Key sent as bearer token.
	 * @param array<string,mixed> $body    JSON body for POST.
	 * @param int                 $timeout Seconds.
	 * @param string              $scheme  Authorization scheme (Bearer, or Key for fal.ai).
	 * @return array<string,mixed> Decoded JSON (an empty array for an empty answer).
	 * @throws \RuntimeException On network errors, non-2xx answers and invalid JSON.
	 */
	public static function json( string $method, string $url, string $key, array $body = array(), int $timeout = 25, string $scheme = 'Bearer' ): array {
		$args = array(
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => $scheme . ' ' . $key,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);
		if ( 'POST' === $method ) {
			$args['body'] = (string) wp_json_encode( $body );
			$response     = wp_safe_remote_post( $url, $args );
		} else {
			$response = wp_safe_remote_get( $url, $args );
		}
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( $response->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, masked and escaped on output.
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$text = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $text, true );
		if ( $code < 200 || $code >= 300 ) {
			$detail = is_array( $data ) ? (string) ( $data['error']['message'] ?? $data['error'] ?? $data['detail'] ?? $data['message'] ?? '' ) : '';
			throw new \RuntimeException( 'HTTP ' . $code . ( '' === $detail ? '' : ': ' . mb_substr( $detail, 0, 200 ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'Invalid answer' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $data;
	}
}
