<?php
/**
 * Breaking-news rules, same cases as in PersonalNewsHost (tests/test_short_updates.py).
 *
 * @package Factchecker
 */

use Factchecker\Breaking\Detector;
use Factchecker\Breaking\Headline;
use Factchecker\Check\Checker;
use Factchecker\Publish\Renderer;
use Factchecker\Publish\Publisher;
use PHPUnit\Framework\TestCase;

final class BreakingTest extends TestCase {

	private const NOW   = 1800000000;
	private const TITLE = 'Hauseinsturz in New York: Mindestens acht Tote';

	private static function article( string $title, string $text, string $publisher, int $minutes_ago = 10, int $source = 1 ): array {
		$t = self::NOW - $minutes_ago * 60;
		return array(
			'title'         => $title,
			'text'          => $text,
			'publisher'     => $publisher,
			'source_id'     => $source,
			'published_at'  => $t,
			'first_seen_at' => $t,
		);
	}

	private static function reason( array $articles, array $settings = array() ): string {
		return Detector::assess( $articles, Detector::settings( $settings ), self::NOW )[0];
	}

	private static function a(): array {
		return self::article( self::TITLE, 'In New York ist ein Wohnhaus eingestürzt. Mindestens acht Menschen kamen ums Leben.', 'orf.at' );
	}

	private static function b(): array {
		return self::article( self::TITLE, 'Ein Wohnhaus in New York ist eingestürzt. Die Feuerwehr sucht nach Verschütteten.', 'derstandard.at', 10, 2 );
	}

	public function test_serious_event_confirmed_by_two_media(): void {
		$this->assertSame( array( 'severe', 2 ), Detector::assess( array( self::a(), self::b() ), Detector::settings( array() ), self::NOW ) );
	}

	public function test_single_medium_is_not_enough(): void {
		$this->assertSame( '', self::reason( array( self::a() ) ) );
	}

	public function test_marker_or_breaking_feed_needs_one_medium(): void {
		$this->assertSame( 'marked', self::reason( array( self::article( 'Eilmeldung: Nationalrat beschließt Budget', 'Der Nationalrat hat das Budget beschlossen.', 'orf.at' ) ) ) );
		$this->assertSame( 'marked', self::reason( array( self::article( '+++ Regierung tritt zurück +++', '', 'orf.at' ) ) ) );
		$feed = self::article( 'Nationalrat beschließt Budget', 'Der Nationalrat hat das Budget beschlossen.', 'sz.de', 10, 7 );
		$this->assertSame( '', self::reason( array( $feed ) ) );
		$this->assertSame( 'marked', self::reason( array( $feed ), array( 'breaking_sources' => array( 7 ) ) ) );
	}

	public function test_sports_and_closures_are_not_breaking(): void {
		$this->assertSame( '', self::reason( array( self::article( 'Salzburg gewinnt Torshow bei Sturm', 'Salzburg gewann 4:3.', 'orf.at' ), self::article( 'Salzburg gewinnt Torshow bei Sturm', 'Salzburg siegte mit 4:3.', 'krone.at' ) ) ) );
		$this->assertSame( '', self::reason( array( self::article( 'Weg zum Wasserfall gesperrt', 'Der Weg ist gesperrt.', 'orf.at' ), self::article( 'Weg zum Wasserfall gesperrt', 'Der Wanderweg bleibt gesperrt.', 'krone.at' ) ) ) );
	}

	public function test_dead_animals_are_not_deaths(): void {
		$this->assertSame( '', self::reason( array( self::article( 'Strafantrag nach Fund von 400 toten Schweinen', '', 'orf.at' ), self::article( 'Strafantrag nach Fund von 400 toten Schweinen', '', 'derstandard.at' ) ) ) );
		$this->assertFalse( Detector::serious( 'Zwei Tauben getötet' ) );
		$this->assertTrue( Detector::serious( 'Mindestens zwei Tote bei Hauseinsturz' ) );
		$this->assertFalse( Detector::serious( 'Energieagentur: Ölversorgung erholt sich erstmals seit Iran-Krieg' ) );
	}

