<?php

namespace Factchecker\Tests;

use Factchecker\Fetch\FullText;
use Factchecker\Fetch\Providers;
use Factchecker\Fetch\Robots;
use Factchecker\Fetch\WebSource;
use Factchecker\Sources\Discovery;
use Factchecker\Sources\Listing;
use Factchecker\Sources\Sitemap;
use PHPUnit\Framework\TestCase;

final class WebSourceTest extends TestCase {

	private const NEWS_SITEMAP = '<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">
<url><loc>https://example.org/politik/budget-2027-beschlossen</loc><news:news><news:publication_date>2026-12-19T10:00:00+01:00</news:publication_date><news:title>Budget 2027 beschlossen</news:title></news:news></url>
<url><loc>https://example.org/sport/derby-endet-remis</loc><news:news><news:publication_date>2026-12-20T09:00:00+01:00</news:publication_date><news:title>Derby endet remis</news:title></news:news></url>
<url><loc>https://other.example/fremd</loc></url>
<url><loc>javascript:alert(1)</loc></url>
</urlset>';

	public function test_news_sitemap_gives_title_date_and_url_newest_first_and_stays_on_site(): void {
		$parsed = Sitemap::parse( self::NEWS_SITEMAP, 'https://example.org/news-sitemap.xml' );
		$this->assertSame( array(), $parsed['index'] );
		$this->assertCount( 2, $parsed['entries'] );
		$this->assertSame( 'Derby endet remis', $parsed['entries'][0]['title'] );
		$this->assertSame( strtotime( '2026-12-20T09:00:00+01:00' ), $parsed['entries'][0]['published'] );
		$this->assertSame( 'https://example.org/politik/budget-2027-beschlossen', $parsed['entries'][1]['url'] );
	}

	public function test_plain_sitemap_uses_lastmod_and_index_lists_children(): void {
		$plain = Sitemap::parse( '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.org/a-b</loc><lastmod>2026-12-01</lastmod></url></urlset>' );
		$this->assertSame( '', $plain['entries'][0]['title'] );
		$this->assertGreaterThan( 0, $plain['entries'][0]['published'] );
		$index = Sitemap::parse( '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.org/s1.xml</loc></sitemap><sitemap><loc>ftp://x/y.xml</loc></sitemap></sitemapindex>' );
		$this->assertSame( array( 'https://example.org/s1.xml' ), $index['index'] );
		$this->assertSame( array(), Sitemap::parse( 'not xml' )['entries'] );
		$this->assertTrue( Sitemap::is_sitemap( self::NEWS_SITEMAP ) );
		$this->assertFalse( Sitemap::is_sitemap( '<html></html>' ) );
	}

	public function test_robots_names_sitemaps_and_crawl_delay(): void {
		$robots = "User-agent: *\nCrawl-delay: 4\nDisallow: /intern\nSitemap: https://example.org/sitemap.xml\nsitemap: https://example.org/news.xml\nSitemap: /relativ.xml\n";
		$this->assertSame( array( 'https://example.org/sitemap.xml', 'https://example.org/news.xml' ), Sitemap::from_robots( $robots ) );
		$this->assertSame( 4.0, Robots::crawl_delay( $robots ) );
		$this->assertSame( 0.0, Robots::crawl_delay( "User-agent: *\nDisallow: /x\n" ) );
		$this->assertSame( 20.0, Robots::crawl_delay( "User-agent: *\nCrawl-delay: 1\n\nUser-agent: factchecker\nCrawl-delay: 20\n" ) );
		$this->assertContains( 'https://example.org/news-sitemap.xml', Sitemap::known_paths( 'https://example.org/irgendwas' ) );
		$this->assertSame( array(), Sitemap::known_paths( 'not a url' ) );
	}

	public function test_known_feed_paths(): void {
		$paths = Discovery::feed_paths( 'https://example.org/start?x=1' );
		$this->assertContains( 'https://example.org/feed', $paths );
		$this->assertContains( 'https://example.org/atom.xml', $paths );
		$this->assertContains( 'https://example.org/index.xml', $paths );
	}

