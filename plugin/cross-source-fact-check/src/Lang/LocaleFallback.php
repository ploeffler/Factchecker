<?php
/**
 * Regional variants without their own translation (de_AT, de_CH, fr_CA, …)
 * use the shipped translation of the same language instead of English.
 * English stays English.
 *
 * @package Factchecker
 */

namespace Factchecker\Lang;

defined( 'ABSPATH' ) || exit;

/**
 * Falls back to the base language of a locale.
 */
final class LocaleFallback {

	public const DOMAIN = 'cross-source-fact-check';

	/**
	 * Preferred locale per language when several variants ship.
	 */
	public const PREFERRED = array(
		'de' => 'de_DE',
		'fr' => 'fr_FR',
		'es' => 'es_ES',
		'it' => 'it_IT',
		'nl' => 'nl_NL',
		'pt' => 'pt_PT',
		'pl' => 'pl_PL',
		'cs' => 'cs_CZ',
		'sk' => 'sk_SK',
		'hu' => 'hu_HU',
		'hr' => 'hr',
	);

	/**
	 * Hooks the filter.
	 */
	public static function register(): void {
		add_filter( 'load_textdomain_mofile', array( self::class, 'mofile' ), 10, 2 );
	}

	/**
	 * Locale to use for a locale without a translation of its own.
	 *
	 * @param string   $locale    Wanted locale, e.g. de_AT.
	 * @param string[] $available Locales that ship a translation.
	 * @return string Locale from $available, empty for none.
	 */
	public static function resolve( string $locale, array $available ): string {
		if ( in_array( $locale, $available, true ) ) {
			return $locale;
		}
		$lang = strtolower( (string) preg_replace( '/[_-].*$/', '', $locale ) );
		if ( '' === $lang || 'en' === $lang ) {
			return '';
		}
		$preferred = self::PREFERRED[ $lang ] ?? '';
		if ( '' !== $preferred && in_array( $preferred, $available, true ) ) {
			return $preferred;
		}
		foreach ( $available as $candidate ) {
			if ( 0 === strpos( strtolower( $candidate ), $lang . '_' ) || strtolower( $candidate ) === $lang ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Filter for load_textdomain_mofile: swaps a missing file for the one of the base language.
	 *
	 * @param string $mofile Path of the .mo file.
	 * @param string $domain Text domain.
	 * @return string
	 */
	public static function mofile( $mofile, $domain ) {
		$mofile = (string) $mofile;
		if ( self::DOMAIN !== $domain || is_readable( $mofile ) || ! preg_match( '/^(.*\/' . self::DOMAIN . '-)([a-z]{2,3}(?:_[A-Za-z0-9]+)*)\.mo$/', $mofile, $m ) ) {
			return $mofile;
		}
		$available = array();
		foreach ( glob( dirname( $mofile ) . '/' . self::DOMAIN . '-*.mo' ) ?: array() as $file ) {
			$available[] = substr( basename( $file, '.mo' ), strlen( self::DOMAIN ) + 1 );
		}
		$locale = self::resolve( $m[2], $available );
		return '' === $locale ? $mofile : $m[1] . $locale . '.mo';
	}
}
