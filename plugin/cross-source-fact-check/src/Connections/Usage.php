<?php
/**
 * Daily counters per connection (own counter, resets at 0:00 UTC) and a short history.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Option factchecker_connection_usage: {day, id => {calls, usd, tokens, credits},
 * days => {date => {id => {calls, usd, tokens, credits}}}}. The history keeps the
 * last RETAIN_DAYS days so the cost tab can sum 1, 7 and 30 days.
 */
final class Usage {

	public const OPTION = 'factchecker_connection_usage';

	/**
	 * Days kept in the history.
	 */
	public const RETAIN_DAYS = 31;

	/**
	 * While set, every recorded call is also added here (see measure()).
	 *
	 * @var array{calls:int,usd:float,tokens:int}|null
	 */
	private static ?array $meter = null;

	/**
	 * Runs $callback and adds up what was recorded meanwhile, also when it throws.
	 *
	 * @param callable                                   $callback Work that may use connections.
	 * @param array{calls:int,usd:float,tokens:int}|null $spent    Receives the sum.
	 * @return mixed Result of $callback.
	 */
	public static function measure( callable $callback, ?array &$spent ) {
		$outer       = self::$meter;
		self::$meter = array(
			'calls'  => 0,
			'usd'    => 0.0,
			'tokens' => 0,
		);
		try {
			return $callback();
		} finally {
			$spent       = self::$meter;
			self::$meter = $outer;
		}
	}

	/**
	 * Today's counters of a connection.
	 *
	 * @param Connection $c Connection.
	 * @return array{calls:int,usd:float,tokens:int,credits:float}
	 */
	public static function today( Connection $c ): array {
		$data = (array) get_option( self::OPTION, array() );
		if ( ( $data['day'] ?? '' ) !== gmdate( 'Y-m-d' ) ) {
			return self::empty_row();
		}
		return self::row( (array) ( $data[ $c->id ] ?? array() ) );
	}

	/**
	 * Counts one call and its use.
	 *
	 * @param Connection $c       Connection.
	 * @param float      $usd     Cost in USD.
	 * @param int        $tokens  Tokens used by the call.
	 * @param float      $credits Credits used by the call.
	 */
	public static function record( Connection $c, float $usd = 0.0, int $tokens = 0, float $credits = 0.0 ): void {
		$today   = gmdate( 'Y-m-d' );
		$data    = (array) get_option( self::OPTION, array() );
		$history = (array) ( $data['days'] ?? array() );
		if ( ( $data['day'] ?? '' ) !== $today ) {
			$data = array( 'day' => $today );
		}
		$row                         = self::row( (array) ( $data[ $c->id ] ?? array() ) );
		$row['calls']               += 1;
		$row['usd']                 += max( 0.0, $usd );
		$row['tokens']              += max( 0, $tokens );
		$row['credits']             += max( 0.0, $credits );
		$data[ $c->id ]              = $row;
		$history[ $today ][ $c->id ] = $row;
		$data['days']                = self::prune( $history );
		update_option( self::OPTION, $data, false );
		if ( null !== self::$meter ) {
			self::$meter['calls']  += 1;
			self::$meter['usd']    += max( 0.0, $usd );
			self::$meter['tokens'] += max( 0, $tokens );
		}
	}

	/**
	 * Sums per connection over the last $days days (today included).
	 *
	 * @param int $days 1, 7 or 30.
	 * @return array<string,array{calls:int,usd:float,tokens:int,credits:float}>
	 */
	public static function totals( int $days ): array {
		$data    = (array) get_option( self::OPTION, array() );
		$history = (array) ( $data['days'] ?? array() );
		$from    = gmdate( 'Y-m-d', time() - ( max( 1, $days ) - 1 ) * 86400 );
		$out     = array();
		foreach ( $history as $date => $rows ) {
			if ( (string) $date < $from || (string) $date > gmdate( 'Y-m-d' ) ) {
				continue;
			}
			foreach ( (array) $rows as $id => $row ) {
				$out[ (string) $id ] = self::add( $out[ (string) $id ] ?? self::empty_row(), self::row( (array) $row ) );
			}
		}
		if ( ! $out && ( $data['day'] ?? '' ) === gmdate( 'Y-m-d' ) ) {
			foreach ( $data as $id => $row ) {
				if ( 'day' === $id || 'days' === $id || ! is_array( $row ) ) {
					continue;
				}
				$out[ (string) $id ] = self::row( $row );
			}
		}
		return $out;
	}

	/**
	 * Deletes the counters and history of a connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function forget( string $id ): void {
		$data = (array) get_option( self::OPTION, array() );
		unset( $data[ $id ] );
		foreach ( (array) ( $data['days'] ?? array() ) as $date => $rows ) {
			unset( $data['days'][ $date ][ $id ] );
		}
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Own counter as quota against the connection's limit, in the unit of the limit.
	 *
	 * @param Connection $c Connection.
	 */
	public static function quota( Connection $c ): Quota {
		$today = self::today( $c );
		$unit  = $c->limit_unit();
		$limit = $c->limit_value();
		$used  = (float) ( $today[ $unit ] ?? 0 );
		if ( null !== $limit && $limit > 0 ) {
			return new Quota( Quota::PERCENT, $used, $limit, $unit, 'own' );
		}
		return new Quota( Quota::UNKNOWN, $used, null, $unit, 'own' );
	}

	/**
	 * Normalised counter row.
	 *
	 * @param array<string,mixed> $row Stored row.
	 * @return array{calls:int,usd:float,tokens:int,credits:float}
	 */
	private static function row( array $row ): array {
		return array(
			'calls'   => (int) ( $row['calls'] ?? 0 ),
			'usd'     => (float) ( $row['usd'] ?? 0 ),
			'tokens'  => (int) ( $row['tokens'] ?? 0 ),
			'credits' => (float) ( $row['credits'] ?? 0 ),
		);
	}

	/**
	 * Empty counter row.
	 *
	 * @return array{calls:int,usd:float,tokens:int,credits:float}
	 */
	private static function empty_row(): array {
		return array(
			'calls'   => 0,
			'usd'     => 0.0,
			'tokens'  => 0,
			'credits' => 0.0,
		);
	}

	/**
	 * Sum of two counter rows.
	 *
	 * @param array{calls:int,usd:float,tokens:int,credits:float} $a Row.
	 * @param array{calls:int,usd:float,tokens:int,credits:float} $b Row.
	 * @return array{calls:int,usd:float,tokens:int,credits:float}
	 */
	private static function add( array $a, array $b ): array {
		return array(
			'calls'   => $a['calls'] + $b['calls'],
			'usd'     => $a['usd'] + $b['usd'],
			'tokens'  => $a['tokens'] + $b['tokens'],
			'credits' => $a['credits'] + $b['credits'],
		);
	}

	/**
	 * Drops history older than RETAIN_DAYS.
	 *
	 * @param array<string,mixed> $history Date => rows.
	 * @return array<string,mixed>
	 */
	private static function prune( array $history ): array {
		$from = gmdate( 'Y-m-d', time() - ( self::RETAIN_DAYS - 1 ) * 86400 );
		foreach ( array_keys( $history ) as $date ) {
			if ( (string) $date < $from ) {
				unset( $history[ $date ] );
			}
		}
		return $history;
	}
}
