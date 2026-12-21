<?php
/**
 * Finds the sign-in endpoints of an MCP server: protected resource metadata (RFC 9728), then authorization server metadata (RFC 8414).
 * The parsing is pure; fetching goes through a callable so tests need no network.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Discovery of authorization servers.
 */
final class Discovery {

	/**
	 * Address of the protected resource metadata for a resource URL (RFC 9728 section 3.1).
	 *
	 * @param string $resource_url Address of the MCP server.
	 */
	public static function resource_metadata_url( string $resource_url ): string {
		$p = wp_parse_url( $resource_url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || 'https' !== ( $p['scheme'] ?? '' ) ) {
			return '';
		}
		$port = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
		$path = rtrim( (string) ( $p['path'] ?? '' ), '/' );
		return 'https://' . $p['host'] . $port . '/.well-known/oauth-protected-resource' . $path;
	}

	/**
	 * Candidate addresses of the authorization server metadata for an issuer (RFC 8414 and OpenID).
	 *
	 * @param string $issuer Issuer address.
	 * @return string[]
	 */
	public static function server_metadata_urls( string $issuer ): array {
		$p = wp_parse_url( $issuer );
		if ( ! is_array( $p ) || empty( $p['host'] ) || 'https' !== ( $p['scheme'] ?? '' ) ) {
			return array();
		}
		$base = 'https://' . $p['host'] . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
		$path = rtrim( (string) ( $p['path'] ?? '' ), '/' );
		return array_values(
			array_unique(
				array(
					$base . '/.well-known/oauth-authorization-server' . $path,
					$base . '/.well-known/openid-configuration' . $path,
					$base . $path . '/.well-known/openid-configuration',
				)
			)
		);
	}

	/**
	 * Address of the resource metadata named in a WWW-Authenticate header (RFC 9728 section 5.1).
	 *
	 * @param string $header Header value.
	 */
	public static function from_challenge( string $header ): string {
		if ( preg_match( '/resource_metadata="([^"]+)"/i', $header, $m ) && str_starts_with( $m[1], 'https://' ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Checks authorization server metadata: https endpoints and S256 support.
	 *
	 * @param array<mixed> $meta Decoded metadata.
	 * @return array{issuer:string,authorization_endpoint:string,token_endpoint:string,registration_endpoint:string,revocation_endpoint:string,scopes:string[]}|null Null when the server cannot be used.
	 */
	public static function parse_server( array $meta ): ?array {
		$out = array();
		foreach ( array( 'issuer', 'authorization_endpoint', 'token_endpoint' ) as $key ) {
			$value = (string) ( $meta[ $key ] ?? '' );
			if ( ! str_starts_with( $value, 'https://' ) ) {
				return null;
			}
			$out[ $key ] = $value;
		}
		$methods = (array) ( $meta['code_challenge_methods_supported'] ?? array() );
		if ( ! in_array( 'S256', $methods, true ) ) {
			return null; // OAuth 2.1: without PKCE S256 the plugin does not sign in.
		}
		foreach ( array( 'registration_endpoint', 'revocation_endpoint' ) as $key ) {
			$value       = (string) ( $meta[ $key ] ?? '' );
			$out[ $key ] = str_starts_with( $value, 'https://' ) ? $value : '';
		}
		$out['scopes'] = array_values( array_filter( array_map( 'strval', (array) ( $meta['scopes_supported'] ?? array() ) ) ) );
		return $out;
	}

	/**
	 * Authorization servers named by protected resource metadata.
	 *
	 * @param array<mixed> $meta Decoded metadata.
	 * @return string[] Issuer addresses (https only).
	 */
	public static function parse_resource( array $meta ): array {
		$list = array_filter( array_map( 'strval', (array) ( $meta['authorization_servers'] ?? array() ) ), static fn( string $u ): bool => str_starts_with( $u, 'https://' ) );
		return array_values( $list );
	}

	/**
	 * Runs the discovery for an MCP server.
	 *
	 * @param string   $resource_url Address of the MCP server.
	 * @param callable $get          fn( string $url ): ?array — decoded JSON of an https GET or null.
	 * @return array{issuer:string,authorization_endpoint:string,token_endpoint:string,registration_endpoint:string,revocation_endpoint:string,scopes:string[]}|null
	 */
	public static function run( string $resource_url, callable $get ): ?array {
		$issuers = array();
		$url     = self::resource_metadata_url( $resource_url );
		if ( '' !== $url ) {
			$issuers = self::parse_resource( (array) $get( $url ) );
		}
		if ( ! $issuers ) { // Older servers: the server itself is the issuer.
			$p       = wp_parse_url( $resource_url );
			$issuers = is_array( $p ) && ! empty( $p['host'] ) ? array( 'https://' . $p['host'] . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' ) ) : array();
		}
		foreach ( $issuers as $issuer ) {
			foreach ( self::server_metadata_urls( $issuer ) as $candidate ) {
				$server = self::parse_server( (array) $get( $candidate ) );
				if ( $server ) {
					return $server;
				}
			}
		}
		return null;
	}
}
