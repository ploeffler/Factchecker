<?php
namespace Factchecker\Tests;

use Factchecker\Sources\Exporter;
use PHPUnit\Framework\TestCase;

final class ExporterTest extends TestCase {
	private function sources(): array {
		return array(
			Exporter::normalize(
				array(
					'feed_url' => 'https://rss.orf.at/news.xml',
					'title'    => 'ORF – Nachrichten & „Österreich“',
					'folders'  => array( 'Österreich > Rundfunk' ),
					'settings' => array(
						'site_url'         => 'https://orf.at',
						'language'         => 'de',
						'fetch_interval'   => 30,
						'fulltext'         => true,
						'active'           => true,
						'breaking_feed'    => true,
						'no_image'         => true,
						'owner'            => 'ORF',
						'financing'        => 'public',
						'genre'            => 'broadcast',
						'country'          => 'AT',
						'filter_rules'     => "-keyword: Horoskop <b>\nlanguage: de & \"x\"\nage: 7d",
						'reliability'      => 'secured',
						'reliability_note' => 'Amtlich, „Öffentlich“',
						'section'          => 'Politik > Inland',
					),
				)
			),
			Exporter::normalize(
				array(
					'feed_url' => 'https://example.org/feed?lang=de',
					'title'    => '',
					'folders'  => array(),
					'settings' => array( 'active' => false, 'fulltext' => false, 'fetch_interval' => 60 ),
				)
			),
		);
	}

	public function test_json_roundtrip_keeps_every_field(): void {
		$sources = $this->sources();
		$json    = Exporter::to_json( $sources, '1.6.0', 0 );
		$this->assertSame( $sources, Exporter::from_json( $json ) );
		$this->assertSame( $sources, Exporter::parse( $json ) );
	}

	public function test_opml_roundtrip_keeps_every_field_and_stays_plain_opml_for_others(): void {
		$sources = $this->sources();
		$opml    = Exporter::to_opml( $sources, '1.6.0', 0 );
		$this->assertSame( $sources, Exporter::from_opml( $opml ) );
		$this->assertSame( $sources, Exporter::parse( $opml ) );
		$plain = \Factchecker\Sources\Discovery::opml( $opml );
		$this->assertSame( 'https://rss.orf.at/news.xml', $plain[0]['feed_url'] );
		$this->assertSame( 'Rundfunk', $plain[0]['folder'], 'readers without the namespace still see the folder' );
	}

	public function test_plain_opml_and_foreign_json_are_handled(): void {
		$plain = '<?xml version="1.0"?><opml version="2.0"><body><outline text="A"><outline type="rss" text="X" xmlUrl="https://x.org/feed" htmlUrl="https://x.org"/></outline></body></opml>';
		$list  = Exporter::parse( $plain );
		$this->assertSame( array( 'A' ), $list[0]['folders'] );
		$this->assertSame( array( 'site_url' => 'https://x.org' ), $list[0]['settings'] );
		$this->assertSame( array(), Exporter::parse( '{"format":"other","sources":[]}' ) );
		$this->assertSame( array(), Exporter::parse( 'nonsense' ) );
	}

	public function test_import_clamps_values_and_rejects_bad_addresses(): void {
		$list = Exporter::from_json( '{"format":"factchecker-sources","sources":[{"feed_url":"javascript:alert(1)"},{"feed_url":"https://a.org/f","settings":{"fetch_interval":99999,"country":"austria","financing":"bogus","reliability":"secured","site_url":"ftp://x"}}]}' );
		$this->assertCount( 1, $list );
		$s = $list[0]['settings'];
		$this->assertSame( array( 1440, 'AU', '', 'normal', '' ), array( $s['fetch_interval'], $s['country'], $s['financing'], $s['reliability'], $s['site_url'] ), 'secured needs a reason' );
	}

	public function test_credentials_are_detected_and_removed(): void {
		$this->assertTrue( Exporter::sensitive( 'https://user:pw@example.org/feed' ) );
		$this->assertTrue( Exporter::sensitive( 'https://example.org/feed?token=abc&x=1' ) );
		$this->assertFalse( Exporter::sensitive( 'https://example.org/feed?lang=de' ) );
		$this->assertSame( 'https://example.org/feed?x=1', Exporter::clean_url( 'https://u:p@example.org/feed?token=abc&x=1' ) );
		$sources = array( Exporter::normalize( array( 'feed_url' => 'https://u:p@example.org/f?key=1', 'settings' => array( 'site_url' => 'https://example.org/?auth=2' ) ) ) );
		$this->assertTrue( Exporter::any_sensitive( $sources ) );
		$clean = Exporter::without_credentials( $sources );
		$this->assertFalse( Exporter::any_sensitive( $clean ) );
		$this->assertStringNotContainsString( 'pw', Exporter::to_json( $clean, '1', 0 ) );
	}

	public function test_export_contains_no_runtime_fields(): void {
		$fields = array_keys( Exporter::fields() );
		foreach ( array( 'last_fetch', 'last_error', 'last_count', 'last_new', 'api_key' ) as $bad ) {
			$this->assertNotContains( $bad, $fields );
		}
	}
}
