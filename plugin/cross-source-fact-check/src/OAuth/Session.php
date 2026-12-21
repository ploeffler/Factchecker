<?php
/**
 * Gives a connector a valid access token: renews it before it expires or after a 401, with a lock against parallel renewals,
 * and signs out (revoke at the provider, then forget). Network calls go through a callable, so tests need no network.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Token use of one connector.
 */
final class Session {

	public const LOCK_SECONDS = 30;

	/**
	 * Sends a form post: fn( string $url, array $fields ): array{status:int,data:?array} (https only, public addresses only).
	 *
	 * @var callable
	 */
	private $post;

	/**
	 * Constructor.
	 *
	 * @param callable|null $post Form sender; null = WordPress HTTP.
	 */
	public function __construct( ?callable $post = null ) {
		$this->post = $post ?? array( self::class, 'wp_post' );
	}

	/**
	 * Valid access token, renewed when needed; empty when the connector must sign in again.
	 *
	 * @param string $id        Connector id.
	 * @param string $mcp_url   Address of the MCP server.
	 * @param int    $now       Time.
	 * @param bool   $force     Renew even if not expired (after a 401).
	 */
	public function access_token( string $id, string $mcp_url, int $now, bool $force = false ): string {
		$e     = Store::get( $id );
		$token = $e['token'];
		if ( ! $token ) {
			return '';
		}
		if ( ! $force && ! $token->needs_refresh( $now ) ) {
			return $token->access;
		}
		if ( ! $token->can_refresh() || '' === (string) ( $e['server']['token_endpoint'] ?? '' ) ) {
			return $force || $token->needs_refresh( $now ) ? '' : $token->access;
		}
		$lock = 'factchecker_oauth_lock_' . md5( $id );
		if ( get_transient( $lock ) ) { // Another request renews right now: use what is stored.
			return $token->needs_refresh( $now ) && $now >= $token->expires_at ? '' : $token->access;
		}
		set_transient( $lock, 1, self::LOCK_SECONDS );
		try {
			$answer = ( $this->post )( (string) $e['server']['token_endpoint'], Flow::refresh_request( $token->refresh, $e['client_id'], $mcp_url ) );
			$new    = 200 === (int) $answer['status'] ? Flow::token( (array) $answer['data'], $now, $token->refresh ) : null;
			if ( ! $new ) {
				if ( in_array( (int) $answer['status'], array( 400, 401 ), true ) ) {
					Store::clear_token( $id ); // The grant is gone: sign in again.
				}
				return '';
			}
			Store::save_token( $id, $new );
			return $new->access;
		} finally {
			delete_transient( $lock );
		}
	}

	/**
	 * Signs out: revokes the refresh and access token at the provider when it offers that, then forgets them.
	 *
	 * @param string $id Connector id.
	 * @return bool Whether the provider confirmed the revocation (the tokens are forgotten either way).
	 */
	public function sign_out( string $id ): bool {
		$e     = Store::get( $id );
		$token = $e['token'];
		$ok    = false;
		$url   = (string) ( $e['server']['revocation_endpoint'] ?? '' );
		if ( $token && '' !== $url ) {
			$ok = true;
			foreach ( array( array( $token->refresh, 'refresh_token' ), array( $token->access, 'access_token' ) ) as $pair ) {
				if ( '' !== $pair[0] ) {
					$answer = ( $this->post )( $url, Flow::revoke_request( $pair[0], $pair[1], $e['client_id'] ) );
					$ok     = $ok && 200 === (int) $answer['status'];
				}
			}
		}
		Store::clear_token( $id );
		return $ok;
	}

	/**
	 * Default sender: https form post without redirects, public addresses only, answer size limited.
	 *
	 * @param string               $url    Address.
	 * @param array<string,string> $fields Form fields.
	 * @return array{status:int,data:?array<mixed>}
	 */
	public static function wp_post( string $url, array $fields ): array {
		if ( ! \Factchecker\Fetch\Url::allowed( $url, true ) || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return array(
				'status' => 0,
				'data'   => null,
			);
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'limit_response_size' => 262144,
				'headers'             => array( 'Accept' => 'application/json' ),
				'body'                => $fields,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 0,
				'data'   => null,
			);
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'data'   => is_array( $data ) ? $data : null,
		);
	}

	/**
	 * Default GET for discovery: https only, public addresses only, no redirects, size limited.
	 *
	 * @param string $url Address.
	 * @return array<mixed>|null Decoded JSON or null.
	 */
	public static function wp_get( string $url ): ?array {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! \Factchecker\Fetch\Url::allowed( $url, true ) ) {
			return null;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 0,
				'limit_response_size' => 262144,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Default JSON post (client registration): same safety rules as wp_post().
	 *
	 * @param string       $url  Address.
	 * @param array<mixed> $body Body.
	 * @return array{status:int,data:?array<mixed>}
	 */
	public static function wp_json( string $url, array $body ): array {
		$none = array(
			'status' => 0,
			'data'   => null,
		);
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! \Factchecker\Fetch\Url::allowed( $url, true ) ) {
			return $none;
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'limit_response_size' => 262144,
				'headers'             => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'body'                => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $none;
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'data'   => is_array( $data ) ? $data : null,
		);
	}
}
