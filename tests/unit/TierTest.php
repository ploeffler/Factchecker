<?php
use Factchecker\Fetch\FullText;
use Factchecker\Fetch\Robots;
use Factchecker\Fetch\Tier;
use PHPUnit\Framework\TestCase;

final class TierTest extends TestCase {

	private const LONG = 'Die Regierung hat am Montag in Wien ein neues Gesetz zur Energieversorgung beschlossen. Es sieht vor, dass die Netzbetreiber bis 2030 mehr als zwei Milliarden Euro investieren und alle Haushalte bessere Tarife erhalten sollen.';

	public function test_tiers_from_origin_and_text(): void {
		$this->assertSame( Tier::FULL, Tier::of( 'linked_article', 'Gesetz Energie', self::LONG ) );
		$this->assertSame( Tier::FULL, Tier::of( 'rss', 'Regierung beschließt Gesetz zur Energieversorgung', self::LONG ) );
		$this->assertSame( Tier::TEASER, Tier::of( 'meta', 'Titel', 'Kurzer Anreißer mit genug Zeichen für ein Teaser.' ) );
		$this->assertSame( Tier::TEASER, Tier::of( 'rss', 'Titel', 'Nur ein Satz Vorschau aus dem Feed, mehr nicht.' ) );
		$this->assertSame( Tier::META, Tier::of( 'rss', 'Titel', '' ) );
		$this->assertSame( Tier::META, Tier::of( 'rss', 'Titel', 'zu kurz' ) );
	}

	public function test_counts_and_note(): void {
		$counts = Tier::counts( array( array( 'text_origin' => 'rss', 'title' => 'T', 'text' => '' ), array( 'text_origin' => 'linked_article', 'title' => 'T', 'text' => self::LONG ) ) );
		$this->assertSame( 1, $counts[ Tier::META ] );
		$this->assertSame( 1, $counts[ Tier::FULL ] );
		$note = Tier::note( array( array( 'publisher' => 'a.at', 'tier' => Tier::TEASER ), array( 'publisher' => 'b.at', 'tier' => Tier::META ), array( 'publisher' => 'c.at', 'tier' => Tier::FULL ) ) );
		$this->assertStringContainsString( 'a.at', $note );
		$this->assertStringContainsString( 'b.at', $note );
		$this->assertStringNotContainsString( 'c.at', $note );
		$this->assertSame( '', Tier::note( array( array( 'publisher' => 'c.at', 'tier' => Tier::FULL ) ) ) );
	}

	public function test_robots_rules(): void {
		$robots = "User-agent: *\nDisallow: /private/\nAllow: /private/open\n\nUser-agent: Factchecker\nDisallow: /nofc/\n";
		$this->assertFalse( Robots::allows( $robots, '/nofc/artikel' ) );
		$this->assertTrue( Robots::allows( $robots, '/private/x' ), 'own group wins over *' );
		$generic = "User-agent: *\nDisallow: /private/\nAllow: /private/open\nDisallow: /*.pdf$\n";
		$this->assertFalse( Robots::allows( $generic, '/private/x' ) );
		$this->assertTrue( Robots::allows( $generic, '/private/open/1' ) );
		$this->assertFalse( Robots::allows( $generic, '/a/b.pdf' ) );
		$this->assertTrue( Robots::allows( $generic, '/a/b.pdfx' ) );
		$this->assertFalse( Robots::allows( "User-agent: *\nDisallow: /", '/irgendwas' ) );
		$this->assertTrue( Robots::allows( '', '/irgendwas' ) );
		$this->assertTrue( Robots::allows( "User-agent: *\nDisallow:", '/x' ) );
	}

	public function test_teaser_from_open_graph_and_json_ld(): void {
		$html = '<html><head><meta property="og:description" content="Kurzer Anreißer"><script type="application/ld+json">{"@type":"NewsArticle","description":"Etwas längerer Anreißer aus schema.org"}</script></head><body></body></html>';
		$this->assertSame( 'Etwas längerer Anreißer aus schema.org', FullText::teaser( $html ) );
		$this->assertSame( '', FullText::teaser( '<html><head><meta name="tdm-reservation" content="1"><meta property="og:description" content="x"></head></html>' ) );
	}

	public function test_tdm_reservation_stops_extraction(): void {
		$html = '<html><head><meta name="tdm-reservation" content="1"><title>Gesetz</title></head><body></body></html>';
		$this->assertSame( 'tdm_reserved', FullText::extract( 'Gesetz', 'https://example.com/a', 'https://example.com/a', $html )['status'] );
	}
}
