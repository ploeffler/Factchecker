<?php
/**
 * Reads the raw data of one day (articles, events, checks, claims) and turns it into counters.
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
		self::count_speed( $rows, $start, $end );
		$checks = self::checked_events( $start, $end );
		Compute::claims( $rows, self::claims( $start, $end ) );
		$pairs = Compute::copies( $rows, $checks );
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

	/**
	 * Speed counters for events that began on the day.
	 *
	 * @param array<string,array<string,mixed>> $rows  Rows (changed).
	 * @param int                               $start Day start.
	 * @param int                               $end   Day end.
	 */
	private static function count_speed( array &$rows, int $start, int $end ): void {
		global $wpdb;
		$events = Schema::table( 'events' );
		$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$events} WHERE first_at >= %d AND first_at < %d AND publisher_count > 1", $start, $end ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array_chunk( $ids, self::CHUNK ) as $part ) {
			$by_event = \Factchecker\Data\Store::articles_of( $part );
			$ressorts = self::ressorts( $part );
			$list     = array();
			foreach ( $by_event as $event_id => $articles ) {
				$list[] = array(
					'ressort'  => $ressorts[ $event_id ] ?? '',
					'articles' => array_map(
						static fn( object $a ): array => array(
							'source_id' => (int) ( $a->source_id ?? 0 ),
							'publisher' => (string) $a->publisher,
							't'         => self::article_time( (int) $a->published_at, (int) $a->first_seen_at ),
						),
						$articles
					),
				);
			}
			Compute::speed( $rows, $list );
		}
	}

	/**
	 * Checked events of a day with their members and clusters.
	 *
	 * @param int $start Day start.
	 * @param int $end   Day end.
	 * @return array<int,array<string,mixed>>
	 */
	private static function checked_events( int $start, int $end ): array {
		global $wpdb;
		$checks = Schema::table( 'checks' );
		$out    = array();
		$found  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, details FROM {$checks} WHERE started_at >= %d AND started_at < %d AND status IN ('checked','held')", $start, $end ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array_chunk( $found, self::CHUNK ) as $part ) {
			$by_event = \Factchecker\Data\Store::articles_of( array_map( static fn( $r ): int => (int) $r->event_id, $part ) );
			foreach ( $part as $row ) {
				$details = (array) json_decode( (string) $row->details, true );
				$members = array();
				foreach ( $by_event[ (int) $row->event_id ] ?? array() as $a ) {
					$members[ (int) $a->id ] = array(
						'source_id' => (int) ( $a->source_id ?? 0 ),
						'publisher' => (string) $a->publisher,
						't'         => self::article_time( (int) $a->published_at, (int) $a->first_seen_at ),
					);
				}
				$out[] = array(
					'ressort'  => (string) ( $details['ressort'] ?? '' ),
					'members'  => $members,
					'clusters' => array_map( 'intval', (array) ( $details['clusters'] ?? array() ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Claims with evidence of checks made on the day.
	 *
	 * @param int $start Day start.
	 * @param int $end   Day end.
	 * @return array<int,array<string,mixed>>
	 */
	private static function claims( int $start, int $end ): array {
		global $wpdb;
		$claims   = Schema::table( 'claims' );
		$checks   = Schema::table( 'checks' );
		$evidence = Schema::table( 'evidence' );
		$articles = Schema::table( 'articles' );
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT cl.id, cl.event_id, cl.rating, v.stance, a.source_id, a.publisher FROM {$claims} cl JOIN {$checks} ch ON ch.id = cl.check_id JOIN {$evidence} v ON v.claim_id = cl.id JOIN {$articles} a ON a.id = v.article_id WHERE ch.started_at >= %d AND ch.started_at < %d", $start, $end ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$by_claim = array();
		foreach ( $rows as $r ) {
			$by_claim[ (int) $r['id'] ]['event_id']   = (int) $r['event_id'];
			$by_claim[ (int) $r['id'] ]['rating']     = (string) $r['rating'];
			$by_claim[ (int) $r['id'] ]['evidence'][] = array(
				'source_id' => (int) $r['source_id'],
				'publisher' => (string) $r['publisher'],
				'stance'    => (string) $r['stance'],
			);
		}
		$ressorts = self::ressorts( array_column( $by_claim, 'event_id' ) );
		foreach ( $by_claim as &$claim ) {
			$claim['ressort'] = $ressorts[ $claim['event_id'] ] ?? '';
		}
		unset( $claim );
		return array_values( $by_claim );
	}
}