	public function test_rules_are_parsed(): void {
		$rules = Listing::rules( "# Kommentar\npattern: /politik/\npattern: /wirtschaft/*\nexclude: /tag/\nselector: main a\nmin_title: 30\nunbekannt: x" );
		$this->assertSame( array( '/politik/', '/wirtschaft/*' ), $rules['pattern'] );
		$this->assertSame( array( '/tag/' ), $rules['exclude'] );
		$this->assertSame( 'main a', $rules['selector'] );
		$this->assertSame( 30, $rules['min_title'] );
		$this->assertSame( Listing::DEFAULT_MIN_TITLE, Listing::rules( '' )['min_title'] );
		$this->assertTrue( Listing::matches( 'https://e.org/wirtschaft/2026/x', '/wirtschaft/*/x' ) );
		$this->assertFalse( Listing::matches( 'https://e.org/sport/x', '/politik/' ) );
	}

	public function test_selector_becomes_xpath_or_nothing(): void {
		$this->assertSame( '//main//a', Listing::xpath( 'main a' ) );
		$this->assertSame( '//*[@id="top"]', Listing::xpath( '#top' ) );
		$this->assertStringContainsString( 'contains(concat(" ", normalize-space(@class), " "), " teaser ")', Listing::xpath( 'article.teaser' ) );
		$this->assertSame( '', Listing::xpath( 'div > a' ) );
		$this->assertSame( '', Listing::xpath( 'a[href^=http]' ) );
	}

	private const FRONT = '<html><body>
<header><a href="/politik/versteckt-im-header-menue-lang-genug">Versteckt im Header Menü lang genug</a></header>
<nav><a href="/ressort/politik-nachrichten-uebersicht">Politik Nachrichten Übersicht Seite</a></nav>
<main>
<article><h2><a href="/politik/budget-2027-beschlossen?utm_source=x#c">Das Budget für 2027 wurde beschlossen</a></h2></article>
<article><a href="https://example.org/sport/derby-endet-remis"><h3>Derby endet nach dramatischem Spiel remis</h3></a></article>
<article><a href="/politik/budget-2027-beschlossen">Das Budget für 2027 wurde beschlossen</a></article>
<a href="/kontakt">Kontakt</a>
<a href="https://fremd.example/artikel-mit-langem-titel-hier">Fremder Artikel mit sehr langem Titel hier</a>
<a href="/">Startseite und noch ein langer Linktext hier</a>
<a href="/tag/wahl-2026-alle-beitraege">Alle Beiträge zur Wahl 2026 im Überblick</a>
</main>
<footer><a href="/impressum-und-datenschutz-hinweise">Impressum und Datenschutz Hinweise ansehen</a></footer>
</body></html>';

	public function test_front_page_links_skip_navigation_other_sites_duplicates_and_short_texts(): void {
		$links = Listing::links( self::FRONT, 'https://example.org/', Listing::rules( '' ) );
		$urls  = array_column( $links, 'url' );
		$this->assertSame(
			array(
				'https://example.org/politik/budget-2027-beschlossen',
				'https://example.org/sport/derby-endet-remis',
				'https://example.org/tag/wahl-2026-alle-beitraege',
			),
			$urls
		);
		$this->assertSame( 'Derby endet nach dramatischem Spiel remis', $links[1]['title'] );
	}

	public function test_pattern_exclude_and_selector_narrow_the_links(): void {
		$only = Listing::links( self::FRONT, 'https://example.org/', Listing::rules( "pattern: /politik/\nexclude: /tag/" ) );
		$this->assertSame( array( 'https://example.org/politik/budget-2027-beschlossen' ), array_column( $only, 'url' ) );
		$sel = Listing::links( self::FRONT, 'https://example.org/', Listing::rules( 'selector: header a' ) );
		$this->assertSame( array( 'https://example.org/politik/versteckt-im-header-menue-lang-genug' ), array_column( $sel, 'url' ) );
		$short = Listing::links( self::FRONT, 'https://example.org/', Listing::rules( 'min_title: 5' ) );
		$this->assertNotContains( 'https://example.org/kontakt', array_column( $short, 'url' ) ); // A bare section is not an article.
		$this->assertNotContains( 'https://example.org/', array_column( $short, 'url' ) );
	}

