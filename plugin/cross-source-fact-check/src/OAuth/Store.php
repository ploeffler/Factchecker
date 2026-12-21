<?php
/**
 * Stores the sign-in of each connector: client id, issuer endpoints and the encrypted tokens.
 * One option (not autoloaded). Tokens are encrypted with the WordPress salts (see Mirror\Vault).
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

use Factchecker\Mirror\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * Read and write the stored sign-ins.
 */
final class Store {

	public const OPTION = 'factchecker_oauth';

	/**
	 * All entries, key = connector id.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function all(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * Entry of a connector: server, client_id, tokens (decrypted) or empty.
	 *
	 * @param string $id Connector id.
	 * @return array{server:array<string,mixed>,client_id:string,token:?Token}
	 */
	public static function get( string $id ): array {
		$e     = (array) ( self::all()[ $id ] ?? array() );
		$plain = '' !== (string) ( $e['token'] ?? '' ) ? json_decode( Vault::reveal( (string) $e['token'] ), true ) : null;
		return array(
			'server'    => (array) ( $e['server'] ?? array() ),
			'client_id' => (string) ( $e['client_id'] ?? '' ),
			'token'     => is_array( $plain ) && '' !== (string) ( $plain['access'] ?? '' ) ? Token::from_array( $plain ) : null,
		);
	}

	/**
	 * Saves the server and client of a connector (keeps its tokens).
	 *
	 * @param string       $id        Connector id.
	 * @param array<mixed> $server    Endpoints from Discovery.
	 * @param string       $client_id Client id.
	 */
	public static function save_client( string $id, array $server, string $client_id ): void {
		$all                     = self::all();
		$all[ $id ]              = (array) ( $all[ $id ] ?? array() );
		$all[ $id ]['server']    = $server;
		$all[ $id ]['client_id'] = $client_id;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Saves the tokens of a connector, encrypted.
	 *
	 * @param string $id    Connector id.
	 * @param Token  $token Tokens.
	 */
	public static function save_token( string $id, Token $token ): void {
		$all                 = self::all();
		$all[ $id ]          = (array) ( $all[ $id ] ?? array() );
		$all[ $id ]['token'] = Vault::protect( (string) wp_json_encode( $token->to_array() ) );
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Forgets the tokens of a connector (the client stays registered).
	 *
	 * @param string $id Connector id.
	 */
	public static function clear_token( string $id ): void {
		$all = self::all();
		if ( isset( $all[ $id ] ) ) {
			unset( $all[ $id ]['token'] );
			update_option( self::OPTION, $all, false );
		}
	}

	/**
	 * Forgets everything of a connector (when it is deleted).
	 *
	 * @param string $id Connector id.
	 */
	public static function forget( string $id ): void {
		$all = self::all();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
	}
}