	public function test_commemoration_is_not_breaking(): void {
		$titles = array(
			'Magdeburg gedenkt der Opfer des Weihnachtsmarkt-Anschlags vor zwei Jahren',
			'Zweiter Jahrestag des Anschlags: Trauerfeier in Magdeburg',
			'Zwei Jahre nach dem Attentat: Wie die Stadt sich erinnert',
			'Magdeburg remembers victims of the Christmas market attack two years on',
			'Anniversary of the shooting: memorial service held',
			'Un an après l\'attentat, hommage aux victimes à Strasbourg',
			'Il y a deux ans, l\'attentat de Nice: la ville commémore les victimes',
		);
		foreach ( $titles as $t ) {
			$this->assertFalse( Detector::serious( $t ), $t );
			$this->assertSame( '', self::reason( array( self::article( $t, 'Die Stadt gedenkt.', 'orf.at' ), self::article( $t, 'Gedenken in der Stadt.', 'derstandard.at', 10, 2 ) ) ), $t );
		}
		$this->assertSame( '', self::reason( array( self::article( 'Zehn Jahre nach dem Rücktritt: Kanzler tritt zurück', '', 'orf.at' ), self::article( 'Zehn Jahre nach dem Rücktritt: Kanzler tritt zurück', '', 'krone.at' ) ) ) );
	}

	public function test_current_attack_stays_breaking(): void {
		foreach ( array( 'Weihnachtsmarkt-Anschlag: Mehrere Tote', 'Attack at Christmas market: several dead', 'Attentat à Strasbourg: plusieurs morts, explosion' ) as $t ) {
			$this->assertTrue( Detector::serious( $t ) || preg_match( Detector::SERIOUS, $t ) === 1, $t );
			$this->assertSame( 'severe', self::reason( array( self::article( $t, 'Es gab einen Anschlag.', 'orf.at' ), self::article( $t, 'Ein Anschlag.', 'derstandard.at', 10, 2 ) ) ), $t );
		}
	}

	public function test_top_office_change(): void {
		$this->assertSame( 'office', self::reason( array( self::article( 'Nvidia-Chef Huang tritt zurück', 'Jensen Huang tritt als Chef von Nvidia zurück.', 'orf.at' ), self::article( 'Nvidia-Chef Huang tritt zurück', 'Der Nvidia-Chef ist zurückgetreten.', 'krone.at' ) ) ) );
	}

	public function test_death_words_can_be_extended_without_an_office(): void {
		$articles = array(
			self::article( 'Schauspieler Peter X ist verstorben', 'Der Schauspieler starb im Alter von 80 Jahren.', 'orf.at' ),
			self::article( 'Schauspieler Peter X ist verstorben', 'Der Schauspieler starb in Wien.', 'derstandard.at', 10, 2 ),
		);
		$this->assertSame( '', self::reason( $articles ), 'verstorben alone is not a death word by default' );
		$this->assertSame( 'severe', self::reason( $articles, array( 'death_words' => Detector::DEFAULT_DEATHS . "\nverstorben\ngestorben" ) ) );
	}

	public function test_prominent_rule_can_take_extra_roles(): void {
		$articles = array(
			self::article( 'Schauspielerin Maria X gestorben', '', 'orf.at' ),
			self::article( 'Schauspielerin Maria X gestorben', '', 'derstandard.at', 10, 2 ),
		);
		$this->assertSame( '', self::reason( $articles ), 'a role is no top office by default' );
		$this->assertSame( 'office', self::reason( $articles, array( 'prominent_words' => "Schauspieler*\nSänger*\nSportler*" ) ) );
	}

	public function test_marked_words_can_be_changed(): void {
		$article = self::article( 'Blitzmeldung: Budget beschlossen', '', 'orf.at' );
		$this->assertSame( '', self::reason( array( $article ) ) );
		$this->assertSame( 'marked', self::reason( array( $article ), array( 'marked_words' => 'blitzmeldung' ) ) );
	}

	public function test_empty_lists_turn_the_rule_off(): void {
		$this->assertSame( 'severe', self::reason( array( self::a(), self::b() ) ) );
		$this->assertSame( '', self::reason( array( self::a(), self::b() ), array( 'death_words' => '', 'serious_words' => '' ) ) );
	}

	public function test_keyword_pattern_handles_wildcards_and_boundaries(): void {
		$pattern = Detector::keyword_pattern( "Grazer*\n+++\nist tot" );
		$this->assertSame( 1, preg_match( $pattern, 'Grazer Polizei' ) );
		$this->assertSame( 0, preg_match( $pattern, 'ÖBBler' ) );
		$this->assertSame( 1, preg_match( $pattern, '+++ Eilmeldung' ) );
		$this->assertSame( 1, preg_match( $pattern, 'Der Mann ist tot' ) );
		$this->assertSame( '', Detector::keyword_pattern( "\n * \n" ) );
	}

