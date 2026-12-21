<?php
/**
 * Stage "breaking": after grouping, finds at most one new breaking event,
 * publishes it at once with the note "Prüfung läuft" and moves it to the
 * front of the check queue. Ends the mark "Eilmeldung" after the display window.
 *
 * @package Factchecker
 */

namespace Factchecker\Breaking;

use Factchecker\Data\Store;
use Factchecker\Publish\Publisher;
use Factchecker\Sources\SourcePostType;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the breaking-news detection.
 */
final class BreakingStage {

	public const OPTION = 'factchecker_breaking';

	/**
	 * Hooks the stage.
	 */
	public static function register(): void {
		add_action( 'factchecker_stage_breaking', array( self::class, 'run' ) );
	}

	/**
	 * Current settings, with the sources marked as breaking feeds.
	 *
	 * @return array<string,mixed>
	 */
	public static function settings(): array {
		$raw                     = (array) get_option( self::OPTION, array() );
		$raw['breaking_sources'] = get_posts(
			array(
				'post_type'      => SourcePostType::NAME,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => 'fc_breaking_feed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few sources.
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- few sources.
			)
		);
		return Detector::settings( $raw );
	}

	/**
	 * Detects, publishes and expires breaking news.
	 *
	 * @return array<string,mixed> Summary.
	 */
	public static function run(): array {
		$now      = time();
		$settings = self::settings();
		$summary  = array(
			'at'      => $now,
			'event'   => 0,
			'reason'  => '',
			'expired' => Publisher::expire_breaking( $now ),
		);
		if ( $settings['enabled'] ) {
			$chosen = self::detect( $settings, $now );
			if ( $chosen ) {
				$row      = array(
					'breaking_at'     => $now,
					'breaking_reason' => $chosen['reason'],
				);
				$articles = Store::event_articles( $chosen['id'] );
				$target   = \Factchecker\Lang\Target::code();
				$headline = Headline::localized(
					$articles,
					$target,
					(string) $chosen['headline'],
					static function ( string $title ) use ( $target ): string {
						try {
							$provider = \Factchecker\AI\Base::tiered( \Factchecker\AI\Registry::make(), 'routine' );
						} catch ( \Factchecker\AI\AiException $e ) {
							return '';
						}
						return Headline::translate( $provider, $title, \Factchecker\Lang\Target::name( $target ) );
					}
				);
				if ( '' !== $headline['title'] ) {
					$row['headline'] = mb_substr( $headline['title'], 0, 1000 );
				}
				Store::save_event( $chosen['id'], $row );
				if ( '' !== $headline['title'] ) {
					Publisher::publish_event( $chosen['id'] );
					$event = Store::event( $chosen['id'] );
					if ( $event && (int) $event->post_id ) {
						Publisher::mark_breaking( (int) $event->post_id, Publisher::breaking_until( $event ) );
					}
				} else {
					// No headline in the target language and no translation: the post waits for the check.
					$summary['held'] = 'translation';
				}
				$summary['event']  = $chosen['id'];
				$summary['reason'] = $chosen['reason'];
				/**
				 * Fires when an event became breaking news.
				 *
				 * @param int    $event_id Event id.
				 * @param string $reason   marked, severe, office or regional.
				 */
				do_action( 'factchecker_breaking', $chosen['id'], $chosen['reason'] );
			}
		}
		update_option( 'factchecker_last_breaking_summary', $summary, false );
		return $summary;
	}

	/**
	 * Picks the next breaking event, if any.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @param int                 $now      Current time.
	 * @return array<string,mixed>|null
	 */
	public static function detect( array $settings, int $now ): ?array {
		$candidates = array();
		foreach ( Store::breaking_candidates( $now - $settings['freshness_minutes'] * MINUTE_IN_SECONDS - HOUR_IN_SECONDS ) as $event ) {
			$articles           = Store::event_articles( (int) $event->id );
			[ $reason, $count ] = Detector::assess( $articles, $settings, $now );
			if ( '' === $reason ) {
				continue;
			}
			$candidates[] = array(
				'id'       => (int) $event->id,
				'headline' => (string) $event->headline,
				'reason'   => $reason,
				'count'    => $count,
				'newest'   => max( array_map( array( Detector::class, 'time' ), $articles ) ),
			);
		}
		if ( ! $candidates ) {
			return null;
		}
		$recent   = array();
		$today    = 0;
		$midnight = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 )->getTimestamp();
		foreach ( Store::breaking_since( min( $midnight, $now - DAY_IN_SECONDS ) ) as $row ) {
			if ( (int) $row->breaking_at > $now - DAY_IN_SECONDS ) {
				$recent[] = array(
					'headline' => (string) $row->headline,
					'at'       => (int) $row->breaking_at,
				);
			}
			$today += (int) $row->breaking_at >= $midnight ? 1 : 0;
		}
		return Detector::select( $candidates, $recent, $today, $settings, $now );
	}
}
