<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\EventMatcher;
use Factchecker\Grouping\Text;
use PHPUnit\Framework\TestCase;

/**
 * One place has one spelling per language (Kiew, Kyiv, Київ …). Grouping
 * compares canonical keys, so the spellings of one place never split a story
 * into two events, while different places stay apart.
 */
final class PlaceSpellingsTest extends TestCase {

	private const NOW = 1800000000;

	/** Language without a profile: neutral place detection, any script. */
	private const NEUTRAL = 'zz';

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

	private static function attack_in( string $id, string $place, int $minutes_ago = 10 ): array {
		return self::article(
			$id,
			'Zwei Tote und 20 Verletzte bei Angriff in ' . $place,
			'Bei dem Angriff in ' . $place . ' wurden zwei Menschen getötet und 20 verletzt. Die Behörden meldeten Einschläge in mehreren Bezirken der Stadt.',
			'de',
			$minutes_ago
		);
	}

	public static function provider_places(): array {
		$cases = array();
		foreach ( EventMatcher::PLACE_SPELLINGS as $canonical => $spellings ) {
			$cases[ $canonical ] = array( $canonical, $spellings );
		}
		return $cases;
	}

	/**
	 * @dataProvider provider_places
	 *
	 * @param string   $canonical Canonical key of the place.
	 * @param string[] $spellings Its spellings.
	 */
	public function test_each_place_is_found_under_all_its_spellings( string $canonical, array $spellings ): void {
		foreach ( $spellings as $spelling ) {
			$this->assertSame( $canonical, EventMatcher::canonical_place( $spelling ), $spelling );
			$this->assertSame(
				array( $canonical => true ),
				EventMatcher::places( 'in ' . $spelling, self::NEUTRAL ),
				$spelling
			);
		}
	}

	public function test_table_has_no_spelling_under_two_places(): void {
		$seen = array();
		foreach ( EventMatcher::PLACE_SPELLINGS as $canonical => $spellings ) {
			$this->assertSame( $canonical, Text::fold( $canonical ), $canonical );
			$this->assertNotContains( $canonical, $spellings, $canonical );
			foreach ( $spellings as $spelling ) {
				$folded = Text::fold( $spelling );
				$this->assertArrayNotHasKey( $folded, $seen, $spelling . ' ist doppelt zugeordnet' );
				$seen[ $folded ] = $canonical;
			}
		}
	}

	public function test_kiew_is_listed_in_german_english_russian_polish_and_cyrillic(): void {
		$keys = array();
		foreach ( array( 'Kiew', 'Kyjiw', 'Kyiv', 'Kiev', 'Kijów', 'Київ', 'Киев' ) as $spelling ) {
			$keys[ $spelling ] = EventMatcher::canonical_place( $spelling );
		}
		$this->assertSame( array( 'kiew' ), array_values( array_unique( $keys ) ) );
		$this->assertSame(
			array(
				'kiew'   => true,
				'donezk' => true,
			),
			EventMatcher::places( 'Angriff in Kiew und in Donezk', 'de' )
		);
	}

	public function test_articles_writing_one_place_differently_form_one_event(): void {
		$kiew  = self::attack_in( 'a', 'Kiew' );
		$kyjiw = self::article(
			'b',
			'Zwei Tote und 20 Verletzte bei Angriff in Kyjiw',
			'Bei dem Angriff in Kyjiw wurden zwei Menschen getötet und 20 verletzt. Die Behörden meldeten Einschläge in mehreren Bezirken der Stadt.'
		);
		$m     = new EventMatcher();
		$this->assertTrue( $m->places_compatible( $kiew, $kyjiw ) );
		$this->assertTrue( $m->same_event( $kiew, $kyjiw ) );
		$this->assertCount( 1, $m->grouping( array( $kiew, $kyjiw ) ) );
	}

	public static function provider_other_places(): array {
		return array(
			'Kiew und Donezk'         => array( 'Kiew', 'Donezk' ),
			'Charkiw und Lwiw'        => array( 'Charkiw', 'Lwiw' ),
			'Moskau und Kiew'         => array( 'Moskau', 'Kiew' ),
			'Wien und Graz'           => array( 'Wien', 'Graz' ),
			'München und Berlin'      => array( 'München', 'Berlin' ),
			'London und Paris'        => array( 'London', 'Paris' ),
			'Rom und Mailand'         => array( 'Rom', 'Mailand' ),
			'Prag und Warschau'       => array( 'Prag', 'Warschau' ),
			'Washington und New York' => array( 'Washington', 'New York' ),
			'Peking und Tokio'        => array( 'Peking', 'Tokio' ),
			'Jerusalem und Tel Aviv'  => array( 'Jerusalem', 'Tel Aviv' ),
			'Gaza und Kairo'          => array( 'Gaza', 'Kairo' ),
		);
	}

	/**
	 * @dataProvider provider_other_places
	 */
	public function test_different_places_stay_separate( string $first, string $second ): void {
		$m = new EventMatcher();
		$a = self::attack_in( 'a', $first );
		$b = self::attack_in( 'b', $second );
		$this->assertNotSame( EventMatcher::canonical_place( $first ), EventMatcher::canonical_place( $second ) );
		$this->assertFalse( $m->places_compatible( $a, $b ) );
		$this->assertFalse( $m->same_event( $a, $b ) );
		$this->assertCount( 2, $m->grouping( array( $a, $b ) ) );
	}

	public function test_unlisted_place_keeps_its_own_key(): void {
		$m = new EventMatcher();
		$this->assertSame( 'kleinkleckersdorf', EventMatcher::canonical_place( 'Kleinkleckersdorf' ) );
		$this->assertFalse( $m->places_compatible( self::attack_in( 'a', 'Kiew' ), self::attack_in( 'b', 'Kleinkleckersdorf' ) ) );
	}
}
