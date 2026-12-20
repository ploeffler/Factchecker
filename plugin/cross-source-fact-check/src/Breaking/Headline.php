<?php
/**
 * Provisional headline of a breaking event: the report with the heaviest core
 * (deaths before injuries before damage before consequences), not the headline
 * of the oldest source. No AI call; the check later replaces it.
 *
 * @package Factchecker
 */

namespace Factchecker\Breaking;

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
}
