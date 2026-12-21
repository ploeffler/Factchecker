<?php
/**
 * Keeps keys out of messages.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

/**
 * Masks stored key values and common key patterns.
 */
final class Secrets {

	/**
	 * Replaces every secret in a text by "***".
	 *
	 * @param string          $text Message.
	 * @param Connection|null $c    Connection whose settings hold secrets.
	 */
	public static function mask( string $text, ?Connection $c = null ): string {
		if ( $c ) {
			$secret_keys = array();
			$driver      = Repository::drivers()[ $c->driver ] ?? null;
			if ( $driver ) {
				foreach ( $driver::fields() as $key => $field ) {
					if ( 'password' === ( $field[1] ?? '' ) ) {
						$secret_keys[] = $key;
					}
				}
			}
			foreach ( $c->settings as $key => $value ) {
				if ( strlen( $value ) >= 4 && ( in_array( $key, $secret_keys, true ) || preg_match( '/key|token|secret|password/i', (string) $key ) ) ) {
					$text = str_replace( $value, '***', $text );
				}
			}
		}
		if ( $c ) { // Tokens of the connectors assigned to this connection.
			foreach ( \Factchecker\Connectors\Repository::assigned( $c ) as $connector ) {
				$text = $connector->mask( $text );
			}
		}
		$text = (string) preg_replace( '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', 'Bearer ***', $text );
		$text = (string) preg_replace( '/\b(Key|Basic)\s+(?=[A-Za-z0-9._~+\/=-]*\d)[A-Za-z0-9._~+\/=-]{8,}/', '$1 ***', $text ); // Only tokens with a digit: "Key rejected" stays readable.
		$text = (string) preg_replace( '/\b(?:sk|pk|rk)-[A-Za-z0-9_-]{8,}/', '***', $text );
		$text = (string) preg_replace( '/\b(api_?key|token|key)=[^&\s"\']+/i', '$1=***', $text );
		return $text;
	}
}
