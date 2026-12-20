<?php
/**
 * Authentifizierung über X-FC-Token.
 *
 * @package FcDevAccess
 */

namespace FcDevAccess;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meldet bei gültigem Token einen festen Benutzer an.
 *
 * Konstanten (wp-config.php):
 * - FC_DEV_ACCESS_TOKEN_HASH  SHA-256 des Tokens, 64 Hex-Zeichen (Pflicht, sonst ist das Plugin wirkungslos)
 * - FC_DEV_ACCESS_USER        Login-Name oder numerische ID des Benutzers (Pflicht)
 * - FC_DEV_ACCESS_DISABLED    true schaltet das Plugin ab
 * - FC_DEV_ACCESS_ALLOW_ADMIN true erlaubt Benutzer mit manage_options (Standard: verboten)
 * - FC_DEV_ACCESS_TRUST_PROXY_HTTPS true wertet X-Forwarded-Proto aus (nur hinter eigenem Proxy)
 * - FC_DEV_ACCESS_MAX_FAILS   Fehlversuche je IP vor der Sperre (Standard 5)
 * - FC_DEV_ACCESS_LOCK_SECONDS Dauer der Sperre / des Zählfensters (Standard 900)
 */
class Authenticator {

	public const HEADER = 'HTTP_X_FC_TOKEN';

	/** Wird gesetzt, wenn die IP gesperrt ist; rest_authentication_errors meldet dann 429. */
	private static bool $locked = false;

	/** Wird gesetzt, wenn ein Token gesendet wurde, aber die Anmeldung scheiterte. */
	private static bool $failed = false;

	/** Ergebnis dieser Anfrage; der Filter läuft mehrfach, Fehlversuche zählen aber nur einmal. */
	private static ?int $cached = null;

