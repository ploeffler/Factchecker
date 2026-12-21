<?php
/**
 * PKCE (RFC 7636, method S256) and the random values of the sign-in.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Verifier, challenge and state.
 */
final class Pkce {

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $raw Bytes.
	 */
	public static function b64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7636 encoding, not obfuscation.
	}

	/**
	 * Random verifier of 43 to 128 characters.
	 *
	 * @param int $bytes Random bytes (32 to 96).
	 */
	public static function verifier( int $bytes = 48 ): string {
		return self::b64url( random_bytes( max( 32, min( 96, $bytes ) ) ) );
	}

	/**
	 * Challenge of a verifier (S256).
	 *
	 * @param string $verifier Verifier.
	 */
	public static function challenge( string $verifier ): string {
		return self::b64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Random value for the state parameter.
	 */
	public static function state(): string {
		return self::b64url( random_bytes( 24 ) );
	}
}
