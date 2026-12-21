<?php
/**
 * Storage of all connections (option factchecker_connections).
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes connections and adopts the old 1.6 settings once per driver.
 */
final class Repository {

	public const OPTION          = 'factchecker_connections';
	public const MIGRATED_OPTION = 'factchecker_connections_migrated';

	/**
	 * Daily call limit given to adopted paid connections. Filterable, 0 = none.
	 */
	public const ADOPTED_CALL_LIMIT = 200;

	/**
	 * Hooks the one-time takeover of old settings (after all drivers registered).
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'migrate_legacy' ), 99 );
	}

	/**
	 * Available drivers (id => class). Drivers add themselves with this filter.
	 *
	 * @return array<string,class-string<Driver>>
	 */
	public static function drivers(): array {
		/**
		 * Filters the connection drivers.
		 *
		 * @param array<string,string> $list Driver id => class implementing Driver.
		 */
		return (array) apply_filters( 'factchecker_connection_drivers', array() );
	}

	/**
	 * Call limit for adopted connections.
	 */
	public static function adopted_call_limit(): int {
		/**
		 * Filters the one-time daily call limit of adopted paid connections.
		 *
		 * @param int $limit Calls per day, 0 = no limit.
		 */
		return max( 0, (int) apply_filters( 'factchecker_adopted_call_limit', self::ADOPTED_CALL_LIMIT ) );
	}

	/**
	 * All connections ordered by position.
	 *
	 * @return Connection[]
	 */
	public static function all(): array {
		$list = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $row ) {
			if ( is_array( $row ) && ! empty( $row['id'] ) ) {
				$list[] = Connection::from_array( $row );
			}
		}
		usort( $list, static fn( Connection $a, Connection $b ): int => $a->order <=> $b->order );
		return $list;
	}

	/**
	 * One connection by id.
	 *
	 * @param string $id Connection id.
	 */
	public static function get( string $id ): ?Connection {
		foreach ( self::all() as $c ) {
			if ( $c->id === $id ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Saves a connection (new id when empty) and returns it.
	 *
	 * @param Connection $c Connection.
	 */
	public static function save( Connection $c ): Connection {
		$all = self::all();
		if ( '' === $c->id ) {
			$c = $c->with_id( self::next_id( $c->driver, $all ) );
		}
		$found = false;
		foreach ( $all as $i => $old ) {
			if ( $old->id === $c->id ) {
				$all[ $i ] = $c;
				$found     = true;
			}
		}
		if ( ! $found ) {
			if ( 0 === $c->order ) {
				$c = $c->with_order( 1 + (int) max( array_merge( array( 0 ), array_map( static fn( Connection $x ): int => $x->order, $all ) ) ) );
			}
			$all[] = $c;
		}
		self::write( $all );
		return $c;
	}

	/**
	 * Removes a connection (and its counters and status).
	 *
	 * @param string $id Connection id.
	 */
	public static function delete( string $id ): void {
		self::write( array_values( array_filter( self::all(), static fn( Connection $c ): bool => $c->id !== $id ) ) );
		Usage::forget( $id );
		\Factchecker\AI\TokenLog::forget( $id );
		StatusStore::forget( $id );
	}

	/**
	 * Enabled connections for a purpose, main provider first, rest as fallback.
	 *
	 * @param string $purpose check|group|translate|categorize|image|image-search|search|fetch.
	 * @return Connection[]
	 */
	public static function for_purpose( string $purpose ): array {
		return array_values( array_filter( self::all(), static fn( Connection $c ): bool => $c->enabled && in_array( $purpose, $c->purposes, true ) ) );
	}

	/**
	 * Adopts the old 1.6 settings, once per driver. The old options stay in place.
	 */
	public static function migrate_legacy(): void {
		$done    = (array) get_option( self::MIGRATED_OPTION, array() );
		$changed = false;
		foreach ( self::drivers() as $id => $class ) {
			if ( in_array( $id, $done, true ) ) {
				continue;
			}
			$c = $class::legacy();
			if ( $c && null === self::get( $c->id ) ) {
				self::save( $c );
			}
			$done[]  = $id;
			$changed = true;
		}
		if ( $changed ) {
			update_option( self::MIGRATED_OPTION, array_values( array_unique( $done ) ), false );
		}
	}

	/**
	 * Next free id like "anthropic-2".
	 *
	 * @param string       $driver Driver id.
	 * @param Connection[] $all    Existing connections.
	 */
	private static function next_id( string $driver, array $all ): string {
		$taken = array_map( static fn( Connection $c ): string => $c->id, $all );
		$n     = 1;
		while ( in_array( $driver . '-' . $n, $taken, true ) ) {
			++$n;
		}
		return $driver . '-' . $n;
	}

	/**
	 * Writes the list.
	 *
	 * @param Connection[] $all Connections.
	 */
	private static function write( array $all ): void {
		update_option( self::OPTION, array_map( static fn( Connection $c ): array => $c->to_array(), $all ), false );
	}
}
