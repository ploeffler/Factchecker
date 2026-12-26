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
 * contradiction from a full text; teasers and metadata do not contradict, as in
 * ClaimStatus) · official (a secured source supports it, uncontradicted) ·
 * multiple (two or more independent sources support it) · single (one
 * independent source, or only a part of the claim is supported). Contradicting a
 * secured source is flagged.
 */
final class Rating {

	public const KEYS = array( 'multiple', 'official', 'single', 'contradictory', 'unverifiable', 'held' );

	/**
	 * Visible labels of the ratings.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'multiple'      => __( 'Confirmed by several outlets', 'cross-source-fact-check' ),
			'official'      => __( 'Officially confirmed', 'cross-source-fact-check' ),
			'single'        => __( 'Single source', 'cross-source-fact-check' ),
			'contradictory' => __( 'Contradictory', 'cross-source-fact-check' ),
			'unverifiable'  => __( 'Not verifiable', 'cross-source-fact-check' ),
			'held'          => __( 'Held', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Label of one rating, the key itself if unknown.
	 *
	 * @param string $rating Rating key.
	 */
	public static function label( string $rating ): string {
		return self::labels()[ $rating ] ?? $rating;
	}

	/**
	 * Rating of one claim.
	 *
	 * @param array<string,mixed> $claim    Claim with kind and evidence.
	 * @param array<mixed,int>    $clusters Independence cluster by source id.
	 * @param array<mixed,bool>   $secured  Whether a source is secured, by id.
	 * @param array<mixed,bool>   $weak     Whether a source gave only a teaser or metadata, by id.
	 * @return array{rating:string,flags:string[],independent:int}
	 */
	public static function claim( array $claim, array $clusters, array $secured, array $weak = array() ): array {
		$support    = array();
		$partial    = array();
		$contradict = array();
		foreach ( $claim['evidence'] as $item ) {
			if ( 'stuetzt' === $item['stance'] ) {
				$support[] = $item['source_id'];
			} elseif ( 'teilweise' === $item['stance'] ) {
				$partial[] = $item['source_id'];
			} elseif ( 'widerspricht' === $item['stance'] ) {
				$contradict[] = $item['source_id'];
			}
		}
		$contradict  = array_filter( $contradict, static fn( $id ): bool => empty( $weak[ $id ] ) );
		$independent = count( array_unique( array_map( static fn( $id ) => $clusters[ $id ] ?? $id, $support ) ) );
		$strong      = count( array_unique( array_map( static fn( $id ) => $clusters[ $id ] ?? $id, array_filter( $support, static fn( $id ): bool => empty( $weak[ $id ] ) ) ) ) );
		$by_secured  = (bool) array_filter( $support, static fn( $id ): bool => ! empty( $secured[ $id ] ) );
		$secured_no  = (bool) array_filter( $contradict, static fn( $id ): bool => ! empty( $secured[ $id ] ) );
		$flags       = array();
		if ( $by_secured && $contradict ) {
			$flags[] = 'contradicts_secured';
		}
		if ( $secured_no && $support ) {
			$flags[] = 'contradicted_by_secured';
		}
		if ( $independent >= 1 && $strong < 1 ) {
			$flags[] = 'teaser_basis';
		}
		if ( 'tatsache' !== $claim['kind'] ) {
			$rating = 'unverifiable';
		} elseif ( $by_secured && ! $contradict ) {
			$rating = 'official';
		} elseif ( $contradict ) {
			$rating = 'contradictory';
		} elseif ( $independent >= 2 && $strong >= 2 ) {
			$rating = 'multiple'; // Teasers repeat the headline: they do not confirm each other.
		} elseif ( $independent >= 1 || $partial ) {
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
