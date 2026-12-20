<?php
/**
 * Stored results of the on-demand provider checks (keys and rights, linked connectors).
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

defined( 'ABSPATH' ) || exit;

/**
 * One result per connection and kind of check, kept with its time.
 */
final class Checks {

	public const OPTION = 'factchecker_provider_checks';

	/**
	 * Stored result, or null.
	 *
	 * @param string $connection_id Connection id.
	 * @param string $kind          Kind of check (rights, connectors).
	 * @return array<string,mixed>|null
	 */
	public static function get( string $connection_id, string $kind ): ?array {
		$all = get_option( self::OPTION, array() );
		$row = is_array( $all ) ? ( $all[ $connection_id ][ $kind ] ?? null ) : null;
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Stores a result.
	 *
	 * @param string              $connection_id Connection id.
	 * @param string              $kind          Kind of check.
	 * @param array<string,mixed> $result        Result.
	 */
	public static function put( string $connection_id, string $kind, array $result ): void {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $connection_id ][ $kind ] = $result;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Drops the results of a removed connection.
	 *
	 * @param string $connection_id Connection id.
	 */
	public static function forget( string $connection_id ): void {
		$all = get_option( self::OPTION, array() );
		if ( is_array( $all ) && isset( $all[ $connection_id ] ) ) {
			unset( $all[ $connection_id ] );
			update_option( self::OPTION, $all, false );
		}
	}
}
