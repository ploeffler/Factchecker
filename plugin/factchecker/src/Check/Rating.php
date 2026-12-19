<?php
/**
 * Ratings of claims and events from verified evidence.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

/**
 * Rating rules.
 *
 * Claim: not checkable (opinion, forecast, quote) · contradictory (a verified
 * contradiction) · official (a secured source supports it) · multiple (two or
 * more independent sources support it) · single (one independent source).
 * Contradicting a secured source is flagged.
 */
final class Rating {

	public const LABELS = array(
		'multiple'      => 'Mehrfach belegt',
		'official'      => 'Amtlich bestätigt',
		'single'        => 'Einzelquelle',
		'contradictory' => 'Widersprüchlich',
		'unverifiable'  => 'Nicht prüfbar',
		'held'          => 'Zurückgestellt',
	);

	/**
	 * Rating of one claim.
	 *
	 * @param array<string,mixed> $claim    Claim with kind and evidence.
	 * @param array<mixed,int>    $clusters Independence cluster by source id.
	 * @param array<mixed,bool>   $secured  Whether a source is secured, by id.
	 * @return array{rating:string,flags:string[],independent:int}
	 */
	public static function claim( array $claim, array $clusters, array $secured ): array {
		$support    = array();
		$contradict = array();
		foreach ( $claim['evidence'] as $item ) {
			if ( 'stuetzt' === $item['stance'] ) {
				$support[] = $item['source_id'];
			} elseif ( 'widerspricht' === $item['stance'] ) {
				$contradict[] = $item['source_id'];
			}
		}
		$independent = count( array_unique( array_map( static fn( $id ) => $clusters[ $id ] ?? $id, $support ) ) );
		$by_secured  = (bool) array_filter( $support, static fn( $id ): bool => ! empty( $secured[ $id ] ) );
		$secured_no  = (bool) array_filter( $contradict, static fn( $id ): bool => ! empty( $secured[ $id ] ) );
		$flags       = array();
		if ( $by_secured && $contradict ) {
			$flags[] = 'contradicts_secured';
		}
		if ( $secured_no && $support ) {
			$flags[] = 'contradicted_by_secured';
		}
		if ( 'tatsache' !== $claim['kind'] ) {
			$rating = 'unverifiable';
		} elseif ( $by_secured ) {
			$rating = 'official';
		} elseif ( $contradict ) {
			$rating = 'contradictory';
		} elseif ( $independent >= 2 ) {
			$rating = 'multiple';
		} elseif ( 1 === $independent ) {
			$rating = 'single';
		} else {
			$rating = 'unverifiable';
		}
		return array(
			'rating'      => $rating,
			'flags'       => $flags,
			'independent' => $independent,
		);
	}

	/**
	 * Overall rating of an event: the weakest checkable claim decides.
	 *
	 * @param array<int,array<string,mixed>> $claims    Rated claims.
	 * @param bool                           $conflicts Rule-based conflicts found.
	 */
	public static function event( array $claims, bool $conflicts ): string {
		$ratings = array_column( $claims, 'rating' );
		if ( $conflicts || in_array( 'contradictory', $ratings, true ) ) {
			return 'contradictory';
		}
		if ( in_array( 'single', $ratings, true ) ) {
			return 'single';
		}
		if ( in_array( 'multiple', $ratings, true ) ) {
			return 'multiple';
		}
		if ( in_array( 'official', $ratings, true ) ) {
			return 'official';
		}
		return 'unverifiable';
	}
}
