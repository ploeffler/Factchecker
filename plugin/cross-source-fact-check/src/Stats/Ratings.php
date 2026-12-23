<?php
/**
 * W8: distribution of the overall ratings over time, per week and per section.
 * Pure counting from the checked events; the query only reads them, nothing new is stored.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Check\Rating;
use Factchecker\Data\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table().

/**
 * Rating counts per week and section.
 */
final class Ratings {

		/**
		 * Most events read for one evaluation.
		 */
	public const LIMIT = 5000;

		/**
		 * Adds one rating to a bucket.
		 *
		 * @param array<string,array<string,mixed>> $groups Groups (changed).
		 * @param string                            $key    Week or section.
		 * @param string                            $rating Rating key.
		 */
	private static function add( array &$groups, string $key, string $rating ): void {
		if ( '' === $rating ) {
				return;
		}
			$groups[ $key ]                    ??= array(
				'counts' => array(),
				'total'  => 0,
			);
			$groups[ $key ]['counts'][ $rating ] = (int) ( $groups[ $key ]['counts'][ $rating ] ?? 0 ) + 1;
			++$groups[ $key ]['total'];
	}

		/**
		 * Shares of one group, null below the minimum.
		 *
		 * @param array<string,int> $counts Counts.
		 * @param int               $total  Events.
		 * @return array<string,float|null>
		 */
	private static function shares( array $counts, int $total ): array {
			$enough = $total >= Report::min();
			$out    = array();
		foreach ( $counts as $rating => $n ) {
				$out[ $rating ] = $enough ? $n / $total : null;
		}
			return $out;
	}

		/**
		 * Ratings per ISO week.
		 *
		 * @param array<int,array<string,mixed>> $events Rows: at (Unix time), rating.
		 * @return array<int,array<string,mixed>> week, counts, total, shares. Oldest week first.
		 */
	public static function by_week( array $events ): array {
			$weeks = array();
		foreach ( $events as $event ) {
				$at = (int) ( $event['at'] ?? 0 );
			if ( $at <= 0 ) {
				continue;
			}
				self::add( $weeks, gmdate( 'o-\WW', $at ), (string) ( $event['rating'] ?? '' ) );
		}
			ksort( $weeks );
			$out = array();
		foreach ( $weeks as $week => $group ) {
				$out[] = array(
					'week'   => (string) $week,
					'counts' => $group['counts'],
					'total'  => (int) $group['total'],
					'shares' => self::shares( $group['counts'], (int) $group['total'] ),
				);
		}
			return $out;
	}

		/**
		 * Ratings per section, largest section first.
		 *
		 * @param array<int,array<string,mixed>> $events Rows: rating, ressort.
		 * @return array<int,array<string,mixed>> ressort, counts, total, shares.
		 */
	public static function by_section( array $events ): array {
			$sections = array();
		foreach ( $events as $event ) {
				self::add( $sections, (string) ( $event['ressort'] ?? '' ), (string) ( $event['rating'] ?? '' ) );
		}
			$out = array();
		foreach ( $sections as $ressort => $group ) {
				$out[] = array(
					'ressort' => (string) $ressort,
					'counts'  => $group['counts'],
					'total'   => (int) $group['total'],
					'shares'  => self::shares( $group['counts'], (int) $group['total'] ),
				);
		}
			usort(
				$out,
				static fn( array $a, array $b ): int => ( $b['total'] <=> $a['total'] ) ?: strcasecmp( (string) $a['ressort'], (string) $b['ressort'] )
			);
			return $out;
	}

		/**
		 * Checked events of a period with their rating and section.
		 *
		 * @param int $from Unix time.
		 * @param int $to   Unix time.
		 * @return array<int,array<string,mixed>> at, rating, ressort.
		 */
	public static function rows( int $from, int $to ): array {
			global $wpdb;
			$events = Schema::table( 'events' );
			$checks = Schema::table( 'checks' );
			$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT e.rating, e.checked_at, c.details FROM {$events} e LEFT JOIN {$checks} c ON c.id = e.check_id WHERE e.checked_at >= %d AND e.checked_at < %d AND e.status = 'checked' ORDER BY e.checked_at DESC LIMIT %d", $from, $to, self::LIMIT ) );
			$out    = array();
		foreach ( $rows as $row ) {
				$details = (array) json_decode( (string) $row->details, true );
				$out[]   = array(
					'at'      => (int) $row->checked_at,
					'rating'  => (string) $row->rating,
					'ressort' => (string) ( $details['ressort'] ?? '' ),
				);
		}
			return $out;
	}

		/**
		 * Rating keys that can appear: the fixed keys first, then any unknown key found in the data.
		 *
		 * @param array<int,array<string,mixed>> $groups Rows from by_week() or by_section().
		 * @return string[]
		 */
	public static function keys( array $groups ): array {
			$keys = Rating::KEYS;
		foreach ( $groups as $group ) {
			foreach ( array_keys( (array) ( $group['counts'] ?? array() ) ) as $key ) {
				if ( ! in_array( $key, $keys, true ) ) {
						$keys[] = (string) $key;
				}
			}
		}
			return $keys;
	}
}
