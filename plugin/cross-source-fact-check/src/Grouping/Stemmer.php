<?php
/**
 * Word stems for headline matching, ported from PersonalNewsHost
 * (scripts/editorial_pipeline.py, GPL-3.0, ploeffler/PersonalNewsHost).
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\Lang\Profile;

/**
 * Reduces headlines to comparable word stems.
 */
final class Stemmer {

	/**
	 * Distinct case-folded words of a text's prose, without stop words, number words and words under three letters.
	 *
	 * @param string $text Input text.
	 * @param string $lang Language code of the text.
	 * @return string[]
	 */
	public static function words( string $text, string $lang = Profile::DEFAULT ): array {
		$profile = Profile::get( $lang );
		$numbers = array_keys( $profile['numbers'] );
		preg_match_all( '/[\p{L}\p{N}\p{M}]{3,}/u', Text::fold( Text::prose( $text ) ), $matches );
		return array_values(
			array_unique(
				array_filter(
					$matches[0],
					static fn( string $w ): bool => ! in_array( $w, $profile['stop'], true ) && ! in_array( $w, $numbers, true )
				)
			)
		);
	}

	/**
	 * Whether a case-folded word is a stop word.
	 *
	 * @param string $word Folded word.
	 * @param string $lang Language code.
	 */
	public static function is_stop_word( string $word, string $lang = Profile::DEFAULT ): bool {
		return in_array( $word, Profile::get( $lang )['stop'], true );
	}

	/**
	 * Strips one common ending of the language, keeping at least four letters.
	 *
	 * @param string $word Lowercase word.
	 * @param string $lang Language code.
	 */
	public static function stem( string $word, string $lang = Profile::DEFAULT ): string {
		foreach ( Profile::get( $lang )['suffixes'] as $suffix ) {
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
	 * @param string $lang Language code of the text.
	 * @return array<string,true>
	 */
	public static function stems( string $text, string $lang = Profile::DEFAULT ): array {
		$result = array();
		foreach ( self::words( $text, $lang ) as $word ) {
			$result[ self::stem( $word, $lang ) ] = true;
		}
		return $result;
	}
}