	public function test_article_check_reads_open_graph_and_json_ld(): void {
		$og = '<html><head><meta property="og:type" content="article"><meta property="og:title" content="Budget beschlossen"><meta property="article:published_time" content="2026-12-19T10:00:00+01:00"><meta property="og:description" content="Der Nationalrat hat das Budget beschlossen."></head><body></body></html>';
		$m  = FullText::page_meta( $og );
		$this->assertTrue( $m['article'] );
		$this->assertSame( 'Budget beschlossen', $m['headline'] );
		$this->assertSame( strtotime( '2026-12-19T10:00:00+01:00' ), $m['published'] );
		$this->assertSame( 'Der Nationalrat hat das Budget beschlossen.', $m['description'] );
		$ld = '<html><head><title>Seite</title><script type="application/ld+json">{"@type":"NewsArticle","headline":"Derby remis","datePublished":"2026-12-20T09:00:00+01:00"}</script></head></html>';
		$m2 = FullText::page_meta( $ld );
		$this->assertTrue( $m2['article'] );
		$this->assertSame( 'Derby remis', $m2['headline'] );
		$home = FullText::page_meta( '<html><head><title>Startseite</title><meta property="og:type" content="website"></head><body><h1>Willkommen</h1></body></html>' );
		$this->assertFalse( $home['article'] );
	}

	public function test_type_is_sanitized(): void {
		$this->assertSame( 'sitemap', WebSource::type( 'sitemap' ) );
		$this->assertSame( 'rss', WebSource::type( 'evil' ) );
		$this->assertSame( 'rss', WebSource::type( null ) );
		$this->assertTrue( WebSource::is_web( 'page' ) );
		$this->assertFalse( WebSource::is_web( 'rss' ) );
	}

	public function test_provider_answers_are_read_defensively(): void {
		$search = Providers::parse_search(
			array(
				'results' => array(
					array(
						'url'            => 'https://example.org/a-b',
						'title'          => '<b>Budget</b> 2027',
						'description'    => 'Kurz <i>und</i> knapp',
						'published_date' => '2026-12-19',
					),
					array( 'url' => 'javascript:x', 'title' => 'Böse' ),
					array( 'url' => 'https://example.org/ohne-titel' ),
					'kaputt',
				),
			)
		);
		$this->assertCount( 1, $search );
		$this->assertSame( 'Budget 2027', $search[0]['title'] );
		$this->assertSame( 'Kurz und knapp', $search[0]['text'] );
		$this->assertSame( strtotime( '2026-12-19' ), $search[0]['published'] );
		$this->assertSame( array(), Providers::parse_search( array( 'foo' => 1 ) ) );
		$this->assertCount( 1, Providers::parse_search( array( 'data' => array( 'results' => array( array( 'link' => 'https://e.org/x-y', 'title' => 'T', 'snippet' => 'S' ) ) ) ) ) );
		$this->assertSame( 'Text', \Factchecker\Fetch\Drivers\Tavily::parse_extract( array( 'results' => array( array( 'raw_content' => ' Text ' ) ) ) ) );
		$this->assertNull( \Factchecker\Fetch\Drivers\Tavily::parse_extract( array( 'results' => array() ) ) );
		$this->assertSame( array( 'https://e.org/a', 'https://e.org/b' ), \Factchecker\Fetch\Drivers\Tavily::parse_map( array( 'results' => array( 'https://e.org/a', array( 'url' => 'https://e.org/b' ), 'nope' ) ) ) );
	}
}
