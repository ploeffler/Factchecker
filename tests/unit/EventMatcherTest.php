<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\EventMatcher;
use Factchecker\Grouping\Text;
use PHPUnit\Framework\TestCase;

/**
 * Cases ported from PersonalNewsHost tests/test_editorial_pipeline.py and
 * tests/test_llm_pair_judge.py.
 */
final class EventMatcherTest extends TestCase {

	private const NOW = 1800000000;

	private static function article( string $id, string $title, string $text = '', string $host = 'example.org', int $minutes_ago = 10 ): array {
		$t = self::NOW - $minutes_ago * 60;
		return array(
			'id'            => $id,
			'title'         => $title,
			'text'          => '' === $text ? $title . '.' : $text,
			'publisher'     => $host,
			'published_at'  => $t,
			'first_seen_at' => $t,
		);
	}

	private static function members(): array {
		return array(
			self::article( 'a', 'Zugunglück in München: Zehn Menschen verletzt', 'Bei dem Zugunglück wurden zehn Menschen verletzt. Die Polizei ermittelt zur Ursache.' ),
			self::article( 'b', 'Zugunglück in München: Zehn Menschen verletzt – Strecke gesperrt', 'Bei dem Zugunglück wurden zehn Menschen verletzt. Die Bahnstrecke bleibt bis zum Abend gesperrt.', 'second.org' ),
		);
	}

	public function test_same_headline_with_addition_is_grouped(): void {
		[ $a, $b ] = self::members();
		$this->assertTrue( ( new EventMatcher() )->same_event( $a, $b ) );
	}

	public function test_distinct_places_and_broad_topics_are_not_grouped(): void {
		$m         = new EventMatcher();
		[ $a, $b ] = self::members();
		$b['title'] = str_replace( 'München', 'Berlin', $a['title'] );
		$this->assertFalse( $m->same_event( $a, $b ) );
		$this->assertFalse( $m->same_event( self::article( 'a', 'Trump gewinnt die Wahl' ), self::article( 'b', 'Trump vor Gericht wegen Betrugsvorwurf' ) ) );
	}

	public static function provider_same(): array {
		return array(
			'Niederlande' => array(
				self::article( 'a', 'Niederlande: Regierungskrise eskaliert', 'Die Krise der niederländischen Minderheitsregierung hat sich heute weiter verschärft.', 'orf.at' ),
				self::article( 'b', 'Regierungskrise in den Niederlanden eskaliert', 'Minderheitsregierung könnte in die Brüche gehen, nachdem zwei der drei Parteien für eine Millionärssteuer stimmten.', 'derstandard.at' ),
			),
			'Packerl'     => array(
				self::article( 'a', 'Post stellt deutlich weniger Packerln zu', 'Die Post hat wegen der neuen Abgaben deutlich weniger Pakete aus Drittstaaten zugestellt.', 'orf.at' ),
				self::article( 'b', 'Folgen der neuen Abgaben: Post verschickt viel weniger Packerl', 'Wegen der neuen Abgaben verschickt die Post deutlich weniger Pakete aus Drittstaaten.', 'kleinezeitung.at' ),
			),
			'Washington'  => array(
				self::article( 'a', 'Schüsse in Washington: Ein Toter, mehrere Verletzte', 'In Washington ist bei Schüssen ein Mensch getötet worden.', 'orf.at' ),
				self::article( 'b', 'Ein Toter bei Schüssen in Washington', 'Bei Schüssen in Washington ist ein Mensch getötet worden.', 'derstandard.at' ),
			),
		);
	}

	/**
	 * @dataProvider provider_same
	 */
	public function test_differently_worded_headlines_of_one_event_are_grouped( array $a, array $b ): void {
		$m = new EventMatcher();
		$this->assertTrue( $m->same_event( $a, $b ) );
		$this->assertCount( 1, $m->grouping( array( $a, $b ) ) );
	}

	public static function provider_different(): array {
		return array(
			'Nvidia'     => array(
				self::article( 'a', 'Nvidia-Chef Huang tritt zurück', 'Jensen Huang ist als Vorstandschef von Nvidia zurückgetreten.' ),
				self::article( 'b', 'Nvidia: US-Handelsminister Lutnick unter Druck', 'Handelsminister Lutnick gerät wegen seiner Kontakte unter Druck.', 'second.org' ),
			),
			'Hochwasser' => array(
				self::article( 'a', 'Hochwasser in Kärnten: Straßen gesperrt', 'In Kärnten sind mehrere Straßen nach Starkregen gesperrt.' ),
				self::article( 'b', 'Hochwasser in Tirol: Straßen gesperrt', 'In Tirol sind mehrere Straßen nach Starkregen gesperrt.', 'second.org' ),
			),
		);
	}

