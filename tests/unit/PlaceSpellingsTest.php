<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\EventMatcher;
use PHPUnit\Framework\TestCase;

/**
 * One place has one spelling per language (Kiew, Kyiv, Київ …). Grouping
 * compares canonical keys, so the spellings of one place never split a story
 * into two events, while different places stay apart.
 */
final class PlaceSpellingsTest extends TestCase {

	private const NOW = 1800000000;

	private static function article( string $id, string $title, string $text, string $lang = 'de', int $minutes_ago = 10 ): array {
		$t = self::NOW - $minutes_ago * 60;
		return array(
			'id'            => $id,
			'title'         => $title,
			'text'          => $text,
			'publisher'     => $id . '.org',
			'language'      => $lang,
			'published_at'  => $t,
			'first_seen_at' => $t,
		);
	}

	private static function kiew_attack(): array {
		return self::article(
			'a',
			'Zwei Tote und bis zu 20 Verletzte nach Angriff in Kiew',
			'Bei dem Angriff in Kiew wurden zwei Menschen getötet und bis zu 20 verletzt. Die Behörden meldeten Einschläge in mehreren Bezirken der Stadt.'
		);
	}

	public static function provider_spellings(): array {
		return array(
			'DE Kiew'                  => array( 'Angriff in Kiew', 'de', array( 'kiew' => true ) ),
			'DE-Umschrift Kyjiw'       => array( 'Angriff in Kyjiw', 'de', array( 'kiew' => true ) ),
			'EN Kyiv'                  => array( 'Two dead in attack in Kyiv', 'en', array( 'kiew' => true ) ),
			'EN Kiev'                  => array( 'Two dead in attack in Kiev', 'en', array( 'kiew' => true ) ),
			'RU Киев'                  => array( 'in Киев', 'ru', array( 'kiew' => true ) ),
			'UK Київ'                  => array( 'in Київ', 'uk', array( 'kiew' => true ) ),
			'PL Kijów'                 => array( 'in Kijów', 'pl', array( 'kiew' => true ) ),
			'PL Kijowie (locative)'    => array( 'in Kijowie', 'pl', array( 'kiew' => true ) ),
			'PL Gdańsk as Danzig'      => array( 'in Gdańsk', 'pl', array( 'danzig' => true ) ),
			'CS Praha as Prag'         => array( 'in Praha', 'cs', array( 'prag' => true ) ),
			'unknown place unchanged'  => array( 'Angriff in Donezk', 'de', array( 'donezk' => true ) ),
		);
	}

	/**
	 * @dataProvider provider_spellings
	 *
	 * @param string              $text     Headline or text.
	 * @param string              $lang     Language of the text.
	 * @param array<string,true>  $expected Canonical place keys.
	 */
	public function test_place_spellings_map_to_one_canonical_key( string $text, string $lang, array $expected ): void {
		$this->assertSame( $expected, EventMatcher::places( $text, $lang ) );
	}

	public function test_one_place_has_the_same_key_in_every_language(): void {
		$de = EventMatcher::places( 'Angriff in Kiew', 'de' );
		$this->assertSame( $de, EventMatcher::places( 'Attack in Kyiv', 'en' ) );
		$this->assertSame( $de, EventMatcher::places( 'in Київ', 'uk' ) );
		$this->assertSame( $de, EventMatcher::places( 'in Kijów', 'pl' ) );
	}

	public function test_articles_writing_one_place_differently_form_one_event(): void {
		$kiew = self::kiew_attack();
		$kyjiw = self::article(
			'b',
			'Zwei Tote und 20 Verletzte bei Angriff in Kyjiw',
			'Bei dem Angriff in Kyjiw wurden zwei Menschen getötet und 20 verletzt. Die Behörden meldeten Einschläge in mehreren Bezirken der Stadt.'
		);
		$m = new EventMatcher();
		$this->assertTrue( $m->places_compatible( $kiew, $kyjiw ) );
		$this->assertTrue( $m->same_event( $kiew, $kyjiw ) );
		$this->assertCount( 1, $m->grouping( array( $kiew, $kyjiw ) ) );
	}

	public function test_different_places_stay_separate(): void {
		$m     = new EventMatcher();
		$kiew  = self::kiew_attack();
		$same  = 'Bei dem Angriff in %s wurden zwei Menschen getötet und 20 verletzt. Die Behörden meldeten Einschläge in mehreren Bezirken der Stadt.';
		$title = 'Zwei Tote und 20 Verletzte bei Angriff in %s';
		foreach ( array( 'Donezk', 'Charkiw', 'München' ) as $other ) {
			$article = self::article( 'x', sprintf( $title, $other ), sprintf( $same, $other ) );
			$this->assertFalse( $m->places_compatible( $kiew, $article ), $other );
			$this->assertFalse( $m->same_event( $kiew, $article ), $other );
			$this->assertCount( 2, $m->grouping( array( $kiew, $article ) ), $other );
		}
	}

	public function test_a_known_spelling_does_not_swallow_other_places(): void {
		$this->assertSame(
			array(
				'kiew'   => true,
				'donezk' => true,
			),
			EventMatcher::places( 'Angriff in Kiew und in Donezk', 'de' )
		);
	}
}
