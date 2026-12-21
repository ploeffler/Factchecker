<?php
/**
 * Extra evaluations W3 (topics without several confirmations), W4 (run times and errors) and W7 (quality of the AI check per provider).
 * The counting is pure (testable); the queries only read the existing tables, nothing new is stored.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Data\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table().

/**
 * Figures about weak confirmation, run times and the quality of the checks.
 */
final class Quality {

	/**
	 * Most rows read for one evaluation.
	 */
	public const LIMIT = 5000;

	/**
	 * W3: events with one source or only a teaser as basis, grouped by section.
	 *
	 * @param array<int,array<string,mixed>> $events Rows: id, headline, at, rating, ressort, teaser (bool), post_id.
	 * @return array{total:int,by_ressort:array<string,int>,list:array<int,array<string,mixed>>}
	 */
	public static function weak_events( array $events ): array {
		$by = array();
		foreach ( $events as $e ) {
			$r        = '' !== (string) ( $e['ressort'] ?? '' ) ? (string) $e['ressort'] : '';
			$by[ $r ] = ( $by[ $r ] ?? 0 ) + 1;
		}
		arsort( $by );
		usort( $events, static fn( array $a, array $b ): int => (int) $b['at'] <=> (int) $a['at'] );
		return array(
			'total'      => count( $events ),
			'by_ressort' => $by,
			'list'       => $events,
		);
	}

	/**
	 * Median of numbers, null for none.
	 *
	 * @param int[]|float[] $values Values.
	 * @return float|null
	 */
	public static function median( array $values ): ?float {
		if ( ! $values ) {
			return null;
		}
		sort( $values );
		$n   = count( $values );
		$mid = intdiv( $n, 2 );
		return 1 === $n % 2 ? (float) $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}

	/**
	 * Nearest-rank percentile, null for none.
	 *
	 * @param int[]|float[] $values  Values.
	 * @param int           $percent 1..100.
	 * @return float|null
	 */
	public static function percentile( array $values, int $percent ): ?float {
		if ( ! $values ) {
			return null;
		}
		sort( $values );
		$rank = (int) ceil( count( $values ) * max( 1, min( 100, $percent ) ) / 100 );
		return (float) $values[ max( 0, $rank - 1 ) ];
	}

	/**
	 * Short, stable group name of an error message (no keys, no ids, no long texts).
	 *
	 * @param string $error Error message of a check.
	 */
	public static function error_kind( string $error ): string {
		$e = strtolower( $error );
		if ( '' === trim( $e ) ) {
			return 'other';
		}
		if ( str_contains( $e, 'valid json' ) ) {
			return 'no_valid_json';
		}
		if ( str_contains( $e, 'timed out' ) || str_contains( $e, 'timeout' ) ) {
			return 'timeout';
		}
		if ( preg_match( '/\b(429|rate limit|overloaded|529)\b/', $e ) ) {
			return 'rate_limit';
		}
		if ( preg_match( '/\b(401|403|unauthori[sz]ed|forbidden|invalid api key)\b/', $e ) ) {
			return 'auth';
		}
		if ( preg_match( '/\b(5\d\d)\b/', $e ) ) {
			return 'server';
		}
		return 'other';
	}

