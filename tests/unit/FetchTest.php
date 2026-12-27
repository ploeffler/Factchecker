<?php

namespace Factchecker\Tests;

use Factchecker\Fetch\Fetcher;
use Factchecker\Fetch\FullText;
use Factchecker\Fetch\Url;
use Factchecker\Sources\Discovery;
use PHPUnit\Framework\TestCase;

final class FetchTest extends TestCase {

	public function test_identity_ignores_tracking_and_host_case(): void {
		$plain = Url::identity( 'https://orf.at/stories/123?id=5', 'X' );
		$this->assertSame( $plain, Url::identity( 'https://ORF.at/stories/123?utm_source=rss&id=5&fbclid=abc#top', 'Y' ) );
		$this->assertNotSame( $plain, Url::identity( 'https://orf.at/stories/123?id=6', 'X' ) );
		$this->assertSame( 24, strlen( $plain ) );
		$this->assertSame( Url::identity( '', 'Brand in Graz', 'f' ), Url::identity( '', 'BRAND IN GRAZ', 'f' ) );
	}

	public function test_identity_matches_personalnewshost(): void {
		// python3 -c "import hashlib;print(hashlib.sha256(b'https://orf.at/stories/123?id=5').hexdigest()[:24])"
		$this->assertSame( substr( hash( 'sha256', 'https://orf.at/stories/123?id=5' ), 0, 24 ), Url::identity( 'https://orf.at/stories/123?id=5&ref=x', '' ) );
	}

	public function test_only_public_urls_are_allowed(): void {
		$this->assertTrue( Url::allowed( 'https://orf.at/a' ) );
		foreach ( array( 'ftp://orf.at/', 'http://localhost/', 'http://router.local/', 'http://192.168.1.1/', 'http://127.0.0.1/', 'http://10.0.0.5/', 'http://user:pw@orf.at/', 'http://[::1]/' ) as $url ) {
			$this->assertFalse( Url::allowed( $url ), $url );
		}
	}

	public function test_same_site_and_absolute(): void {
		$this->assertTrue( Url::same_site( 'https://www.orf.at/a', 'https://orf.at/b' ) );
		$this->assertTrue( Url::same_site( 'https://orf.at/a', 'https://wien.orf.at/b' ) );
		$this->assertFalse( Url::same_site( 'https://orf.at/a', 'https://evil.example/b' ) );
		$this->assertSame( 'https://a.at/rss.xml', Url::absolute( 'https://a.at/news/index.html', '/rss.xml' ) );
		$this->assertSame( 'https://a.at/news/feed', Url::absolute( 'https://a.at/news/index.html', 'feed' ) );
		$this->assertSame( 'https://a.at/feed', Url::absolute( 'https://a.at/news/x', '../feed' ) );
		$this->assertSame( 'https://cdn.at/f', Url::absolute( 'https://a.at/', '//cdn.at/f' ) );
	}

	public function test_opml_and_discovery(): void {
		$opml  = '<?xml version="1.0"?><opml version="2.0"><body><outline text="Österreich"><outline type="rss" text="ORF" xmlUrl="https://rss.orf.at/news.xml" htmlUrl="https://orf.at"/><outline text="Doppelt" xmlUrl="https://rss.orf.at/news.xml"/><outline text="Standard" title="DER STANDARD" xmlUrl="https://www.derstandard.at/rss"/></outline></body></opml>';
		$feeds = Discovery::opml( $opml );
		$this->assertCount( 2, $feeds );
		$this->assertSame( array( 'feed_url' => 'https://rss.orf.at/news.xml', 'title' => 'ORF', 'site_url' => 'https://orf.at', 'folder' => 'Österreich' ), $feeds[0] );
		$this->assertSame( 'DER STANDARD', $feeds[1]['title'] );
		$this->assertSame( array(), Discovery::opml( 'kein xml' ) );

		$html = '<html><head><link rel="alternate" type="application/rss+xml" title="Alle Meldungen" href="/feed/"><link rel="stylesheet" href="a.css"><link rel="alternate" type="text/html" href="/en"></head></html>';
		$this->assertSame( array( array( 'feed_url' => 'https://blog.at/feed/', 'title' => 'Alle Meldungen' ) ), Discovery::feed_links( $html, 'https://blog.at/start' ) );
		$this->assertTrue( Discovery::is_feed( "<?xml version=\"1.0\"?>\n<rss version=\"2.0\">" ) );
		$this->assertTrue( Discovery::is_feed( '<feed xmlns="http://www.w3.org/2005/Atom">' ) );
		$this->assertFalse( Discovery::is_feed( '<!doctype html><html>' ) );
		$this->assertSame( array( 'https://a.at/rss', 'https://b.at' ), Discovery::urls( "https://a.at/rss\n https://b.at, https://a.at/rss" ) );
	}

