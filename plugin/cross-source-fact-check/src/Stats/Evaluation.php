<?php
/**
 * Nightly evaluation of the sources: quality, same wording and speed as stored key figures.
 * Reads the durable results of the checks (P19-03); for days counted before them it falls back to the raw tables.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Data\Schema;
use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table(), id lists are intval()ed.

/**
 * Key figures per source for the standard periods. The nightly job sums the daily counters into table fc_stat_report,
 * so the page never calculates over the raw data. 30 days is the standard period, 90 days the comparison (Peter, 23.12.2026).
 */
final class Evaluation {

	public const HOOK         = 'factchecker_stats_report';
	public const STATE        = 'factchecker_stats_report_state';
	public const PERIODS      = array( 7, 30, 90 );
	public const DEFAULT_DAYS = 30;
	public const COMPARE_DAYS = 90;

	/**
	 * Hooks the job.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 31 );
	}

	/**
	 * Plans the next night (about 04:40 UTC, after the counters of 04:10) when nothing is planned.
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			$at = strtotime( 'tomorrow 04:40 UTC' );
			wp_schedule_single_event( $at ? $at : time() + DAY_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Period of the page: one of PERIODS, ending yesterday. Anything else uses the standard period of 30 days.
	 *
	 * @param int $days Days.
	 * @param int $now  Time.
	 * @return array{0:string,1:string,2:int} From, to, days.
	 */
	public static function period( int $days, int $now ): array {
		$days = in_array( $days, self::PERIODS, true ) ? $days : self::DEFAULT_DAYS;
		return array( gmdate( 'Y-m-d', $now - $days * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $now - DAY_IN_SECONDS ), $days );
	}

	/**
	 * Cron callback. Returns the number of stored rows.
	 */
	public static function run(): int {
		return self::refresh();
	}

	/**
	 * Sums the daily counters into the standard periods and stores them. Also called by the button "Calculate now".
	 *
	 * @param int $now Time, 0 = now.
	 * @return int Rows written over all periods.
	 */
	public static function refresh( int $now = 0 ): int {
		$now          = $now > 0 ? $now : time();
		list( $from ) = self::period( self::COMPARE_DAYS, $now );
		$to           = gmdate( 'Y-m-d', $now - DAY_IN_SECONDS );
		$rows         = Table::rows( $from, $to );
		$count        = 0;
		foreach ( self::PERIODS as $days ) {
			list( $start ) = self::period( $days, $now );
			$count        += Table::replace_report( $days, self::sum( $rows, $start ), $now );
		}
		update_option(
			self::STATE,
			array(
				'at'   => $now,
				'rows' => $count,
			),
			false
		);
		return $count;
	}

	/**
	 * Stored evaluation of a period. Before the first nightly run it is calculated once from the daily counters,
	 * so the page is never empty on a fresh install.
	 *
	 * @param int $days Period in days.
	 * @return array<int,array<string,mixed>> Rows in the shape of Table::rows().
	 */
	public static function stored( int $days ): array {
		$days = in_array( $days, self::PERIODS, true ) ? $days : self::DEFAULT_DAYS;
		if ( Table::report_generated( $days ) > 0 ) {
			return Table::report( $days );
		}
		list( $from, $to ) = self::period( $days, time() );
		return array_values( self::sum( Table::rows( $from, $to ), $from ) );
	}

	/**
	 * Time of the stored evaluation of a period, 0 = not calculated yet.
	 *
	 * @param int $days Period in days.
	 */
	public static function generated( int $days ): int {
		$days = in_array( $days, self::PERIODS, true ) ? $days : self::DEFAULT_DAYS;
		return Table::report_generated( $days );
	}

