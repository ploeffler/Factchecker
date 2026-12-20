<?php
/**
 * Extra evaluations: AI cost per check and provider (W1), breaking news and false alarms (W2).
 * The counting is pure (testable); the two small queries read the existing tables, nothing new is stored.
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\AI\TokenLog;
use Factchecker\Connections\Repository;
use Factchecker\Data\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables, no object cache layer.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from Schema::table().

/**
 * Cost and breaking-news figures.
 */
final class Extra {

	/**
	 * Ratings after which a breaking event counts as "not confirmed".
	 */
	public const NOT_CONFIRMED = array( 'contradictory', 'unverifiable', 'held' );

	/**
	 * Cost rows: one per connection and model, from the measured token use.
	 *
	 * @param array<string,array<string,array<string,mixed>>> $tokens Connection id => model => sums (see TokenLog::for_connection()).
	 * @param array<string,string>                            $labels  Connection id => label.
	 * @param array<string,int>                               $checks  Model => finished checks since the measurement began.
	 * @return array<int,array<string,mixed>> connection, model, calls, tokens, usd (null = no price), checks, per_check (null = too few checks or no price).
	 */
	public static function cost_rows( array $tokens, array $labels, array $checks ): array {
		$out = array();
		foreach ( $tokens as $id => $models ) {
			foreach ( $models as $model => $s ) {
				$n     = (int) ( $checks[ $model ] ?? 0 );
				$usd   = isset( $s['usd'] ) ? ( null === $s['usd'] ? null : (float) $s['usd'] ) : null;
				$out[] = array(
					'connection' => (string) ( $labels[ $id ] ?? $id ),
					'model'      => (string) $model,
					'calls'      => (int) $s['calls'],
					'tokens'     => (int) $s['input'] + (int) $s['output'],
					'usd'        => $usd,
					'checks'     => $n,
					'per_check'  => null !== $usd && $n >= 1 ? $usd / $n : null,
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => ( $b['usd'] ?? 0 ) <=> ( $a['usd'] ?? 0 ) );
		return $out;
	}

	/**
	 * Breaking-news figures.
	 *
	 * @param array<int,array<string,mixed>> $events Breaking events: reason, rating ('' = not checked yet).
	 * @return array{total:int,checked:int,not_confirmed:int,share:float|null,reasons:array<string,array{total:int,not_confirmed:int}>}
	 */
	public static function breaking( array $events ): array {
		$sum = array(
			'total'         => 0,
			'checked'       => 0,
			'not_confirmed' => 0,
			'share'         => null,
			'reasons'       => array(),
		);
		foreach ( $events as $e ) {
			$reason = (string) ( $e['reason'] ?? '' );
			$bad    = in_array( (string) ( $e['rating'] ?? '' ), self::NOT_CONFIRMED, true );
			++$sum['total'];
			$sum['checked']             += '' !== (string) ( $e['rating'] ?? '' ) ? 1 : 0;
			$sum['not_confirmed']       += $bad ? 1 : 0;
			$sum['reasons'][ $reason ] ??= array(
				'total'         => 0,
				'not_confirmed' => 0,
			);
			++$sum['reasons'][ $reason ]['total'];
			$sum['reasons'][ $reason ]['not_confirmed'] += $bad ? 1 : 0;
		}
		if ( $sum['checked'] >= Report::min() ) {
			$sum['share'] = $sum['not_confirmed'] / $sum['checked'];
		}
		return $sum;
	}

	/**
	 * Cost rows for the page.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function cost_report(): array {
		$tokens = array();
		$labels = array();
		$since  = 0;
		foreach ( Repository::all() as $c ) {
			$sums = TokenLog::for_connection( $c->id );
			if ( ! $sums ) {
				continue;
			}
			$tokens[ $c->id ] = $sums;
			$labels[ $c->id ] = $c->label;
			foreach ( $sums as $s ) {
				$since = 0 === $since ? $s['since'] : min( $since, $s['since'] );
			}
		}
		return self::cost_rows( $tokens, $labels, $tokens ? self::checks_by_model( $since ) : array() );
	}

	/**
	 * Finished checks per model since a time.
	 *
	 * @param int $since Unix time.
	 * @return array<string,int>
	 */
	public static function checks_by_model( int $since ): array {
		global $wpdb;
		$table = Schema::table( 'checks' );
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT model, COUNT(*) AS n FROM {$table} WHERE started_at >= %d AND status <> 'error' GROUP BY model", $since ) ) as $row ) {
			$out[ (string) $row->model ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Breaking events of a period with the rating of their check.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time.
	 * @return array<int,array<string,mixed>>
	 */
	public static function breaking_events( int $from, int $to ): array {
		global $wpdb;
		$table = Schema::table( 'events' );
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, headline, breaking_at, breaking_reason, rating, post_id FROM {$table} WHERE breaking_at >= %d AND breaking_at < %d ORDER BY breaking_at DESC", $from, $to ) ) as $row ) {
			$out[] = array(
				'id'       => (int) $row->id,
				'headline' => (string) $row->headline,
				'at'       => (int) $row->breaking_at,
				'reason'   => (string) $row->breaking_reason,
				'rating'   => (string) $row->rating,
				'post_id'  => (int) $row->post_id,
			);
		}
		return $out;
	}
}