	private const BODY = 'Am Samstagabend ist in einer Lagerhalle in Graz-Puntigam ein Großbrand ausgebrochen. Die Feuerwehr war mit über hundert Kräften im Einsatz. Verletzt wurde nach ersten Angaben niemand, die Brandursache ist noch unklar.';

	public function test_full_text_from_article_body(): void {
		$html   = '<html><head><title>Großbrand in Graz – Beispiel</title><link rel="canonical" href="/chronik/brand"></head><body><nav><p>Startseite Politik Chronik Sport Kultur Wetter und noch mehr Menüpunkte hier</p></nav><article><h1>Großbrand in Graz</h1><div class="article-body"><p>' . self::BODY . '</p><div class="consent-box"><p>Bitte stimmen Sie den Cookies zu, damit wir Inhalte anzeigen können, vielen Dank.</p></div></div></article><footer><p>Impressum</p></footer></body></html>';
		$result = FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://www.example.at/a', $html );
		$this->assertSame( 'success', $result['status'] );
		$this->assertSame( 'article_body_dom', $result['method'] );
		$this->assertSame( self::BODY, $result['text'] );
		$this->assertSame( 'https://www.example.at/chronik/brand', $result['canonical_url'] );
	}

	public function test_full_text_rejections(): void {
		$page = '<html><head><title>Großbrand in Graz</title></head><body><article><p>' . self::BODY . '</p></article></body></html>';
		$this->assertSame( 'success', FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://example.at/a', $page )['status'] );
		$this->assertSame( 'redirect_rejected', FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://other.example/a', $page )['status'] );
		$this->assertSame( 'consent_or_login', FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://example.at/consent/x', $page )['status'] );
		$this->assertSame( 'title_mismatch', FullText::extract( 'Hochwasser in Tirol', 'https://example.at/a', 'https://example.at/a', $page )['status'] );
		$paywall = str_replace( '</head>', '<script type="application/ld+json">{"@type":"NewsArticle","isAccessibleForFree":false}</script></head>', $page );
		$this->assertSame( 'paywall', FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://example.at/a', $paywall )['status'] );
		$short = '<html><head><title>Großbrand in Graz</title></head><body><article><p>Kurz.</p></article></body></html>';
		$this->assertSame( 'no_article_text', FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://example.at/a', $short )['status'] );
	}

	public function test_json_ld_article_body_is_used(): void {
		$page = '<html><head><title>Großbrand in Graz</title><script type="application/ld+json">{"@graph":[{"@type":["NewsArticle"],"headline":"Großbrand in Graz","articleBody":"' . self::BODY . '"}]}</script></head><body><p>Nichts.</p></body></html>';
		$this->assertSame( 'json_ld_article_body', FullText::extract( 'Großbrand in Graz', 'https://example.at/a', 'https://example.at/a', $page )['method'] );
	}

	public function test_slow_feeds_get_a_twenty_second_timeout(): void {
		factchecker_test_reset();
		Fetcher::register();
		$this->assertArrayHasKey( 'wp_feed_options', $GLOBALS['factchecker_test_filters'] );
		$feed = new class() {
			public int $timeout = 10;

			public function set_timeout( int $seconds ): void {
				$this->timeout = $seconds;
			}
		};
		apply_filters( 'wp_feed_options', $feed );
		$this->assertSame( 20, $feed->timeout );
		factchecker_test_reset();
	}

	public function test_feeds_are_requested_under_the_plugins_own_name(): void {
		$feed = new class() {
			public string $agent = '';

			public function set_useragent( string $agent ): void {
				$this->agent = $agent;
			}
		};
		Fetcher::identify( $feed );
		$this->assertStringStartsWith( 'Factchecker/' . FACTCHECKER_VERSION . ' (+', $feed->agent );
		$this->assertStringNotContainsStringIgnoringCase( 'wordpress', strtok( $feed->agent, ' ' ) );
	}
}