	/**
	 * Sums the daily counters of a period per source and section, in the shape of the daily rows.
	 * The view over all sections sums these rows in Report::by_source(), so a stored total would count twice.
	 *
	 * @param array<int,array<string,mixed>> $rows Daily counters (see Table::rows()).
	 * @param string                         $from First day Y-m-d, empty = all rows.
	 * @return array<string,array<string,mixed>> Keyed "source|ressort", in the shape of Compute::blank().
	 */
	public static function sum( array $rows, string $from = '' ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( '' !== $from && (string) ( $row['day'] ?? '' ) < $from ) {
				continue;
			}
			$id      = (int) $row['source_id'];
			$ressort = (string) ( $row['ressort'] ?? '' );
			$key     = $id . '|' . $ressort;
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = Compute::blank( $id, $ressort, (string) ( $row['publisher'] ?? '' ) );
			}
			foreach ( Table::COUNTERS as $column ) {
				$out[ $key ][ $column ] += (int) ( $row[ $column ] ?? 0 );
			}
			$out[ $key ]['lags'] = array_merge( $out[ $key ]['lags'], (array) ( $row['lags'] ?? array() ) );
			if ( '' === $out[ $key ]['publisher'] && '' !== (string) ( $row['publisher'] ?? '' ) ) {
				$out[ $key ]['publisher'] = (string) $row['publisher'];
			}
		}
		return $out;
	}

	/**
	 * Claims of a day with their evidence. The durable table of P19-03 is the source; days counted before it
	 * existed, or checks that never reached it, fall back to the raw tables.
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return array<int,array<string,mixed>> Claims: ressort, rating, evidence (source_id, stance, publisher).
	 */
	public static function day_claims( string $day ): array {
		$claims = self::stored_claims( $day );
		return $claims ? $claims : self::raw_claims( $day );
	}

	/**
	 * Checked events of a day with members and clusters, durable first and raw as the fallback.
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return array<int,array<string,mixed>> Events: ressort, members (article id => source_id, publisher, t), clusters (article id => number).
	 */
	public static function day_events( string $day ): array {
		$events = self::stored_events( $day );
		return $events ? $events : self::raw_events( $day );
	}

	/**
	 * Per-claim results of a day from the durable table.
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return array<int,array<string,mixed>>
	 */
	private static function stored_claims( string $day ): array {
		global $wpdb;
		$table = Schema::table( 'stat_claims' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, ressort, claim_key, source_id, rating, stance FROM {$table} WHERE day = %s ORDER BY event_id, claim_key, id", $day ), ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$key = (int) $row['event_id'] . '|' . (string) $row['claim_key'];
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'event_id' => (int) $row['event_id'],
					'ressort'  => (string) $row['ressort'],
					'rating'   => (string) $row['rating'],
					'evidence' => array(),
				);
			}
			$out[ $key ]['evidence'][] = array(
				'source_id' => (int) $row['source_id'],
				'publisher' => '',
				'stance'    => (string) $row['stance'],
			);
		}
		return array_values( $out );
	}

	/**
	 * Cluster assignment of a day from the durable table.
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return array<int,array<string,mixed>>
	 */
	private static function stored_events( string $day ): array {
		global $wpdb;
		$table = Schema::table( 'stat_clusters' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, ressort, article_id, source_id, publisher, cluster_no, published_at, first_seen_at FROM {$table} WHERE day = %s ORDER BY event_id, cluster_no, first_seen_at, article_id", $day ), ARRAY_A );
		$out   = array();
		foreach ( $rows as $row ) {
			$event_id = (int) $row['event_id'];
			if ( ! isset( $out[ $event_id ] ) ) {
				$out[ $event_id ] = array(
					'ressort'  => (string) $row['ressort'],
					'members'  => array(),
					'clusters' => array(),
				);
			}
			$article_id = (int) $row['article_id'];

			$out[ $event_id ]['members'][ $article_id ]  = array(
				'source_id' => (int) $row['source_id'],
				'publisher' => (string) $row['publisher'],
				't'         => Collector::article_time( (int) $row['published_at'], (int) $row['first_seen_at'] ),
			);
			$out[ $event_id ]['clusters'][ $article_id ] = (int) $row['cluster_no'];
		}
		foreach ( $out as &$event ) {
			$event['articles'] = array_values( $event['members'] );
		}
		unset( $event );
		return array_values( $out );
	}

	/**
	 * Claims with evidence of checks made on the day (raw tables, fallback).
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return array<int,array<string,mixed>>
	 */
	private static function raw_claims( string $day ): array {
		global $wpdb;
		$start    = (int) strtotime( $day . ' 00:00:00 UTC' );
		$end      = $start + DAY_IN_SECONDS;
		$claims   = Schema::table( 'claims' );
		$checks   = Schema::table( 'checks' );
		$evidence = Schema::table( 'evidence' );
		$articles = Schema::table( 'articles' );
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT cl.id, cl.event_id, cl.rating, v.stance, a.source_id, a.publisher FROM {$claims} cl JOIN {$checks} ch ON ch.id = cl.check_id JOIN {$evidence} v ON v.claim_id = cl.id JOIN {$articles} a ON a.id = v.article_id WHERE ch.started_at >= %d AND ch.started_at < %d", $start, $end ), ARRAY_A );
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

	/**
	 * Checked events of a day with members and clusters (raw tables, fallback).
	 *
	 * @param string $day Date Y-m-d (UTC).
	 * @return array<int,array<string,mixed>>
	 */
	private static function raw_events( string $day ): array {
		global $wpdb;
		$start  = (int) strtotime( $day . ' 00:00:00 UTC' );
		$end    = $start + DAY_IN_SECONDS;
		$checks = Schema::table( 'checks' );
		$out    = array();
		$found  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT event_id, details FROM {$checks} WHERE started_at >= %d AND started_at < %d AND status IN ('checked','held')", $start, $end ) );
		foreach ( array_chunk( $found, Collector::CHUNK ) as $part ) {
			$by_event = Store::articles_of( array_map( static fn( $r ): int => (int) $r->event_id, $part ) );
			foreach ( $part as $row ) {
				$details = (array) json_decode( (string) $row->details, true );
				$members = array();
				foreach ( $by_event[ (int) $row->event_id ] ?? array() as $a ) {
					$members[ (int) $a->id ] = array(
						'source_id' => (int) ( $a->source_id ?? 0 ),
						'publisher' => (string) $a->publisher,
						't'         => Collector::article_time( (int) $a->published_at, (int) $a->first_seen_at ),
					);
				}
				$out[] = array(
					'ressort'  => (string) ( $details['ressort'] ?? '' ),
					'members'  => $members,
					'articles' => array_values( $members ),
					'clusters' => array_map( 'intval', (array) ( $details['clusters'] ?? array() ) ),
				);
			}
		}
		return $out;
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
}
