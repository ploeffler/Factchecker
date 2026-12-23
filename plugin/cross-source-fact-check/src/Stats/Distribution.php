<?php
/**
 * W6: distribution of the reports by country, owner, funding and type, for the period, per section and per week.
 * Pure counting from the counters and the source attributes; nothing is calculated while the page is built.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Shares of the source attributes, never a judgement of a single outlet.
 */
final class Distribution {

		/**
		 * Attributes the evaluation can group by.
		 */
	public const KEYS = array( 'country', 'owner', 'financing', 'genre' );

		/**
		 * Adds one row to a value bucket.
		 *
		 * @param array<string,array<string,mixed>> $buckets  Buckets (changed).
		 * @param string                            $value    Attribute value.
		 * @param int                               $source   Source id.
		 * @param int                               $articles Articles.
		 * @param int                               $events   Events.
		 */
	private static function add( array &$buckets, string $value, int $source, int $articles, int $events ): void {
		if ( ! isset( $buckets[ $value ] ) ) {
				$buckets[ $value ] = array(
					'value'    => $value,
					'articles' => 0,
					'events'   => 0,
					'sources'  => array(),
				);
		}
			$buckets[ $value ]['articles']          += $articles;
			$buckets[ $value ]['events']            += $events;
			$buckets[ $value ]['sources'][ $source ] = true;
	}

		/**
		 * Turns buckets into a sorted list with shares.
		 *
		 * @param array<string,array<string,mixed>> $buckets Buckets.
		 * @param int                               $total   Articles of the group.
		 * @return array<int,array<string,mixed>> value, articles, events, sources, share (null below the minimum).
		 */
	private static function list_of( array $buckets, int $total ): array {
			$enough = $total >= Report::min();
			$out    = array();
		foreach ( $buckets as $bucket ) {
				$out[] = array(
					'value'    => (string) $bucket['value'],
					'articles' => (int) $bucket['articles'],
					'events'   => (int) $bucket['events'],
					'sources'  => count( $bucket['sources'] ),
					'share'    => $enough ? (int) $bucket['articles'] / $total : null,
				);
		}
			usort(
				$out,
				static fn( array $a, array $b ): int => ( $b['articles'] <=> $a['articles'] ) ?: strcasecmp( (string) $a['value'], (string) $b['value'] )
			);
			return $out;
	}

		/**
		 * Distribution over all sections of the period.
		 *
		 * @param array<int,array<string,mixed>> $rows       Counters: source_id, ressort, articles, events.
		 * @param array<int,array<string,mixed>> $attributes By source id: country, owner, financing, genre.
		 * @param string                         $key        One of KEYS.
		 * @return array<int,array<string,mixed>> value, articles, events, sources, share.
		 */
	public static function by_value( array $rows, array $attributes, string $key ): array {
			$buckets = array();
			$total   = 0;
		foreach ( $rows as $row ) {
				$articles = (int) ( $row['articles'] ?? 0 );
			if ( $articles <= 0 ) {
				continue;
			}
				$total += $articles;
				self::add(
					$buckets,
					(string) ( $attributes[ (int) ( $row['source_id'] ?? 0 ) ][ $key ] ?? '' ),
					(int) ( $row['source_id'] ?? 0 ),
					$articles,
					(int) ( $row['events'] ?? 0 )
				);
		}
			return self::list_of( $buckets, $total );
	}

		/**
		 * Distribution per section, largest section first.
		 *
		 * @param array<int,array<string,mixed>> $rows       Counters.
		 * @param array<int,array<string,mixed>> $attributes By source id.
		 * @param string                         $key        One of KEYS.
		 * @return array<int,array<string,mixed>> ressort, total, values (see by_value()).
		 */
	public static function by_section( array $rows, array $attributes, string $key ): array {
			$groups = array();
		foreach ( $rows as $row ) {
				$articles = (int) ( $row['articles'] ?? 0 );
			if ( $articles <= 0 ) {
				continue;
			}
				$ressort                      = (string) ( $row['ressort'] ?? '' );
				$groups[ $ressort ]         ??= array(
					'buckets' => array(),
					'total'   => 0,
				);
				$groups[ $ressort ]['total'] += $articles;
				self::add(
					$groups[ $ressort ]['buckets'],
					(string) ( $attributes[ (int) ( $row['source_id'] ?? 0 ) ][ $key ] ?? '' ),
					(int) ( $row['source_id'] ?? 0 ),
					$articles,
					(int) ( $row['events'] ?? 0 )
				);
		}
			$out = array();
		foreach ( $groups as $ressort => $group ) {
				$out[] = array(
					'ressort' => (string) $ressort,
					'total'   => (int) $group['total'],
					'values'  => self::list_of( $group['buckets'], (int) $group['total'] ),
				);
		}
			usort(
				$out,
				static fn( array $a, array $b ): int => ( $b['total'] <=> $a['total'] ) ?: strcasecmp( (string) $a['ressort'], (string) $b['ressort'] )
			);
			return $out;
	}

		/**
		 * Weekly counts of the attribute from the daily counters.
		 *
		 * @param array<int,array<string,mixed>> $rows       Daily counters: day, source_id, articles.
		 * @param array<int,array<string,mixed>> $attributes By source id.
		 * @param string                         $key        One of KEYS.
		 * @return array<int,array<string,mixed>> week, values (value => articles), total. Oldest week first.
		 */
	public static function by_week( array $rows, array $attributes, string $key ): array {
			$weeks = array();
		foreach ( $rows as $row ) {
				$day = (string) ( $row['day'] ?? '' );
			if ( '' === $day || (int) ( $row['articles'] ?? 0 ) <= 0 ) {
				continue;
			}
				$week                               = gmdate( 'o-\WW', (int) strtotime( $day . ' 00:00:00 UTC' ) );
				$value                              = (string) ( $attributes[ (int) ( $row['source_id'] ?? 0 ) ][ $key ] ?? '' );
				$weeks[ $week ]                   ??= array(
					'week'   => $week,
					'values' => array(),
					'total'  => 0,
				);
				$articles                           = (int) ( $row['articles'] ?? 0 );
				$weeks[ $week ]['values'][ $value ] = (int) ( $weeks[ $week ]['values'][ $value ] ?? 0 ) + $articles;
				$weeks[ $week ]['total']           += $articles;
		}
			ksort( $weeks );
			return array_values( $weeks );
	}
}
