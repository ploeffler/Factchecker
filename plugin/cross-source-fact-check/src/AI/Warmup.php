<?php
/**
 * Wakes the OpenHands sandbox at the start of a run.
 *
 * @package Factchecker
 */

namespace Factchecker\AI;

use Factchecker\Connections\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Plans one background step at the start of a run that wakes the sandbox and
 * the anchor conversation. The run only plans the step; the wake-up call runs
 * in its own cron request, so the start of the sandbox runs beside fetching
 * the feeds instead of blocking the run.
 */
final class Warmup {

	public const HOOK   = 'factchecker_openhands_warmup';
	public const OPTION = 'factchecker_openhands_warmup_state';

	public const ERROR = 'error';

	/**
	 * Hooks the background step.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Plans the wake-up for the next cron request. Returns at once; no server is called here.
	 *
	 * @param string[] $stages Stages the run will execute.
	 * @return bool True when a step was planned.
	 */
	public static function schedule( array $stages ): bool {
		if ( ! in_array( 'check', $stages, true ) || ! self::wanted() || wp_next_scheduled( self::HOOK ) ) {
			return false;
		}
		if ( ! wp_schedule_single_event( time(), self::HOOK ) ) {
			return false;
		}
		// A plain cron event waits for the next page view. Spawning the cron request now
		// makes the sandbox wake while the run fetches the feeds.
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		return true;
	}

	/**
	 * Whether the active connection uses OpenHands, the only provider with a sandbox.
	 */
	public static function wanted(): bool {
		return OpenHands::id() === Registry::active_connection()->driver;
	}

	/**
	 * Cron callback: wakes the sandbox once and stores the state for the backend.
	 */
	public static function run(): void {
		$connection = Registry::active_connection();
		if ( OpenHands::id() !== $connection->driver ) {
			return;
		}
		try {
			$result = ( new OpenHands( $connection ) )->wake();
		} catch ( AiException $e ) {
			$result = array(
				'state'  => self::ERROR,
				'status' => '',
				'error'  => Secrets::mask( $e->getMessage(), $connection ),
			);
		}
		self::store( $result );
	}

	/**
	 * Last stored state, or an empty array when no run has warmed up yet.
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$row = get_option( self::OPTION, array() );
		return is_array( $row ) && isset( $row['state'] ) ? $row : array();
	}

	/**
	 * Plain sentence for the backend.
	 *
	 * @param array<string,mixed> $row Stored state.
	 */
	public static function text( array $row ): string {
		$state  = (string) ( $row['state'] ?? '' );
		$status = strtolower( (string) ( $row['status'] ?? '' ) );
		switch ( $state ) {
			case OpenHands::WAKE_RUNNING:
				return __( 'Sandbox and anchor conversation are running.', 'cross-source-fact-check' );
			case OpenHands::WAKE_SLEEPING:
				return __( 'Sandbox and anchor conversation were sleeping and are being woken in the background.', 'cross-source-fact-check' );
			case OpenHands::WAKE_STARTING:
				/* translators: %s: sandbox state */
				return '' !== $status ? sprintf( __( 'Sandbox is starting (state %s).', 'cross-source-fact-check' ), $status ) : __( 'Sandbox is starting.', 'cross-source-fact-check' );
			case OpenHands::WAKE_MISSING:
				if ( 'nokey' === $status ) {
					return __( 'No API key entered for OpenHands.', 'cross-source-fact-check' );
				}
				if ( 'gone' === $status ) {
					return __( 'The anchor conversation no longer exists: click "Initialize again".', 'cross-source-fact-check' );
				}
				if ( in_array( $status, array( 'missing', 'error' ), true ) ) {
					/* translators: %s: sandbox state */
					return sprintf( __( 'Sandbox is in state %s: click "Initialize again".', 'cross-source-fact-check' ), $status );
				}
				return __( 'Sandbox and anchor conversation are missing: click "Initialize".', 'cross-source-fact-check' );
			case self::ERROR:
				return (string) ( $row['error'] ?? '' );
		}
		return '';
	}

	/**
	 * Style of the state line: ok, info, warn or bad.
	 *
	 * @param array<string,mixed> $row Stored state.
	 */
	public static function kind( array $row ): string {
		switch ( (string) ( $row['state'] ?? '' ) ) {
			case OpenHands::WAKE_RUNNING:
				return 'ok';
			case OpenHands::WAKE_SLEEPING:
			case OpenHands::WAKE_STARTING:
				return 'info';
			case self::ERROR:
				return 'bad';
			default:
				return 'warn';
		}
	}

	/**
	 * Stores the result of one wake-up.
	 *
	 * @param array{state?:string,status?:string,error?:string} $result Result.
	 */
	private static function store( array $result ): void {
		update_option(
			self::OPTION,
			array(
				'state'  => (string) ( $result['state'] ?? self::ERROR ),
				'status' => (string) ( $result['status'] ?? '' ),
				'error'  => (string) ( $result['error'] ?? '' ),
				'at'     => time(),
			),
			false
		);
	}
}
