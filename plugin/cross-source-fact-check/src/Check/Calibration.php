<?php
	/**
	 * * Thresholds that the measurement of stages 3 and 4 changed, in one place,
	 * * with the measured value that caused the change.
	 * *
	 * * The report tests/faktencheck/KALIBRIERUNG.md carries the numbers. Values
	 * * without a measurement stay as they are; guessing a threshold would look like
	 * * calibration without being one.
	 * *
	 * * @package Factchecker
	 */

namespace Factchecker\Check;

defined( 'ABSPATH' ) || exit;

	/**
	 * * Rules and thresholds of stage 5.
	 */
final class Calibration {

	/**
	 * Rule version of this calibration, stored with the checks.
	 */
	public const RULES = '1.18.0';

	/**
	 * Most claims per event.
	 *
	 * Stage 3 found three events whose five to seven claims had no evidence
	 * at all (posts 1010, 1066 and 980). The model is asked for three to six
	 * claims now, and a longer answer keeps the claims with evidence first.
	 */
	public const MAX_CLAIMS = 6;

	/**
	 * Share of covered claims for the second review pass, in percent.
	 *
	 * Stage 3 found 6 of 114 covered claims (5.3 %) in posts that the site
	 * lists as contradictory. The former 10 % sample covered 11 claims; 25 %
	 * covers about 29 and reaches the two failing posts more often.
	 */
	public const SECOND_PASS_SAMPLE = 25;

	/**
	 * Share in percent.
	 *
	 * @param int $part  Part.
	 * @param int $whole Whole.
	 */
	public static function rate( int $part, int $whole ): float {
		return $whole > 0 ? 100 * $part / $whole : 0.0;
	}

	/**
	 * Keeps at most the given number of claims. Claims with a quoted piece
	 * of evidence come first; the original order stays inside both groups.
	 *
	 * @param array<int,array<string,mixed>> $claims Claims as Checker::verify() returns them.
	 * @param int                            $max    Most claims.
	 * @return array<int,array<string,mixed>>
	 */
	public static function trim_claims( array $claims, int $max = self::MAX_CLAIMS ): array {
		$claims = array_values( $claims );
		$max    = max( 1, $max );
		if ( count( $claims ) <= $max ) {
			return $claims;
		}
		$ranked = array();
		foreach ( $claims as $index => $claim ) {
			$ranked[] = array(
				'index'   => $index,
				'without' => self::has_evidence( $claim ) ? 0 : 1,
				'claim'   => $claim,
			);
		}
		usort(
			$ranked,
			static function ( array $a, array $b ): int {
				if ( $a['without'] !== $b['without'] ) {
					return $a['without'] <=> $b['without'];
				}
				return $a['index'] <=> $b['index'];
			}
		);
		$kept = array_slice( $ranked, 0, $max );
		usort( $kept, static fn( array $a, array $b ): int => $a['index'] <=> $b['index'] );
		return array_values( array_map( static fn( array $row ): array => $row['claim'], $kept ) );
	}

	/**
	 * Whether a claim carries at least one quoted piece of evidence.
	 *
	 * @param array<string,mixed> $claim Claim with evidence.
	 */
	public static function has_evidence( array $claim ): bool {
		foreach ( (array) ( $claim['evidence'] ?? array() ) as $item ) {
			if ( is_array( $item ) && '' !== trim( (string) ( $item['quote'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}
}
