<?php
/**
 * Last known status per connection, filled by status checks and by real calls.
 *
 * @package Factchecker
 */

namespace Factchecker\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Option factchecker_connection_status (id => data). The last error is kept
 * until the next error replaces it, also after a later success.
 */
final class StatusStore {

	public const OPTION = 'factchecker_connection_status';

	/**
	 * Cache time of a status check in seconds.
	 */
	public const CACHE = 60;

	/**
	 * Stored status, or null.
	 *
	 * @param string $id Connection id.
	 */
	public static function get( string $id ): ?Status {
		$row = self::rows()[ $id ] ?? null;
		return is_array( $row ) ? Status::from_array( $row ) : null;
	}

	/**
	 * Stored status when younger than CACHE seconds.
	 *
	 * @param string $id Connection id.
	 */
	public static function fresh( string $id ): ?Status {
		$status = self::get( $id );
		return $status && time() - $status->checked_at < self::CACHE ? $status : null;
	}

	/**
	 * Stores the result of a status check (keeps the last error if the new status has none).
	 *
	 * @param string $id Connection id.
	 * @param Status $s  Status.
	 */
	public static function put( string $id, Status $s ): void {
		$rows = self::rows();
		$old  = isset( $rows[ $id ] ) ? Status::from_array( $rows[ $id ] ) : null;
		$row  = $s->to_array();
		if ( null === $s->error && $old && null !== $old->error ) {
			$row['error']    = $old->error;
			$row['error_at'] = $old->error_at;
		}
		$row['checked_at'] = $s->checked_at ? $s->checked_at : time();
		$row['meta']       = (array) ( $rows[ $id ]['meta'] ?? array() );
		$rows[ $id ]       = $row;
		self::write( $rows );
	}

	/**
	 * Notes a successful real call.
	 *
	 * @param string $id Connection id.
	 * @param int    $ms Response time.
	 */
	public static function record_success( string $id, int $ms ): void {
		$rows              = self::rows();
		$row               = (array) ( $rows[ $id ] ?? array() );
		$row['state']      = Status::OK;
		$row['latency_ms'] = $ms;
		$row['checked_at'] = time();
		$rows[ $id ]       = $row;
		self::write( $rows );
	}

	/**
	 * Notes a failed real call. The text must already be masked.
	 *
	 * @param string $id   Connection id.
	 * @param string $text Plain-text error.
	 */
	public static function record_error( string $id, string $text ): void {
		$rows              = self::rows();
		$row               = (array) ( $rows[ $id ] ?? array() );
		$row['state']      = Status::ERROR;
		$row['error']      = mb_substr( $text, 0, 500 );
		$row['error_at']   = time();
		$row['checked_at'] = time();
		$rows[ $id ]       = $row;
		self::write( $rows );
	}

	/**
	 * Keeps extra facts from real calls, e.g. Yep "balance.after".
	 *
	 * @param string              $id   Connection id.
	 * @param array<string,mixed> $meta Values merged into the stored meta.
	 */
	public static function record_meta( string $id, array $meta ): void {
		$rows        = self::rows();
		$row         = (array) ( $rows[ $id ] ?? array() );
		$row['meta'] = array_merge( (array) ( $row['meta'] ?? array() ), $meta, array( 'at' => time() ) );
		$rows[ $id ] = $row;
		self::write( $rows );
	}

	/**
	 * Stored meta values of a connection.
	 *
	 * @param string $id Connection id.
	 * @return array<string,mixed>
	 */
	public static function meta( string $id ): array {
		return (array) ( self::rows()[ $id ]['meta'] ?? array() );
	}

	/**
	 * Deletes the status of a connection.
	 *
	 * @param string $id Connection id.
	 */
	public static function forget( string $id ): void {
		$rows = self::rows();
		unset( $rows[ $id ] );
		self::write( $rows );
	}

	/**
	 * All rows.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function rows(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * Writes all rows.
	 *
	 * @param array<string,array<string,mixed>> $rows Rows.
	 */
	private static function write( array $rows ): void {
		update_option( self::OPTION, $rows, false );
	}
}
