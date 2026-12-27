<?php
/**
 * Use of the connections per calling plugin.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Option factchecker_api_usage: {date => {caller => {calls, usd, tokens}}}. The
 * same calls are also counted per connection (Usage), where the limits apply.
 */
final class CallerUsage {

	public const OPTION = 'factchecker_api_usage';

	/**
	 * Adds use to a caller's counters of today.
	 *
	 * @param string                                  $caller Caller slug.
	 * @param array{calls:int,usd:float,tokens:int} $spent  Use.
	 */
	public static function add( string $caller, array $spent ): void {
		$data  = (array) get_option( self::OPTION, array() );
		$today = gmdate( 'Y-m-d' );
		$row   = self::sum( (array) ( $data[ $today ][ $caller ] ?? array() ), $spent );

		$data[ $today ][ $caller ] = $row;
		$from                      = gmdate( 'Y-m-d', time() - ( Usage::RETAIN_DAYS - 1 ) * 86400 );
		foreach ( array_keys( $data ) as $date ) {
			if ( (string) $date < $from ) {
				unset( $data[ $date ] );
			}
		}
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Sums per caller over the last $days days.
	 *
	 * @param int $days Days, today included.
	 * @return array<string,array{calls:int,usd:float,tokens:int}>
	 */
	public static function totals( int $days ): array {
		$from = gmdate( 'Y-m-d', time() - ( max( 1, $days ) - 1 ) * 86400 );
		$out  = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $date => $callers ) {
			if ( (string) $date < $from ) {
				continue;
			}
			foreach ( (array) $callers as $caller => $row ) {
				$out[ (string) $caller ] = self::sum( $out[ (string) $caller ] ?? array(), (array) $row );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Sum of two rows.
	 *
	 * @param array<string,mixed> $a Row.
	 * @param array<string,mixed> $b Row.
	 * @return array{calls:int,usd:float,tokens:int}
	 */
	private static function sum( array $a, array $b ): array {
		return array(
			'calls'  => (int) ( $a['calls'] ?? 0 ) + (int) ( $b['calls'] ?? 0 ),
			'usd'    => (float) ( $a['usd'] ?? 0 ) + (float) ( $b['usd'] ?? 0 ),
			'tokens' => (int) ( $a['tokens'] ?? 0 ) + (int) ( $b['tokens'] ?? 0 ),
		);
	}
}
