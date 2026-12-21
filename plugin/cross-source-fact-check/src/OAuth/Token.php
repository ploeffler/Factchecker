<?php
/**
 * An OAuth token set (value object). Never print it; Secrets::mask() hides the values in messages.
 *
 * @package Factchecker
 */

namespace Factchecker\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Access token, refresh token and expiry.
 */
final class Token {

	/**
	 * Seconds before the expiry at which the token is renewed.
	 */
	public const SKEW = 120;

	/**
	 * Constructor.
	 *
	 * @param string $access     Access token.
	 * @param string $refresh    Refresh token (may be empty).
	 * @param int    $expires_at Unix time, 0 = unknown.
	 * @param string $scope      Granted scopes.
	 */
	public function __construct(
		public readonly string $access,
		public readonly string $refresh = '',
		public readonly int $expires_at = 0,
		public readonly string $scope = ''
	) {}

	/**
	 * Whether the access token should be renewed before use.
	 *
	 * @param int $now Time.
	 */
	public function needs_refresh( int $now ): bool {
		return $this->expires_at > 0 && $now >= $this->expires_at - self::SKEW;
	}

	/**
	 * Whether a renewal is possible at all.
	 */
	public function can_refresh(): bool {
		return '' !== $this->refresh;
	}

	/**
	 * Replaces the secrets in a text by "***".
	 *
	 * @param string $text Message.
	 */
	public function mask( string $text ): string {
		foreach ( array( $this->access, $this->refresh ) as $secret ) {
			if ( strlen( $secret ) >= 4 ) {
				$text = str_replace( $secret, '***', $text );
			}
		}
		return $text;
	}

	/**
	 * Plain array for storing (encrypted by the Store).
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'access'     => $this->access,
			'refresh'    => $this->refresh,
			'expires_at' => $this->expires_at,
			'scope'      => $this->scope,
		);
	}

	/**
	 * Back from the stored array.
	 *
	 * @param array<mixed> $data Array.
	 */
	public static function from_array( array $data ): self {
		return new self( (string) ( $data['access'] ?? '' ), (string) ( $data['refresh'] ?? '' ), (int) ( $data['expires_at'] ?? 0 ), (string) ( $data['scope'] ?? '' ) );
	}
}
