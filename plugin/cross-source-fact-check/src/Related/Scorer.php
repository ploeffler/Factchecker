<?php
/**
 * Score of a candidate post against the shown post: shared focus topics,
 * keywords (rare ones count more, very common ones not at all), section,
 * country and recency. No AI, only stored data.
 *
 * @package Factchecker
 */

namespace Factchecker\Related;

defined( 'ABSPATH' ) || exit;

/**
 * Pure scoring.
 */
final class Scorer {

	public const MIN_POINTS = 4.0;

	/**
	 * Points for the shared keywords.
	 *
	 * @param string[]           $shared Keys of the shared keywords.
	 * @param array<string,int>  $uses   Posts per keyword key in the candidate set (including the shown post).
	 * @param int                $total  Number of posts in the candidate set.
	 */
	public static function tag_points( array $shared, array $uses, int $total ): float {
		$points = 0.0;
		foreach ( $shared as $key ) {
			$n = max( 2, (int) ( $uses[ $key ] ?? 2 ) );
			if ( $total >= 10 && $n / $total > 0.2 ) {
				continue; // A word in more than a fifth of the posts says nothing.
			}
			$points += 1.5 + 1.5 / $n;
		}
		return $points;
	}

	/**
	 * Factor for the age of the candidate: 1.0 up to 3 days, falling to 0.4 at 90 days.
	 *
	 * @param float $days Age difference in days.
	 */
	public static function time_factor( float $days ): float {
		$days = abs( $days );
		if ( $days <= 3 ) {
			return 1.0;
		}
		if ( $days >= 90 ) {
			return 0.4;
		}
		return 1.0 - 0.6 * ( $days - 3 ) / 87;
	}

	/**
	 * Score of a candidate.
	 *
	 * @param array{tags:string[],section:string,sub:string,countries:string[],focus:int[],time:int}                $post      Shown post.
	 * @param array{tags:string[],section:string,sub:string,countries:string[],focus:int[],time:int}                $candidate Candidate.
	 * @param array<string,int>                                                                                    $uses      Posts per keyword key.
	 * @param int                                                                                                  $total     Posts in the set.
	 */
	public static function score( array $post, array $candidate, array $uses, int $total ): float {
		$points  = 10.0 * count( array_intersect( $post['focus'], $candidate['focus'] ) );
		$points += self::tag_points( array_values( array_intersect( $post['tags'], $candidate['tags'] ) ), $uses, $total );
		if ( '' !== $post['sub'] && $post['sub'] === $candidate['sub'] ) {
			$points += 2.0;
		} elseif ( '' !== $post['section'] && $post['section'] === $candidate['section'] ) {
			$points += 1.0;
		}
		$points += min( 2.0, (float) count( array_intersect( $post['countries'], $candidate['countries'] ) ) );
		return $points * self::time_factor( ( $post['time'] - $candidate['time'] ) / DAY_IN_SECONDS );
	}

	/**
	 * Ranks candidates: at least the minimum, best first, newer first on a tie, at most $per_source from one source.
	 *
	 * @param array<int,float> $scores     Post id => score.
	 * @param array<int,int>   $times      Post id => time.
	 * @param array<int,int>   $sources    Post id => lead source (0 unknown).
	 * @param float            $min        Minimum score.
	 * @param int              $limit      Number of posts.
	 * @param int              $per_source Maximum per lead source.
	 * @return int[] Post ids.
	 */
	public static function rank( array $scores, array $times, array $sources, float $min, int $limit, int $per_source = 2 ): array {
		$ids = array_keys( array_filter( $scores, static fn( float $s ): bool => $s >= $min ) );
		usort(
			$ids,
			static fn( int $a, int $b ): int => array( $scores[ $b ], $times[ $b ] ?? 0, $b ) <=> array( $scores[ $a ], $times[ $a ] ?? 0, $a )
		);
		$out  = array();
		$used = array();
		foreach ( $ids as $id ) {
			$source = (int) ( $sources[ $id ] ?? 0 );
			if ( $source > 0 && ( $used[ $source ] ?? 0 ) >= $per_source ) {
				continue;
			}
			$out[] = $id;
			if ( $source > 0 ) {
				$used[ $source ] = ( $used[ $source ] ?? 0 ) + 1;
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
