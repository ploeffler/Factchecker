<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\EventMatcher;
use Factchecker\Grouping\EventMerger;
use PHPUnit\Framework\TestCase;

/**
 * One story must not end up as two events only because one report names the
 * country and another the city, or two headlines share no words.
 */
final class EventMergerTest extends TestCase {

	private const NOW = 1800000000;

	private static function article( int $id, string $title, string $text, int $event = 0, int $minutes_ago = 30 ): array {
		$t = self::NOW - $minutes_ago * 60;
		return array(
			'id'            => $id,
			'event_id'      => $event,
			'title'         => $title,
			'text'          => $text,
			'publisher'     => $id . '.org',
			'language'      => 'de',
			'published_at'  => $t,
			'first_seen_at' => $t,
		);
	}

	/** Two events of one protest, as published twice on 26 December 2026. */
	private static function protest( int $first_event = 0, int $second_event = 0 ): array {
		return array(
			array(
				self::article( 1, 'Erneut Gewalt bei Protesten in Israel', 'Wieder demonstrieren Regierungsgegner in Israel.', $first_event ),
				self::article( 2, 'Tausende demonstrieren in Israel gegen Regierung Eisenkot', 'Wieder demonstrieren Regierungsgegner in Israel.', $first_event ),
			),
			array(
				self::article( 3, 'Tausende demonstrieren in Tel Aviv gegen Regierung Eisenkot', 'Es ist die dritte Samstagsdemonstration in Folge.', $second_event ),
			),
		);
	}

	public function test_country_and_its_city_fit_but_two_cities_do_not(): void {
		$israel = EventMatcher::places( 'Proteste in Israel' );
		$aviv   = EventMatcher::places( 'Proteste in Tel Aviv' );
		$salem  = EventMatcher::places( 'Proteste in Jerusalem' );
		$this->assertTrue( EventMatcher::places_fit( $israel, $aviv ) );
		$this->assertTrue( EventMatcher::places_fit( $aviv, $israel ) );
		$this->assertFalse( EventMatcher::places_fit( $aviv, $salem ) );
		$this->assertFalse( EventMatcher::places_fit( $aviv, EventMatcher::places( 'Proteste in Österreich' ) ) );
	}

	public function test_words_after_in_are_no_places(): void {
		$this->assertSame( array(), EventMatcher::places( 'Die dritte Demonstration in Folge Tausende bei Protesten' ) );
		$this->assertSame( array( 'israel' => true ), EventMatcher::places( 'Am Samstag sind in Israel Regierungsgegner unterwegs' ) );
	}

	public function test_yes_merges_both_events(): void {
		$groups     = self::protest();
		$candidates = EventMerger::candidates( $groups, array(), array(), self::NOW );
		$this->assertCount( 1, $candidates );
		$fake      = new FakeJudge( array( true, true ) );
		$decisions = EventMerger::judge( $fake, $candidates )['decisions'];
		$this->assertSame( array( 'g:1|3' => true ), $decisions );
		$this->assertCount( 1, EventMerger::merge( $groups, $decisions, array() ) );
		$this->assertSame( array(), EventMerger::candidates( $groups, $decisions, array(), self::NOW ) );
	}

	public function test_no_or_inconsistent_answer_keeps_them_apart(): void {
		$groups    = self::protest();
		$fake      = new FakeJudge( array( true, false ) );
		$decisions = EventMerger::judge( $fake, EventMerger::candidates( $groups, array(), array(), self::NOW ) )['decisions'];
		$this->assertCount( 2, EventMerger::merge( $groups, $decisions, array() ) );
	}

	public function test_posted_event_keeps_its_id_and_two_posts_are_never_merged(): void {
		$yes    = array( 'g:1|3' => true );
		$groups = self::protest( 7, 9 );
		$this->assertSame( array(), EventMerger::candidates( $groups, array(), array( 7, 9 ), self::NOW ) );
		$this->assertCount( 2, EventMerger::merge( $groups, $yes, array( 7, 9 ) ) );
		$merged = EventMerger::merge( $groups, $yes, array( 9 ) );
		$this->assertCount( 1, $merged );
		$this->assertSame( 9, EventMerger::event_id( $merged[0], array( 9 ) ) );
		$this->assertSame( 7, EventMerger::event_id( $merged[0], array() ) );
	}

	public function test_headlines_connect_events_in_different_languages(): void {
		$italian = array( 'language' => 'it' ) + self::article( 1, "Nave da guerra degli Usa al largo delle coste di Cuba", 'La nave è stata avvistata.', 7 );
		$german  = self::article( 2, 'Karibik: US-Militär hält sich bedeckt', 'Weiter ist unklar, was geplant ist.', 8 );
		$groups  = array( array( $italian ), array( $german ) );
		$heads   = array(
			7 => array( 'title' => 'US-Kriegsschiff vor Kuba gesichtet, Spannungen nehmen zu', 'summary' => '', 'language' => 'de' ),
			8 => array( 'title' => 'US-Kriegsschiff vor Kuba gesichtet – Sorgen vor Militäreinsatz', 'summary' => '', 'language' => 'de' ),
		);
		$this->assertSame( array(), EventMerger::candidates( $groups, array(), array(), self::NOW ) );
		$found = EventMerger::candidates( $groups, array(), array(), self::NOW, true, DAY_IN_SECONDS, $heads );
		$this->assertCount( 1, $found );
		$this->assertSame( array( 'g:1|2' => true ), EventMerger::judge( new FakeJudge( array( true, true ) ), $found, $heads )['decisions'] );
		// The second look of a run finds the same pair by the headlines alone.
		$this->assertSame( $found, EventMerger::headline_candidates( $groups, array(), array(), self::NOW, true, $heads ) );
		$this->assertSame( array(), EventMerger::headline_candidates( $groups, array( 'g:1|2' => false ), array(), self::NOW, true, $heads ) );
		$this->assertSame( array(), EventMerger::headline_candidates( $groups, array(), array( 7, 8 ), self::NOW, true, $heads ) );
		$heads[8]['title'] = 'Wetter: Schnee in Tirol';
		$this->assertSame( array(), EventMerger::candidates( $groups, array(), array(), self::NOW, true, DAY_IN_SECONDS, $heads ) );
	}

	public function test_only_reports_with_shared_words_or_names_are_compared(): void {
		$reports = array(
			self::article( 1, 'Hochwasser überschwemmt Keller in Graz', '' ),
			self::article( 2, 'Parlament beschließt neues Budget', '' ),
			self::article( 3, 'Keller in Graz nach Hochwasser überschwemmt', '' ),
		);
		$this->assertSame( array( 0 => array( 2 ) ), ( new EventMatcher() )->possible_pairs( $reports ) );
	}
}
