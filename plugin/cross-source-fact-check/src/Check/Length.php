<?php
/**
 * Length of generated posts: levels with a word target. The target is a
 * guideline for the language model, not a hard limit.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Length levels (short, medium, long) with global setting and override per language.
 */
final class Length {

	public const OPTION           = 'factchecker_length_level';
	public const LANGUAGES_OPTION = 'factchecker_length_by_language';
	public const DEFAULT_LEVEL    = 'short';

	/**
	 * Levels: key => word target of the full text (0 = summary only).
	 *
	 * @return array<string,int>
	 */
	public static function words(): array {
		return array(
			'short'  => 0,
			'medium' => 180,
			'long'   => 450,
		);
	}

	/**
	 * Labels of the levels.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		$words = self::words();
		return array(
			'short'  => __( 'short: summary only', 'cross-source-fact-check' ),
			/* translators: %d: target number of words */
			'medium' => sprintf( __( 'medium: summary and text of about %d words', 'cross-source-fact-check' ), $words['medium'] ),
			/* translators: %d: target number of words */
			'long'   => sprintf( __( 'detailed: summary and text of about %d words', 'cross-source-fact-check' ), $words['long'] ),
		);
	}

	/**
	 * Valid level or the default.
	 *
	 * @param mixed $level Level.
	 */
	public static function sanitize( $level ): string {
		return is_string( $level ) && isset( self::words()[ $level ] ) ? $level : self::DEFAULT_LEVEL;
	}

	/**
	 * Overrides per language: language code => level.
	 *
	 * @param mixed $value Submitted text, one "code=level" per line, or array.
	 * @return array<string,string>
	 */
	public static function sanitize_languages( $value ): array {
		if ( is_string( $value ) ) {
			$pairs = array();
			foreach ( preg_split( '/\R/', $value ) ?: array() as $line ) {
				if ( str_contains( $line, '=' ) ) {
					[ $code, $level ] = array_map( 'trim', explode( '=', $line, 2 ) );
					$pairs[ $code ]   = $level;
				}
			}
			$value = $pairs;
		}
		$clean = array();
		foreach ( (array) $value as $code => $level ) {
			if ( is_array( $level ) ) { // Rows from the settings table: array( 'code' => 'de', 'level' => 'long' ).
				$code  = (string) ( $level['code'] ?? '' );
				$level = $level['level'] ?? '';
			}
			$code = strtolower( preg_replace( '/[^a-zA-Z_-]/', '', (string) $code ) );
			if ( '' !== $code && isset( self::words()[ (string) $level ] ) ) {
				$clean[ $code ] = (string) $level;
			}
		}
		return $clean;
	}

	/**
	 * Level for a language: its override, else the global level.
	 *
	 * @param string $language Language code such as "de" ("" = global).
	 */
	public static function level( string $language = '' ): string {
		$level = self::sanitize( get_option( self::OPTION, self::DEFAULT_LEVEL ) );
		$code  = strtolower( substr( $language, 0, 2 ) );
		if ( '' !== $code ) {
			$overrides = (array) get_option( self::LANGUAGES_OPTION, array() );
			if ( isset( $overrides[ $code ] ) ) {
				$level = self::sanitize( $overrides[ $code ] );
			}
		}
		/**
		 * Filters the length level, for example for a language profile.
		 *
		 * @param string $level    short, medium or long.
		 * @param string $language Language code.
		 */
		return self::sanitize( apply_filters( 'factchecker_length_level', $level, $language ) );
	}

	/**
	 * Word target of a level (0 = no full text).
	 *
	 * @param string $level Level.
	 */
	public static function target( string $level ): int {
		return self::words()[ self::sanitize( $level ) ];
	}

	/**
	 * Instruction for the model; empty for the level "short".
	 *
	 * @param string $level Level.
	 */
	public static function instruction( string $level ): string {
		$target = self::target( $level );
		if ( ! $target ) {
			return '';
		}
		return ' Additionally write, in the field "body", a coherent text of about ' . $target . ' words (a guideline, not a hard limit) that tells the event, '
			. 'the state of the sources and the result of the check in context. It may only contain statements that appear in the sources; after every '
			. 'factual claim name the source in the text as [Q1], [Q2] … and write nothing without evidence. Put verbatim evidence in quotation marks. '
			. 'Structure longer texts with subheadings on their own line prefixed with "## ", followed by an empty line. '
			. 'Write plain text: no other Markdown (no bold, italics, lists, links or other heading levels).';
	}

	/**
	 * Removes Markdown from a single-line text (headline, summary, claim):
	 * emphasis, code, headings, list markers, links and images.
	 *
	 * @param string $text Text.
	 */
	public static function plain( string $text ): string {
		$text = (string) preg_replace( '/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $text );
		$text = (string) preg_replace( '/^\s*(?:#{1,6}\s+|[-*+•]\s+)/mu', '', $text );
		$text = (string) preg_replace( '/(\*{1,3}|_{2,3})(?=\S)(.+?)(?<=\S)\1/us', '$2', $text );
		$text = str_replace( '`', '', $text );
		return trim( $text );
	}

	/**
	 * Cleans the full text from a model answer: no references to unknown
	 * sources, no markup, at most one blank line between paragraphs.
	 *
	 * @param string $text    Text.
	 * @param int    $sources Number of sources in the prompt.
	 */
	public static function clean_body( string $text, int $sources ): string {
		$text  = str_replace( array( "\r\n", "\r" ), "\n", wp_strip_all_tags( $text ) );
		$text  = (string) preg_replace_callback(
			'/\s*\[Q(\d+)\]/u',
			static fn( array $m ): string => ( (int) $m[1] >= 1 && (int) $m[1] <= $sources ) ? ' [Q' . (int) $m[1] . ']' : '',
			$text
		);
		$text  = (string) preg_replace( '/^#{1,6}[ \t]+/mu', '## ', $text );
		$text  = (string) preg_replace( '/^[ \t]*[-*+•][ \t]+/mu', '', $text );
		$text  = (string) preg_replace( '/^[ \t]*\d+[.)][ \t]+/mu', '', $text );
		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$lines[] = str_starts_with( $line, '## ' ) ? '## ' . self::plain( substr( $line, 3 ) ) : self::plain( $line );
		}
		$text = implode( "\n", $lines );
		$text = (string) preg_replace( '/[ \t]+\n/', "\n", $text );
		return self::separate_headings( $text );
	}

	/**
	 * Puts an empty line before and after every "## " heading line, so a heading
	 * the model wrote directly above its text is still a heading of its own.
	 *
	 * @param string $text Text with "## " headings.
	 */
	public static function separate_headings( string $text ): string {
		$text = (string) preg_replace( '/\n*^([ \t]*## [^\n]*)\n*/mu', "\n\n$1\n\n", str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		return trim( (string) preg_replace( '/\n{3,}/', "\n\n", $text ) );
	}
}
