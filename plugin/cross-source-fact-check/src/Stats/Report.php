<?php
/**
 * Key figures per source from the daily counters. Pure functions: counters in, table rows out.
 * The figures are measurements, not a judgement of the newsroom.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Sums, shares and medians with a minimum amount of data.
 */
final class Report {

	/**
	 * Minimum number of statements per source before a rate is shown (Peter, 23.12.2026).
	 */
	public const MIN_STATEMENTS = 20;

	/**
	 * Minimum number of statements (or articles, events) before a share is shown.
	 */
	public const MIN = self::MIN_STATEMENTS;

	/**
	 * Minimum number of statements (or articles, events) before a share is shown. The filter can raise it,
	 * never lower it below the agreed 20 statements.
	 */
	public static function min(): int {
		return max( self::MIN_STATEMENTS, (int) apply_filters( 'factchecker_stats_min', self::MIN ) );
	}

	/**
	 * Whether a source has enough statements for a rate. Below the minimum no figure is shown.
	 *
	 * @param int      $statements Statements of the source.
	 * @param int|null $min        Minimum, null for the setting.
	 */
	public static function enough_statements( int $statements, ?int $min = null ): bool {
		return $statements >= ( null === $min ? self::min() : max( self::MIN_STATEMENTS, $min ) );
	}

	/**
	 * One row per source for a period.
	 *
	 * @param array<int,array<string,mixed>> $rows    Counters (see Table::rows()).
	 * @param string                         $ressort  Only this section, empty = all.
	 * @return array<int,array<string,mixed>> By source id: name, articles, full_share, supports, statements, enough_statements, hit_rate, copy_share, derived, templates, firsts, events, first_share, median_lag. A figure is null when there is too little data or the source has fewer than 20 statements.
	 */
	public static function by_source( array $rows, string $ressort = '' ): array {
		$sum = array();
		foreach ( $rows as $row ) {
			if ( '' !== $ressort && $row['ressort'] !== $ressort ) {
				continue;
			}
			$id = (int) $row['source_id'];
			if ( ! isset( $sum[ $id ] ) ) {
				$sum[ $id ] = array(
					'source_id' => $id,
					'name'      => '',
					'lags'      => array(),
				);
				foreach ( array( 'articles', 'full_text', 'teaser', 'meta', 'checked', 'templates', 'derived', 'events', 'firsts', 'supports', 'confirmed', 'contradicted', 'disputes' ) as $k ) {
					$sum[ $id ][ $k ] = 0;
				}
			}
			foreach ( array( 'articles', 'full_text', 'teaser', 'meta', 'checked', 'templates', 'derived', 'events', 'firsts', 'supports', 'confirmed', 'contradicted', 'disputes' ) as $k ) {
				$sum[ $id ][ $k ] += (int) $row[ $k ];
			}
			$sum[ $id ]['lags'] = array_merge( $sum[ $id ]['lags'], (array) $row['lags'] );
			if ( '' !== (string) $row['publisher'] ) {
				$sum[ $id ]['name'] = (string) $row['publisher'];
			}
		}
		$min = self::min();
		$out = array();
		foreach ( $sum as $id => $s ) {
			$enough     = self::enough_statements( $s['supports'], $min );
			$out[ $id ] = array(
				'source_id'         => $id,
				'name'              => '' !== $s['name'] ? $s['name'] : '#' . $id,
				'articles'          => $s['articles'],
				'full_share'        => $enough && $s['articles'] >= $min ? $s['full_text'] / $s['articles'] : null,
				'supports'          => $s['supports'],
				'statements'        => $s['supports'],
				'enough_statements' => $enough,
				'hit_rate'          => $enough ? $s['confirmed'] / $s['supports'] : null,
				'checked'           => $s['checked'],
				'copy_share'        => $enough && $s['checked'] >= $min ? $s['derived'] / $s['checked'] : null,
				'derived'           => $s['derived'],
				'templates'         => $s['templates'],
				'events'            => $s['events'],
				'firsts'            => $s['firsts'],
				'first_share'       => $enough && $s['events'] >= $min ? $s['firsts'] / $s['events'] : null,
				'median_lag'        => $enough && $s['events'] >= $min ? self::median( $s['lags'] ) : null,
			);
		}
		return $out;
	}

	/**
	 * Median of whole numbers, null for an empty list.
	 *
	 * @param int[] $values Values.
	 */
	public static function median( array $values ): ?float {
		$values = array_map( 'intval', $values );
		sort( $values );
		$n = count( $values );
		if ( 0 === $n ) {
			return null;
		}
		$mid = intdiv( $n, 2 );
		return 1 === $n % 2 ? (float) $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}

	/**
	 * Sorts rows by a column; missing figures (too little data) always come last.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @param string                         $by   Column.
	 * @param bool                           $desc Descending.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sort( array $rows, string $by, bool $desc ): array {
		$allowed = array( 'name', 'articles', 'full_share', 'hit_rate', 'copy_share', 'firsts', 'first_share', 'median_lag' );
		$by      = in_array( $by, $allowed, true ) ? $by : 'articles';
		$rows    = array_values( $rows );
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $by, $desc ): int {
				if ( null === $a[ $by ] || null === $b[ $by ] ) {
					return null === $a[ $by ] ? ( null === $b[ $by ] ? 0 : 1 ) : -1;
				}
				$cmp = is_string( $a[ $by ] ) ? strcasecmp( $a[ $by ], $b[ $by ] ) : $a[ $by ] <=> $b[ $by ];
				return $desc ? -$cmp : $cmp;
			}
		);
		return $rows;
	}

	/**
	 * CSV of rows. Shares in percent, empty cell for "too little data". Cells that could start a formula are defused.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 */
	public static function csv( array $rows ): string {
		$head = array( 'source', 'articles', 'full_text_share_percent', 'statements', 'confirmed_share_percent', 'checked_articles', 'derived_share_percent', 'first_count', 'events', 'first_share_percent', 'median_lag_minutes' );
		$out  = array( implode( ',', $head ) );
		$pct  = static fn( $v ): string => null === $v ? '' : (string) round( $v * 100, 1 );
		foreach ( $rows as $r ) {
			$name  = (string) $r['name'];
			$name  = preg_match( '/^[=+\-@\t\r]/', $name ) ? "'" . $name : $name;
			$out[] = implode(
				',',
				array(
					'"' . str_replace( '"', '""', $name ) . '"',
					$r['articles'],
					$pct( $r['full_share'] ),
					$r['supports'],
					$pct( $r['hit_rate'] ),
					$r['checked'],
					$pct( $r['copy_share'] ),
					$r['firsts'],
					$r['events'],
					$pct( $r['first_share'] ),
					null === $r['median_lag'] ? '' : (string) $r['median_lag'],
				)
			);
		}
		return implode( "\n", $out ) . "\n";
	}
}
