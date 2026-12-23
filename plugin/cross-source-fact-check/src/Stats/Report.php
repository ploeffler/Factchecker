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
	 * Rows of one period narrowed by section, folder, language and country. Empty filters keep everything.
	 * A row whose source has no attribute for a set filter is dropped, so the page never shows a source that
	 * does not belong to the chosen group.
	 *
	 * @param array<int,array<string,mixed>> $rows       Counters (see Table::rows()).
	 * @param array<string,string>           $filters    ressort, folder, language, country; empty = all.
	 * @param array<int,array<string,mixed>> $attributes By source id: folders (slugs), language, country.
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter( array $rows, array $filters, array $attributes ): array {
		$ressort  = (string) ( $filters['ressort'] ?? '' );
		$folder   = (string) ( $filters['folder'] ?? '' );
		$language = (string) ( $filters['language'] ?? '' );
		$country  = (string) ( $filters['country'] ?? '' );
		if ( '' === $ressort && '' === $folder && '' === $language && '' === $country ) {
			return array_values( $rows );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( '' !== $ressort && (string) ( $row['ressort'] ?? '' ) !== $ressort ) {
				continue;
			}
			$of_source = (array) ( $attributes[ (int) ( $row['source_id'] ?? 0 ) ] ?? array() );
			if ( '' !== $folder && ! in_array( $folder, (array) ( $of_source['folders'] ?? array() ), true ) ) {
				continue;
			}
			if ( '' !== $language && (string) ( $of_source['language'] ?? '' ) !== $language ) {
				continue;
			}
			if ( '' !== $country && (string) ( $of_source['country'] ?? '' ) !== $country ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * How much data the rows rest on: sources, articles, statements, checked articles and events.
	 * The page names these numbers next to the shares, so a figure is never read without its base.
	 *
	 * @param array<int,array<string,mixed>> $rows Counters (see Table::rows()).
	 * @return array{sources:int,articles:int,statements:int,checked:int,events:int}
	 */
	public static function volume( array $rows ): array {
		$sources    = array();
		$articles   = 0;
		$statements = 0;
		$checked    = 0;
		$events     = 0;
		foreach ( $rows as $row ) {
			$sources[ (int) ( $row['source_id'] ?? 0 ) ] = true;

			$articles   += (int) ( $row['articles'] ?? 0 );
			$statements += (int) ( $row['supports'] ?? 0 );
			$checked    += (int) ( $row['checked'] ?? 0 );
			$events     += (int) ( $row['events'] ?? 0 );
		}
		return array(
			'sources'    => count( $sources ),
			'articles'   => $articles,
			'statements' => $statements,
			'checked'    => $checked,
			'events'     => $events,
		);
	}

	/**
	 * Pairs the figures of the standard period with the longer comparison period, per source.
	 *
	 * @param array<int,array<string,mixed>> $current By source, from by_source() of the standard period.
	 * @param array<int,array<string,mixed>> $compare By source, from by_source() of the comparison period.
	 * @return array<int,array<string,mixed>> List: source_id, name, articles (current/compare), full_share, hit_rate, copy_share, first_share.
	 */
	public static function comparison( array $current, array $compare ): array {
		$ids = array_unique( array_merge( array_keys( $current ), array_keys( $compare ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			$id  = (int) $id;
			$a   = (array) ( $current[ $id ] ?? array() );
			$b   = (array) ( $compare[ $id ] ?? array() );
			$row = array(
				'source_id' => $id,
				'name'      => (string) ( $a['name'] ?? $b['name'] ?? '#' . $id ),
				'articles'  => array(
					'current' => (int) ( $a['articles'] ?? 0 ),
					'compare' => (int) ( $b['articles'] ?? 0 ),
				),
			);
			foreach ( array( 'full_share', 'hit_rate', 'copy_share', 'first_share' ) as $metric ) {
				$row[ $metric ] = array(
					'current' => $a[ $metric ] ?? null,
					'compare' => $b[ $metric ] ?? null,
				);
			}
			$out[] = $row;
		}
		usort(
			$out,
			static fn( array $x, array $y ): int => ( (int) $y['articles']['current'] <=> (int) $x['articles']['current'] ) ?: strcasecmp( (string) $x['name'], (string) $y['name'] )
		);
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
	 * Day-by-day counters of one source for the detail view. Counts are always shown; a day's median lag is null
	 * while the day has no event with another source.
	 *
	 * @param array<int,array<string,mixed>> $rows   Daily counters (see Table::rows()).
	 * @param int                            $source Source id.
	 * @return array<int,array<string,mixed>> By day, oldest first: day, articles, full_text, supports, confirmed, checked, derived, events, firsts, median_lag.
	 */
	public static function history( array $rows, int $source ): array {
		$days = array();
		foreach ( $rows as $row ) {
			if ( (int) ( $row['source_id'] ?? 0 ) !== $source ) {
				continue;
			}
			$day = (string) ( $row['day'] ?? '' );
			if ( '' === $day ) {
				continue;
			}
			if ( ! isset( $days[ $day ] ) ) {
				$days[ $day ] = array(
					'day'  => $day,
					'lags' => array(),
				);
				foreach ( array( 'articles', 'full_text', 'supports', 'confirmed', 'checked', 'derived', 'events', 'firsts' ) as $k ) {
					$days[ $day ][ $k ] = 0;
				}
			}
			foreach ( array( 'articles', 'full_text', 'supports', 'confirmed', 'checked', 'derived', 'events', 'firsts' ) as $k ) {
				$days[ $day ][ $k ] += (int) ( $row[ $k ] ?? 0 );
			}
			$days[ $day ]['lags'] = array_merge( $days[ $day ]['lags'], (array) ( $row['lags'] ?? array() ) );
		}
		ksort( $days );
		$out = array();
		foreach ( $days as $day ) {
			$out[] = array(
				'day'        => $day['day'],
				'articles'   => $day['articles'],
				'full_text'  => $day['full_text'],
				'supports'   => $day['supports'],
				'confirmed'  => $day['confirmed'],
				'checked'    => $day['checked'],
				'derived'    => $day['derived'],
				'events'     => $day['events'],
				'firsts'     => $day['firsts'],
				'median_lag' => self::median( $day['lags'] ),
			);
		}
		return $out;
	}

	/**
	 * Word-equality pairs of one source, split by direction. The share of "takes over" rests on the source's derived
	 * articles and is null below the minimum, like every other share on the page.
	 *
	 * @param array<int,array{source_id:int,from_id:int,n:int}> $pairs   Pairs of the period (Table::pairs()).
	 * @param int                                              $source  Source id.
	 * @param array<int,string>                                $names   Source id => name.
	 * @param int                                              $derived Derived articles of the source in the period.
	 * @return array{takes:array<int,array{source_id:int,name:string,n:int,share:float|null}>,gives:array<int,array{source_id:int,name:string,n:int}>} takes = from whom the source takes over, gives = to whom it passes on, both by count.
	 */
	public static function pair_rows( array $pairs, int $source, array $names, int $derived = 0 ): array {
		$takes = array();
		$gives = array();
		foreach ( $pairs as $pair ) {
			$from = (int) ( $pair['source_id'] ?? 0 );
			$to   = (int) ( $pair['from_id'] ?? 0 );
			$n    = (int) ( $pair['n'] ?? 0 );
			if ( $from === $source ) {
				$takes[] = array(
					'source_id' => $to,
					'name'      => (string) ( $names[ $to ] ?? '#' . $to ),
					'n'         => $n,
					'share'     => $derived >= self::min() ? $n / $derived : null,
				);
			}
			if ( $to === $source ) {
				$gives[] = array(
					'source_id' => $from,
					'name'      => (string) ( $names[ $from ] ?? '#' . $from ),
					'n'         => $n,
				);
			}
		}
		$by_count = static fn( array $a, array $b ): int => ( $b['n'] <=> $a['n'] ) ?: strcasecmp( $a['name'], $b['name'] );
		usort( $takes, $by_count );
		usort( $gives, $by_count );
		return array(
			'takes' => $takes,
			'gives' => $gives,
		);
	}

	/**
	 * Events in which one source reported first, from the stored cluster members. Only events with at least two
	 * sources count; the lag is the median of the other sources behind the first one.
	 *
	 * @param array<int,array<string,mixed>> $rows   Cluster members: event_id, ressort, source_id, headline, post_id, published_at, first_seen_at.
	 * @param int                            $source Source id.
	 * @param int                            $limit  Most events, 0 = all.
	 * @return array<int,array<string,mixed>> Newest first: event_id, ressort, at, headline, post_id, sources, lag (minutes, null = no other source).
	 */
	public static function first_events( array $rows, int $source, int $limit = 20 ): array {
		$events = array();
		foreach ( $rows as $row ) {
			$event = (int) ( $row['event_id'] ?? 0 );
			if ( $event <= 0 ) {
				continue;
			}
			if ( ! isset( $events[ $event ] ) ) {
				$events[ $event ] = array(
					'event_id' => $event,
					'ressort'  => (string) ( $row['ressort'] ?? '' ),
					'headline' => (string) ( $row['headline'] ?? '' ),
					'post_id'  => (int) ( $row['post_id'] ?? 0 ),
					'first'    => array(),
				);
			}
			$id = (int) ( $row['source_id'] ?? 0 );
			$t  = Collector::article_time( (int) ( $row['published_at'] ?? 0 ), (int) ( $row['first_seen_at'] ?? 0 ) );
			if ( $t > 0 && ( ! isset( $events[ $event ]['first'][ $id ] ) || $t < $events[ $event ]['first'][ $id ] ) ) {
				$events[ $event ]['first'][ $id ] = $t;
			}
			if ( '' === $events[ $event ]['headline'] && '' !== (string) ( $row['headline'] ?? '' ) ) {
				$events[ $event ]['headline'] = (string) $row['headline'];
			}
			if ( 0 === $events[ $event ]['post_id'] && (int) ( $row['post_id'] ?? 0 ) > 0 ) {
				$events[ $event ]['post_id'] = (int) $row['post_id'];
			}
		}
		$out = array();
		foreach ( $events as $event ) {
			if ( count( $event['first'] ) < 2 ) {
				continue;
			}
			asort( $event['first'] );
			$leader = (int) array_key_first( $event['first'] );
			if ( $leader !== $source ) {
				continue;
			}
			$start = (int) $event['first'][ $leader ];
			$lags  = array();
			foreach ( $event['first'] as $id => $t ) {
				if ( (int) $id !== $source ) {
					$lags[] = (int) round( ( (int) $t - $start ) / 60 );
				}
			}
			$out[] = array(
				'event_id' => $event['event_id'],
				'ressort'  => $event['ressort'],
				'at'       => $start,
				'headline' => $event['headline'],
				'post_id'  => $event['post_id'],
				'sources'  => count( $event['first'] ),
				'lag'      => self::median( $lags ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => ( $b['at'] <=> $a['at'] ) ?: ( $a['event_id'] <=> $b['event_id'] ) );
		return $limit > 0 ? array_slice( $out, 0, $limit ) : $out;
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
