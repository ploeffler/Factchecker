<?php
namespace Factchecker\Tests;

use Factchecker\Fetch\Cap;
use PHPUnit\Framework\TestCase;

final class CapAdapterTest extends TestCase {
	private function fixture( string $name ): string {
		return (string) file_get_contents( __DIR__ . '/../fixtures/cap/' . $name );
	}

	public function test_every_fixture_parses_as_cap(): void {
		foreach ( array( 'meteoalarm-at-severe.xml', 'aemet-es-extreme.xml', 'alertswiss-alert.xml', 'alertswiss-update.xml', 'alertswiss-cancel.xml' ) as $file ) {
			$alert = Cap::parse( $this->fixture( $file ) );
			$this->assertNotNull( $alert, $file );
			$this->assertNotSame( '', $alert['identifier'], $file );
		}
	}

	public function test_non_cap_xml_is_rejected(): void {
		$this->assertNull( Cap::parse( '<rss version="2.0"><channel/></rss>' ) );
		$this->assertNull( Cap::parse( 'not xml' ) );
	}

	public function test_severe_and_extreme_are_breaking_moderate_is_not(): void {
		$this->assertTrue( Cap::is_breaking( Cap::parse( $this->fixture( 'meteoalarm-at-severe.xml' ) ) ) );
		$this->assertTrue( Cap::is_breaking( Cap::parse( $this->fixture( 'aemet-es-extreme.xml' ) ) ) );
		$this->assertFalse( Cap::is_breaking( Cap::parse( $this->fixture( 'alertswiss-alert.xml' ) ) ) );
	}

	public function test_update_and_cancel_share_the_uid_of_the_referenced_alert(): void {
		$alert  = Cap::parse( $this->fixture( 'alertswiss-alert.xml' ) );
		$update = Cap::parse( $this->fixture( 'alertswiss-update.xml' ) );
		$cancel = Cap::parse( $this->fixture( 'alertswiss-cancel.xml' ) );
		$this->assertSame( Cap::uid( $alert ), Cap::uid( $update ) );
		$this->assertSame( Cap::uid( $alert ), Cap::uid( $cancel ) );
	}

	public function test_uid_fits_the_article_column(): void {
		$uid = Cap::uid( Cap::parse( $this->fixture( 'meteoalarm-at-severe.xml' ) ) );
		$this->assertLessThanOrEqual( 24, strlen( $uid ) );
	}

	public function test_german_headline_is_preferred_and_item_is_built(): void {
		$alert = Cap::parse( $this->fixture( 'meteoalarm-at-severe.xml' ) );
		$item  = Cap::item( $alert, 7, 'https://meteoalarm.example/feed.xml', 1000000 );
		$this->assertSame( 'Orangene Windwarnung für Wien', $item['title'] );
		$this->assertSame( 7, $item['source_id'] );
		$this->assertSame( 'https://meteoalarm.example/warnings/at/wind-1', $item['url'] );
	}

	public function test_feed_links_find_cap_documents(): void {
		$links = Cap::feed_links( $this->fixture( 'meteoalarm-at-atom.xml' ) );
		$this->assertNotEmpty( $links );
		foreach ( $links as $link ) {
			$this->assertStringStartsWith( 'https://', $link );
		}
	}
}