	/**
	 * Hooks setzen.
	 */
	public static function register(): void {
		add_filter( 'determine_current_user', array( __CLASS__, 'filter_determine_current_user' ), 20 );
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'filter_rest_errors' ), 5 );
	}

	/**
	 * Filter determine_current_user.
	 *
	 * @param int|false $user_id Bisher ermittelter Benutzer.
	 * @return int|false
	 */
	public static function filter_determine_current_user( $user_id ) {
		if ( null !== self::$cached ) {
			return $user_id ? $user_id : ( self::$cached > 0 ? self::$cached : $user_id );
		}
		if ( $user_id || empty( $_SERVER[ self::HEADER ] ) || ! is_string( $_SERVER[ self::HEADER ] ) ) {
			return $user_id;
		}
		$server = array(
			'REMOTE_ADDR'            => isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '',
			'HTTPS'                  => isset( $_SERVER['HTTPS'] ) ? (string) $_SERVER['HTTPS'] : '',
			'SERVER_PORT'            => isset( $_SERVER['SERVER_PORT'] ) ? (string) $_SERVER['SERVER_PORT'] : '',
			'HTTP_X_FORWARDED_PROTO' => isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] : '',
			'REQUEST_URI'            => isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '',
			'QUERY_REST_ROUTE'       => isset( $_GET['rest_route'] ) ? (string) $_GET['rest_route'] : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'TOKEN'                  => (string) wp_unslash( $_SERVER[ self::HEADER ] ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);
		$config = array(
			'hash'        => defined( 'FC_DEV_ACCESS_TOKEN_HASH' ) ? (string) FC_DEV_ACCESS_TOKEN_HASH : '',
			'user'        => defined( 'FC_DEV_ACCESS_USER' ) ? FC_DEV_ACCESS_USER : '',
			'allow_admin' => defined( 'FC_DEV_ACCESS_ALLOW_ADMIN' ) && FC_DEV_ACCESS_ALLOW_ADMIN,
			'trust_proxy' => defined( 'FC_DEV_ACCESS_TRUST_PROXY_HTTPS' ) && FC_DEV_ACCESS_TRUST_PROXY_HTTPS,
			'max_fails'   => defined( 'FC_DEV_ACCESS_MAX_FAILS' ) ? (int) FC_DEV_ACCESS_MAX_FAILS : 5,
			'lock_secs'   => defined( 'FC_DEV_ACCESS_LOCK_SECONDS' ) ? (int) FC_DEV_ACCESS_LOCK_SECONDS : 900,
			'rest_prefix' => function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json',
		);

		$result = self::evaluate(
			$server,
			$config,
			array( __CLASS__, 'lookup_user' ),
			array( __CLASS__, 'get_fail_count' ),
			array( __CLASS__, 'set_fail_count' ),
			array( __CLASS__, 'reset_fail_count' )
		);

		self::$locked = 'locked' === $result['status'];
		self::$failed = in_array( $result['status'], array( 'locked', 'bad_token', 'bad_user' ), true );
		self::$cached = 'ok' === $result['status'] ? $result['user_id'] : 0;
		return self::$cached > 0 ? self::$cached : $user_id;
	}

	/**
	 * Blockiert die Anfrage mit 429/401, wenn ein Token gesendet, aber abgelehnt wurde.
	 *
	 * @param mixed $result Bisheriges Ergebnis.
	 * @return mixed
	 */
	public static function filter_rest_errors( $result ) {
		if ( self::$locked ) {
			return new \WP_Error( 'fc_dev_access_locked', 'Zu viele Fehlversuche. Bitte später erneut versuchen.', array( 'status' => 429 ) );
		}
		if ( self::$failed ) {
			return new \WP_Error( 'fc_dev_access_invalid', 'Ungültiges Token.', array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * Kernlogik, frei von WordPress-Funktionen (testbar).
	 *
	 * @param array    $server     Relevante Serverwerte, siehe filter_determine_current_user().
	 * @param array    $config     Konfiguration aus Konstanten.
	 * @param callable $lookup     fn( $user_spec ): ?array{ id:int, is_admin:bool }.
	 * @param callable $get_fails  fn( $ip ): int.
	 * @param callable $set_fails  fn( $ip, $count, $ttl ): void.
	 * @param callable $reset      fn( $ip ): void.
	 * @return array{status:string,user_id?:int} status: ok|ignored|locked|bad_token|bad_user
	 */
	public static function evaluate( array $server, array $config, callable $lookup, callable $get_fails, callable $set_fails, callable $reset ): array {
		// Nur REST-Anfragen.
		if ( ! self::is_rest_request( $server, $config['rest_prefix'] ) ) {
			return array( 'status' => 'ignored' );
		}
		// Nur über HTTPS, das Token darf nie im Klartext reisen.
		if ( ! self::is_https( $server, $config['trust_proxy'] ) ) {
			return array( 'status' => 'ignored' );
		}
		// Hash muss ein gültiger SHA-256-Hex-Wert sein, sonst bleibt das Plugin wirkungslos.
		$hash = strtolower( trim( $config['hash'] ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) || '' === (string) $config['user'] ) {
			return array( 'status' => 'ignored' );
		}

		$ip = $server['REMOTE_ADDR'];
		if ( $config['max_fails'] > 0 && $get_fails( $ip ) >= $config['max_fails'] ) {
			return array( 'status' => 'locked' );
		}

		$token = trim( $server['TOKEN'] );
		if ( strlen( $token ) < 32 || strlen( $token ) > 512 || ! hash_equals( $hash, hash( 'sha256', $token ) ) ) {
			$set_fails( $ip, $get_fails( $ip ) + 1, max( 60, $config['lock_secs'] ) );
			return array( 'status' => 'bad_token' );
		}

		$user = $lookup( $config['user'] );
		if ( null === $user || ( $user['is_admin'] && ! $config['allow_admin'] ) ) {
			return array( 'status' => 'bad_user' );
		}
		$reset( $ip );
		return array(
			'status'  => 'ok',
			'user_id' => (int) $user['id'],
		);
	}

	/**
	 * Ist die Anfrage ein REST-Aufruf?
	 *
	 * @param array  $server Serverwerte.
	 * @param string $prefix REST-Präfix.
	 */
	public static function is_rest_request( array $server, string $prefix ): bool {
		if ( '' !== $server['QUERY_REST_ROUTE'] ) {
			return true;
		}
		$path = (string) parse_url( $server['REQUEST_URI'], PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		return 1 === preg_match( '#(^|/)' . preg_quote( trim( $prefix, '/' ), '#' ) . '(/|$)#', $path );
	}

	/**
	 * Wurde die Anfrage über HTTPS gestellt?
	 *
	 * @param array $server      Serverwerte.
	 * @param bool  $trust_proxy X-Forwarded-Proto beachten.
	 */
	public static function is_https( array $server, bool $trust_proxy ): bool {
		if ( '' !== $server['HTTPS'] && 'off' !== strtolower( $server['HTTPS'] ) ) {
			return true;
		}
		if ( '443' === $server['SERVER_PORT'] ) {
			return true;
		}
		return $trust_proxy && 'https' === strtolower( $server['HTTP_X_FORWARDED_PROTO'] );
	}

	/**
	 * Benutzer nachschlagen.
	 *
	 * @param string|int $spec Login oder ID.
	 * @return array|null
	 */
	public static function lookup_user( $spec ): ?array {
		$user = ctype_digit( (string) $spec ) ? get_user_by( 'id', (int) $spec ) : get_user_by( 'login', (string) $spec );
		if ( ! $user ) {
			return null;
		}
		return array(
			'id'       => (int) $user->ID,
			'is_admin' => user_can( $user, 'manage_options' ) || is_super_admin( $user->ID ),
		);
	}

	/**
	 * Schlüssel für den Fehlzähler (IP nur gehasht gespeichert).
	 *
	 * @param string $ip IP-Adresse.
	 */
	private static function key( string $ip ): string {
		return 'fc_dev_access_' . substr( hash( 'sha256', $ip ), 0, 32 );
	}

	/**
	 * Fehlversuche lesen.
	 *
	 * @param string $ip IP-Adresse.
	 */
	public static function get_fail_count( string $ip ): int {
		return (int) get_transient( self::key( $ip ) );
	}

	/**
	 * Fehlversuche speichern.
	 *
	 * @param string $ip    IP-Adresse.
	 * @param int    $count Anzahl.
	 * @param int    $ttl   Lebensdauer in Sekunden.
	 */
	public static function set_fail_count( string $ip, int $count, int $ttl ): void {
		set_transient( self::key( $ip ), $count, $ttl );
	}

	/**
	 * Zähler zurücksetzen.
	 *
	 * @param string $ip IP-Adresse.
	 */
	public static function reset_fail_count( string $ip ): void {
		delete_transient( self::key( $ip ) );
	}
}
