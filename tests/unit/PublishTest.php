<?php

namespace Factchecker\Tests;

use Factchecker\Check\Checker;
use Factchecker\Publish\Categories;
use Factchecker\Publish\Publisher;
use Factchecker\Publish\Renderer;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

final class PublishTest extends TestCase {

	private const NOW = 1800000000;

	private static function event( array $over = array() ): array {
		return $over + array( 'publisher_count' => 2, 'article_count' => 2, 'rating' => 'multiple', 'status' => 'checked' );
	}

	private static function post( array $over = array() ): array {
		return $over + array( 'deleted' => false, 'locked' => false, 'published_at' => self::NOW - 3600, 'article_count' => 2, 'hash' => 'old' );
	}

	public function test_threshold_and_mode_decide_about_new_posts(): void {
		$this->assertSame( 'create', Publisher::decide( self::event(), array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event( array( 'publisher_count' => 1 ) ), array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( self::event( array( 'publisher_count' => 1, 'rating' => 'official' ) ), array(), 'after_check', 2, 'h', self::NOW ) );
		$unchecked = self::event( array( 'status' => 'new', 'rating' => '' ) );
		$this->assertSame( 'skip', Publisher::decide( $unchecked, array(), 'after_check', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( $unchecked, array(), 'immediate', 2, 'h', self::NOW ) );
		$this->assertSame( 'create', Publisher::decide( $unchecked, array(), 'draft', 2, 'h', self::NOW ) );
	}

	public function test_existing_posts_are_updated_continued_or_left_alone(): void {
		$this->assertSame( 'update', Publisher::decide( self::event(), self::post(), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event(), self::post( array( 'hash' => 'new' ) ), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event(), self::post( array( 'locked' => true ) ), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'skip', Publisher::decide( self::event(), array( 'deleted' => true ), 'after_check', 2, 'new', self::NOW ) );
		$old = self::post( array( 'published_at' => self::NOW - 25 * 3600 ) );
		$this->assertSame( 'follow_up', Publisher::decide( self::event( array( 'article_count' => 3 ) ), $old, 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'follow_up', Publisher::decide( self::event( array( 'article_count' => 3 ) ), $old + array(), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'update', Publisher::decide( self::event( array( 'article_count' => 3 ) ), self::post(), 'after_check', 2, 'new', self::NOW ) );
		$this->assertSame( 'update', Publisher::decide( self::event(), $old, 'after_check', 2, 'new', self::NOW ), 'no new articles: same post' );
		$draft = self::post( array( 'published_at' => 0 ) );
		$this->assertSame( 'update', Publisher::decide( self::event( array( 'article_count' => 3 ) ), $draft, 'draft', 2, 'new', self::NOW ) );
	}

	public function test_render_contains_status_claims_coverage_sources_and_escapes(): void {
		$html = Renderer::render(
			array(
				'summary'   => 'Bei einem Unfall <b>wurden</b> zehn Menschen verletzt.',
				'rating'    => 'contradictory',
				'status'    => 'checked',
				'conflicts' => array( 'Die Medien nennen unterschiedliche Zahlen (Verletzte): a.at 10, b.at 12.' ),
				'claims'    => array(
					array(
						'text'     => 'Zehn Menschen wurden verletzt.',
						'rating'   => 'official',
						'flags'    => array( 'contradicts_secured' ),
						'evidence' => array( array( 'publisher' => 'polizei.gv.at', 'url' => 'https://polizei.gv.at/1', 'stance' => 'stuetzt', 'quote' => 'Zehn Personen wurden verletzt.' ) ),
					),
				),
				'coverage'  => array( 'media' => 3, 'independent' => 2, 'secured' => 1, 'owners' => array( 'ORF' ), 'countries' => array( 'AT' ) ),
				'articles'  => array( array( 'publisher' => 'a.at', 'title' => 'Unfall', 'url' => 'https://a.at/1', 'time' => '19.12.2026 10:00' ) ),
				'previous'  => array( 'url' => 'https://seite/alt', 'title' => 'Unfall (Vortag)' ),
			)
		);
		$this->assertStringContainsString( 'Fortsetzung von:', $html );
		$this->assertStringContainsString( '&lt;b&gt;wurden&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'Bewertung: Widersprüchlich', $html );
		$this->assertStringContainsString( 'unterschiedliche Zahlen', $html );
		$this->assertStringContainsString( '<strong>Amtlich bestätigt:</strong> Zehn Menschen wurden verletzt.', $html );
		$this->assertStringContainsString( 'andere Medien widersprechen der gesicherten Quelle', $html );
		$this->assertStringContainsString( 'stützt: „Zehn Personen wurden verletzt.“', $html );
		$this->assertStringContainsString( '3 Medien · 2 unabhängige Texte · 1 gesicherte Quelle · Eigentümer: ORF · Länder: AT · alle Quellen gehören einem Eigentümer', $html );
		$this->assertStringContainsString( '<a href="https://a.at/1" rel="nofollow noopener">Unfall</a> – a.at, 19.12.2026 10:00', $html );
		$this->assertStringContainsString( 'keine unabhängige Wahrheitsfeststellung', $html );
		$this->assertStringContainsString( '<!-- wp:paragraph', $html );
	}

	public function test_status_line(): void {
		$this->assertSame( 'Prüfung läuft.', Renderer::status_line( array( 'status' => 'new', 'rating' => '' ) ) );
		$this->assertStringStartsWith( 'Prüfung zurückgestellt', Renderer::status_line( array( 'status' => 'held' ) ) );
	}

	public function test_ressort_list_parsing(): void {
		$this->assertSame( array( 'Politik', 'Lokales Graz' ), Categories::parse( "Politik\n\n  Lokales   Graz \npolitik\n" ) );
	}

	public function test_checker_returns_only_allowed_ressort_and_clean_tags(): void {
		$source = array( 'id' => 'a', 'title' => 'Brand in Graz', 'text' => 'In Graz brannte eine Halle.', 'publisher' => 'a.at' );
		$answer = array( 'zusammenfassung' => 'x', 'aussagen' => array(), 'ressort' => 'Chronik', 'schlagwoerter' => array( 'Graz', 'graz', '<b>Feuerwehr</b>', '' ) );
		$r      = Checker::verify( $answer, array( $source ), array( 'Chronik', 'Sonstiges' ) );
		$this->assertSame( array( 'Chronik', array( 'Graz', 'Feuerwehr' ) ), array( $r['ressort'], $r['tags'] ) );
		$answer['ressort'] = 'Erfunden';
		$this->assertSame( '', Checker::verify( $answer, array( $source ), array( 'Chronik' ) )['ressort'] );
		$schema = Checker::schema( array( 'Chronik', 'Sonstiges' ) );
		$this->assertSame( array( 'Chronik', 'Sonstiges' ), $schema['properties']['ressort']['enum'] );
		$this->assertArrayNotHasKey( 'ressort', Checker::schema()['properties'] );
	}
}
