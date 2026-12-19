<?php
/**
 * Pre-check without a language model, ported from PersonalNewsHost
 * (scripts/editorial_pipeline.py, GPL-3.0): differing casualty counts and
 * sentences that differ only by negation or uncertainty. Also groups nearly
 * identical texts (copied agency reports) so they count as one source.
 *
 * Members are arrays with id, title and text.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\Grouping\Stemmer;
use Factchecker\Grouping\Text;

/**
 * Rule-based conflict and independence checks.
 */
final class Conflicts {

	private const NUMBERS = array(
		'kein'      => '0',
		'keine'     => '0',
		'keinen'    => '0',
		'ein'       => '1',
		'eine'      => '1',
		'einer'     => '1',
		'zwei'      => '2',
		'drei'      => '3',
		'vier'      => '4',
		'fünf'      => '5',
		'sechs'     => '6',
		'sieben'    => '7',
		'acht'      => '8',
		'neun'      => '9',
		'zehn'      => '10',
		'elf'       => '11',
		'zwölf'     => '12',
		'dreizehn'  => '13',
		'vierzehn'  => '14',
		'fünfzehn'  => '15',
		'zwanzig'   => '20',
	);

	private const NEGATIVE  = array( 'nicht', 'kein', 'keine', 'keinen', 'keinem', 'keiner', 'keines', 'nie', 'not', 'no' );
	private const UNCERTAIN = array( 'möglicherweise', 'vermutlich', 'mutmaßlich', 'angeblich', 'könnte', 'könnten', 'dürfte', 'dürften', 'unbestätigt', 'possibly', 'allegedly', 'reportedly' );

	/**
	 * Sources that state different numbers of injured or dead.
	 *
	 * @param array<int,array<string,mixed>> $members Articles of one event.
	 * @return array<int,array{metric:string,values:array<int,array{source_id:mixed,value:string}>}>
	 */
	public static function numeric( array $members ): array {
		$pattern = '/(*UCP)\b(\d+(?:[.,]\d+)*|' . implode( '|', array_keys( self::NUMBERS ) ) . ')\s+(?:(?:Menschen|Personen|Männer|Frauen|wurden|werden|sind|schwer|leicht)\s+){0,3}(Verletzt\w*|Tote\w*|getötet|gestorben)\b/iu';
		$metrics = array();
		foreach ( $members as $source ) {
			preg_match_all( $pattern, $source['title'] . '. ' . ( $source['text'] ?? '' ), $matches, PREG_SET_ORDER );
			$values = array();
			foreach ( $matches as $m ) {
				$key    = str_starts_with( Text::fold( $m[2] ), 'verletzt' ) ? 'injured' : 'dead';
				$number = self::NUMBERS[ Text::fold( $m[1] ) ] ?? $m[1];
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
			$units[ $index ] = array_map(
				static fn( string $s ): array => array( $s ) + self::signature( $s ),
				Text::evidence_units( (string) $member['title'], (string) ( $member['text'] ?? '' ) )
			);
		}
		$result = array();
		$count  = count( $members );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				foreach ( $units[ $i ] as [ $a, $sa, $na, $ua ] ) {
					foreach ( $units[ $j ] as [ $b, $sb, $nb, $ub ] ) {
						if ( array( $na, $ua ) === array( $nb, $ub ) || count( array_intersect( Stemmer::words( $a ), Stemmer::words( $b ) ) ) < 4 ) {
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
	 * @return array{1:string,2:bool,3:bool}
	 */
	private static function signature( string $text ): array {
		preg_match_all( '/[\p{L}\p{N}\p{M}]+/u', Text::fold( $text ), $m );
		$tokens = $m[0];
		$base   = implode( ' ', array_diff( $tokens, self::NEGATIVE, self::UNCERTAIN, array( 'noch', 'bereits' ) ) );
		return array(
			1 => $base,
			2 => (bool) array_intersect( $tokens, self::NEGATIVE ),
			3 => (bool) array_intersect( $tokens, self::UNCERTAIN ),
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
			$number[ $cluster[ $k ] ] = $number[ $cluster[ $k ] ] ?? count( $number ) + 1;
			$result[ $members[ $key ]['id'] ] = $number[ $cluster[ $k ] ];
		}
		return $result;
	}
}
