<?php
/**
 * Reads the articles of one day and turns them into counters. Claims, clusters and speed come from the durable
 * results of the checks (see Evaluation), so the figures survive the deletion of the raw check data.
 * Runs only in the background (see Nightly), never while a page is built.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Data\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table(), id lists are intval()ed.

/**
 * Database part of the statistics.
 */
final class Collector {

	public const CHUNK = 500;

	/**
	 * Counts one day and stores the result.
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return int Number of counter rows.
	 */
	public static function run_day( string $day ): int {
		$start = (int) strtotime( $day . ' 00:00:00 UTC' );
		$end   = $start + DAY_IN_SECONDS;
		$rows  = array();
		self::count_articles( $rows, $start, $end );
		$events = Evaluation::day_events( $day );
		Compute::speed( $rows, $events );
		Compute::claims( $rows, Evaluation::day_claims( $day ) );
		$pairs = Compute::copies( $rows, $events );
		Table::replace_day( $day, $rows, $pairs );
		return count( $rows );
	}

	/**
	 * Section (top level) of events, from their last check.
	 *
	 * @param int[] $event_ids Event ids.
	 * @return array<int,string>
	 */
	private static function ressorts( array $event_ids ): array {
		global $wpdb;
		$event_ids = array_filter( array_map( 'intval', $event_ids ) );
		if ( ! $event_ids ) {
			return array();
		}
		$events = Schema::table( 'events' );
		$checks = Schema::table( 'checks' );
		$list   = implode( ',', $event_ids );
		$out    = array();
		foreach ( (array) $wpdb->get_results( "SELECT e.id, c.details FROM {$events} e JOIN {$checks} c ON c.id = e.check_id WHERE e.id IN ({$list})" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- ids cast to int.
			$details               = (array) json_decode( (string) $row->details, true );
			$out[ (int) $row->id ] = (string) ( $details['ressort'] ?? '' );
		}
		return $out;
	}

	/**
	 * Article counters of a day, in chunks.
	 *
	 * @param array<string,array<string,mixed>> $rows  Rows (changed).
	 * @param int                               $start Day start.
	 * @param int                               $end   Day end.
	 */
	private static function count_articles( array &$rows, int $start, int $end ): void {
		global $wpdb;
		$table = Schema::table( 'articles' );
		$last  = 0;
		$size  = 0;
		do {
			$chunk = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source_id, publisher, text_origin, title, text, event_id FROM {$table} WHERE first_seen_at >= %d AND first_seen_at < %d AND id > %d ORDER BY id LIMIT %d", $start, $end, $last, self::CHUNK ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$size  = count( $chunk );
			if ( $chunk ) {
				Compute::articles( $rows, $chunk, self::ressorts( array_column( $chunk, 'event_id' ) ) );
				$last = (int) end( $chunk )['id'];
			}
		} while ( self::CHUNK === $size );
	}

	/**
	 * Time of an article for the speed ranking: the time in the feed when it is plausible, else the time it was first seen.
	 * Both values depend on something outside (feed, retrieval interval), so a feed time more than a day before the first sight is ignored.
	 *
	 * @param int $published  Time in the feed (0 = none).
	 * @param int $first_seen Time of the first retrieval.
	 */
	public static function article_time( int $published, int $first_seen ): int {
		return $published > 0 && $published <= $first_seen && $first_seen - $published <= DAY_IN_SECONDS ? $published : $first_seen;
	}
}
