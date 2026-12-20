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

	private const COLUMNS = array( 'articles', 'full_text', 'teaser', 'meta', 'checked', 'templates', 'derived', 'events', 'firsts', 'supports', 'confirmed', 'contradicted', 'disputes' );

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
			foreach ( self::COLUMNS as $column ) {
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
}
