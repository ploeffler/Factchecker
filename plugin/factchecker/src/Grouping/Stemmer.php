<?php
/**
 * Word stems for headline matching, ported from PersonalNewsHost
 * (scripts/editorial_pipeline.py, GPL-3.0, ploeffler/PersonalNewsHost).
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

/**
 * Reduces headlines to comparable word stems.
 */
final class Stemmer {

	private const STOP = array( 'der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einer', 'einem', 'einen', 'eines', 'und', 'oder', 'aber', 'mit', 'von', 'vom', 'zum', 'zur', 'aus', 'für', 'auf', 'bei', 'nach', 'über', 'gegen', 'wegen', 'durch', 'wurde', 'wurden', 'wird', 'werden', 'ist', 'sind', 'hat', 'haben', 'hatte', 'hätten', 'sich', 'nicht', 'mehr', 'neue', 'neuer', 'neues', 'heute', 'jetzt', 'sagt', 'melden', 'meldet', 'berichtet', 'menschen', 'personen' );

	private const NUMBERS = array( 'kein', 'keine', 'keinen', 'ein', 'eine', 'einer', 'zwei', 'drei', 'vier', 'fünf', 'sechs', 'sieben', 'acht', 'neun', 'zehn', 'elf', 'zwölf', 'dreizehn', 'vierzehn', 'fünfzehn', 'zwanzig' );

	private const SUFFIXES = array( 'ern', 'en', 'er', 'es', 'em', 'e', 'n', 's' );

	/**
	 * Lowercase words of a text, without stop words, number words and words under three letters.
	 *
	 * @param string $text Input text.
	 * @return string[]
	 */
	public static function words( string $text ): array {
		preg_match_all( '/[\p{L}\p{N}]+/u', mb_strtolower( $text ), $matches );
		return array_values(
			array_filter(
				$matches[0],
				static fn( string $w ): bool => mb_strlen( $w ) > 2 && ! in_array( $w, self::STOP, true ) && ! in_array( $w, self::NUMBERS, true )
			)
		);
	}

	/**
	 * Strips one common German ending, keeping at least four letters.
	 *
	 * @param string $word Lowercase word.
	 */
	public static function stem( string $word ): string {
		foreach ( self::SUFFIXES as $suffix ) {
			if ( str_ends_with( $word, $suffix ) && mb_strlen( $word ) - mb_strlen( $suffix ) >= 4 ) {
				return mb_substr( $word, 0, mb_strlen( $word ) - mb_strlen( $suffix ) );
			}
		}
		return $word;
	}

	/**
	 * Set of stems of a text.
	 *
	 * @param string $text Input text.
	 * @return array<string,true>
	 */
	public static function stems( string $text ): array {
		$result = array();
		foreach ( self::words( $text ) as $word ) {
			$result[ self::stem( $word ) ] = true;
		}
		return $result;
	}
}
