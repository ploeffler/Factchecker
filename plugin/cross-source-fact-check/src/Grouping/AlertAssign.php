<?php
/**
 * Assigns alert reports to existing events as official confirmation.
 *
 * Alerts (source role "alert") are stored but never grouped, so they cannot
 * become events, breaking news or posts. This stage only links an alert to an
 * event it reports on.
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\Data\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Links alert reports to existing events.
 */
final class AlertAssign {

	/** Alerts looked at per run (newest first). */
	public const ALERTS_PER_RUN = 200;

	/** Events an alert may be compared with (newest first). */
	public const EVENTS_PER_RUN = 300;

	/**
	 * Assigns new alerts to the events they confirm.
	 *
	 * @param int $now    Current time.
	 * @param int $window Grouping window in hours.
	 * @return array{alerts:int,assigned:int} Number of alerts looked at and newly linked.
	 */
	public static function run( int $now, int $window ): array {
		$since  = $now - max( 1, $window ) * HOUR_IN_SECONDS;
		$alerts = Store::alert_articles( $since, self::ALERTS_PER_RUN );
		$events = Store::events_to_confirm( $since, self::EVENTS_PER_RUN );
		if ( ! $alerts || ! $events ) {
			return array(
				'alerts'   => count( $alerts ),
				'assigned' => 0,
			);
		}
		$articles = Store::articles_to_confirm( array_map( static fn( $event ): int => (int) $event->id, $events ) );
		foreach ( $events as $event ) {
			$event->articles = $articles[ (int) $event->id ] ?? array();
		}
		$matcher  = new AlertMatcher();
		$assigned = 0;
		foreach ( $alerts as $alert ) {
			$candidates = $matcher->matches( $alert, $events );
			if ( ! $candidates ) {
				continue;
			}
			$assigned += Store::confirm( array( (int) $alert['id'] ), $candidates[0] );
		}
		return array(
			'alerts'   => count( $alerts ),
			'assigned' => $assigned,
		);
	}
}
