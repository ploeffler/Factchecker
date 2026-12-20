<?php
namespace Factchecker\Tests;

use Factchecker\Publish\Categories;
use Factchecker\Publish\Sections;
use PHPUnit\Framework\TestCase;

final class SectionsTest extends TestCase {
	private function tree(): array {
		return Categories::parse_tree( "Politik\n  Inland\n  Ausland\nWirtschaft\nSport\n  Fußball\nSonstiges" );
	}

	public function test_url_names_skip_numbers_slug_and_noise(): void {
		$this->assertSame( array( 'Politik', 'Inland' ), Sections::url_names( 'https://www.beispiel.at/politik/inland/2026/12/der-minister-tritt-zurueck-123456', true ) );
		$this->assertSame( array( 'Wirtschaft' ), Sections::url_names( 'https://beispiel.at/rubrik/wirtschaft/feed', false ) );
		$this->assertSame( array( 'Lokales Graz' ), Sections::url_names( 'https://x.at/lokales-graz/rss.xml', false ) );
		$this->assertSame( array(), Sections::url_names( 'https://x.at/', false ) );
	}

	public function test_block_list_with_wildcards(): void {
		$list = "Anzeige\nSponsored*\n# nichts";
		$this->assertTrue( Sections::blocked( 'ANZEIGE', $list ) );
		$this->assertTrue( Sections::blocked( 'Sponsored Content', $list ) );
		$this->assertFalse( Sections::blocked( 'Politik', $list ) );
		$this->assertFalse( Sections::plausible( 'x', '' ) );
		$this->assertFalse( Sections::plausible( '2026', '' ) );
		$this->assertFalse( Sections::plausible( 'Anzeige', Sections::DEFAULT_BLOCKLIST ) );
		$this->assertTrue( Sections::plausible( 'Landtag', Sections::DEFAULT_BLOCKLIST ) );
	}

	public function test_fixed_source_section_comes_first(): void {
		$r = Sections::decide(
			$this->tree(),
			2,
			array(
				'fixed' => array( 'politik > inland', 'Sport' ),
				'feed'  => array( 'Sport' ),
				'ai'    => array( 'ressort' => 'Sport' ),
			),
			''
		);
		$this->assertSame( array( 'Politik', 'Inland' ), $r['path'] );
		$this->assertSame( 'fixed', $r['origin'] );
	}

	public function test_feed_category_beats_url_and_ai(): void {
		$r = Sections::decide( $this->tree(), 2, array( 'feed' => array( 'Wirtschaft' ), 'url' => array( 'Sport' ), 'ai' => array( 'ressort' => 'Politik' ) ), '' );
		$this->assertSame( array( 'Wirtschaft' ), $r['path'] );
		$this->assertSame( '', $r['candidate'] );
		$r = Sections::decide( $this->tree(), 2, array( 'url' => array( 'Sport', 'Fußball' ), 'ai' => array( 'ressort' => 'Politik' ) ), '' );
		$this->assertSame( array( 'Sport', 'Fußball' ), $r['path'], 'known sub-section found in the URL' );
	}

	public function test_existing_sub_section_wins_over_new_name(): void {
		$r = Sections::decide( $this->tree(), 2, array( 'feed' => array( 'Landtag' ), 'ai' => array( 'ressort' => 'Politik', 'sub' => 'Ausland' ) ), '' );
		$this->assertSame( array( 'Politik', 'Ausland' ), $r['path'] ); // feed 'Landtag' is unknown, AI names a known child.
		$r = Sections::decide( $this->tree(), 2, array( 'feed' => array( 'Politik', 'Landtag' ) ), '' );
		$this->assertSame( array( 'Politik' ), $r['path'] );
		$this->assertSame( 'Landtag', $r['candidate'] );
		$this->assertSame( 'feed', $r['origin'] );
	}

	public function test_blocked_and_too_deep_names_are_not_used(): void {
		$r = Sections::decide( $this->tree(), 2, array( 'feed' => array( 'Politik', 'Anzeige' ) ), Sections::DEFAULT_BLOCKLIST );
		$this->assertSame( '', $r['candidate'] );
		$r = Sections::decide( $this->tree(), 1, array( 'feed' => array( 'Politik', 'Landtag' ) ), '' );
		$this->assertSame( array( 'Politik' ), $r['path'] );
		$this->assertSame( '', $r['candidate'], 'one level only: no sub-section' );
	}

	public function test_ai_and_fallback(): void {
		$r = Sections::decide( $this->tree(), 2, array( 'ai' => array( 'ressort' => 'Kultur', 'sub' => 'Theater' ), 'fallback' => 'Sonstiges' ), '' );
		$this->assertSame( array( 'Kultur' ), $r['path'] );
		$this->assertSame( 'Theater', $r['candidate'] );
		$r = Sections::decide( $this->tree(), 2, array( 'fallback' => 'Sonstiges' ), '' );
		$this->assertSame( array( 'Sonstiges' ), $r['path'] );
		$this->assertSame( 'fallback', $r['origin'] );
	}

	public function test_frequency_order(): void {
		$this->assertSame( array( 'wahl', 'Graz', 'Wien' ), Sections::by_frequency( array( 'Graz', 'wahl', 'Wien', 'Wahl' ) ) );
	}

	public function test_rights(): void {
		$config = array( 'Politik' => array( 'view' => array( 'editor' ), 'check' => array( 'editor' ), 'publish' => array() ) );
		$this->assertTrue( \Factchecker\Publish\Rights::allowed( $config, 'view', 'Politik > Inland', array( 'editor' ), false ), 'sub-section follows its section' );
		$this->assertFalse( \Factchecker\Publish\Rights::allowed( $config, 'view', 'Politik', array( 'author' ), false ) );
		$this->assertTrue( \Factchecker\Publish\Rights::allowed( $config, 'view', 'Sport', array( 'author' ), false ), 'no entry: everyone sees' );
		$this->assertFalse( \Factchecker\Publish\Rights::allowed( $config, 'check', 'Sport', array( 'editor' ), false ), 'no entry: only administrators check' );
		$this->assertTrue( \Factchecker\Publish\Rights::allowed( $config, 'publish', 'Politik', array( 'author' ), false ) );
		$this->assertTrue( \Factchecker\Publish\Rights::allowed( $config, 'check', 'Sport', array(), true ) );
		$clean = \Factchecker\Publish\Rights::sanitize( array( array( 'path' => 'Politik', 'view' => array( 'editor', 'bogus' ) ), array( 'path' => 'Nope', 'view' => array( 'editor' ) ) ), array( 'Politik' ), array( 'editor' ) );
		$this->assertSame( array( 'Politik' => array( 'page' => 0, 'view' => array( 'editor' ), 'check' => array(), 'publish' => array() ) ), $clean );
	}

	public function test_checker_schema_and_verify_carry_the_subsection(): void {
		$schema = \Factchecker\Check\Checker::schema( array( 'Politik' ) );
		$this->assertContains( 'subsection', $schema['required'] );
		$r = \Factchecker\Check\Checker::verify( array( 'section' => 'Politik', 'subsection' => '  **Inland** ', 'claims' => array() ), array(), array( 'Politik' ) );
		$this->assertSame( 'Inland', $r['subsection'] );
	}
}
