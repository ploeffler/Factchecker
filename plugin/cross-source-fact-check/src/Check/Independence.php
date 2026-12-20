<?php
/**
 * Which reports of an event go back to the same source text: word-for-word
 * copies, lightly edited agency reports and reports with a shared template.
 * Such reports count as one source in the rating.
 *
 * A pair belongs together when its text is nearly identical (shingles), or its
 * opening sentences and its names and numbers agree, or both name the same news
 * agency and share a good part of their text or facts. All limits can be set.
 *
 * @package Factchecker
 */

namespace Factchecker\Check;

use Factchecker\Grouping\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Similarity of reports.
 */
final class Independence {

	public const OPTION_SHINGLE = 'factchecker_indep_shingle';
	public const OPTION_LEAD    = 'factchecker_indep_lead';
	public const OPTION_FACTS   = 'factchecker_indep_facts';
	public const OPTION_AGENCY  = 'factchecker_indep_agency';
	public const OPTION_DEBUG   = 'factchecker_indep_debug';

	/**
	 * Agencies named in a dateline or credit line, such as "Wien (APA) –" or "(dpa/AFP)".
	 */
	private const AGENCY = 'APA|dpa|AFP|Reuters|SDA|ANSA|AP|KNA|ATS|PAP|ČTK|MTI|TASR|EFE|Lusa|Belga|ANP|epd|Tanjug|Hina|SITA|TASS|Interfax|Xinhua|Keystone-SDA';

	/**
	 * Limits in percent: default, minimum, maximum, label.
	 *
	 * @return array<string,array{0:int,1:int,2:int}>
	 */
	public static function limits(): array {
		return array(
			self::OPTION_SHINGLE => array( 50, 20, 100 ),
			self::OPTION_LEAD    => array( 70, 30, 100 ),
			self::OPTION_FACTS   => array( 60, 30, 100 ),
			self::OPTION_AGENCY  => array( 25, 5, 100 ),
		);
	}

	/**
	 * Current limits as fractions.
	 *
	 * @return array{shingle:float,lead:float,facts:float,agency:float}
	 */
	public static function thresholds(): array {
		$out = array();
		foreach ( self::limits() as $option => [ $default, $min, $max ] ) {
			$out[ $option ] = min( $max, max( $min, (int) get_option( $option, $default ) ) ) / 100;
		}
		return array(
			'shingle' => $out[ self::OPTION_SHINGLE ],
			'lead'    => $out[ self::OPTION_LEAD ],
			'facts'   => $out[ self::OPTION_FACTS ],
			'agency'  => $out[ self::OPTION_AGENCY ],
		);
	}

	/**
	 * News agency named in a text, empty if none.
	 *
	 * @param string $text Headline and text.
	 */
	public static function agency( string $text ): string {
		$text = Text::prose( $text );
		$head = mb_substr( $text, 0, 400 ) . ' ' . mb_substr( $text, -300 );
		$any  = '(?<![\p{L}\p{N}])(' . self::AGENCY . ')(?![\p{L}\p{N}])';
		// In brackets, after a dash or slash, or one of the four agencies that are rarely anything else.
		if ( preg_match( '/[(\[][^)\]]{0,40}?' . $any . '/u', $head, $m ) || preg_match( '/[\/–—-]\s*' . $any . '/u', $head, $m ) || preg_match( '/(?<![\p{L}\p{N}])(APA|dpa|AFP|Reuters)(?![\p{L}\p{N}])/u', $head, $m ) ) {
			return strtolower( $m[1] ) === 'dpa' ? 'dpa' : $m[1];
		}
		return '';
	}

	/**
	 * Features of one report for the comparison.
	 *
	 * @param array<string,mixed> $member Report with title, text, language.
	 * @return array{shingles:array<string,true>,lead:array<string,true>,facts:array<string,true>,numbers:int,agency:string}
	 */
	public static function features( array $member ): array {
		$title = (string) ( $member['title'] ?? '' );
		$text  = (string) ( $member['text'] ?? '' );
		$lang  = (string) ( $member['language'] ?? 'de' );
		preg_match_all( '/[\p{L}\p{N}\p{M}]+/u', Text::fold( Text::prose( $title . ' ' . $text ) ), $m );
		$words    = $m[0];
		$shingles = array();
		for ( $i = 0, $n = count( $words ) - 4; $i < $n; $i++ ) {
			$shingles[ implode( ' ', array_slice( $words, $i, 5 ) ) ] = true;
		}
		$lead_text = implode( ' ', array_slice( Text::sentence_units( $text, $lang ), 0, 3 ) );
		preg_match_all( '/[\p{L}\p{N}\p{M}]{4,}/u', Text::fold( $lead_text ), $l );
		$lead    = array_fill_keys( $l[0], true );
		$anchors = Text::anchors( $title . ' ' . $lead_text, $lang );
		return array(
			'shingles' => $shingles,
			'lead'     => $lead,
			'facts'    => $anchors['names'] + array_combine( array_map( static fn( $k ): string => '#' . $k, array_keys( $anchors['numbers'] ) ), array_fill( 0, count( $anchors['numbers'] ), true ) ),
			'numbers'  => count( $anchors['numbers'] ),
			'agency'   => self::agency( $title . ' ' . $text ),
		);
	}

