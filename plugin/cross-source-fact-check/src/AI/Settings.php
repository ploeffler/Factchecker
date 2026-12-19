<?php
/**
 * Stored AI settings: factchecker_ai_provider and factchecker_ai_{provider}_{field}.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Reads provider settings with defaults.
 */
final class Settings {

	/**
	 * Option name of one provider field.
	 *
	 * @param string $provider Provider id.
	 * @param string $field    Field key.
	 */
	public static function option( string $provider, string $field ): string {
		return 'factchecker_ai_' . $provider . '_' . $field;
	}

	/**
	 * Value of a provider field, falling back to the provider's default.
	 *
	 * @param class-string<Provider> $provider_class Provider class.
	 * @param string                 $field          Field key.
	 */
	public static function get( string $provider_class, string $field ): string {
		$fields  = $provider_class::fields();
		$default = $fields[ $field ][2] ?? '';
		$value   = (string) get_option( self::option( $provider_class::id(), $field ), '' );
		return '' === $value ? $default : $value;
	}
}
