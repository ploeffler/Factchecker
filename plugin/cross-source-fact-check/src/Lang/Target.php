<?php
/**
 * Target language of the generated posts and model answers. Independent of
 * the language of the sources; by default it is the language of WordPress.
 *
 * @package Factchecker
 */

namespace Factchecker\Lang;

defined( 'ABSPATH' ) || exit;

/**
 * Setting, language names and locale switching.
 */
final class Target {

	public const OPTION = 'factchecker_target_language';

	/**
	 * English names of languages for the model instructions.
	 *
	 * @return array<string,string>
	 */
	public static function names(): array {
		return array(
			'de' => 'German',
			'en' => 'English',
			'fr' => 'French',
			'es' => 'Spanish',
			'it' => 'Italian',
			'pt' => 'Portuguese',
			'nl' => 'Dutch',
			'pl' => 'Polish',
			'cs' => 'Czech',
			'sk' => 'Slovak',
			'hu' => 'Hungarian',
			'ro' => 'Romanian',
			'bg' => 'Bulgarian',
			'sl' => 'Slovenian',
			'hr' => 'Croatian',
			'sv' => 'Swedish',
			'da' => 'Danish',
			'fi' => 'Finnish',
			'tr' => 'Turkish',
			'uk' => 'Ukrainian',
			'ru' => 'Russian',
			'el' => 'Greek',
			'ar' => 'Arabic',
			'ja' => 'Japanese',
			'zh' => 'Chinese',
		);
	}

	/**
	 * WordPress locales for the codes above.
	 *
	 * @return array<string,string>
	 */
	public static function locales(): array {
		return array(
			'de' => 'de_DE',
			'en' => 'en_US',
			'fr' => 'fr_FR',
			'es' => 'es_ES',
			'it' => 'it_IT',
			'pt' => 'pt_PT',
			'nl' => 'nl_NL',
			'pl' => 'pl_PL',
			'cs' => 'cs_CZ',
			'sk' => 'sk_SK',
			'hu' => 'hu_HU',
			'ro' => 'ro_RO',
			'bg' => 'bg_BG',
			'sl' => 'sl_SI',
			'hr' => 'hr',
			'sv' => 'sv_SE',
			'da' => 'da_DK',
			'fi' => 'fi',
			'tr' => 'tr_TR',
			'uk' => 'uk',
			'ru' => 'ru_RU',
			'el' => 'el',
			'ar' => 'ar',
			'ja' => 'ja',
			'zh' => 'zh_CN',
		);
	}

	/**
	 * Locale of the target language: the setting, else the language of the site.
	 * A setting with the same language as the site keeps the site's own locale (de_AT stays de_AT).
	 */
	public static function locale(): string {
		$site = (string) get_locale();
		$code = self::sanitize( get_option( self::OPTION, '' ) );
		if ( '' === $code || Profile::code( $site ) === $code ) {
			return $site;
		}
		return self::locales()[ $code ] ?? $site;
	}

	/**
	 * Two-letter code of the target language.
	 */
	public static function code(): string {
		return Profile::code( self::locale() ) ?: Profile::DEFAULT;
	}

	/**
	 * English name of the target language for prompts ("German").
	 *
	 * @param string $locale Locale or code; empty for the target language.
	 */
	public static function name( string $locale = '' ): string {
		$code = '' === $locale ? self::code() : Profile::code( $locale );
		return self::names()[ $code ] ?? $code;
	}

	/**
	 * Sanitizes the setting: a known language code such as "de", or empty for the site language.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize( $value ): string {
		$value = Profile::code( (string) $value );
		return isset( self::names()[ $value ] ) ? $value : '';
	}

	/**
	 * Runs a callback with the target language as the active locale (for
	 * translated labels in generated posts), then restores the previous one.
	 *
	 * @param callable $callback Callback.
	 * @return mixed Its result.
	 */
	public static function run( callable $callback ) {
		$locale   = self::locale();
		$differs  = (string) get_locale() !== $locale;
		$switched = $differs && function_exists( 'switch_to_locale' ) && switch_to_locale( $locale );
		if ( $switched ) {
			\Factchecker\Plugin::load_textdomain();
		} elseif ( $differs ) {
			// WordPress only switches to installed languages; the plugin's own file works without them.
			\Factchecker\Plugin::load_textdomain_for( $locale );
		}
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( $differs ) {
				unload_textdomain( 'cross-source-fact-check' );
				\Factchecker\Plugin::load_textdomain();
			}
		}
	}
}
