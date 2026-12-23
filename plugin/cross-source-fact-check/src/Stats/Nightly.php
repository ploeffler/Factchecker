<?php
/**
 * Nightly background job: counts finished days that were not counted yet (up to 14 per night).
 *
 * @package Factchecker
 */

namespace Factchecker\Stats;

use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Cron hook factchecker_stats_nightly; option factchecker_stats_state keeps the last counted day.
 * The same nightly hook applies the deadlines for trash and check logs.
 */
final class Nightly {

	public const HOOK       = 'factchecker_stats_nightly';
	public const STATE      = 'factchecker_stats_state';
	public const MAX_DAYS   = 14;
	public const START_BACK = 30;

	/**
	 * Hooks the job.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'cleanup' ), 5 );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
	}

	/**
	 * Cron callback: deletes the posts and logs that are past their deadline. The button "Calculate now"
	 * calls run() only, so a look at the statistics never deletes anything.
	 */
	public static function cleanup(): void {
		Store::purge_trash();
		Store::purge_logs();
	}

	/**
	 * Plans the next night (about 4:10 UTC) when nothing is planned.
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			$at = strtotime( 'tomorrow 04:10 UTC' );
			wp_schedule_single_event( $at ? $at : time() + DAY_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Days to count: after the last counted one up to yesterday, at most MAX_DAYS, oldest first.
	 *
	 * @param string $last  Last counted day Y-m-d, empty = never.
	 * @param int    $now   Time.
	 * @return string[]
	 */
	public static function pending_days( string $last, int $now ): array {
		$yesterday = gmdate( 'Y-m-d', $now - DAY_IN_SECONDS );
		$from      = '' === $last ? gmdate( 'Y-m-d', $now - self::START_BACK * DAY_IN_SECONDS ) : gmdate( 'Y-m-d', strtotime( $last . ' UTC' ) + DAY_IN_SECONDS );
		$days      = array();
		$d         = $from;
		$n         = 0;
		while ( $d <= $yesterday && self::MAX_DAYS > $n ) {
			$days[] = $d;
			++$n;
			$d = gmdate( 'Y-m-d', strtotime( $d . ' UTC' ) + DAY_IN_SECONDS );
		}
		return $days;
	}

	/**
	 * Cron callback. Also called by the button "Calculate now".
	 *
	 * @return int Days counted.
	 */
	public static function run(): int {
		$state = (array) get_option( self::STATE, array() );
		$days  = self::pending_days( (string) ( $state['last'] ?? '' ), time() );
		foreach ( $days as $day ) {
			Collector::run_day( $day );
			$state['last'] = $day;
			$state['at']   = time();
			update_option( self::STATE, $state, false );
		}
		self::ensure_scheduled();
		return count( $days );
	}
}
