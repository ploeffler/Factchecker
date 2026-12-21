<?php
/**
 * Provisional headline of a breaking event: the report with the heaviest core
 * (deaths before injuries before damage before consequences), not the headline
 * of the oldest source. It is brought into the target language before the post
 * is published: a headline already in that language is preferred (no AI call),
 * else one small translation call. The check later replaces it.
 *
 * @package Factchecker
 */

namespace Factchecker\Breaking;

use Factchecker\AI\AiException;
use Factchecker\AI\Provider;
use Factchecker\Lang\Profile;

defined( 'ABSPATH' ) || exit;

/**
 * Chooses a headline by severity.
 */
final class Headline {

	public const INJURED      = '/(*UCP)\b(verletzt\w*|schwerverletzt\w*|leichtverletzt\w*|verwundet\w*|injur\w*|wounded|blessé\w*)\b/iu';
	public const DEAD         = '/(*UCP)\b(ums leben|opfer|gestorben|verstorben|todesfall\w*|todesfälle\w*|deaths?|died|victims?|morts?|décès)\b/iu';
	public const DAMAGE       = '/(*UCP)\b(unfall|unglück|brand|feuer|explosion\w*|einsturz|absturz|entgleis\w*|zusammenstoß|crash|collision|accident|fire|schaden|schäden|zerstört\w*|evakuier\w*)\b/iu';
	public const CONSEQUENCES = '/(*UCP)\b(reparatur\w*|verspätung\w*|sperrung\w*|gesperrt|ausfall\w*|ausfälle\w*|folgen|auswirkung\w*|aufräum\w*|wiederaufbau|repairs?|delays?|disruption\w*|aftermath|reaktion\w*|ermittlung\w*)\b/iu';

	/**
	 * Weight of the core of a headline: 4 deaths, 3 injured, 2 damage or disaster, 0 none.
	 *
	 * @param string $title Headline.
	 */
	public static function weight( string $title ): int {
		if ( Detector::retrospect( $title ) || preg_match( Detector::ANIMALS, $title ) ) {
			return 0;
		}
		if ( preg_match( Detector::DEATHS, $title ) || preg_match( self::DEAD, $title ) ) {
			return 4;
		}
		if ( preg_match( self::INJURED, $title ) ) {
			return 3;
		}
		if ( preg_match( Detector::SERIOUS, $title ) || preg_match( self::DAMAGE, $title ) ) {
			return 2;
		}
		return 0;
	}

	/**
	 * Picks the headline that names the heaviest core; on a tie the one with
	 * fewer words about consequences, then the shorter one, then the earlier.
	 *
	 * @param string[] $titles Headlines of the event, oldest first.
	 * @param string   $fallback Returned when no headline names a core.
	 */
	public static function pick( array $titles, string $fallback = '' ): string {
		$best = null;
		foreach ( $titles as $i => $title ) {
			$title = trim( (string) $title );
			if ( '' === $title ) {
				continue;
			}
			$weight = self::weight( $title );
			if ( $weight < 1 ) {
				continue;
			}
			$key = array( $weight, -preg_match_all( self::CONSEQUENCES, $title ), -mb_strlen( $title ), -$i );
			if ( null === $best || $key > $best[0] ) {
				$best = array( $key, $title );
			}
		}
		return $best ? $best[1] : $fallback;
	}

	/**
	 * Removes ticker marks from a headline: "++", "+++", "***" around it and prefixes like "LIVE:", "UPDATE:", "EILMELDUNG:".
	 *
	 * @param string $title Headline as reported.
	 */
	public static function clean( string $title ): string {
		$title = trim( $title );
		$orig  = $title;
		$edge  = '/^[\s+*#=~|\x{2022}\x{25CF}\x{25B6}\x{2014}\x{2013}-]+|[\s+*#=~|\x{2022}\x{25CF}\x{2014}\x{2013}-]+$/u';
		$label = '/^(?:(?:\+\+\s*)?(?:live|update|updated|breaking(?:\s+news)?|eilmeldung|eilmeldung\s+update|urgent|flash|dernière\s+minute|ultima\s+hora|ultim\'ora|ultime\s+notizie|última\s+hora|pilne|срочно)\s*[:\-\x{2013}\x{2014}|]\s*)+/iu';
		for ( $i = 0; $i < 3; $i++ ) {
			$before = $title;
			$title  = (string) preg_replace( $edge, '', $title );
			$title  = (string) preg_replace( $label, '', $title );
			$title  = trim( $title );
			if ( $before === $title ) {
				break;
			}
		}
		return '' !== $title ? $title : $orig;
	}

	/**
	 * Whether a headline is the headline of a report in another language than the target
	 * (and of none in the target language), so it must not be published as it is.
	 *
	 * @param string                         $headline Headline of the event.
	 * @param array<int,array<string,mixed>> $articles Reports with title and language.
	 * @param string                         $target   Two-letter code of the target language.
	 */
	public static function is_foreign( string $headline, array $articles, string $target ): bool {
		$headline = self::clean( $headline );
		if ( '' === $headline ) {
			return false;
		}
		$foreign = false;
		foreach ( $articles as $article ) {
			if ( self::clean( (string) $article['title'] ) !== $headline ) {
				continue;
			}
			if ( Profile::code( (string) ( $article['language'] ?? '' ) ) === $target ) {
				return false;
			}
			$foreign = true;
		}
		return $foreign;
	}

