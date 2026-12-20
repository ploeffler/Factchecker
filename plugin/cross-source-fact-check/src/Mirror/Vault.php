<?php
/**
 * Stores the application password of a display instance encrypted.
 *
 * AES-256-GCM with a key derived from the WordPress salts. This keeps the password
 * out of database dumps and exports; it cannot protect against someone who also has
 * the salts from wp-config.php.
 *
 * @package Factchecker
 */

namespace Factchecker\Mirror;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts and reveals secrets.
 */
final class Vault {

	private const PREFIX = 'fcv1:';
	private const CIPHER = 'aes-256-gcm';

	/**
	 * Encrypts a secret; without OpenSSL the plain value is kept.
	 *
	 * @param string $plain Secret.
	 */
	public static function protect( string $plain ): string {
		if ( '' === $plain || str_starts_with( $plain, self::PREFIX ) || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher ) {
			return $plain;
		}
		return self::PREFIX . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary packing, not obfuscation.
	}

	/**
	 * Returns the secret in plain text (also for values stored before encryption).
	 *
	 * @param string $stored Stored value.
	 */
	public static function reveal( string $stored ): string {
		if ( ! str_starts_with( $stored, self::PREFIX ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary packing.
		if ( false === $raw || strlen( $raw ) < 29 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Key from the site's salts.
	 */
	private static function key(): string {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'secure_auth' ) : 'factchecker';
		return hash( 'sha256', 'factchecker-mirror|' . $salt, true );
	}
}
