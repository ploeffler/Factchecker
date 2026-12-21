<?php
/**
 * Connects the sign-in library to a connector: begin (discovery, registration, redirect address), finish (code to tokens),
 * and a connector copy that carries the current access token. Network goes through callables, so tests need no network.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

use Factchecker\Connectors\Connector;

defined( 'ABSPATH' ) || exit;

/**
 * Sign-in of one connector.
 */
final class Link {

	public const PENDING_SECONDS = 600;
	public const CLIENT_NAME     = 'Factchecker';

	/**
	 * Discovery GET: fn( string $url ): ?array.
	 *
	 * @var callable
	 */
	private $get;

	/**
	 * Registration POST: fn( string $url, array $body ): array{status:int,data:?array}.
	 *
	 * @var callable
	 */
	private $json;

	/**
	 * Token POST: fn( string $url, array $fields ): array{status:int,data:?array}.
	 *
	 * @var callable
	 */
	private $form;

	/**
	 * Constructor.
	 *
	 * @param callable|null $get  Discovery GET.
	 * @param callable|null $json Registration POST.
	 * @param callable|null $form Token POST.
	 */
	public function __construct( ?callable $get = null, ?callable $json = null, ?callable $form = null ) {
		$this->get  = $get ?? array( Session::class, 'wp_get' );
		$this->json = $json ?? array( Session::class, 'wp_json' );
		$this->form = $form ?? array( Session::class, 'wp_post' );
	}

	/**
	 * Return address in the admin (the browser of the admin must reach it).
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=factchecker_oauth_return' );
	}

	/**
	 * Whether the return address is probably not reachable from outside (local or private host).
	 *
	 * @param string $uri Address.
	 */
	public static function is_local( string $uri ): bool {
		$host = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.test' ) || str_ends_with( $host, '.internal' ) ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return false;
	}

	/**
	 * Begins a sign-in: finds the endpoints, registers the client when needed and returns the address for the browser.
	 *
	 * @param Connector $k       Connector.
	 * @param int       $user_id Admin who signs in.
	 * @return array{url:string}|array{error:string} error: discovery, registration or address.
	 */
	public function begin( Connector $k, int $user_id ): array {
		if ( 'https' !== strtolower( (string) wp_parse_url( $k->url, PHP_URL_SCHEME ) ) ) {
			return array( 'error' => 'address' );
		}
		$known  = Store::get( $k->id );
		$server = $known['server'];
		$client = $known['client_id'];
		if ( ! $server || '' === $client || ! str_starts_with( (string) ( $server['authorization_endpoint'] ?? '' ), 'https://' ) ) {
			$server = Discovery::run( $k->url, $this->get );
			if ( ! $server ) {
				return array( 'error' => 'discovery' );
			}
			$client = '';
		}
		$redirect = self::redirect_uri();
		if ( '' === $client ) {
			if ( '' === $server['registration_endpoint'] ) {
				return array( 'error' => 'registration' );
			}
			$answer = ( $this->json )( $server['registration_endpoint'], Flow::registration_body( $redirect, self::CLIENT_NAME ) );
			$client = in_array( (int) $answer['status'], array( 200, 201 ), true ) ? Flow::client_id( (array) $answer['data'] ) : '';
			if ( '' === $client ) {
				return array( 'error' => 'registration' );
			}
		}
		Store::save_client( $k->id, $server, $client );
		$verifier = Pkce::verifier();
		$state    = Pkce::state();
		set_transient(
			self::pending_key( $state ),
			array(
				'id'       => $k->id,
				'verifier' => $verifier,
				'user'     => $user_id,
				'url'      => $k->url,
			),
			self::PENDING_SECONDS
		);
		return array( 'url' => Flow::authorization_url( $server['authorization_endpoint'], $client, $redirect, Pkce::challenge( $verifier ), $state, '', $k->url ) );
	}

	/**
	 * Finishes a sign-in from the return request.
	 *
	 * @param array<string,mixed> $query   Query values (unslashed).
	 * @param int                 $user_id Current admin.
	 * @param int                 $now     Time.
	 * @return array{id:string}|array{error:string} The connector id, or an error code.
	 */
	public function finish( array $query, int $user_id, int $now ): array {
		$state   = (string) ( $query['state'] ?? '' );
		$pending = '' !== $state ? get_transient( self::pending_key( $state ) ) : false;
		if ( ! is_array( $pending ) || (int) $pending['user'] !== $user_id ) {
			return array( 'error' => 'state' );
		}
		delete_transient( self::pending_key( $state ) ); // One use only.
		$read = Flow::callback( $query, $state );
		if ( isset( $read['error'] ) ) {
			return $read;
		}
		$known = Store::get( (string) $pending['id'] );
		$ep    = (string) ( $known['server']['token_endpoint'] ?? '' );
		if ( '' === $ep || '' === $known['client_id'] ) {
			return array( 'error' => 'token' );
		}
		$answer = ( $this->form )( $ep, Flow::code_request( $read['code'], (string) $pending['verifier'], $known['client_id'], self::redirect_uri(), (string) $pending['url'] ) );
		$token  = 200 === (int) $answer['status'] ? Flow::token( (array) $answer['data'], $now ) : null;
		if ( ! $token ) {
			return array( 'error' => 'token' );
		}
		Store::save_token( (string) $pending['id'], $token );
		return array( 'id' => (string) $pending['id'] );
	}

	/**
	 * Name of the transient that holds a pending sign-in.
	 *
	 * @param string $state State value.
	 */
	public static function pending_key( string $state ): string {
		return 'factchecker_oauth_pending_' . md5( $state );
	}

	/**
	 * Whether a connector uses a sign-in (a client is registered for it).
	 *
	 * @param string $id Connector id.
	 */
	public static function linked( string $id ): bool {
		return '' !== Store::get( $id )['client_id'];
	}

	/**
	 * Copy of the connector with the current access token (renewed when needed); unchanged when it does not use a sign-in.
	 * Only for use, never for saving: the token must not end up in the connector's own storage.
	 *
	 * @param Connector $k Connector.
	 */
	public static function resolve( Connector $k ): Connector {
		if ( ! self::linked( $k->id ) ) {
			return $k;
		}
		return $k->with( array( 'token' => ( new Session() )->access_token( $k->id, $k->url, time() ) ) );
	}

	/**
	 * Copy for warnings and status lines only: counts as "has a token" while a sign-in is stored, without any network call.
	 * Never used to talk to a server.
	 *
	 * @param Connector $k Connector.
	 */
	public static function placeholder( Connector $k ): Connector {
		return self::linked( $k->id ) && Store::get( $k->id )['token'] ? $k->with( array( 'token' => 'signed-in' ) ) : $k;
	}
}
