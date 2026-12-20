<?php
/**
 * REST client of a display instance (WordPress REST API, application password).
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

use Factchecker\Connections\Connection;
use Factchecker\Connections\Gate;
use Factchecker\Connections\LimitException;

defined( 'ABSPATH' ) || exit;

/**
 * Every call goes through Gate::call(); answers and errors are masked.
 */
class Client {

	/**
	 * Connection to a display instance.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Creates the client.
	 *
	 * @param Connection $connection Connection of the driver "mirror".
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The connection.
	 */
	public function connection(): Connection {
		return $this->connection;
	}

	/**
	 * Address of the display instance without trailing slash; https only.
	 *
	 * @throws MirrorException When missing or not https.
	 */
	public function base(): string {
		$url = untrailingslashit( trim( $this->connection->get( 'base_url' ) ) );
		if ( '' === $url ) {
			throw new MirrorException( esc_html__( 'The address of the display instance is missing.', 'cross-source-fact-check' ) );
		}
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			throw new MirrorException( esc_html__( 'The address of the display instance must use https.', 'cross-source-fact-check' ) );
		}
		return $url;
	}

	/**
	 * The application password in plain text.
	 */
	private function password(): string {
		return Vault::reveal( $this->connection->get( 'app_password' ) );
	}

	/**
	 * Basic-auth header.
	 *
	 * @return array<string,string>
	 * @throws MirrorException When user or password is missing.
	 */
	private function auth(): array {
		$user = $this->connection->get( 'user' );
		$pass = $this->password();
		if ( '' === $user || '' === $pass ) {
			throw new MirrorException( esc_html__( 'User or application password of the display instance is missing.', 'cross-source-fact-check' ) );
		}
		return array( 'Authorization' => 'Basic ' . base64_encode( $user . ':' . $pass ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
	}

	/**
	 * Masks secrets in a message.
	 *
	 * @param string $text Text.
	 */
	public function mask( string $text ): string {
		$pass = $this->password();
		if ( strlen( $pass ) >= 4 ) {
			$text = str_replace( array( $pass, str_replace( ' ', '', $pass ) ), '***', $text );
		}
		$text = (string) preg_replace( '/\bBasic\s+[A-Za-z0-9+\/=]{8,}/', 'Basic ***', $text );
		return \Factchecker\Connections\Secrets::mask( $text, $this->connection );
	}

	/**
	 * JSON request to the REST API of the display instance.
	 *
	 * @param string              $method GET|POST|DELETE.
	 * @param string              $route  Route below /wp-json, e.g. /wp/v2/posts.
	 * @param array<mixed>|null   $body   JSON body.
	 * @param array<string,mixed> $query  Query arguments.
	 * @return array{0:int,1:mixed} Status and decoded body.
	 * @throws MirrorException On network errors, a closed gate or an HTTP status outside 2xx (except in $ok).
	 */
	public function request( string $method, string $route, ?array $body = null, array $query = array() ): array {
		$url = $this->base() . '/wp-json' . $route;
		if ( $query ) {
			$url .= '?' . http_build_query( $query );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array_merge( array( 'Accept' => 'application/json' ), $this->auth() ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		return $this->send( $url, $args );
	}

	/**
	 * Uploads a file to the media library of the display instance.
	 *
	 * @param string $path     Local file.
	 * @param string $filename File name on the display instance.
	 * @param string $mime     MIME type.
	 * @param string $alt      Alternative text.
	 * @return int Media id.
	 * @throws MirrorException On failure.
	 */
	public function upload( string $path, string $filename, string $mime, string $alt = '' ): int {
		$bytes = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, binary.
		if ( false === $bytes || '' === $bytes ) {
			throw new MirrorException( esc_html__( 'The image file cannot be read.', 'cross-source-fact-check' ) );
		}
		$args           = array(
			'method'  => 'POST',
			'timeout' => 60,
			'headers' => array_merge(
				array(
					'Accept'              => 'application/json',
					'Content-Type'        => $mime,
					'Content-Disposition' => 'attachment; filename="' . preg_replace( '/[^A-Za-z0-9._-]/', '-', $filename ) . '"',
				),
				$this->auth()
			),
			'body'    => $bytes,
		);
		list( , $data ) = $this->send( $this->base() . '/wp-json/wp/v2/media', $args );
		$id             = is_array( $data ) ? (int) ( $data['id'] ?? 0 ) : 0;
		if ( $id < 1 ) {
			throw new MirrorException( esc_html__( 'The display instance did not return a media id.', 'cross-source-fact-check' ) );
		}
		if ( '' !== $alt ) {
			$this->request( 'POST', '/wp/v2/media/' . $id, array( 'alt_text' => $alt ) );
		}
		return $id;
	}

	/**
	 * Sends one request through the gate.
	 *
	 * @param string              $url  URL.
	 * @param array<string,mixed> $args wp_remote_request() arguments.
	 * @return array{0:int,1:mixed}
	 * @throws MirrorException On failure.
	 */
	protected function send( string $url, array $args ): array {
		try {
			return Gate::call(
				$this->connection,
				function () use ( $url, $args ): array {
					$response = wp_remote_request( $url, $args );
					if ( is_wp_error( $response ) ) {
						throw new MirrorException( esc_html( $this->mask( $response->get_error_message() ) ) );
					}
					$status = (int) wp_remote_retrieve_response_code( $response );
					$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
					if ( ( $status < 200 || $status >= 300 ) && 404 !== $status ) {
						$detail = is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '';
						/* translators: 1: HTTP status, 2: message of the display instance */
						throw new MirrorException( esc_html( $this->mask( trim( sprintf( __( 'HTTP %1$d %2$s', 'cross-source-fact-check' ), $status, $detail ) ) ) ), (int) $status );
					}
					return array( $status, $data );
				}
			);
		} catch ( LimitException $e ) {
			throw new MirrorException( esc_html( $this->connection->label . ': ' . $e->getMessage() ) );
		}
	}

	/**
	 * Version of the plugin on the display instance, or null when it is not installed there.
	 */
	public function plugin_version(): ?string {
		try {
			list( $status, $data ) = $this->request( 'GET', '/factchecker/v1/mirror/ping' );
		} catch ( MirrorException $e ) {
			unset( $e );
			return null;
		}
		return 200 === $status && is_array( $data ) && isset( $data['version'] ) ? (string) $data['version'] : null;
	}
}
