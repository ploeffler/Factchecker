<?php
/**
 * Daily counters and limits of the connectors: one set per connector and a total over all of them.
 *
 * Checks and fetching share it: reserve() before work, commit() after it.
 *
 * @package Factchecker
 */

namespace Factchecker\Connectors;

use Factchecker\Connections\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Counters live in the option factchecker_connector_usage (one day, then reset); the total limit in
 * factchecker_connector_total_limit. A total limit of 0 means "no extra cap" (each connector still needs its own limits).
 */
final class Budget {

	public const USAGE_OPTION = 'factchecker_connector_usage';
	public const TOTAL_OPTION = 'factchecker_connector_total_limit';

	/**
	 * Total limit over all connectors per day.
	 *
	 * @return array{checks:int,cost:string} Checks (0 = no cap) and cost in the site currency (empty/0 = no cap).
	 */
	public static function total_limit(): array {
		$o = (array) get_option( self::TOTAL_OPTION, array() );
		return array(
			'checks' => max( 0, (int) ( $o['checks'] ?? 0 ) ),
			'cost'   => (string) ( $o['cost'] ?? '' ),
		);
	}

	/**
	 * Saves the total limit.
	 *
	 * @param int    $checks Checks per day, 0 = no cap.
	 * @param string $cost   Cost per day in the site currency, empty or 0 = no cap.
	 */
	public static function set_total_limit( int $checks, string $cost ): void {
		update_option(
			self::TOTAL_OPTION,
			array(
				'checks' => max( 0, $checks ),
				'cost'   => $cost,
			),
			false
		);
	}

	/**
	 * Total cost limit in US dollars, 0 = no cap.
	 */
	public static function total_cost_limit_usd(): float {
		$amount = (float) str_replace( ',', '.', self::total_limit()['cost'] );
		return $amount > 0 ? Currency::to_usd( $amount, Currency::code(), Currency::rate() ) : 0.0;
	}

	/**
	 * Checks with this connector today.
	 *
	 * @param Connector $c Connector.
	 */
	public static function used_today( Connector $c ): int {
		return (int) ( self::today()['checks'][ $c->id ] ?? 0 );
	}

	/**
	 * Cost of this connector today in US dollars.
	 *
	 * @param Connector $c Connector.
	 */
	public static function cost_today( Connector $c ): float {
		return (float) ( self::today()['usd'][ $c->id ] ?? 0 );
	}

	/**
	 * Checks with any connector today.
	 */
	public static function total_used_today(): int {
		return (int) ( self::today()['total_checks'] ?? 0 );
	}

	/**
	 * Cost of all connectors today in US dollars.
	 */
	public static function total_cost_today(): float {
		return (float) ( self::today()['total_usd'] ?? 0 );
	}

	/**
	 * Whether the connector has room today: its own limits and the total limit.
	 *
	 * @param Connector $c Connector.
	 */
	public static function allows( Connector $c ): bool {
		$config = $c->config();
		if ( null === $config || self::used_today( $c ) >= $config['per_day'] || self::cost_today( $c ) >= $config['cost_limit_usd'] ) {
			return false;
		}
		return self::total_allows();
	}

	/**
	 * Whether the total limit still has room (always true without a total limit).
	 */
	public static function total_allows(): bool {
		$total = self::total_limit();
		if ( $total['checks'] > 0 && self::total_used_today() >= $total['checks'] ) {
			return false;
		}
		$usd = self::total_cost_limit_usd();
		return ! ( $usd > 0 && self::total_cost_today() >= $usd );
	}

	/**
	 * Takes one check and an estimated cost before work starts. False (nothing counted) when a limit is reached
	 * or the estimate would pass the cost limit of the connector or the total.
	 *
	 * @param Connector $c        Connector.
	 * @param float     $estimate Estimated cost in US dollars.
	 */
	public static function reserve( Connector $c, float $estimate = 0.0 ): bool {
		$estimate = max( 0.0, $estimate );
		$config   = $c->config();
		if ( null === $config || ! self::allows( $c ) ) {
			return false;
		}
		if ( $estimate > 0 && self::cost_today( $c ) + $estimate > $config['cost_limit_usd'] ) {
			return false;
		}
		$usd = self::total_cost_limit_usd();
		if ( $estimate > 0 && $usd > 0 && self::total_cost_today() + $estimate > $usd ) {
			return false;
		}
		$data                     = self::today();
		$data['checks'][ $c->id ] = (int) ( $data['checks'][ $c->id ] ?? 0 ) + 1;
		$data['total_checks']     = (int) ( $data['total_checks'] ?? 0 ) + 1;
		$data['usd'][ $c->id ]    = (float) ( $data['usd'][ $c->id ] ?? 0 ) + $estimate;
		$data['total_usd']        = (float) ( $data['total_usd'] ?? 0 ) + $estimate;
		update_option( self::USAGE_OPTION, $data, false );
		return true;
	}

	/**
	 * Replaces the estimate taken by reserve() with the real cost.
	 *
	 * @param Connector $c        Connector.
	 * @param float     $reserved Estimate given to reserve().
	 * @param float     $actual   Real cost in US dollars.
	 */
	public static function commit( Connector $c, float $reserved, float $actual ): void {
		self::add_cost( $c, max( 0.0, $actual ) - max( 0.0, $reserved ) );
	}

	/**
	 * Adds (or, when negative, takes back) cost without counting a check.
	 *
	 * @param Connector $c   Connector.
	 * @param float     $usd Difference in US dollars.
	 */
	public static function add_cost( Connector $c, float $usd ): void {
		$data                  = self::today();
		$data['usd'][ $c->id ] = max( 0.0, (float) ( $data['usd'][ $c->id ] ?? 0 ) + $usd );
		$data['total_usd']     = max( 0.0, (float) ( $data['total_usd'] ?? 0 ) + $usd );
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Counts one check without reserving cost (a provider made one request that used the connector).
	 *
	 * @param Connector $c Connector.
	 */
	public static function count( Connector $c ): void {
		$data                     = self::today();
		$data['checks'][ $c->id ] = (int) ( $data['checks'][ $c->id ] ?? 0 ) + 1;
		$data['total_checks']     = (int) ( $data['total_checks'] ?? 0 ) + 1;
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Drops the counters of a removed connector.
	 *
	 * @param string $id Connector id.
	 */
	public static function forget( string $id ): void {
		$data = self::today();
		unset( $data['checks'][ $id ], $data['usd'][ $id ] );
		update_option( self::USAGE_OPTION, $data, false );
	}

	/**
	 * Today's counters (a new day starts empty).
	 *
	 * @return array<string,mixed>
	 */
	private static function today(): array {
		$data = (array) get_option( self::USAGE_OPTION, array() );
		return ( $data['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? $data : array( 'day' => gmdate( 'Y-m-d' ) );
	}
}
