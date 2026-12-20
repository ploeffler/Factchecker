<?php
/**
 * Pre-check without a language model, ported from PersonalNewsHost
 * (scripts/editorial_pipeline.py, GPL-3.0): differing casualty counts and
 * sentences that differ only by negation or uncertainty. Also groups nearly
 * identical texts (copied agency reports) so they count as one source.
 *
 * Members are arrays with id, title, text and optionally language (default
 * German); each member is read with the word lists of its language.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\Grouping\Stemmer;
use Factchecker\Grouping\Text;
use Factchecker\Lang\Profile;

/**
 * Rule-based conflict and independence checks.
 */
final class Conflicts {

	/**
	 * Sources that state different numbers of injured or dead.
	 *
	 * @param array<int,array<string,mixed>> $members Articles of one event.
	 * @return array<int,array{metric:string,values:array<int,array{source_id:mixed,value:string}>}>
	 */
	public static function numeric( array $members ): array {
		$metrics = array();
		foreach ( $members as $source ) {
			$lang    = (string) ( $source['language'] ?? Profile::DEFAULT );
			$profile = Profile::get( $lang );
			if ( ! $profile['numbers'] && '(?!)' === $profile['injured'] ) {
				continue;
			}
			$words   = implode( '|', array_map( 'preg_quote', array_keys( $profile['numbers'] ) ) );
			$fillers = implode( '|', array_map( 'preg_quote', $profile['subjects'] ) );
			$pattern = '/(*UCP)\b(\d+(?:[.,]\d+)*' . ( '' !== $words ? '|' . $words : '' ) . ')\s+' . ( '' !== $fillers ? '(?:(?:' . $fillers . ')\s+){0,3}' : '' ) . '(' . $profile['injured'] . '|' . $profile['dead'] . ')\b/iu';
			preg_match_all( $pattern, $source['title'] . '. ' . ( $source['text'] ?? '' ), $matches, PREG_SET_ORDER );
			$values = array();
			foreach ( $matches as $m ) {
				$key    = preg_match( '/^(?:' . $profile['injured'] . ')$/iu', $m[2] ) ? 'injured' : 'dead';
				$number = $profile['numbers'][ Text::fold( $m[1] ) ] ?? $m[1];
				if ( preg_match( '/^\d{1,3}(?:\.\d{3})+$/', $number ) ) {
					$number = str_replace( '.', '', $number );
				}
				$values[ $key ][ $number ] = true;
			}
			foreach ( $values as $key => $counts ) {
				if ( 1 === count( $counts ) ) {
					$metrics[ $key ][] = array(
						'source_id' => $source['id'],
						'value'     => (string) array_key_first( $counts ),
					);
				}
			}
		}
		$result = array();
		foreach ( $metrics as $key => $values ) {
			if ( count( array_unique( array_column( $values, 'source_id' ) ) ) > 1 && count( array_unique( array_column( $values, 'value' ) ) ) > 1 ) {
				$result[] = array(
					'metric' => $key,
					'values' => $values,
				);
			}
		}
		return $result;
	}

