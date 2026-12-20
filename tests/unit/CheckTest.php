<?php

namespace Factchecker\Tests;

use Factchecker\AI\AiException;
use Factchecker\Check\Checker;
use Factchecker\Check\Conflicts;
use Factchecker\Check\Rating;
use PHPUnit\Framework\TestCase;

final class CheckTest extends TestCase {

	private static function source( string $id, string $title, string $text, string $host = 'example.org', bool $secured = false ): array {
		return array( 'id' => $id, 'title' => $title, 'text' => $text, 'publisher' => $host, 'secured' => $secured );
	}

	private static function members(): array {
		return array(
			self::source( 'a', 'Zugunglück in München: Zehn Menschen verletzt', 'Bei dem Zugunglück wurden zehn Menschen verletzt. Die Polizei ermittelt zur Ursache.' ),
			self::source( 'b', 'Zugunglück in München: Zehn Menschen verletzt – Strecke gesperrt', 'Bei dem Zugunglück wurden zehn Menschen verletzt. Die Bahnstrecke bleibt bis zum Abend gesperrt.', 'second.org' ),
		);
	}

	public function test_counter_disagreement_is_found(): void {
		[ $a, $b ]  = self::members();
		$this->assertSame( array(), Conflicts::numeric( array( $a, $b ) ) );
		$b['title'] = str_replace( 'Zehn', 'Zwölf', $b['title'] );
		$b['text']  = str_replace( 'zehn', 'zwölf', $b['text'] );
		$conflicts  = Conflicts::numeric( array( $a, $b ) );
		$this->assertSame( 'injured', $conflicts[0]['metric'] );
		$this->assertSame( array( '10', '12' ), array_column( $conflicts[0]['values'], 'value' ) );
	}

	public function test_negation_and_uncertainty_are_found(): void {
		$title = 'Ermittlungen nach Zwischenfall in München dauern an';
		foreach ( array(
			array( 'Die Polizei bestätigt eine Sperre der gesamten Bahnstrecke.', 'Die Polizei bestätigt keine Sperre der gesamten Bahnstrecke.', 'negation' ),
			array( 'Das Feuer wurde durch einen technischen Defekt verursacht.', 'Das Feuer wurde möglicherweise durch einen technischen Defekt verursacht.', 'uncertainty' ),
		) as [ $first, $second, $kind ] ) {
			$found = Conflicts::wording( array( self::source( 'a', $title, $first ), self::source( 'b', $title, $second, 'second.org' ) ) );
			$this->assertSame( $kind, $found[0]['kind'] ?? null, $kind );
		}
		$this->assertSame( array(), Conflicts::wording( self::members() ) );
	}

	public function test_copied_agency_text_counts_once(): void {
		$apa   = 'Ein Großbrand in einer Lagerhalle in Graz-Puntigam hat am Samstagabend einen Großeinsatz der Feuerwehr ausgelöst. Über hundert Kräfte waren im Einsatz, verletzt wurde niemand. Die Ursache ist noch unklar, die Polizei ermittelt.';
		$other = 'In Puntigam stand am Abend eine Halle in Flammen. Laut Feuerwehr gab es keine Verletzten, die Löscharbeiten dauerten bis in die Nacht.';
		$c     = Conflicts::independence(
			array(
				self::source( 'a', 'Großbrand in Graz', $apa, 'krone.at' ),
				self::source( 'b', 'Großbrand in Graz-Puntigam', $apa . ' Mehr in Kürze.', 'heute.at' ),
				self::source( 'c', 'Halle in Graz brannte', $other, 'orf.at' ),
			)
		);
		$this->assertSame( $c['a'], $c['b'] );
		$this->assertNotSame( $c['a'], $c['c'] );
	}

	public function test_quotes_must_be_verbatim(): void {
		[ $a ] = self::members();
		$this->assertTrue( Checker::quote_found( 'Bei dem Zugunglück wurden zehn Menschen verletzt.', $a ) );
		$this->assertTrue( Checker::quote_found( 'bei dem  Zugunglück wurden zehn Menschen verletzt', $a ) );
		$this->assertFalse( Checker::quote_found( 'Bei dem Zugunglück wurden elf Menschen verletzt.', $a ) );
		$this->assertFalse( Checker::quote_found( 'zehn', $a ) );
		$quoted = self::source( 'q', 'X', 'Der Minister sagte: „Wir prüfen das genau.“' );
		$this->assertTrue( Checker::quote_found( 'Der Minister sagte: "Wir prüfen das genau."', $quoted ) );
	}

	public function test_claim_ratings(): void {
		$clusters = array( 'a' => 1, 'b' => 2, 'c' => 2, 'p' => 3 );
		$secured  = array( 'p' => true );
		$claim    = static fn( string $kind, array $ev ): array => array( 'kind' => $kind, 'evidence' => array_map( static fn( $e ) => array( 'source_id' => $e[0], 'stance' => $e[1], 'quote' => 'x' ), $ev ) );
		$this->assertSame( 'multiple', Rating::claim( $claim( 'tatsache', array( array( 'a', 'stuetzt' ), array( 'b', 'stuetzt' ) ) ), $clusters, $secured )['rating'] );
		$this->assertSame( 'single', Rating::claim( $claim( 'tatsache', array( array( 'b', 'stuetzt' ), array( 'c', 'stuetzt' ) ) ), $clusters, $secured )['rating'] );
		$this->assertSame( 'contradictory', Rating::claim( $claim( 'tatsache', array( array( 'a', 'stuetzt' ), array( 'b', 'widerspricht' ) ) ), $clusters, $secured )['rating'] );
		$this->assertSame( 'unverifiable', Rating::claim( $claim( 'meinung', array( array( 'a', 'stuetzt' ), array( 'b', 'stuetzt' ) ) ), $clusters, $secured )['rating'] );
		$official = Rating::claim( $claim( 'tatsache', array( array( 'p', 'stuetzt' ), array( 'a', 'widerspricht' ) ) ), $clusters, $secured );
		$this->assertSame( 'official', $official['rating'] );
		$this->assertSame( array( 'contradicts_secured' ), $official['flags'] );
		$against = Rating::claim( $claim( 'tatsache', array( array( 'a', 'stuetzt' ), array( 'p', 'widerspricht' ) ) ), $clusters, $secured );
		$this->assertSame( array( 'contradictory', array( 'contradicted_by_secured' ) ), array( $against['rating'], $against['flags'] ) );
	}

