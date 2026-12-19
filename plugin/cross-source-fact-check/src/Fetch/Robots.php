<?php
/**
 * robots.txt check before an article page is downloaded.
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal robots.txt parser (groups, Allow, Disallow, * and $, longest match wins).
 */
final class Robots {

	public const AGENT = 'factchecker';

	/**
	 * Whether a path may be fetched under a robots.txt.
	 *
	 * @param string $robots robots.txt content ("" = no restrictions).
	 * @param string $path   Path with query.
	 * @param string $agent  Our user agent token.
	 */
	public static function allows( string $robots, string $path, string $agent = self::AGENT ): bool {
		$agent  = strtolower( $agent );
		$groups = array();
		$names  = array();
		$open   = false;
		foreach ( preg_split( '/\R/', $robots ) ?: array() as $line ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', $line ) );
			if ( ! preg_match( '/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m ) ) {
				continue;
			}
			$key   = strtolower( $m[1] );
			$value = trim( $m[2] );
			if ( 'user-agent' === $key ) {
				if ( $open ) {
					$names = array();
					$open  = false;
				}
				$names[] = strtolower( $value );
				continue;
			}
			if ( ! in_array( $key, array( 'allow', 'disallow' ), true ) ) {
				continue;
			}
			$open = true;
			foreach ( $names as $name ) {
				$groups[ $name ][] = array( $key, $value );
			}
		}
		$rules = $groups[ $agent ] ?? array();
		if ( ! $rules ) {
			foreach ( $groups as $name => $list ) {
				if ( '*' !== $name && '' !== $name && str_contains( $agent, $name ) ) {
					$rules = $list;
					break;
				}
			}
		}
		$rules = $rules ?: ( $groups['*'] ?? array() );
		$best  = -1;
		$allow = true;
		foreach ( $rules as [ $type, $pattern ] ) {
			if ( '' === $pattern ) {
				continue;
			}
			$regex = '#^' . str_replace( array( '\*', '\$' ), array( '.*', '$' ), preg_quote( $pattern, '#' ) ) . '#';
			if ( preg_match( $regex, $path ) && strlen( $pattern ) >= $best ) {
				$allow = ( 'allow' === $type ) || ( strlen( $pattern ) === $best && $allow );
				$best  = strlen( $pattern );
			}
		}
		return $allow;
	}

	/**
	 * Whether the page at a URL may be fetched; the robots.txt of the host is
	 * cached for a day. Unreachable or missing robots.txt does not block.
	 *
	 * @param string $url Article URL.
	 */
	public static function url_allowed( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return false;
		}
		$key  = 'fc_robots_' . md5( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
		$body = get_transient( $key );
		if ( false === $body ) {
			$origin   = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
			$response = wp_safe_remote_get(
				$origin . '/robots.txt',
				array(
					'timeout'             => 8,
					'limit_response_size' => 500000,
					'user-agent'          => 'Factchecker/' . FACTCHECKER_VERSION . ' (WordPress; article text)',
				)
			);
			$body     = '';
			if ( ! is_wp_error( $response ) ) {
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( 200 === $code ) {
					$body = (string) wp_remote_retrieve_body( $response );
				} elseif ( $code >= 500 ) {
					// Server trouble: be careful, do not load now and retry later.
					return false;
				}
			}
			set_transient( $key, $body, DAY_IN_SECONDS );
		}
		$path = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		return self::allows( (string) $body, '' === $path ? '/' : $path );
	}
}
