<?php
/**
 * Builds the requests of the sign-in (authorization code with PKCE, refresh, revoke, client registration) and reads the answers.
 * Pure: no network, so it is testable. Tokens are never printed.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Request builders and answer parsers.
 */
final class Flow {

	/**
	 * Body of the dynamic client registration (RFC 7591) for a public client.
	 *
	 * @param string $redirect_uri Return address in the admin.
	 * @param string $client_name  Name shown to the user at the provider.
	 * @return array<string,mixed>
	 */
	public static function registration_body( string $redirect_uri, string $client_name ): array {
		return array(
			'client_name'                => $client_name,
			'redirect_uris'              => array( $redirect_uri ),
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => 'none',
		);
	}

	/**
	 * Client id from the registration answer.
	 *
	 * @param array<mixed> $answer Decoded answer.
	 */
	public static function client_id( array $answer ): string {
		$id = (string) ( $answer['client_id'] ?? '' );
		return strlen( $id ) <= 512 ? $id : '';
	}

	/**
	 * Address the admin's browser is sent to.
	 *
	 * @param string $endpoint     Authorization endpoint.
	 * @param string $client_id    Client id.
	 * @param string $redirect_uri Return address.
	 * @param string $challenge    PKCE challenge.
	 * @param string $state        State.
	 * @param string $scope        Scopes, space separated (may be empty).
	 * @param string $mcp_url     Address of the MCP server (RFC 8707).
	 */
	public static function authorization_url( string $endpoint, string $client_id, string $redirect_uri, string $challenge, string $state, string $scope = '', string $mcp_url = '' ): string {
		$args = array(
			'response_type'         => 'code',
			'client_id'             => $client_id,
			'redirect_uri'          => $redirect_uri,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
			'state'                 => $state,
		);
		if ( '' !== $scope ) {
			$args['scope'] = $scope;
		}
		if ( '' !== $mcp_url ) {
			$args['resource'] = $mcp_url;
		}
		return $endpoint . ( str_contains( $endpoint, '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Reads the return request: the code, or null when the state differs or the provider reported an error.
	 *
	 * @param array<string,mixed> $query    Query values (unslashed).
	 * @param string              $expected State stored when the sign-in began.
	 * @return array{code:string}|array{error:string}
	 */
	public static function callback( array $query, string $expected ): array {
		$state = (string) ( $query['state'] ?? '' );
		if ( '' === $expected || ! hash_equals( $expected, $state ) ) {
			return array( 'error' => 'state' );
		}
		if ( ! empty( $query['error'] ) ) {
			return array( 'error' => (string) preg_replace( '/[^a-z_]/', '', strtolower( (string) $query['error'] ) ) );
		}
		$code = (string) ( $query['code'] ?? '' );
		return '' !== $code && strlen( $code ) <= 2048 ? array( 'code' => $code ) : array( 'error' => 'code' );
	}

	/**
	 * Form fields to exchange the code for tokens.
	 *
	 * @param string $code         Code.
	 * @param string $verifier     PKCE verifier.
	 * @param string $client_id    Client id.
	 * @param string $redirect_uri Return address.
	 * @param string $mcp_url     Address of the MCP server.
	 * @return array<string,string>
	 */
	public static function code_request( string $code, string $verifier, string $client_id, string $redirect_uri, string $mcp_url = '' ): array {
		return array_filter(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $verifier,
				'client_id'     => $client_id,
				'redirect_uri'  => $redirect_uri,
				'resource'      => $mcp_url,
			),
			static fn( string $v ): bool => '' !== $v
		);
	}

	/**
	 * Form fields to renew the access token.
	 *
	 * @param string $refresh   Refresh token.
	 * @param string $client_id Client id.
	 * @param string $mcp_url  Address of the MCP server.
	 * @return array<string,string>
	 */
	public static function refresh_request( string $refresh, string $client_id, string $mcp_url = '' ): array {
		return array_filter(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
				'client_id'     => $client_id,
				'resource'      => $mcp_url,
			),
			static fn( string $v ): bool => '' !== $v
		);
	}

	/**
	 * Form fields to revoke a token (RFC 7009).
	 *
	 * @param string $token     Token.
	 * @param string $hint      access_token or refresh_token.
	 * @param string $client_id Client id.
	 * @return array<string,string>
	 */
	public static function revoke_request( string $token, string $hint, string $client_id ): array {
		return array(
			'token'           => $token,
			'token_type_hint' => 'refresh_token' === $hint ? 'refresh_token' : 'access_token',
			'client_id'       => $client_id,
		);
	}

	/**
	 * Reads a token answer into a Token; the old refresh token stays when the provider sends no new one.
	 *
	 * @param array<mixed> $answer      Decoded answer.
	 * @param int          $now         Time.
	 * @param string       $old_refresh Refresh token in use.
	 * @return Token|null Null when the answer holds no access token.
	 */
	public static function token( array $answer, int $now, string $old_refresh = '' ): ?Token {
		$access = (string) ( $answer['access_token'] ?? '' );
		if ( '' === $access || 'bearer' !== strtolower( (string) ( $answer['token_type'] ?? 'Bearer' ) ) ) {
			return null;
		}
		$ttl = (int) ( $answer['expires_in'] ?? 0 );
		return new Token(
			$access,
			(string) ( $answer['refresh_token'] ?? '' ) !== '' ? (string) $answer['refresh_token'] : $old_refresh,
			$ttl > 0 ? $now + $ttl : 0,
			(string) ( $answer['scope'] ?? '' )
		);
	}
}