	public function test_event_rating(): void {
		$r = static fn( string ...$x ) => array_map( static fn( $v ) => array( 'rating' => $v ), $x );
		$this->assertSame( 'multiple', Rating::event( $r( 'multiple', 'official', 'unverifiable' ), false ) );
		$this->assertSame( 'single', Rating::event( $r( 'multiple', 'single' ), false ) );
		$this->assertSame( 'contradictory', Rating::event( $r( 'multiple', 'contradictory' ), false ) );
		$this->assertSame( 'contradictory', Rating::event( $r( 'multiple' ), true ) );
		$this->assertSame( 'official', Rating::event( $r( 'official', 'unverifiable' ), false ) );
		$this->assertSame( 'unverifiable', Rating::event( $r( 'unverifiable' ), false ) );
	}

	private static function answer( string $quote_b ): array {
		return array(
			'summary'         => 'Bei einem Zugunglück in München wurden zehn Menschen verletzt.',
			'claims'          => array(
				array(
					'claim'   => 'Zehn Menschen wurden verletzt.',
					'kind'    => 'fact',
					'evidence' => array(
						array( 'source' => 'Q1', 'stance' => 'supports', 'quote' => 'Bei dem Zugunglück wurden zehn Menschen verletzt.' ),
						array( 'source' => 'Q2', 'stance' => 'supports', 'quote' => $quote_b ),
					),
				),
				array(
					'claim'   => 'Die Strecke ist bis zum Abend gesperrt.',
					'kind'    => 'fact',
					'evidence' => array(
						array( 'source' => 'Q1', 'stance' => 'not_mentioned', 'quote' => '' ),
						array( 'source' => 'Q2', 'stance' => 'supports', 'quote' => 'Die Bahnstrecke bleibt bis zum Abend gesperrt.' ),
					),
				),
			),
		);
	}

	public function test_check_returns_translated_title(): void {
		$answer          = self::answer( 'Bei dem Zugunglück wurden zehn Menschen verletzt.' );
		$answer['title'] = 'Zugunglück mit zehn Verletzten';
		$result          = Checker::check( new ArrayProvider( array( $answer ) ), self::members(), array(), 'short', 'German' );
		$this->assertSame( 'Zugunglück mit zehn Verletzten', $result['title'] );
		$this->assertContains( 'title', Checker::schema()['required'] );
	}

	public function test_check_verifies_quotes_with_one_correction_round(): void {
		$provider = new ArrayProvider( array( self::answer( 'Zehn Personen erlitten Verletzungen.' ), self::answer( 'Bei dem Zugunglück wurden zehn Menschen verletzt.' ) ) );
		$result   = Checker::check( $provider, self::members() );
		$this->assertStringContainsString( 'Q2: Zehn Personen erlitten Verletzungen.', $provider->prompts[1] );
		$this->assertSame( 'checked', $result['status'] );
		$this->assertSame( 2, $result['rounds'] );
		$this->assertSame( array( 'multiple', 'single' ), array_column( $result['claims'], 'rating' ) );
		$this->assertSame( 'single', $result['rating'] );
	}

	public function test_check_is_held_when_quotes_stay_wrong(): void {
		$bad    = self::answer( 'Zehn Personen erlitten Verletzungen.' );
		$result = Checker::check( new ArrayProvider( array( $bad, $bad ) ), self::members() );
		$this->assertSame( 'held', $result['status'] );
		$this->assertSame( 'Zehn Personen erlitten Verletzungen.', $result['failed'][0]['quote'] );
	}

	public function test_check_reports_unreachable_model(): void {
		$result = Checker::check( new ArrayProvider( array( new AiException( 'weg' ) ) ), self::members() );
		$this->assertSame( array( 'error', 'weg' ), array( $result['status'], $result['error'] ) );
	}

	public function test_prompt_lists_sources_with_ids(): void {
		$prompt = Checker::prompt( self::members() );
		$this->assertStringContainsString( "Q1 (example.org)\nHeadline: Zugunglück in München", $prompt );
		$this->assertStringContainsString( 'Q2 (second.org)', $prompt );
	}
}

final class ArrayProvider implements \Factchecker\AI\Provider {
	public array $prompts = array();
	public function __construct( private array $answers ) {}
	public static function id(): string {
		return 'array';
	}
	public static function label(): string {
		return 'Array';
	}
	public static function fields(): array {
		return array();
	}
	public function complete( string $system, string $user, array $schema ): array {
		$this->prompts[] = $user;
		$answer          = array_shift( $this->answers );
		if ( $answer instanceof AiException ) {
			throw $answer;
		}
		return $answer;
	}
	public function test(): string {
		return 'ok';
	}
}
