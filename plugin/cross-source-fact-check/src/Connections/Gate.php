<?php
/**
 * The one way to make a paid or external call.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Checks limits, counts usage, measures time and records success or error.
 *
 * Codes: inactive, no_key, limit_missing, calls_reached, amount_reached,
 * price_unknown (only an amount limit is set and the price is not known).
 */
final class Gate {

	/**
	 * Why a connection may not run now, or null when it may.
	 *
	 * @param Connection $c            Connection.
	 * @param float|null $estimate_usd Expected cost of this call; null = price unknown.
	 */
	public static function check( Connection $c, ?float $estimate_usd = 0.0 ): ?string {
		if ( ! $c->enabled ) {
			return 'inactive';
		}
		$class = Repository::drivers()[ $c->driver ] ?? null;
		$paid  = ( $class ? $class::paid() : true ) && '1' !== $c->get( 'free' ); // A connection can declare itself free (own server).
		if ( $paid && self::lacks_key( $c, $class ) ) {
			return 'no_key';
		}
		if ( $paid && ! $c->has_limit() ) {
			return 'limit_missing';
		}
		$today = Usage::today( $c );
		if ( null !== $c->limit_calls && $c->limit_calls > 0 && $today['calls'] >= $c->limit_calls ) {
			return 'calls_reached';
		}
		$usd = $c->limit_usd();
		if ( null !== $usd ) {
			if ( null === $estimate_usd ) {
				if ( ! ( null !== $c->limit_calls && $c->limit_calls > 0 ) ) {
					return 'price_unknown';
				}
			} elseif ( $today['usd'] + $estimate_usd > $usd + 1e-9 || $today['usd'] >= $usd ) {
				return 'amount_reached';
			}
		}
		$unit = $c->limit_unit();
		if ( in_array( $unit, array( Quota::CREDITS, Quota::TOKENS ), true ) ) {
			$limit = $c->limit_value();
			if ( null !== $limit && $limit > 0 && (float) ( $today[ $unit ] ?? 0 ) >= $limit ) {
				return $unit . '_reached';
			}
		}
		return null;
	}

	/**
	 * Plain-text reason for a code.
	 *
	 * @param string     $code Gate code.
	 * @param Connection $c    Connection.
	 */
	public static function reason_text( string $code, Connection $c ): string {
		switch ( $code ) {
			case 'inactive':
				return __( 'Connection is switched off.', 'cross-source-fact-check' );
			case 'no_key':
				return __( 'Key is missing.', 'cross-source-fact-check' );
			case 'limit_missing':
				return __( 'Limit missing: this paid service only runs once a limit is set.', 'cross-source-fact-check' );
			case 'calls_reached':
				return __( 'Limit reached, available again from 0:00 (UTC).', 'cross-source-fact-check' );
			case 'amount_reached':
				return __( 'Amount limit reached, available again from 0:00 (UTC).', 'cross-source-fact-check' );
			case 'credits_reached':
				return __( 'Credit limit reached, available again from 0:00 (UTC).', 'cross-source-fact-check' );
			case 'tokens_reached':
				return __( 'Token limit reached, available again from 0:00 (UTC).', 'cross-source-fact-check' );
			case 'price_unknown':
				return __( 'Price unknown, please limit the number of calls instead.', 'cross-source-fact-check' );
		}
		return $c->label;
	}

	/**
	 * Runs $callback(Connection) when the gate is open and records the result.
	 *
	 * @param Connection         $c             Connection.
	 * @param callable           $callback          Call to make; receives the connection.
	 * @param float|null         $estimate_usd  Expected cost; null = price unknown.
	 * @param callable|null      $actual_usd    Gets the result and returns the real cost in USD.
	 * @param callable|null      $actual_tokens Gets the result and returns the tokens used.
	 * @return mixed Result of $callback.
	 * @throws LimitException When the gate is closed.
	 * @throws \Throwable     What $callback throws, after recording it.
	 */
	public static function call( Connection $c, callable $callback, ?float $estimate_usd = 0.0, ?callable $actual_usd = null, ?callable $actual_tokens = null ) {
		$code = self::check( $c, $estimate_usd );
		if ( null !== $code ) {
			throw new LimitException( $code, self::reason_text( $code, $c ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped on output.
		}
		$start = microtime( true );
		try {
			$result = $callback( $c );
		} catch ( \Throwable $e ) {
			Usage::record( $c, 0.0 );
			StatusStore::record_error( $c->id, Secrets::mask( $e->getMessage(), $c ) );
			throw $e;
		}
		$cost   = null !== $actual_usd ? (float) $actual_usd( $result ) : (float) $estimate_usd;
		$tokens = null !== $actual_tokens ? max( 0, (int) $actual_tokens( $result ) ) : 0;
		// Tavily and similar services bill one credit per call; a credits limit counts that way.
		$credits = Quota::CREDITS === $c->limit_unit() ? 1.0 : 0.0;
		Usage::record( $c, $cost, $tokens, $credits );
		StatusStore::record_success( $c->id, (int) round( ( microtime( true ) - $start ) * 1000 ) );
		return $result;
	}

	/**
	 * True when the driver has password fields and all of them are empty.
	 *
	 * @param Connection        $c     Connection.
	 * @param string|null       $driver_class Driver class.
	 */
	private static function lacks_key( Connection $c, ?string $driver_class ): bool {
		if ( ! $driver_class ) {
			return false;
		}
		$has    = false;
		$fields = $driver_class::fields();
		foreach ( $fields as $key => $field ) {
			// With an "api_key" field only that one counts (other password fields are extras such as tool tokens).
			if ( 'password' === ( $field[1] ?? '' ) && ( 'api_key' === $key || ! isset( $fields['api_key'] ) ) ) {
				$has = true;
				if ( '' !== $c->get( $key, (string) ( $field[2] ?? '' ) ) ) {
					return false;
				}
			}
		}
		return $has;
	}
}
