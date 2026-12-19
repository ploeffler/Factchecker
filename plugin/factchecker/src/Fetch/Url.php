<?php
/**
 * URL helpers: article identity, public-address check, same site, joining.
 * Identity and checks ported from PersonalNewsHost (scripts/collect_news.py,
 * scripts/article_enrichment.py, GPL-3.0).
 *
 * @package Factchecker
 */

namespace Factchecker\Fetch;

// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure helpers, also used without WordPress (unit tests).
/**
 * Pure URL functions without WordPress dependencies.
 */
final class Url {

	/**
	 * Stable 24-hex id of an article: normalized URL without tracking
	 * parameters, or feed plus headline when there is no URL.
	 *
	 * @param string $url   Article URL.
	 * @param string $title Headline.
	 * @param string $feed  Feed URL.
	 */
	public static function identity( string $url, string $title, string $feed = '' ): string {
		if ( preg_match( '#^https?://#', $url ) ) {
			$p     = parse_url( $url );
			$pairs = array();
			foreach ( explode( '&', $p['query'] ?? '' ) as $chunk ) {
				if ( '' === $chunk || ! str_contains( $chunk, '=' ) ) {
					continue;
				}
				[ $key, $value ] = array_map( 'urldecode', explode( '=', $chunk, 2 ) );
				if ( '' === $value || str_starts_with( $key, 'utm_' ) || in_array( $key, array( 'ref', 'fbclid' ), true ) ) {
					continue;
				}
				$pairs[] = self::plus( $key ) . '=' . self::plus( $value );
			}
			$netloc = strtolower( ( isset( $p['user'] ) ? $p['user'] . ( isset( $p['pass'] ) ? ':' . $p['pass'] : '' ) . '@' : '' ) . ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) );
			$value  = $p['scheme'] . '://' . $netloc . ( $p['path'] ?? '' ) . ( $pairs ? '?' . implode( '&', $pairs ) : '' );
		} else {
			$value = $feed . '|' . mb_convert_case( $title, MB_CASE_FOLD, 'UTF-8' );
		}
		return substr( hash( 'sha256', $value ), 0, 24 );
	}

	/**
	 * Like Python's quote_plus.
	 *
	 * @param string $value Raw value.
	 */
	private static function plus( string $value ): string {
		return str_replace( '%20', '+', rawurlencode( $value ) );
	}

	/**
	 * Host without "www.".
	 *
	 * @param string $url URL.
	 */
	public static function host( string $url ): string {
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Public http(s) URL: no credentials, no localhost, no private or reserved IP.
	 * With $resolve the host's addresses are checked too.
	 *
	 * @param string $url     URL.
	 * @param bool   $resolve Look up DNS.
	 */
	public static function allowed( string $url, bool $resolve = false ): bool {
		$p = parse_url( $url );
		if ( ! $p || ! in_array( $p['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return false;
		}
		$host = strtolower( trim( $p['host'], '[]' ) );
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) ) {
			return false;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::public_ip( $host );
		}
		if ( $resolve ) {
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- lookup failures are a "no".
			if ( ! $records ) {
				return false;
			}
			foreach ( $records as $record ) {
				if ( ! self::public_ip( $record['ip'] ?? $record['ipv6'] ?? '' ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Whether an IP address is globally routable.
	 *
	 * @param string $ip Address.
	 */
	private static function public_ip( string $ip ): bool {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Same site, ignoring "www.".
	 *
	 * @param string $first  URL.
	 * @param string $second URL.
	 */
	public static function same_site( string $first, string $second ): bool {
		$a = self::host( $first );
		$b = self::host( $second );
		return '' !== $a && ( $a === $b || str_ends_with( $a, '.' . $b ) || str_ends_with( $b, '.' . $a ) );
	}

	/**
	 * Resolves a possibly relative reference against a base URL.
	 *
	 * @param string $base Base URL.
	 * @param string $ref  Reference.
	 */
	public static function absolute( string $base, string $ref ): string {
		$ref = trim( $ref );
		if ( '' === $ref ) {
			return $base;
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*:#i', $ref ) ) {
			return $ref;
		}
		$b      = parse_url( $base );
		$origin = ( $b['scheme'] ?? 'https' ) . '://' . ( $b['host'] ?? '' ) . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		if ( str_starts_with( $ref, '//' ) ) {
			return ( $b['scheme'] ?? 'https' ) . ':' . $ref;
		}
		if ( str_starts_with( $ref, '/' ) ) {
			return $origin . $ref;
		}
		if ( str_starts_with( $ref, '?' ) || str_starts_with( $ref, '#' ) ) {
			return $origin . ( $b['path'] ?? '/' ) . $ref;
		}
		$dir   = preg_replace( '#/[^/]*$#', '/', $b['path'] ?? '/' );
		$parts = array();
		foreach ( explode( '/', $dir . $ref ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $parts );
			} elseif ( '.' !== $segment ) {
				$parts[] = $segment;
			}
		}
		return $origin . '/' . ltrim( implode( '/', $parts ), '/' );
	}
}
