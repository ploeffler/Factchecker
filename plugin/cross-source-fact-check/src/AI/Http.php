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
		$full = self::request_full( $method, $url, $headers, $body, $timeout );
		return array( $full[0], $full[1] );
	}

	/**
	 * Like request(), but also returns the response headers (names in lower case).
	 *
	 * @param string              $method  GET|POST|DELETE.
	 * @param string              $url     URL.
	 * @param array<string,string> $headers Headers.
	 * @param array<mixed>|null   $body    JSON body.
	 * @param int                 $timeout Seconds.
	 * @return array{0:int,1:mixed,2:array<string,string>,3:string} Status, decoded body, headers, raw body.
	 * @throws AiException On network errors.
	 */
	public static function request_full( string $method, string $url, array $headers = array(), ?array $body = null, int $timeout = 120 ): array {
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
		$received = array();
		if ( isset( $response['headers'] ) && ( is_array( $response['headers'] ) || $response['headers'] instanceof \ArrayAccess || $response['headers'] instanceof \Traversable ) ) {
			foreach ( $response['headers'] as $name => $value ) {
				$received[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
			}
		}
		$raw = (string) wp_remote_retrieve_body( $response );
		return array( (int) wp_remote_retrieve_response_code( $response ), json_decode( $raw, true ), $received, $raw );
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
		$data = self::try_json( $text );
		if ( null === $data ) {
			throw new AiException( esc_html__( 'The answer contains no valid JSON.', 'cross-source-fact-check' ) );
		}
		return $data;
	}

	/**
	 * Like json_from_text(), but returns null instead of throwing. Accepts the plain
	 * text, a ```json fence, or prose around one or several objects; with several
	 * objects the last one wins (an agent's final answer comes after its working notes).
	 *
	 * @param string $text Model output.
	 * @return array<mixed>|null
	 */
	public static function try_json( string $text ): ?array {
		$text = trim( $text );
		$data = json_decode( $text, true );
		if ( is_array( $data ) ) {
			return $data;
		}
		if ( preg_match_all( '/```(?:json)?\s*(.*?)```/s', $text, $fences ) ) {
			foreach ( array_reverse( $fences[1] ) as $block ) {
				$data = json_decode( trim( $block ), true );
				if ( is_array( $data ) ) {
					return $data;
				}
			}
		}
		$found = null;
		$len   = strlen( $text );
		$pos   = 0;
		while ( $pos < $len ) {
			$start = strpos( $text, '{', $pos );
			if ( false === $start ) {
				break;
			}
			$end = self::object_end( $text, $start );
			if ( null === $end ) {
				$pos = $start + 1;
				continue;
			}
			$candidate = json_decode( substr( $text, $start, $end - $start + 1 ), true );
			if ( is_array( $candidate ) ) {
				$found = $candidate;
				$pos   = $end + 1;
			} else {
				$pos = $start + 1;
			}
		}
		return $found;
	}

	/**
	 * Position of the brace that closes the object opened at $start, ignoring braces in strings.
	 *
	 * @param string $text  Text.
	 * @param int    $start Position of the opening brace.
	 */
	private static function object_end( string $text, int $start ): ?int {
		$depth  = 0;
		$string = false;
		$len    = strlen( $text );
		for ( $i = $start; $i < $len; $i++ ) {
			$ch = $text[ $i ];
			if ( $string ) {
				if ( '\\' === $ch ) {
					++$i;
				} elseif ( '"' === $ch ) {
					$string = false;
				}
				continue;
			}
			if ( '"' === $ch ) {
				$string = true;
			} elseif ( '{' === $ch ) {
				++$depth;
			} elseif ( '}' === $ch ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return null;
	}
}
