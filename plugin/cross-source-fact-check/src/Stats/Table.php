<?php
/**
 * Storage of the daily counters (tables fc_stats and fc_stat_pairs).
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Data\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table(), id lists are intval()ed.

/**
 * Reads and writes the counters; the only place with SQL for them besides the Collector.
 */
final class Table {

	/**
	 * Counter columns, shared by the daily counters and the stored evaluation.
	 */
	public const COUNTERS = array( 'articles', 'full_text', 'teaser', 'meta', 'checked', 'templates', 'derived', 'events', 'firsts', 'supports', 'confirmed', 'contradicted', 'disputes' );

	/**
	 * Most lags kept per source and period; the median uses this sample.
	 */
	public const MAX_LAGS = 2000;

	/**
	 * Replaces all counters of one day.
	 *
	 * @param string                            $day   Date Y-m-d (UTC).
	 * @param array<string,array<string,mixed>> $rows  Rows from Compute.
	 * @param array<string,int>                 $pairs "derived|template" => number.
	 */
	public static function replace_day( string $day, array $rows, array $pairs ): void {
		global $wpdb;
		$stats = Schema::table( 'stats' );
		$pair  = Schema::table( 'stat_pairs' );
		$wpdb->delete( $stats, array( 'day' => $day ) );
		$wpdb->delete( $pair, array( 'day' => $day ) );
		foreach ( $rows as $row ) {
			$data = array(
				'day'       => $day,
				'source_id' => (int) $row['source_id'],
				'ressort'   => mb_substr( (string) $row['ressort'], 0, 60 ),
				'publisher' => mb_substr( (string) $row['publisher'], 0, 190 ),
				'lags'      => implode( ',', array_slice( array_map( 'intval', (array) $row['lags'] ), 0, 200 ) ),
			);
			foreach ( self::COUNTERS as $column ) {
				$data[ $column ] = (int) $row[ $column ];
			}
			$wpdb->insert( $stats, $data );
		}
		foreach ( $pairs as $key => $n ) {
			list( $from, $to ) = array_map( 'intval', explode( '|', (string) $key ) );
			$wpdb->insert(
				$pair,
				array(
					'day'       => $day,
					'source_id' => $from,
					'from_id'   => $to,
					'n'         => (int) $n,
				)
			);
		}
	}

	/**
	 * Counters of a period.
	 *
	 * @param string $from Date Y-m-d, included.
	 * @param string $to   Date Y-m-d, included.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( string $from, string $to ): array {
		global $wpdb;
		$table = Schema::table( 'stats' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE day >= %s AND day <= %s", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as &$row ) {
			$row['lags'] = '' === (string) $row['lags'] ? array() : array_map( 'intval', explode( ',', (string) $row['lags'] ) );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Pairs of a period: which source takes over from which.
	 *
	 * @param string $from Date Y-m-d, included.
	 * @param string $to   Date Y-m-d, included.
	 * @return array<int,array{source_id:int,from_id:int,n:int}>
	 */
	public static function pairs( string $from, string $to ): array {
		global $wpdb;
		$table = Schema::table( 'stat_pairs' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id, from_id, SUM(n) AS n FROM {$table} WHERE day >= %s AND day <= %s GROUP BY source_id, from_id", $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map(
			static fn( array $r ): array => array(
				'source_id' => (int) $r['source_id'],
				'from_id'   => (int) $r['from_id'],
				'n'         => (int) $r['n'],
			),
			$rows
		);
	}