	/**
	 * @dataProvider provider_different
	 */
	public function test_shared_subject_with_different_events_stays_separate( array $a, array $b ): void {
		$this->assertFalse( ( new EventMatcher() )->same_event( $a, $b ) );
	}

	public function test_model_yes_merges_only_borderline_pairs_with_compatible_places(): void {
		$huang = self::article( 'a', 'Nvidia-Chef Huang legt alle Ämter zurück', 'Jensen Huang legt alle Ämter bei Nvidia zurück.', 'orf.at' );
		$why   = self::article( 'b', 'Spionage und Affären: Warum Nvidias CEO Jensen Huang zurückgetreten ist', 'Der Nvidia-Chef ist nach der Spionageaffäre zurückgetreten.', 'derstandard.at' );
		$other = self::article( 'c', 'Wetter: Schnee in Tirol', '', 'krone.at' );
		$this->assertFalse( ( new EventMatcher() )->same_event( $huang, $why ) );
		$this->assertTrue( ( new EventMatcher( array( 'a|b' => true ) ) )->same_event( $huang, $why ) );
		$this->assertFalse( ( new EventMatcher( array( 'a|c' => true ) ) )->same_event( $huang, $other ) );
		$k = self::article( 'k', 'Hochwasser in Kärnten: Straßen gesperrt', '', 'orf.at' );
		$t = self::article( 't', 'Straßen gesperrt nach Hochwasser in Tirol', '', 'krone.at' );
		$this->assertFalse( ( new EventMatcher( array( 'k|t' => true ) ) )->same_event( $k, $t ) );
		$late = self::article( 'b', $why['title'], $why['text'], 'derstandard.at', 8 * 60 );
		$this->assertFalse( ( new EventMatcher( array( 'a|b' => true ) ) )->same_event( $huang, $late ) );
	}

	public function test_grouping_requires_every_member_to_match(): void {
		[ $a, $b ] = self::members();
		$c         = self::article( 'c', 'Hochwasser in Tirol: Straßen gesperrt', '', 'third.org' );
		$groups    = ( new EventMatcher() )->grouping( array( $a, $c, $b ) );
		$this->assertCount( 2, $groups );
	}

	public static function provider_sentences(): array {
		return array(
			array( 'Papst Leo XIV. hat in Peru ein Ende der Macho-Mentalität eingemahnt. Er sprach in Lima.', array( 'Papst Leo XIV. hat in Peru ein Ende der Macho-Mentalität eingemahnt.', 'Er sprach in Lima.' ) ),
			array( 'Heute wurden weitere 171 Mio. Euro freigegeben. Das Geld fließt in Leitungen.', array( 'Heute wurden weitere 171 Mio. Euro freigegeben.', 'Das Geld fließt in Leitungen.' ) ),
			array( 'Der Umsatz sank von 93,7 Mio. auf 81,9 Mio. Euro. Die Firma bleibt zuversichtlich.', array( 'Der Umsatz sank von 93,7 Mio. auf 81,9 Mio. Euro.', 'Die Firma bleibt zuversichtlich.' ) ),
			array( 'Von 11. bis 13. Dezember finden Vorträge statt. Der Eintritt ist frei.', array( 'Von 11. bis 13. Dezember finden Vorträge statt.', 'Der Eintritt ist frei.' ) ),
			array( 'Die Räumung beginnt in den St. Pöltner Bezirken. Die Stadt bittet um Geduld.', array( 'Die Räumung beginnt in den St. Pöltner Bezirken.', 'Die Stadt bittet um Geduld.' ) ),
		);
	}

	/**
	 * @dataProvider provider_sentences
	 */
	public function test_sentence_splitting_keeps_abbreviations_ordinals_and_regnal_numbers( string $text, array $expected ): void {
		$this->assertSame( $expected, Text::sentence_units( $text ) );
	}

	public function test_district_cleanup_and_html(): void {
		$this->assertSame( 'Döllach im Bezirk Liezen: Am 26. Oktober ereignete sich ein Verkehrsunfall.', Text::prose( 'Liezen | Döllach. – Am 26. Oktober ereignete sich ein Verkehrsunfall.' ) );
		$this->assertSame( 'Brand & Rauch in Graz', Text::prose( '<p>Brand &amp; Rauch <a href="https://x.at">in Graz</a></p><script>x()</script>' ) );
	}
}