	/**
	 * W4 and W7: figures per provider and model from the finished and failed checks.
	 *
	 * @param array<int,array<string,mixed>> $checks Rows: provider, model, status, rounds, duration_ms, error.
	 * @return array<int,array<string,mixed>> provider, model, checks, errors, held, corrected, no_json, share_*, median_s, p90_s, error_kinds. Shares are null below the minimum.
	 */
	public static function by_provider( array $checks ): array {
		$min = Report::min();
		$acc = array();
		foreach ( $checks as $c ) {
			$key           = (string) $c['provider'] . '|' . (string) $c['model'];
			$acc[ $key ] ??= array(
				'provider'    => (string) $c['provider'],
				'model'       => (string) $c['model'],
				'checks'      => 0,
				'errors'      => 0,
				'held'        => 0,
				'corrected'   => 0,
				'no_json'     => 0,
				'durations'   => array(),
				'error_kinds' => array(),
			);
			$a             = &$acc[ $key ];
			++$a['checks'];
			if ( 'error' === (string) $c['status'] ) {
				++$a['errors'];
				$kind                      = self::error_kind( (string) ( $c['error'] ?? '' ) );
				$a['error_kinds'][ $kind ] = ( $a['error_kinds'][ $kind ] ?? 0 ) + 1;
				if ( 'no_valid_json' === $kind ) {
					++$a['no_json'];
				}
			}
			$a['held']      += 'held' === (string) $c['status'] ? 1 : 0;
			$a['corrected'] += (int) ( $c['rounds'] ?? 1 ) > 1 ? 1 : 0;
			if ( (int) ( $c['duration_ms'] ?? 0 ) > 0 ) {
				$a['durations'][] = (int) $c['duration_ms'] / 1000;
			}
			unset( $a );
		}
		$out = array();
		foreach ( $acc as $a ) {
			$n     = $a['checks'];
			$ok    = $n >= $min;
			$out[] = array(
				'provider'        => $a['provider'],
				'model'           => $a['model'],
				'checks'          => $n,
				'errors'          => $a['errors'],
				'held'            => $a['held'],
				'corrected'       => $a['corrected'],
				'no_json'         => $a['no_json'],
				'share_errors'    => $ok ? $a['errors'] / $n : null,
				'share_held'      => $ok ? $a['held'] / $n : null,
				'share_corrected' => $ok ? $a['corrected'] / $n : null,
				'share_no_json'   => $ok ? $a['no_json'] / $n : null,
				'median_s'        => self::median( $a['durations'] ),
				'p90_s'           => self::percentile( $a['durations'], 90 ),
				'error_kinds'     => $a['error_kinds'],
			);
		}
		usort( $out, static fn( array $x, array $y ): int => $y['checks'] <=> $x['checks'] );
		return $out;
	}

	/**
	 * Checks of a period.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time.
	 * @return array<int,array<string,mixed>>
	 */
	public static function checks( int $from, int $to ): array {
		global $wpdb;
		$table = Schema::table( 'checks' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT provider, model, status, rounds, duration_ms, error FROM {$table} WHERE started_at >= %d AND started_at < %d ORDER BY id DESC LIMIT %d", $from, $to, self::LIMIT ), ARRAY_A );
	}

	/**
	 * Events of a period whose check ended with a single source or rested only on teasers.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time.
	 * @return array<int,array<string,mixed>>
	 */
	public static function weak_event_rows( int $from, int $to ): array {
		global $wpdb;
		$events = Schema::table( 'events' );
		$checks = Schema::table( 'checks' );
		$claims = Schema::table( 'claims' );
		$rows   = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id, e.headline, e.checked_at, e.rating, e.post_id, c.details,
				EXISTS( SELECT 1 FROM {$claims} cl WHERE cl.check_id = e.check_id AND FIND_IN_SET( 'teaser_basis', cl.flags ) ) AS teaser
			FROM {$events} e LEFT JOIN {$checks} c ON c.id = e.check_id
			WHERE e.checked_at >= %d AND e.checked_at < %d AND e.status = 'checked'
			AND ( e.rating = 'single' OR EXISTS( SELECT 1 FROM {$claims} cl2 WHERE cl2.check_id = e.check_id AND FIND_IN_SET( 'teaser_basis', cl2.flags ) ) )
			ORDER BY e.checked_at DESC LIMIT %d",
				$from,
				$to,
				self::LIMIT
			)
		);
		$out    = array();
		foreach ( $rows as $row ) {
			$details = (array) json_decode( (string) $row->details, true );
			$out[]   = array(
				'id'       => (int) $row->id,
				'headline' => (string) $row->headline,
				'at'       => (int) $row->checked_at,
				'rating'   => (string) $row->rating,
				'ressort'  => (string) ( $details['ressort'] ?? '' ),
				'teaser'   => (bool) $row->teaser,
				'post_id'  => (int) $row->post_id,
			);
		}
		return $out;
	}
}