	public function test_region_rule_needs_urgency_and_can_be_changed(): void {
		$x = self::article( 'Russland droht Wien mit Vergeltung', 'Russland droht Österreich wegen der Ausweisung von Diplomaten.', 'orf.at' );
		$y = self::article( 'Russland droht Wien mit Vergeltung', 'Moskau droht Wien nach Ausweisungen mit Konsequenzen.', 'derstandard.at' );
		$this->assertSame( 'regional', self::reason( array( $x, $y ) ) );
		$this->assertSame( '', self::reason( array( $x, $y ), array( 'region' => '' ) ) );
		$this->assertSame( '', self::reason( array( $x, $y ), array( 'region' => "Bayern\nMünchen*" ) ) );
		$m = self::article( 'Unwetter: Münchner Feuerwehr im Großeinsatz', 'In München ...', 'br.de' );
		$n = self::article( 'Unwetter: Münchner Feuerwehr im Großeinsatz', 'Die Feuerwehr in München ...', 'sz.de' );
		$this->assertSame( 'regional', self::reason( array( $m, $n ), array( 'region' => "Bayern\nMünchen*\nMünchner*" ) ) );
		$this->assertSame( 'regional', self::reason( array( self::article( 'ÖVP droht mit Koalitionsbruch', '', 'orf.at' ), self::article( 'ÖVP droht mit Koalitionsbruch', '', 'krone.at' ) ) ) );
		$this->assertSame( '', self::reason( array( self::article( 'Zuwanderung nach Österreich gesunken', '', 'orf.at' ), self::article( 'Zuwanderung nach Österreich gesunken', '', 'krone.at' ) ) ) );
	}

	public function test_old_or_stale_events_are_ignored(): void {
		$old = self::a();
		$old['published_at'] = self::NOW - 4 * HOUR_IN_SECONDS;
		$old['first_seen_at'] = $old['published_at'];
		$this->assertSame( '', self::reason( array( $old, self::b() ) ) );
		$this->assertSame( '', self::reason( array( self::article( self::TITLE, '', 'orf.at', 120 ), self::article( self::TITLE, '', 'krone.at', 120 ) ) ) );
	}

	public function test_select_applies_brakes_and_prefers_marked(): void {
		$s = Detector::settings( array() );
		$c = array(
			array( 'id' => 1, 'headline' => self::TITLE, 'reason' => 'severe', 'count' => 3, 'newest' => self::NOW ),
			array( 'id' => 2, 'headline' => 'Eilmeldung: Budget beschlossen', 'reason' => 'marked', 'count' => 1, 'newest' => self::NOW - 60 ),
		);
		$this->assertSame( 2, Detector::select( $c, array(), 0, $s, self::NOW )['id'] );
		$this->assertNull( Detector::select( $c, array(), 6, $s, self::NOW ), 'daily limit' );
		$this->assertNull( Detector::select( $c, array( array( 'headline' => 'x', 'at' => self::NOW - 600 ) ), 1, $s, self::NOW ), 'interval' );
		$recent = array( array( 'headline' => 'Eilmeldung: Budget beschlossen!', 'at' => self::NOW - 3600 ) );
		$this->assertSame( 1, Detector::select( $c, $recent, 1, $s, self::NOW )['id'], 'similar headline skipped' );
	}

	public function test_region_pattern(): void {
		$p = Detector::region_pattern( "Graz*\nÖBB\n\n*" );
		$this->assertSame( 1, preg_match( $p, 'Grazer Polizei' ) );
		$this->assertSame( 1, preg_match( $p, 'Zug der ÖBB entgleist' ) );
		$this->assertSame( 0, preg_match( $p, 'ÖBBler' ) );
		$this->assertSame( '', Detector::region_pattern( "\n " ) );
	}