	/**
	 * Translator for localized(): builds the connection (tier "routine") on the first use,
	 * makes at most $max calls and gives up for good at the first failure or limit.
	 *
	 * @param string $target Two-letter code of the target language.
	 * @param int    $max    Highest number of calls.
	 * @param int    $calls  Counts the calls made (by reference).
	 */
	public static function translator( string $target, int $max, int &$calls ): callable {
		$provider = null;
		$stopped  = false;
		return static function ( string $title ) use ( $target, $max, &$calls, &$provider, &$stopped ): string {
			if ( $stopped || $calls >= $max ) {
				return '';
			}
			try {
				$provider = $provider ?? \Factchecker\AI\Base::tiered( \Factchecker\AI\Registry::make(), 'routine' );
			} catch ( AiException | \Factchecker\Connections\LimitException $e ) {
				$stopped = true;
				return '';
			}
			++$calls;
			$result = self::translate( $provider, $title, \Factchecker\Lang\Target::name( $target ) );
			if ( '' === $result ) {
				$stopped = true;
			}
			return $result;
		};
	}

	public const TRANSLATE_SYSTEM = 'You are a news editor. Translate the given news headline into the requested language. Keep names, numbers and the meaning; add nothing, and do not soften or sharpen it. '
		. 'Answer as a JSON object with the field "title" holding only the translated headline.';

	public const TRANSLATE_SCHEMA = array(
		'type'                 => 'object',
		'properties'           => array( 'title' => array( 'type' => 'string' ) ),
		'required'             => array( 'title' ),
		'additionalProperties' => false,
	);

	/**
	 * Translates a headline into the target language with one small model call.
	 * Returns an empty string when the call fails or the answer is unusable.
	 *
	 * @param Provider $provider Model connection (tier "routine").
	 * @param string   $title    Headline in the source language.
	 * @param string   $language English name of the target language ("German").
	 */
	public static function translate( Provider $provider, string $title, string $language ): string {
		try {
			$answer = $provider->complete( self::TRANSLATE_SYSTEM, 'Target language: ' . $language . "\nHeadline: " . $title, self::TRANSLATE_SCHEMA );
		} catch ( AiException | \Factchecker\Connections\LimitException $e ) {
			return '';
		}
		$translated = self::clean( wp_strip_all_tags( (string) ( $answer['title'] ?? '' ) ) );
		return mb_strlen( $translated ) > 1000 ? '' : $translated;
	}

	/**
	 * Provisional headline of an event in the target language.
	 *
	 * Headlines of reports in the target language come first (no AI call). If the
	 * best headline is in another language, the translator is called once. When
	 * that gives nothing, the title is empty and the post must wait for the check
	 * instead of being published in a foreign language.
	 *
	 * @param array<int,array<string,mixed>> $articles  Reports with title and language, oldest first.
	 * @param string                         $target    Two-letter code of the target language.
	 * @param string                         $fallback  Headline of the event (oldest report).
	 * @param callable|null                  $translate Receives the headline, returns its translation or ''.
	 * @return array{title:string,translated:bool}
	 */
	public static function localized( array $articles, string $target, string $fallback, ?callable $translate ): array {
		$articles = array_map(
			static function ( array $a ): array {
				$a['title'] = self::clean( (string) $a['title'] );
				return $a;
			},
			$articles
		);
		$fallback = self::clean( $fallback );
		if ( '' === $fallback && $articles ) {
			$fallback = (string) reset( $articles )['title'];
		}
		$in_target = array();
		foreach ( $articles as $article ) {
			if ( Profile::code( (string) ( $article['language'] ?? '' ) ) === $target ) {
				$in_target[] = (string) $article['title'];
			}
		}
		$title = self::pick( $in_target, $in_target ? (string) $in_target[0] : '' );
		if ( '' !== $title ) {
			return array(
				'title'      => $title,
				'translated' => false,
			);
		}
		$title = self::pick( array_map( static fn( array $a ): string => (string) $a['title'], $articles ), $fallback );
		if ( '' === trim( $title ) ) {
			return array(
				'title'      => '',
				'translated' => false,
			);
		}
		$language = $target;
		foreach ( $articles as $article ) {
			if ( trim( (string) $article['title'] ) === trim( $title ) ) {
				$language = Profile::code( (string) ( $article['language'] ?? '' ) ) ?: $target;
				break;
			}
		}
		if ( $language === $target ) {
			return array(
				'title'      => $title,
				'translated' => false,
			);
		}
		$translated = $translate ? trim( (string) $translate( $title ) ) : '';
		return array(
			'title'      => $translated,
			'translated' => '' !== $translated,
		);
	}
}