	/**
	 * Similarity values of two reports.
	 *
	 * @param array<string,mixed> $a Features of the first.
	 * @param array<string,mixed> $b Features of the second.
	 * @return array{shingle:float,lead:float,facts:float,agency:string}
	 */
	public static function compare( array $a, array $b ): array {
		$shingle = 0.0;
		if ( count( $a['shingles'] ) >= 4 && count( $b['shingles'] ) >= 4 ) {
			$shingle = count( array_intersect_key( $a['shingles'], $b['shingles'] ) ) / max( 1, count( $a['shingles'] + $b['shingles'] ) );
		}
		$lead = 0.0;
		if ( count( $a['lead'] ) >= 8 && count( $b['lead'] ) >= 8 ) {
			$lead = count( array_intersect_key( $a['lead'], $b['lead'] ) ) / min( count( $a['lead'] ), count( $b['lead'] ) );
		}
		$facts = 0.0;
		if ( count( $a['facts'] ) >= 4 && count( $b['facts'] ) >= 4 ) {
			$both  = array_intersect_key( $a['facts'], $b['facts'] );
			$facts = count( $both ) / min( count( $a['facts'] ), count( $b['facts'] ) );
			if ( ! array_filter( array_keys( $both ), static fn( $k ): bool => str_starts_with( (string) $k, '#' ) ) ) {
				$facts = min( $facts, 0.3 ); // Names alone do not prove a shared text.
			}
		}
		return array(
			'shingle' => $shingle,
			'lead'    => $lead,
			'facts'   => $facts,
			'agency'  => '' !== $a['agency'] && $a['agency'] === $b['agency'] ? (string) $a['agency'] : '',
		);
	}

	/**
	 * Whether two reports go back to the same text.
	 *
	 * @param array{shingle:float,lead:float,facts:float,agency:string} $values Result of compare().
	 * @param array{shingle:float,lead:float,facts:float,agency:float}  $limits Limits.
	 */
	public static function related( array $values, array $limits ): bool {
		if ( $values['shingle'] >= $limits['shingle'] ) {
			return true;
		}
		if ( $values['lead'] >= $limits['lead'] && $values['facts'] >= $limits['facts'] ) {
			return true;
		}
		return '' !== $values['agency'] && ( $values['shingle'] >= $limits['agency'] || $values['lead'] >= 0.5 || $values['facts'] >= $limits['facts'] );
	}

	/**
	 * Clusters of related reports.
	 *
	 * @param array<int,array<string,mixed>> $members Reports of one event (id, title, text, language).
	 * @param array<string,float>|null       $limits  Limits, default the configured ones.
	 * @return array<mixed,int> Cluster number by member id.
	 */
	public static function clusters( array $members, ?array $limits = null ): array {
		$limits   = $limits ?? self::thresholds();
		$members  = array_values( $members );
		$features = array_map( array( self::class, 'features' ), $members );
		$count    = count( $members );
		$cluster  = array_keys( $members );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( $cluster[ $i ] !== $cluster[ $j ] && self::related( self::compare( $features[ $i ], $features[ $j ] ), $limits ) ) {
					$from = $cluster[ $j ];
					foreach ( $cluster as $k => $c ) {
						if ( $c === $from ) {
							$cluster[ $k ] = $cluster[ $i ];
						}
					}
				}
			}
		}
		$result = array();
		$number = array();
		foreach ( $members as $k => $member ) {
			$number[ $cluster[ $k ] ] = $number[ $cluster[ $k ] ] ?? count( $number ) + 1;
			$result[ $member['id'] ]  = $number[ $cluster[ $k ] ];
		}
		return $result;
	}

	/**
	 * Similarity values of every pair, for the diagnostic view of administrators.
	 *
	 * @param array<int,array<string,mixed>> $members Reports of one event.
	 * @return array<int,array{a:string,b:string,shingle:float,lead:float,facts:float,agency:string,related:bool}>
	 */
	public static function pairs( array $members ): array {
		$members  = array_values( $members );
		$features = array_map( array( self::class, 'features' ), $members );
		$limits   = self::thresholds();
		$rows     = array();
		$count    = count( $members );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$values = self::compare( $features[ $i ], $features[ $j ] );
				$rows[] = array(
					'a'       => (string) ( $members[ $i ]['publisher'] ?? $i ),
					'b'       => (string) ( $members[ $j ]['publisher'] ?? $j ),
					'related' => self::related( $values, $limits ),
				) + $values;
			}
		}
		return $rows;
	}
}