	/**
	 * Nearly identical sentences of two sources where one negates or hedges.
	 *
	 * @param array<int,array<string,mixed>> $members Articles of one event.
	 * @return array<int,array{kind:string,source_ids:array<int,mixed>,quotes:array<int,string>}>
	 */
	public static function wording( array $members ): array {
		$units = array();
		foreach ( $members as $index => $member ) {
			$lang            = (string) ( $member['language'] ?? Profile::DEFAULT );
			$units[ $index ] = array_map(
				static fn( string $s ): array => array( $s ) + self::signature( $s, $lang ),
				Text::evidence_units( (string) $member['title'], (string) ( $member['text'] ?? '' ), $lang )
			);
		}
		$result = array();
		$count  = count( $members );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( ! Profile::same( (string) ( $members[ $i ]['language'] ?? '' ), (string) ( $members[ $j ]['language'] ?? '' ) ) ) {
					continue;
				}
				$lang = (string) ( $members[ $i ]['language'] ?? Profile::DEFAULT );
				foreach ( $units[ $i ] as [ $a, $sa, $na, $ua ] ) {
					foreach ( $units[ $j ] as [ $b, $sb, $nb, $ub ] ) {
						if ( array( $na, $ua ) === array( $nb, $ub ) || count( array_intersect( Stemmer::words( $a, $lang ), Stemmer::words( $b, $lang ) ) ) < 4 ) {
							continue;
						}
						if ( self::ratio( $sa, $sb ) < .88 ) {
							continue;
						}
						$result[] = array(
							'kind'       => $na !== $nb ? 'negation' : 'uncertainty',
							'source_ids' => array( $members[ $i ]['id'], $members[ $j ]['id'] ),
							'quotes'     => array( $a, $b ),
						);
					}
				}
			}
		}
		return $result;
	}

	/**
	 * Sentence without negation and hedge words, plus whether it had any.
	 *
	 * @param string $text Sentence.
	 * @param string $lang Language code.
	 * @return array{1:string,2:bool,3:bool}
	 */
	private static function signature( string $text, string $lang ): array {
		$profile   = Profile::get( $lang );
		$negative  = $profile['negative'];
		$uncertain = $profile['uncertain'];
		preg_match_all( '/[\p{L}\p{N}\p{M}]+/u', Text::fold( $text ), $m );
		$tokens = $m[0];
		$base   = implode( ' ', array_diff( $tokens, $negative, $uncertain, $profile['fillers'] ) );
		return array(
			1 => $base,
			2 => (bool) array_intersect( $tokens, $negative ),
			3 => (bool) array_intersect( $tokens, $uncertain ),
		);
	}

	/**
	 * Similarity of two strings between 0 and 1.
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 */
	public static function ratio( string $a, string $b ): float {
		if ( '' === $a && '' === $b ) {
			return 1.0;
		}
		similar_text( $a, $b, $percent );
		return $percent / 100;
	}

	/**
	 * Groups members whose texts are nearly identical (copied agency reports):
	 * five-word shingles with a Jaccard overlap of at least 0.5.
	 *
	 * @param array<int,array<string,mixed>> $members Articles of one event.
	 * @return array<mixed,int> Cluster number by member id.
	 */
	public static function independence( array $members ): array {
		$members  = array_values( $members );
		$shingles = array();
		foreach ( $members as $member ) {
			preg_match_all( '/[\p{L}\p{N}\p{M}]+/u', Text::fold( Text::prose( $member['title'] . ' ' . ( $member['text'] ?? '' ) ) ), $m );
			$words = $m[0];
			$set   = array();
			for ( $i = 0, $n = count( $words ) - 4; $i < $n; $i++ ) {
				$set[ implode( ' ', array_slice( $words, $i, 5 ) ) ] = true;
			}
			$shingles[] = $set;
		}
		$cluster = array_keys( $members );
		$count   = count( $members );
		$keys    = array_keys( $members );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$a = $shingles[ $i ];
				$b = $shingles[ $j ];
				if ( count( $a ) < 8 || count( $b ) < 8 ) {
					continue;
				}
				$shared = count( array_intersect_key( $a, $b ) );
				if ( $shared / max( 1, count( $a + $b ) ) >= .5 ) {
					$from = $cluster[ $j ];
					$to   = $cluster[ $i ];
					foreach ( $cluster as $k => $c ) {
						if ( $c === $from ) {
							$cluster[ $k ] = $to;
						}
					}
				}
			}
		}
		$result = array();
		$number = array();
		foreach ( $keys as $k => $key ) {
			$number[ $cluster[ $k ] ]         = $number[ $cluster[ $k ] ] ?? count( $number ) + 1;
			$result[ $members[ $key ]['id'] ] = $number[ $cluster[ $k ] ];
		}
		return $result;
	}
}
