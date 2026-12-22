<?php
/**
 * Status of one claim from its verified evidence.
 *
 * Fixed rules from the concept (#244 section 4), no language model. The status
 * describes the source situation, never the truth. Every status needs a quote;
 * teasers and metadata never count as covered.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Assigns the status of one claim.
 *
 * Statuses: covered (Gedeckt), partial (Teilweise gedeckt), contradicted
 * (Widersprochen), conflicting (Widersprüchlich) and unverifiable (Nicht
 * belegbar).
 */
final class ClaimStatus {

	public const COVERED      = 'covered';
	public const PARTIAL      = 'partial';
	public const CONTRADICTED = 'contradicted';
	public const CONFLICTING  = 'conflicting';
	public const UNVERIFIABLE = 'unverifiable';

	public const KEYS = array( self::COVERED, self::PARTIAL, self::CONTRADICTED, self::CONFLICTING, self::UNVERIFIABLE );

	/**
	 * Visible labels of the statuses.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::COVERED      => __( 'Covered', 'cross-source-fact-check' ),
			self::PARTIAL      => __( 'Partially covered', 'cross-source-fact-check' ),
			self::CONTRADICTED => __( 'Contradicted', 'cross-source-fact-check' ),
			self::CONFLICTING  => __( 'Conflicting', 'cross-source-fact-check' ),
			self::UNVERIFIABLE => __( 'Not verifiable', 'cross-source-fact-check' ),
		);
	}

	/**
	 * Label of one status, the key itself if unknown.
	 *
	 * @param string $status Status key.
	 */
	public static function label( string $status ): string {
		return self::labels()[ $status ] ?? $status;
	}

	/**
	 * Status of one claim from its verified evidence.
	 *
	 * Rules, in this order:
	 * 1. Evidence without a quote does not count. Without a quoted support or
	 *    contradiction the claim is not verifiable.
	 * 2. Only facts are checkable; opinions, forecasts and quotes are not.
	 * 3. An anchor with full text supports it and no full-text source
	 *    contradicts it: covered.
	 * 4. Two anchors disagree, or an anchor supports it while another
	 *    full-text source contradicts it: conflicting.
	 * 5. A full-text contradiction without anchor support: contradicted.
	 * 6. Two independent full-text sources support it: covered.
	 * 7. One full-text source supports it: partially covered.
	 * 8. Only teasers or metadata support it: partially covered.
	 * 9. Otherwise: not verifiable.
	 *
	 * @param array<string,mixed> $claim    Claim with kind and evidence (source_id, stance, quote).
	 * @param array<mixed,int>    $clusters Independence cluster by source id.
	 * @param array<mixed,bool>   $anchors  Whether a source is an anchor, by id.
	 * @param array<mixed,bool>   $weak     Whether a source gave only a teaser or metadata, by id.
	 * @return array{status:string,rule:string,flags:string[],independent:int}
	 */
	public static function status( array $claim, array $clusters, array $anchors, array $weak = array() ): array {
		$support    = array();
		$contradict = array();
		$quoted     = 0;
		$unquoted   = 0;
		foreach ( (array) ( $claim['evidence'] ?? array() ) as $item ) {
			$stance = (string) ( $item['stance'] ?? '' );
			if ( 'stuetzt' !== $stance && 'widerspricht' !== $stance ) {
				continue;
			}
			if ( '' === trim( (string) ( $item['quote'] ?? '' ) ) ) {
				++$unquoted;
				continue;
			}
			++$quoted;
			if ( 'stuetzt' === $stance ) {
				$support[] = $item['source_id'] ?? 0;
			} else {
				$contradict[] = $item['source_id'] ?? 0;
			}
		}

		if ( 0 === $quoted ) {
			return self::result( self::UNVERIFIABLE, 0 === $unquoted ? 'no_evidence' : 'no_quote', array(), 0 );
		}
		$flags = $unquoted > 0 ? array( 'missing_quote' ) : array();
		if ( 'tatsache' !== (string) ( $claim['kind'] ?? 'tatsache' ) ) {
			return self::result( self::UNVERIFIABLE, 'not_a_fact', $flags, 0 );
		}

		$cluster      = static fn( $id ) => (string) ( $clusters[ $id ] ?? $id );
		$full_support = array();
		$weak_support = array();
		foreach ( $support as $id ) {
			if ( empty( $weak[ $id ] ) ) {
				$full_support[ $cluster( $id ) ] = true;
			} else {
				$weak_support[ $cluster( $id ) ] = true;
			}
		}
		$weak_support = array_diff_key( $weak_support, $full_support );

		$full_contra = array();
		foreach ( $contradict as $id ) {
			if ( empty( $weak[ $id ] ) ) {
				$full_contra[ $cluster( $id ) ] = true;
			}
		}

		$anchor_support = false;
		foreach ( $support as $id ) {
			if ( ! empty( $anchors[ $id ] ) && empty( $weak[ $id ] ) ) {
				$anchor_support = true;
			}
		}
		$anchor_against = false;
		foreach ( $contradict as $id ) {
			if ( ! empty( $anchors[ $id ] ) && empty( $weak[ $id ] ) ) {
				$anchor_against = true;
			}
		}

		$independent = count( array_unique( array_map( $cluster, $support ) ) );

		if ( $anchor_support && $anchor_against ) {
			return self::result( self::CONFLICTING, 'anchor_conflict', $flags, $independent );
		}
		if ( $anchor_support && $full_contra ) {
			return self::result( self::CONFLICTING, 'anchor_contradicted', $flags, $independent );
		}
		if ( $anchor_support ) {
			return self::result( self::COVERED, 'anchor', $flags, $independent );
		}
		if ( $full_contra ) {
			if ( $anchor_against ) {
				$flags[] = 'contradicted_by_anchor';
			}
			return self::result( self::CONTRADICTED, 'contradicted', $flags, $independent );
		}
		if ( count( $full_support ) >= 2 ) {
			return self::result( self::COVERED, 'independent', $flags, $independent );
		}
		if ( 1 === count( $full_support ) ) {
			return self::result( self::PARTIAL, 'single', $flags, $independent );
		}
		if ( $weak_support ) {
			$flags[] = 'teaser_basis';
			return self::result( self::PARTIAL, 'teaser', $flags, $independent );
		}
		return self::result( self::UNVERIFIABLE, 'no_support', $flags, $independent );
	}

	/**
	 * Status with its rule, flags and number of independent supporting sources.
	 *
	 * @param string   $status      Status key.
	 * @param string   $rule        Rule that decided the status.
	 * @param string[] $flags       Notes on the evidence.
	 * @param int      $independent Independent supporting sources.
	 * @return array{status:string,rule:string,flags:string[],independent:int}
	 */
	private static function result( string $status, string $rule, array $flags, int $independent ): array {
		return array(
			'status'      => $status,
			'rule'        => $rule,
			'flags'       => $flags,
			'independent' => $independent,
		);
	}
}
