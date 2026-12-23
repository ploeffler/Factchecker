<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\AlertMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Alert reports confirm existing events by topic, place and time; they never
 * form events of their own. No model and no HTTP call is involved.
 */
final class AlertMatcherTest extends TestCase {

	private const NOW = 1800000000;

	/**
	 * Article row as the matcher expects it.
	 *
	 * @param string $id      Article id.
	 * @param string $title   Headline.
	 * @param string $text    Text.
	 * @param int    $minutes Minutes before NOW.
	 * @param string $lang    Language code.
	 */
	private static function article( string $id, string $title, string $text = '', int $minutes = 10, string $lang = 'de' ): array {
		$time = self::NOW - $minutes * 60;
		return array(
			'id'            => $id,
			'title'         => $title,
			'text'          => '' === $text ? $title . '.' : $text,
			'publisher'     => 'source.example',
			'language'      => $lang,
			'published_at'  => $time,
			'first_seen_at' => $time,
		);
	}

	/**
	 * Event with one report.
	 *
	 * @param int   $id      Event id.
	 * @param array $article Report of the event.
	 * @param int   $first   Age of the oldest report.
	 * @param int   $last    Age of the newest report.
	 */
	private static function event( int $id, array $article, int $first, int $last ): array {
		return array(
			'id'       => $id,
			'first_at' => $first,
			'last_at'  => $last,
			'articles' => array( $article ),
		);
	}

	public function test_alert_with_the_same_headline_confirms_the_event(): void {
		$alert = self::article( 'alert', 'Unwetter in München: Straßen gesperrt' );
		$event = self::event( 7, self::article( 'news', 'Unwetter in München: Straßen gesperrt', 'In München sind Straßen nach Starkregen gesperrt.', 30 ), self::NOW - 1800, self::NOW - 1800 );
		$this->assertTrue( ( new AlertMatcher() )->same_event( $alert, $event ) );
		$this->assertSame( array( 7 ), ( new AlertMatcher() )->matches( $alert, array( $event ) ) );
	}

	public function test_alert_with_another_place_does_not_confirm(): void {
		$alert = self::article( 'alert', 'Unwetter in Berlin: Straßen gesperrt' );
		$event = self::event( 7, self::article( 'news', 'Unwetter in München: Straßen gesperrt' ), self::NOW - 1800, self::NOW - 1800 );
		$this->assertFalse( ( new AlertMatcher() )->same_event( $alert, $event ) );
	}

	public function test_alert_too_far_from_the_event_does_not_confirm(): void {
		$alert = self::article( 'alert', 'Unwetter in München: Straßen gesperrt', '', 0 );
		$late  = self::event( 7, self::article( 'news', 'Unwetter in München: Straßen gesperrt' ), self::NOW - 30 * HOUR_IN_SECONDS, self::NOW - 30 * HOUR_IN_SECONDS );
		$this->assertFalse( ( new AlertMatcher() )->same_event( $alert, $late ) );

		$edge = self::event( 8, self::article( 'news', 'Unwetter in München: Straßen gesperrt' ), self::NOW - 24 * HOUR_IN_SECONDS, self::NOW - 24 * HOUR_IN_SECONDS );
		$this->assertTrue( ( new AlertMatcher() )->same_event( $alert, $edge ) );
	}

	public function test_shared_topic_and_place_confirm_despite_other_wording(): void {
		$alert = self::article( 'alert', 'Amtliche Warnung vor schwerem Gewitter in München', 'Der Wetterdienst warnt vor schwerem Gewitter.' );
		$event = self::event( 9, self::article( 'news', 'Gewitter in München: Überflutete Straßen', 'Nach dem Gewitter stehen Straßen in München unter Wasser.' ), self::NOW - 3600, self::NOW - 3600 );
		$m     = new AlertMatcher();
		$this->assertFalse( ( new \Factchecker\Grouping\EventMatcher() )->title_match( $alert, $event['articles'][0] ) );
		$this->assertTrue( $m->same_event( $alert, $event ) );
	}

	public function test_a_shared_place_alone_does_not_confirm(): void {
		$alert = self::article( 'alert', 'Amtliche Warnung vor Sturm in München', 'Der Wetterdienst warnt vor Sturm.' );
		$event = self::event( 10, self::article( 'news', 'Unfall in München: Zwei Verletzte', 'Bei einem Unfall in München wurden zwei Menschen verletzt.' ), self::NOW - 3600, self::NOW - 3600 );
		$this->assertFalse( ( new AlertMatcher() )->same_event( $alert, $event ) );
	}

	public function test_reports_in_other_languages_are_not_compared(): void {
		$alert = self::article( 'alert', 'Unwetter in München: Straßen gesperrt', '', 10, 'fr' );
		$event = self::event( 7, self::article( 'news', 'Unwetter in München: Straßen gesperrt' ), self::NOW - 1800, self::NOW - 1800 );
		$this->assertFalse( ( new AlertMatcher() )->same_event( $alert, $event ) );
	}

	public function test_matches_keeps_the_order_of_the_events(): void {
		$alert  = self::article( 'alert', 'Unwetter in München: Straßen gesperrt' );
		$hit    = self::event( 3, self::article( 'news', 'Unwetter in München: Straßen gesperrt' ), self::NOW - 1800, self::NOW - 1800 );
		$miss   = self::event( 4, self::article( 'news', 'Haushaltsstreit in Berlin vertagt' ), self::NOW - 1800, self::NOW - 1800 );
		$second = self::event( 5, self::article( 'news', 'Unwetter in München: Straßen gesperrt' ), self::NOW - 2400, self::NOW - 2400 );
		$this->assertSame( array( 3, 5 ), ( new AlertMatcher() )->matches( $alert, array( $hit, $miss, $second ) ) );
	}

	public function test_events_as_rows_from_the_store_are_accepted(): void {
		$alert = self::article( 'alert', 'Unwetter in München: Straßen gesperrt' );
		$event = (object) self::event( 7, self::article( 'news', 'Unwetter in München: Straßen gesperrt', 'In München sind Straßen nach Starkregen gesperrt.', 30 ), self::NOW - 1800, self::NOW - 1800 );
		$this->assertSame( array( 7 ), ( new AlertMatcher() )->matches( $alert, array( $event ) ) );
	}
}