	public function test_breaking_event_is_published_at_once(): void {
		$event = array(
			'publisher_count' => 1,
			'rating'          => '',
			'status'          => 'new',
			'article_count'   => 1,
		);
		$this->assertSame( 'skip', Publisher::decide( $event, array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( array( 'breaking' => true ) + $event, array(), 'after_check', 2, 'h', self::NOW ) );
	}

	public function test_title_drops_breaking_markers(): void {
		$this->assertSame( 'Landesregierung tritt zurück', Publisher::title( 'Eilmeldung: Landesregierung tritt zurück' ) );
		$this->assertSame( 'Regierung tritt zurück', Publisher::title( '+++ Regierung tritt zurück +++' ) );
		$this->assertSame( 'Gold für Österreich', Publisher::title( 'Breaking News – Gold für Österreich' ) );
		$this->assertSame( 'Eilverfahren gestartet', Publisher::title( 'Eilverfahren gestartet' ) );
		$this->assertSame( '+++', Publisher::title( '+++' ) );
	}

	public function test_old_event_with_one_new_report_is_not_breaking(): void {
		$old = self::article( 'Eilmeldung: Explosion in Fabrik', 'Eine Explosion erschütterte die Fabrik.', 'orf.at', 2 * 24 * 60 );
		$new = self::article( 'Explosion in Fabrik: neue Details', 'Neue Details zur Explosion.', 'derstandard.at', 5, 2 );
		$this->assertSame( '', self::reason( array( $old, $new ) ) );
		$this->assertSame( 'marked', self::reason( array( $old, $new ), array( 'max_age_hours' => 72, 'freshness_minutes' => 60 ) ) );
	}

	public function test_time_windows_are_clamped(): void {
		$s = Detector::settings( array( 'max_age_hours' => 0, 'display_hours' => 999 ) );
		$this->assertSame( 1, $s['max_age_hours'] );
		$this->assertSame( 72, $s['display_hours'] );
	}

	public function test_provisional_headline_names_the_heaviest_core(): void {
		$old   = 'Bahn rechnet nach ICE-Unfall mit tagelangen Reparaturen';
		$dead  = 'Zwei Tote: Bahn rechnet nach ICE-Unfall mit tagelangen Reparaturen';
		$clean = 'ICE-Unfall bei Potsdam: Zwei Tote';
		$this->assertSame( $dead, Headline::pick( array( $old, $dead ) ), 'deaths before consequences' );
		$this->assertSame( $clean, Headline::pick( array( $old, $dead, $clean ) ), 'fewer consequence words win a tie' );
		$this->assertSame( 'Kurz: Tote', Headline::pick( array( 'Lange Überschrift: Tote bei Unfall', 'Kurz: Tote' ) ), 'shorter wins on a tie' );
		$this->assertSame( 'Drei Verletzte bei Brand', Headline::pick( array( 'Brand: Sperrung der A1', 'Drei Verletzte bei Brand' ) ), 'injured before damage' );
		$this->assertSame( 'Erste Meldung', Headline::pick( array( 'Erste Meldung', 'Zweite Meldung' ), 'Erste Meldung' ), 'no core: fallback' );
		$this->assertSame( 'x', Headline::pick( array( 'Zwei Tauben getötet' ), 'x' ), 'animals are no core' );
	}

	public function test_foreign_headline_is_translated_before_publishing(): void {
		$articles = array(
			array( 'title' => 'Russia to transport passengers to Crimea by ferry after attack, two dead', 'language' => 'en' ),
			array( 'title' => 'Ukraine hits Crimean bridge, two dead', 'language' => 'en' ),
		);
		$calls    = 0;
		$result   = Headline::localized(
			$articles,
			'de',
			$articles[0]['title'],
			static function ( string $title ) use ( &$calls ): string {
				++$calls;
				return 'Zwei Tote nach Angriff auf Krim-Brücke';
			}
		);
		$this->assertSame( 'Zwei Tote nach Angriff auf Krim-Brücke', $result['title'] );
		$this->assertTrue( $result['translated'] );
		$this->assertSame( 1, $calls );
	}

	public function test_headline_in_target_language_needs_no_translation(): void {
		$articles = array(
			array( 'title' => 'Ukraine hits Crimean bridge, two dead', 'language' => 'en' ),
			array( 'title' => 'Zwei Tote nach Angriff auf Krim-Brücke', 'language' => 'de' ),
		);
		$result   = Headline::localized( $articles, 'de', $articles[0]['title'], static function (): string {
			throw new RuntimeException( 'no call expected' );
		} );
		$this->assertSame( 'Zwei Tote nach Angriff auf Krim-Brücke', $result['title'] );
		$this->assertFalse( $result['translated'] );
	}

	public function test_failed_translation_holds_the_post_back(): void {
		$articles = array( array( 'title' => 'Two dead after bridge attack', 'language' => 'en' ) );
		$this->assertSame( '', Headline::localized( $articles, 'de', $articles[0]['title'], static fn(): string => '' )['title'] );
		$this->assertSame( '', Headline::localized( $articles, 'de', $articles[0]['title'], null )['title'] );
		$this->assertSame( 'Two dead after bridge attack', Headline::localized( $articles, 'en', $articles[0]['title'], null )['title'], 'same language: no translation' );
	}

	public function test_prompt_asks_for_the_event_before_its_consequences(): void {
		$this->assertStringContainsString( 'naming first what happened', Checker::SYSTEM );
		$this->assertStringContainsString( 'the most serious first', Checker::SYSTEM );
	}

	public function test_preliminary_headline_is_marked_until_checked(): void {
		$this->assertSame( 'Preliminary headline, check in progress.', Renderer::status_line( array( 'status' => 'new', 'rating' => '', 'breaking' => true ) ) );
		$this->assertSame( 'Check in progress.', Renderer::status_line( array( 'status' => 'new', 'rating' => '' ) ) );
	}

	public function test_ticker_marks_are_removed(): void {
		$this->assertSame( "Lybia Observer, 'Saddam Haftar nominato comandante supremo al posto del padre'", Headline::clean( "++ Lybia Observer, 'Saddam Haftar nominato comandante supremo al posto del padre' ++" ) );
		$this->assertSame( 'Zwei Tote nach Unfall', Headline::clean( 'EILMELDUNG: Zwei Tote nach Unfall' ) );
		$this->assertSame( 'Zwei Tote nach Unfall', Headline::clean( '+++ LIVE: Zwei Tote nach Unfall +++' ) );
		$this->assertSame( 'Ein Zug – zwei Welten', Headline::clean( 'Ein Zug – zwei Welten' ) );
		$this->assertSame( '++', Headline::clean( '++' ), 'nothing left: keep it' );
	}

	public function test_italian_ticker_is_translated_without_ticker_marks(): void {
		$articles = array( array( 'title' => "++ Lybia Observer, 'Saddam Haftar nominato comandante supremo' ++", 'language' => 'it' ) );
		$seen     = '';
		$result   = Headline::localized( $articles, 'de', $articles[0]['title'], static function ( string $title ) use ( &$seen ): string {
			$seen = $title;
			return 'Saddam Haftar wird Oberbefehlshaber';
		} );
		$this->assertSame( "Lybia Observer, 'Saddam Haftar nominato comandante supremo'", $seen );
		$this->assertSame( 'Saddam Haftar wird Oberbefehlshaber', $result['title'] );
	}

	public function test_french_title_is_translated_for_any_source_language(): void {
		$fr       = 'En Thaïlande, une enquête ouverte pour traite d’êtres humains après la découverte de 240 migrants sur des îles au large de la province de Krabi';
		$articles = array( array( 'title' => $fr, 'language' => 'fr' ) );
		$result   = Headline::localized( $articles, 'de', $fr, static fn( string $t ): string => 'Thailand: Ermittlungen wegen Menschenhandels nach Fund von 240 Migranten' );
		$this->assertTrue( $result['translated'] );
		$this->assertStringStartsWith( 'Thailand', $result['title'] );
		$this->assertSame( '', Headline::localized( $articles, 'de', $fr, static fn(): string => '' )['title'], 'no translation: not published' );
	}

	public function test_report_in_target_language_is_taken_even_without_a_core(): void {
		$articles = array(
			array( 'title' => 'Ukraine opens talks', 'language' => 'en' ),
			array( 'title' => '++ Ukraine nimmt Gespräche auf ++', 'language' => 'de' ),
		);
		$result   = Headline::localized( $articles, 'de', $articles[0]['title'], static function (): string {
			throw new RuntimeException( 'no call expected' );
		} );
		$this->assertSame( 'Ukraine nimmt Gespräche auf', $result['title'] );
	}

	public function test_foreign_headline_is_detected_and_never_used_for_a_post(): void {
		$articles = array(
			array( 'title' => 'En Thaïlande, une enquête', 'language' => 'fr' ),
			array( 'title' => 'Thailand: Ermittlungen', 'language' => 'de' ),
		);
		$this->assertTrue( Headline::is_foreign( '++ En Thaïlande, une enquête ++', $articles, 'de' ) );
		$this->assertFalse( Headline::is_foreign( 'Thailand: Ermittlungen', $articles, 'de' ) );
		$this->assertFalse( Headline::is_foreign( 'Thailand: Menschenhandel untersucht', $articles, 'de' ), 'a translation matches no report' );
	}

	public function test_translator_stops_after_the_limit(): void {
		$calls = 5;
		$this->assertSame( '', ( Headline::translator( 'de', 5, $calls ) )( 'Two dead' ) );
		$this->assertSame( 5, $calls );
	}
}
