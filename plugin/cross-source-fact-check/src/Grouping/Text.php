<?php
/**
 * Text cleanup and sentence splitting, ported from PersonalNewsHost
 * (scripts/editorial_pipeline.py, GPL-3.0, ploeffler/PersonalNewsHost).
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\Lang\Profile;

/**
 * Turns feed HTML into plain prose and splits it into sentences.
 */
final class Text {

	private const DOT = "\u{2024}";

	/**
	 * Plain prose from HTML or Markdown: no tags, links, image credits.
	 * "Liezen | Döllach. – Am …" becomes "Döllach im Bezirk Liezen: Am …".
	 *
	 * @param string|null $value Raw text.
	 */
	public static function prose( ?string $value ): string {
		$value = (string) $value;
		$value = (string) preg_replace( '/<(?:script|style)\b[^>]*>.*?<\/(?:script|style)>/isu', ' ', $value );
		$value = html_entity_decode( (string) preg_replace( '/<[^>]+>/u', ' ', $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = (string) preg_replace( '/!?\[([^\]]+)\]\([^)]*\)/u', '$1', $value );
		$value = (string) preg_replace( '/https?:\/\/\S+/u', ' ', $value );
		$value = (string) preg_replace( '/\(\s*Bild\b[^)]*\)/iu', ' ', $value );
		$value = (string) preg_replace_callback(
			'/^([^|.!?]+?)\s*\|\s*([^|.!?]+?)\.\s*[–—-]\s*/u',
			static fn( array $m ): string => trim( $m[2] ) . ' im Bezirk ' . trim( $m[1] ) . ': ',
			$value
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Unicode case folding like Python's str.casefold() (ß becomes ss).
	 *
	 * @param string $value Text.
	 */
	public static function fold( string $value ): string {
		return mb_convert_case( $value, MB_CASE_FOLD, 'UTF-8' );
	}

	/**
	 * Words that survive translation: capitalized words of four or more letters
	 * (names, places) and numbers, folded. Stop words and years are left out.
	 *
	 * @param string $text Headline and opening sentence.
	 * @param string $lang Language code of the text.
	 * @return array{names:array<string,true>,numbers:array<string,true>}
	 */
	public static function anchors( string $text, string $lang = Profile::DEFAULT ): array {
		$names   = array();
		$numbers = array();
		preg_match_all( '/\p{Lu}[\p{L}\p{M}\-]{3,}/u', $text, $m );
		foreach ( $m[0] as $word ) {
			$key = self::fold( rtrim( $word, '-' ) );
			if ( ! Stemmer::is_stop_word( $key, $lang ) ) {
				$names[ $key ] = true;
			}
		}
		preg_match_all( '/(?<![\d.,])\d[\d.,]*\d(?![\d])/u', $text, $n );
		foreach ( $n[0] as $number ) {
			$digits = (string) preg_replace( '/\D/', '', $number );
			if ( strlen( $digits ) >= 2 && ! preg_match( '/^(?:19|20)\d\d$/', $digits ) ) {
				$numbers[ $digits ] = true;
			}
		}
		return array(
			'names'   => $names,
			'numbers' => $numbers,
		);
	}

	/**
	 * Sentences of a text. Dates, decimals, ordinals, regnal numbers and common
	 * abbreviations do not end a sentence; a German sentence never starts lowercase.
	 *
	 * @param string|null $text Raw text.
	 * @param string      $lang Language code of the text.
	 * @return string[]
	 */
	public static function sentence_units( ?string $text, string $lang = Profile::DEFAULT ): array {
		$profile = Profile::get( $lang );
		$text    = self::prose( $text );
		$months  = $profile['months'] ? '|\s+(?:' . implode( '|', array_map( 'preg_quote', $profile['months'] ) ) . ')' : '';
		$text    = (string) preg_replace( '/(?<=\d)\.(?=\d' . $months . ')/iu', self::DOT, $text );
		$guard   = static fn( array $m ): string => str_replace( '.', self::DOT, $m[0] );
		if ( 'de' === Profile::code( $lang ) ) {
			$text = (string) preg_replace_callback( '/(*UCP)\b(?:z\.\s*B|u\.\s*a|d\.\s*h)\./u', $guard, $text );
		}
		$text  = (string) preg_replace_callback( '/(*UCP)\b(?:' . implode( '|', array_map( 'preg_quote', $profile['abbrev'] ) ) . ')\./u', $guard, $text );
		$units = array();
		foreach ( preg_split( '/(?<=[.!?])\s+(?![' . $profile['lower'] . '])/u', $text ) as $part ) {
			$part = trim( str_replace( self::DOT, '.', $part ) );
			if ( '' === $part ) {
				continue;
			}
			if ( ! in_array( substr( $part, -1 ), array( '.', '!', '?' ), true ) ) {
				$part .= '.';
			}
			$units[] = $part;
		}
		return $units;
	}

	/**
	 * Sentences that can carry a statement: not too short or long, no question,
	 * not the headline again, no "read more" boilerplate.
	 *
	 * @param string $title Headline.
	 * @param string $text  Body text.
	 * @param string $lang  Language code of the text.
	 * @return string[]
	 */
	public static function evidence_units( string $title, string $text, string $lang = Profile::DEFAULT ): array {
		$boiler   = (string) Profile::get( $lang )['boilerplate'];
		$headline = rtrim( self::fold( self::prose( $title ) ), '.!?' );
		return array_values(
			array_filter(
				self::sentence_units( $text, $lang ),
				static function ( string $s ) use ( $headline, $lang, $boiler ): bool {
					$length = mb_strlen( $s );
					return $length >= 18 && $length <= 700 && count( Stemmer::words( $s, $lang ) ) >= 2 && ! str_ends_with( $s, '?' )
						&& rtrim( self::fold( $s ), '.!?' ) !== $headline
						&& ! preg_match( '/^(?:' . $boiler . ')\b/iu', $s );
				}
			)
		);
	}
}
