<?php
/**
 * Daily counters per connection (own counter, resets at 0:00 UTC).
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Option factchecker_connection_usage: {day, id => {calls, usd}}.
 */
final class Usage {

	public const OPTION = 'factchecker_connection_usage';

	/**
	 * Today's counters of a connection.
	 *
	 * @param Connection $c Connection.
	 * @return array{calls:int,usd:float}
	 */
	public static function today( Connection $c ): array {
		$data = (array) get_option( self::OPTION, array() );
		if ( ( $data['day'] ?? '' ) !== gmdate( 'Y-m-d' ) ) {
			return array(
				'calls' => 0,
				'usd'   => 0.0,
			);
		}
		$row = (array) ( $data[ $c->id ] ?? array() );
		return array(
			'calls' => (int) ( $row['calls'] ?? 0 ),
			'usd'   => (float) ( $row['usd'] ?? 0 ),
		);
	}

	/**
	 * Counts one call and its cost.
	 *
	 * @param Connection $c   Connection.
	 * @param float      $usd Cost in USD.
	 */
	public static function record( Connection $c, float $usd = 0.0 ): void {
		$today = gmdate( 'Y-m-d' );
		$data  = (array) get_option( self::OPTION, array() );
		if ( ( $data['day'] ?? '' ) !== $today ) {
			$data = array( 'day' => $today );
		}
		$row            = (array) ( $data[ $c->id ] ?? array() );
		$data[ $c->id ] = array(
			'calls' => (int) ( $row['calls'] ?? 0 ) + 1,
			'usd'   => (float) ( $row['usd'] ?? 0 ) + max( 0.0, $usd ),
		);
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Deletes the counters of a connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function forget( string $id ): void {
		$data = (array) get_option( self::OPTION, array() );
		unset( $data[ $id ] );
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Own counter as quota against the connection's limits (for the overview).
	 *
	 * @param Connection $c Connection.
	 */
	public static function quota( Connection $c ): Quota {
		$today = self::today( $c );
		$usd   = $c->limit_usd();
		if ( null !== $usd ) {
			return new Quota( Quota::PERCENT, $today['usd'], $usd, 'usd', 'own' );
		}
		if ( null !== $c->limit_calls && $c->limit_calls > 0 ) {
			return new Quota( Quota::PERCENT, (float) $today['calls'], (float) $c->limit_calls, 'calls', 'own' );
		}
		return new Quota( Quota::UNKNOWN, (float) $today['calls'], null, 'calls', 'own' );
	}
}
