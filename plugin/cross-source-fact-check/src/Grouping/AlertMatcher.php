<?php
/**
 * Matches alert reports (sources with role "alert") to existing events.
 *
 * An alert never becomes an event of its own. It only confirms an event that
 * reports the same thing: same topic, compatible place and close in time.
 *
 * @package Factchecker
 */

namespace Factchecker\Grouping;

use Factchecker\Lang\Profile;

defined( 'ABSPATH' ) || exit;

/**
 * Conservative, rule-based match between an alert report and events.
 */
final class AlertMatcher {

	/** An alert confirms only events this close to its own report time. */
	public const MAX_HOURS_APART = 24;

	/** Shared headline stems that tie an alert to an event despite other wording. */
	private const MIN_STEMS = 2;

	/**
	 * Matcher for headline and place rules.
	 *
	 * @var EventMatcher
	 */
	private EventMatcher $matcher;

	/**
	 * Creates a matcher.
	 *
	 * @param EventMatcher|null $matcher Matcher to reuse; a new one by default.
	 */
	public function __construct( ?EventMatcher $matcher = null ) {
		$this->matcher = $matcher ?? new EventMatcher();
	}

	/**
	 * Ids of the events an alert belongs to, in the given order.
	 *
	 * @param array<string,mixed>                   $alert  Alert article (id, title, text, published_at, first_seen_at, language).
	 * @param array<int,array<string,mixed>|object> $events Events with id, first_at, last_at and articles, as rows or objects from the store.
	 * @return int[]
	 */
	public function matches( array $alert, array $events ): array {
		$ids = array();
		foreach ( $events as $event ) {
			$event = (array) $event;
			if ( $this->same_event( $alert, $event ) ) {
				$ids[] = (int) ( $event['id'] ?? 0 );
			}
		}
		return $ids;
	}

	/**
	 * Whether an alert belongs to an event.
	 *
	 * @param array<string,mixed> $alert Alert article.
	 * @param array<string,mixed> $event Event with first_at, last_at and articles.
	 */
	public function same_event( array $alert, array $event ): bool {
		if ( ! $this->in_window( $alert, (int) ( $event['first_at'] ?? 0 ), (int) ( $event['last_at'] ?? 0 ) ) ) {
			return false;
		}
		foreach ( (array) ( $event['articles'] ?? array() ) as $article ) {
			if ( $this->report_matches( $alert, (array) $article ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An alert belongs to the period of an event, or ends at most
	 * MAX_HOURS_APART hours after its last report.
	 *
	 * @param array<string,mixed> $alert    Alert article.
	 * @param int                 $first_at Age of the oldest report of the event.
	 * @param int                 $last_at  Age of the newest report of the event.
	 */
	public function in_window( array $alert, int $first_at, int $last_at ): bool {
		$limit = self::MAX_HOURS_APART * HOUR_IN_SECONDS;
		$age   = EventMatcher::age( $alert );
		if ( $first_at && $age < $first_at ) {
			return $first_at - $age <= $limit;
		}
		if ( $last_at && $age > $last_at ) {
			return $age - $last_at <= $limit;
		}
		return true;
	}

	/**
	 * Whether the alert reports the same thing as one report of the event.
	 *
	 * Different languages are not compared: without the model, stems of two
	 * languages do not overlap, and alerts are never put to the model.
	 *
	 * @param array<string,mixed> $alert   Alert article.
	 * @param array<string,mixed> $article Report of the event.
	 */
	private function report_matches( array $alert, array $article ): bool {
		if ( ! EventMatcher::same_language( $alert, $article ) ) {
			return false;
		}
		if ( ! $this->matcher->places_compatible( $alert, $article ) ) {
			return false;
		}
		if ( $this->matcher->title_match( $alert, $article ) ) {
			return true;
		}
		$lang   = (string) ( $alert['language'] ?? Profile::DEFAULT );
		$shared = count( array_intersect_key( Stemmer::stems( (string) $alert['title'], $lang ), Stemmer::stems( (string) $article['title'], $lang ) ) );
		if ( $shared < self::MIN_STEMS ) {
			return false;
		}
		return $this->shared_places( $alert, $article, $lang ) > 0;
	}

	/**
	 * Number of places the alert and a report have in common.
	 *
	 * @param array<string,mixed> $alert   Alert article.
	 * @param array<string,mixed> $article Report of the event.
	 * @param string              $lang    Language of both texts.
	 */
	private function shared_places( array $alert, array $article, string $lang ): int {
		$a = EventMatcher::places( (string) $alert['title'] . '. ' . (string) ( $alert['text'] ?? '' ), $lang );
		$b = EventMatcher::places( (string) $article['title'] . '. ' . (string) ( $article['text'] ?? '' ), $lang );
		return count( array_intersect_key( $a, $b ) );
	}
}
