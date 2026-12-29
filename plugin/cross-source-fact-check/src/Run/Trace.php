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

	/** Set after the server ended a run during model questions: seconds it had lived. */
	public const MODEL_LIMIT = 'factchecker_model_limit';

	/** Labels of marks set around model questions start with this. */
	public const MODEL = 'model ';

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
	 * Seconds a run may spend on model questions, or null without a limit.
	 * After a run the server ended during them: half of what that run lived,
	 * and none when it lived too short to tell. So the next run finishes; the
	 * limit is forgotten after some hours.
	 */
	public static function model_seconds(): ?int {
		$limit = get_transient( self::MODEL_LIMIT );
		if ( ! is_array( $limit ) ) {
			return null;
		}
		$half = (int) ( (float) ( $limit['seconds'] ?? 0 ) / 2 );
		return $half >= 10 ? $half : 0;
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
		if ( str_starts_with( (string) $last['label'], self::MODEL ) ) {
			set_transient( self::MODEL_LIMIT, array( 'seconds' => (float) $last['seconds'] ), 6 * HOUR_IN_SECONDS );
		}
		return sprintf( ' [%s, %s s, %d MB]', $last['label'], $last['seconds'], $last['mb'] );
	}
}
