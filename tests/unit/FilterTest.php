<?php

namespace Factchecker\Tests;

use Factchecker\Fetch\FullText;
use Factchecker\Sources\Filter;
use PHPUnit\Framework\TestCase;

final class FilterTest extends TestCase {

	private const NOW = 1000000;

	/**
	 * @param array<string,mixed> $over Overrides.
	 * @return array<string,mixed>
	 */
	private function item( array $over = array() ): array {
		return $over + array(
			'title'     => 'Sturm über Wien',
			'text'      => 'Heftiger Wind am Abend.',
			'sections'  => array( 'Chronik' ),
			'language'  => 'de-AT',
			'published' => self::NOW - 3600,
		);
	}

	private function passes( string $rules, array $item = array() ): bool {
		return Filter::passes( Filter::parse( $rules ), $this->item( $item ), self::NOW );
	}

	public function test_parse_reads_english_and_german_fields_and_skips_junk(): void {
		$rules = Filter::parse( "# Kommentar\nkeyword: Wahl\n-Ressort: Sport\nsprache: de\nage: 7d\n-age: 7d\nunbekannt: x\nohne doppelpunkt\nkeyword:   \n" );
		$this->assertSame(
			array(
				array( 'field' => 'keyword', 'exclude' => false, 'value' => 'Wahl' ),
				array( 'field' => 'section', 'exclude' => true, 'value' => 'Sport' ),
				array( 'field' => 'language', 'exclude' => false, 'value' => 'de' ),
				array( 'field' => 'age', 'exclude' => false, 'value' => '7d' ),
			),
			$rules
		);
	}

	public function test_max_age_units(): void {
		$this->assertSame( 36 * 3600, Filter::max_age( '36h' ) );
		$this->assertSame( 7 * 86400, Filter::max_age( '7d' ) );
		$this->assertSame( 14 * 86400, Filter::max_age( '2w' ) );
		$this->assertSame( 3 * 86400, Filter::max_age( '3' ) );
		$this->assertNull( Filter::max_age( '0d' ) );
		$this->assertNull( Filter::max_age( 'bald' ) );
	}

	public function test_no_rules_pass_everything(): void {
		$this->assertTrue( $this->passes( '' ) );
	}

	public function test_exclude_keyword_is_case_insensitive_in_title_and_text(): void {
		$this->assertFalse( $this->passes( '-keyword: STURM' ) );
		$this->assertFalse( $this->passes( '-keyword: abend' ) );
		$this->assertTrue( $this->passes( '-keyword: Horoskop' ) );
	}

	public function test_include_rules_of_one_kind_are_alternatives(): void {
		$this->assertTrue( $this->passes( "keyword: Wahl\nkeyword: Sturm" ) );
		$this->assertFalse( $this->passes( "keyword: Wahl\nkeyword: Budget" ) );
	}

	public function test_different_kinds_must_all_match(): void {
		$this->assertTrue( $this->passes( "keyword: Sturm\nsection: Chronik" ) );
		$this->assertFalse( $this->passes( "keyword: Sturm\nsection: Politik" ) );
	}

	public function test_exclude_beats_include(): void {
		$this->assertFalse( $this->passes( "keyword: Sturm\n-section: chronik" ) );
	}

	public function test_language_matches_primary_subtag(): void {
		$this->assertTrue( $this->passes( 'language: de' ) );
		$this->assertTrue( $this->passes( 'language: de-CH' ) );
		$this->assertFalse( $this->passes( 'language: en' ) );
		$this->assertFalse( $this->passes( '-language: de' ) );
	}

	public function test_age_limits_only_known_dates(): void {
		$this->assertTrue( $this->passes( 'age: 2h' ) );
		$this->assertFalse( $this->passes( 'age: 1h', array( 'published' => self::NOW - 7200 ) ) );
		$this->assertTrue( $this->passes( 'age: 1h', array( 'published' => 0 ) ) );
	}

	public function test_unknown_section_or_language_is_not_dropped(): void {
		$this->assertTrue( $this->passes( 'section: Politik', array( 'sections' => array() ) ) );
		$this->assertTrue( $this->passes( 'language: en', array( 'language' => '' ) ) );
	}

	public function test_barrier_detection(): void {
		$this->assertSame( 'paywall', FullText::barrier( array( 'article:content_tier' => 'locked' ), '' ) );
		$this->assertSame( 'paywall', FullText::barrier( array(), '<p>Dieser Artikel ist nur für Abonnenten.</p>' ) );
		$this->assertSame( 'consent_or_login', FullText::barrier( array(), '<h1>Wir respektieren Ihre Privatsphäre</h1><p>Bitte Cookies akzeptieren</p>' ) );
		$this->assertSame( 'consent_or_login', FullText::barrier( array(), '<p>Bitte melden Sie sich an</p>' ) );
		$this->assertNull( FullText::barrier( array(), '<p>Ein ganz normaler Text.</p>' ) );
		$this->assertNull( FullText::barrier( array(), '<script>var a="nur für Abonnenten";</script><p>Normal</p>' ) );
	}

	public function test_page_without_headline_match_reports_barrier(): void {
		$html = '<html><head><title>Cookies</title></head><body><p>Bitte Cookies akzeptieren</p></body></html>';
		$this->assertSame( 'consent_or_login', FullText::extract( 'Sturm über Wien', 'https://orf.at/a', 'https://orf.at/a', $html )['status'] );
	}

	public function test_main_element_is_a_text_source(): void {
		$p    = str_repeat( 'Der Sturm über Wien richtete am Abend große Schäden an. ', 4 );
		$html = '<html><head><title>Sturm über Wien</title></head><body><main><h1>Sturm über Wien</h1><p>' . $p . '</p></main></body></html>';
		$res  = FullText::extract( 'Sturm über Wien', 'https://orf.at/a', 'https://orf.at/a', $html );
		$this->assertSame( 'success', $res['status'] );
		$this->assertSame( 'main_dom', $res['method'] );
	}

	public function test_fulltext_statistics_and_verdict(): void {
		$stats = array();
		$this->assertSame( 'unknown', FullText::verdict( $stats )['verdict'] );
		foreach ( array( 'success', 'paywall', 'paywall', 'paywall', 'paywall' ) as $status ) {
			$stats = FullText::record( $stats, $status );
		}
		$this->assertSame( array( 'verdict' => 'fails', 'reason' => 'paywall' ), FullText::verdict( $stats ) );
		$stats = FullText::record( FullText::record( $stats, 'success' ), 'success' );
		$this->assertSame( array( 'verdict' => 'partial', 'reason' => 'paywall' ), FullText::verdict( $stats ) );
		for ( $i = 0; $i < 8; $i++ ) {
			$stats = FullText::record( $stats, 'success' );
		}
		$this->assertSame( array( 'verdict' => 'works', 'reason' => '' ), FullText::verdict( $stats ) );
	}

	public function test_statistics_are_halved_when_large(): void {
		$stats = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$stats = FullText::record( $stats, 0 === $i % 2 ? 'success' : 'paywall' );
		}
		$this->assertLessThan( 60, $stats['ok'] + $stats['fail'] );
	}
}
