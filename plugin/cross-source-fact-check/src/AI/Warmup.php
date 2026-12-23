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
 * Wakes the sandbox and the anchor conversation at the start of a run, before
 * the stages. Only the resume call is made; the start of the sandbox then runs
 * in the background beside fetching the feeds instead of blocking the run.
 *
 * The wake-up runs inside the run and not on its own cron event: the documented
 * stack turns WP-Cron off and runs due events only after the run, so a scheduled
 * step would wake the sandbox too late to help.
 */
final class Warmup {

	public const OPTION = 'factchecker_openhands_warmup_state';

	public const ERROR = 'error';

	/**
	 * Wakes the sandbox right away when this run will check events.
	 *
	 * @param string[] $stages Stages the run will execute.
	 * @return bool True when the wake-up ran.
	 */
	public static function before_stages( array $stages ): bool {
		if ( ! in_array( 'check', $stages, true ) || ! self::wanted() ) {
			return false;
		}
		self::wake();
		return true;
	}

	/**
	 * Whether the active connection uses OpenHands, the only provider with a sandbox.
	 */
	public static function wanted(): bool {
		return OpenHands::id() === Registry::active_connection()->driver;
	}

	/**
	 * Wakes the sandbox once and stores the state for the backend.
	 */
	private static function wake(): void {
		$connection = Registry::active_connection();
		try {
			$result = ( new OpenHands( $connection ) )->wake();
		} catch ( \Throwable $e ) {
			// Best effort: a failed wake-up must never stop the run.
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
