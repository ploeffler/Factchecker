<?php
/**
 * One processing run: fetch feeds, group, check. Started by an external cron,
 * WP-CLI, a page view in frontend or backend, or a button.
 *
 * @package Factchecker
 */

namespace Factchecker\Run;

use Factchecker\AI\Warmup;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the pipeline stages under a lock so runs never overlap.
 */
final class Runner {

	private const LOCK     = 'factchecker_run_lock';
	private const LOCK_TTL = 15 * MINUTE_IN_SECONDS;
	public const LAST_RUN  = 'factchecker_last_run';

	/**
	 * Pipeline stages in order. Each stage is a WordPress action that the
	 * components hook into (fetch, group, detect breaking news, check,
	 * publish posts).
	 */
	public const STAGES = array( 'fetch', 'group', 'breaking', 'check', 'publish' );

	/**
	 * Runs all stages, or the given ones.
	 *
	 * @param string   $trigger What started the run: cron, cli, visit, manual.
	 * @param string[] $stages  Stages to run.
	 * @return bool False when another run holds the lock.
	 */
	public static function run( string $trigger, array $stages = self::STAGES ): bool {
		if ( get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, $trigger, self::LOCK_TTL );
		try {
			// Plan the wake-up first: it then runs beside the feeds instead of blocking the run.
			Warmup::schedule( $stages );
			foreach ( array_intersect( self::STAGES, $stages ) as $stage ) {
				/**
				 * Fires for one pipeline stage.
				 *
				 * @param string $trigger What started the run.
				 */
				try {
					do_action( 'factchecker_stage_' . $stage, $trigger );
				} catch ( \Throwable $error ) {
					// A stage that dies before writing its summary still leaves a row in the run history.
					RunLog::record( $stage, array( 'error' => $error->getMessage() ) );
					throw $error;
				}
			}
			update_option( self::LAST_RUN, time(), false );
		} finally {
			delete_transient( self::LOCK );
		}
		return true;
	}

	/**
	 * Whether the configured interval has passed since the last run.
	 */
	public static function is_due(): bool {
		$interval = max( 1, (int) get_option( 'factchecker_interval_minutes', 15 ) ) * MINUTE_IN_SECONDS;
		return time() - (int) get_option( self::LAST_RUN, 0 ) >= $interval;
	}
}
