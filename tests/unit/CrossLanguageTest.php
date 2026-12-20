<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\EventMatcher;
use Factchecker\Grouping\PairJudge;
use Factchecker\Grouping\Text;
use PHPUnit\Framework\TestCase;

final class CrossLanguageTest extends TestCase {

	private const NOW = 1800000000;

	private static function article( int $id, string $title, string $lang, string $publisher, int $minutes_ago = 30 ): array {
		$t = self::NOW - $minutes_ago * 60;
		return array(
			'id'            => $id,
			'title'         => $title,
			'text'          => $title . '.',
			'language'      => $lang,
			'publisher'     => $publisher,
			'published_at'  => $t,
			'first_seen_at' => $t,
			'source_id'     => $id,
		);
	}

	private static function set(): array {
		return array(
			self::article( 1, 'Merz trifft Macron in Paris: Streit über Ukraine-Hilfen', 'de', 'orf.at' ),
			self::article( 2, 'Merz meets Macron in Paris amid dispute over Ukraine aid', 'en', 'bbc.co.uk' ),
			self::article( 3, 'Merz rencontre Macron à Paris, désaccord sur l’aide à l’Ukraine', 'fr', 'lemonde.fr' ),
		);
	}

	public function test_anchors_are_names_and_numbers_without_years_and_stop_words(): void {
		$a = Text::anchors( 'Erdbeben der Stärke 6,4 erschüttert Istanbul im Jahr 2026', 'de' );
		$this->assertArrayHasKey( 'istanbul', $a['names'] );
		$this->assertArrayHasKey( 'erdbeben', $a['names'] );
		$this->assertSame( array( '64' => true ), $a['numbers'] );
		$this->assertArrayNotHasKey( 'der', $a['names'] );
	}

	public function test_same_story_in_three_languages_is_a_candidate(): void {
		[ $de, $en, $fr ] = self::set();
		$matcher          = new EventMatcher();
		$this->assertFalse( $matcher->title_match( $de, $en ) );
		$this->assertTrue( $matcher->cross_candidate( $de, $en ) );
		$this->assertTrue( $matcher->cross_candidate( $en, $fr ) );
		$this->assertTrue( $matcher->borderline( $de, $fr ) );
		$this->assertTrue( $matcher->places_compatible( $de, $en ), 'place names differ between languages' );
	}

	public function test_candidates_need_two_names_or_a_name_and_a_number(): void {
		$matcher = new EventMatcher();
		$texas   = $matcher->cross_candidate(
			self::article( 1, 'Sturm in Texas fordert zwei Tote', 'de', 'a' ),
			self::article( 2, 'Texas governor signs new budget', 'en', 'b' )
		);
		$this->assertFalse( $texas, 'one shared name is not enough' );
		$quake = $matcher->cross_candidate(
			self::article( 1, 'Erdbeben der Stärke 6,4 erschüttert Istanbul', 'de', 'a' ),
			self::article( 2, 'Magnitude 6.4 earthquake hits Istanbul', 'en', 'b' )
		);
		$this->assertTrue( $quake, 'a name plus a number is enough' );
		$year = $matcher->cross_candidate(
			self::article( 1, 'Gipfel in Genf 2026 beginnt', 'de', 'a' ),
			self::article( 2, 'Summit in Geneva 2026 opens', 'en', 'b' )
		);
		$this->assertFalse( $year, 'years do not count' );
		$apart = $matcher->borderline(
			self::article( 1, 'Merz trifft Macron in Paris', 'de', 'a', 10 ),
			self::article( 2, 'Merz meets Macron in Paris', 'en', 'b', 10 + 7 * 60 )
		);
		$this->assertFalse( $apart, 'more than six hours apart' );
		$this->assertFalse( ( new EventMatcher( array(), false ) )->cross_candidate( ...array_slice( self::set(), 0, 2 ) ), 'switched off' );
	}

	public function test_only_a_model_yes_merges_across_languages(): void {
		[ $de, $en, $fr ] = self::set();
		$this->assertFalse( ( new EventMatcher() )->same_event( $de, $en ) );
		$yes = array(
			EventMatcher::pair_key( $de, $en ) => true,
			EventMatcher::pair_key( $de, $fr ) => true,
			EventMatcher::pair_key( $en, $fr ) => true,
		);
		$this->assertTrue( ( new EventMatcher( $yes ) )->same_event( $de, $en ) );
		$this->assertCount( 1, ( new EventMatcher( $yes ) )->grouping( array( $de, $en, $fr ) ) );
		$no = array_merge( $yes, array( EventMatcher::pair_key( $de, $fr ) => false ) );
		$this->assertCount( 2, ( new EventMatcher( $no ) )->grouping( array( $de, $en, $fr ) ), 'every pair must agree' );
		$this->assertCount( 3, ( new EventMatcher( $yes, false ) )->grouping( array( $de, $en, $fr ) ), 'switched off: stay apart' );
	}

	public function test_pending_pairs_include_cross_language_pairs_unless_switched_off(): void {
		$pairs = PairJudge::pending_pairs( self::set(), array(), self::NOW );
		$this->assertCount( 3, $pairs );
		$this->assertCount( 0, PairJudge::pending_pairs( self::set(), array(), self::NOW, false ) );
		$decided = array( EventMatcher::pair_key( self::set()[0], self::set()[1] ) => true );
		$this->assertCount( 2, PairJudge::pending_pairs( self::set(), $decided, self::NOW ) );
	}

	public function test_the_model_sees_the_language_of_each_report(): void {
		$brief = PairJudge::brief( self::set()[1] );
		$this->assertStringStartsWith( '[en] Merz meets Macron', $brief );
		$this->assertStringContainsString( 'different languages', PairJudge::SYSTEM );
	}
}
