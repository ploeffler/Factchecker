<?php
/**
 * Where a run is: one mark per sub-step with seconds and memory, saved at once.
 * A server can end a run without any message; the marks are then all that is left.
 *
 * @package Factchecker
 */

namespace Factchecker\Run;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the marks of the running step and of the last step that did not finish.
 */
final class Trace {

	public const OPTION = 'factchecker_run_trace';
	public const FAILED = 'factchecker_run_trace_failed';

	/**
	 * Start of the step; 0 when nothing is traced.
	 *
	 * @var float
	 */
	private static float $start = 0.0;

	/**
	 * The trace of this process.
	 *
	 * @var array<string,mixed>
	 */
	private static array $trace = array();

	/**
	 * Starts the trace of a step and notes the limits it runs under.
	 *
	 * @param string $stage Stage name.
	 */
	public static function start( string $stage ): void {
		self::$start = microtime( true );
		self::$trace = array(
			'stage'              => $stage,
			'at'                 => time(),
			'sapi'               => PHP_SAPI,
			'memory_limit'       => (string) ini_get( 'memory_limit' ),
			'max_execution_time' => (string) ini_get( 'max_execution_time' ),
			'marks'              => array(),
		);
		self::mark( 'start' );
	}

	/**
	 * Notes that the run reached a point.
	 *
	 * @param string $label Point, with its count where there is one.
	 */
	public static function mark( string $label ): void {
		if ( ! self::$start ) {
			return;
		}
		self::$trace['marks'][] = array(
			'label'   => $label,
			'seconds' => round( microtime( true ) - self::$start, 1 ),
			'mb'      => (int) ( memory_get_peak_usage( true ) / 1048576 ),
		);
		update_option( self::OPTION, self::$trace, false );
	}

	/**
	 * Keeps the marks of a step that never finished and describes the last one.
	 *
	 * @param string $stage Stage name.
	 */
	public static function failed( string $stage ): string {
		$trace = (array) get_option( self::OPTION, array() );
		if ( ( $trace['stage'] ?? '' ) !== $stage || empty( $trace['marks'] ) ) {
			return '';
		}
		update_option( self::FAILED, $trace, false );
		$last = end( $trace['marks'] );
		return sprintf( ' [%s, %s s, %d MB]', $last['label'], $last['seconds'], $last['mb'] );
	}
}