	/**
	 * Daily counters of one source for the detail view, oldest first.
	 *
	 * @param int    $source Source id.
	 * @param string $from   Date Y-m-d, included.
	 * @param string $to     Date Y-m-d, included.
	 * @return array<int,array<string,mixed>>
	 */
	public static function source_rows( int $source, string $from, string $to ): array {
		global $wpdb;
		$table = Schema::table( 'stats' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE source_id = %d AND day >= %s AND day <= %s ORDER BY day", $source, $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as &$row ) {
			$row['lags'] = '' === (string) $row['lags'] ? array() : array_map( 'intval', explode( ',', (string) $row['lags'] ) );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Word-equality pairs of one source in both directions.
	 *
	 * @param int    $source Source id.
	 * @param string $from   Date Y-m-d, included.
	 * @param string $to     Date Y-m-d, included.
	 * @return array<int,array{source_id:int,from_id:int,n:int}> source_id = who took over, from_id = template.
	 */
	public static function source_pairs( int $source, string $from, string $to ): array {
		global $wpdb;
		$table = Schema::table( 'stat_pairs' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id, from_id, SUM(n) AS n FROM {$table} WHERE day >= %s AND day <= %s AND ( source_id = %d OR from_id = %d ) GROUP BY source_id, from_id", $from, $to, $source, $source ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map(
			static fn( array $r ): array => array(
				'source_id' => (int) $r['source_id'],
				'from_id'   => (int) $r['from_id'],
				'n'         => (int) $r['n'],
			),
			$rows
		);
	}

	/**
	 * Stored cluster members of the events a source took part in, with the event headline. The first-source
	 * calculation needs every member of an event, not only the articles of the chosen source.
	 *
	 * @param int    $source Source id.
	 * @param string $from   Date Y-m-d, included.
	 * @param string $to     Date Y-m-d, included.
	 * @return array<int,array<string,mixed>> event_id, ressort, article_id, source_id, cluster_no, published_at, first_seen_at, headline, post_id.
	 */
	public static function source_event_members( int $source, string $from, string $to ): array {
		global $wpdb;
		$clusters = Schema::table( 'stat_clusters' );
		$events   = Schema::table( 'events' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.event_id, c.ressort, c.article_id, c.source_id, c.cluster_no, c.published_at, c.first_seen_at, e.headline, e.post_id FROM {$clusters} c JOIN {$events} e ON e.id = c.event_id WHERE c.event_id IN ( SELECT DISTINCT s.event_id FROM {$clusters} s WHERE s.day >= %s AND s.day <= %s AND s.source_id = %d ) ORDER BY c.event_id, c.first_seen_at, c.article_id", $from, $to, $source ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Replaces the stored evaluation of one period.
	 *
	 * @param int                               $days      Period in days.
	 * @param array<string,array<string,mixed>> $rows      Summed rows (see Evaluation::sum()).
	 * @param int                               $generated Time of the calculation.
	 * @return int Rows written.
	 */
	public static function replace_report( int $days, array $rows, int $generated ): int {
		global $wpdb;
		$table   = Schema::table( 'stat_report' );
		$written = 0;
		$wpdb->delete( $table, array( 'period' => $days ) );
		foreach ( $rows as $row ) {
			$data = array(
				'period'       => $days,
				'ressort'      => mb_substr( (string) $row['ressort'], 0, 60 ),
				'source_id'    => (int) $row['source_id'],
				'publisher'    => mb_substr( (string) $row['publisher'], 0, 190 ),
				'lags'         => implode( ',', array_slice( array_map( 'intval', (array) $row['lags'] ), 0, self::MAX_LAGS ) ),
				'generated_at' => $generated,
			);
			foreach ( self::COUNTERS as $column ) {
				$data[ $column ] = (int) $row[ $column ];
			}
			$wpdb->replace( $table, $data );
			++$written;
		}
		return $written;
	}

	/**
	 * Stored evaluation of one period, in the shape of rows().
	 *
	 * @param int $days Period in days.
	 * @return array<int,array<string,mixed>>
	 */
	public static function report( int $days ): array {
		global $wpdb;
		$table = Schema::table( 'stat_report' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE period = %d ORDER BY source_id, ressort", $days ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as &$row ) {
			foreach ( self::COUNTERS as $column ) {
				$row[ $column ] = (int) $row[ $column ];
			}
			$row['period']       = (int) $row['period'];
			$row['source_id']    = (int) $row['source_id'];
			$row['generated_at'] = (int) $row['generated_at'];
			$row['lags']         = '' === (string) $row['lags'] ? array() : array_map( 'intval', explode( ',', (string) $row['lags'] ) );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Time of the last stored evaluation of a period, 0 = never calculated.
	 *
	 * @param int $days Period in days.
	 */
	public static function report_generated( int $days ): int {
		global $wpdb;
		$table = Schema::table( 'stat_report' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(generated_at) FROM {$table} WHERE period = %d", $days ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
