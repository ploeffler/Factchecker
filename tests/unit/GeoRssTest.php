<?php
namespace Factchecker\Tests;

use Factchecker\Fetch\GeoRss;
use PHPUnit\Framework\TestCase;

final class GeoRssTest extends TestCase {
	public function test_georss_point_is_normalised(): void {
		$this->assertSame( '46.5,13.25', GeoRss::from_point( '46.5 13.25' ) );
		$this->assertSame( '46.5,13.25', GeoRss::from_point( " 46.5,13.25\n" ) );
	}

	public function test_invalid_positions_are_dropped(): void {
		$this->assertSame( '', GeoRss::from_point( '123.0 10.0' ) );
		$this->assertSame( '', GeoRss::from_point( '10.0 200.0' ) );
		$this->assertSame( '', GeoRss::from_point( 'abc def' ) );
		$this->assertSame( '', GeoRss::from_point( '46.5' ) );
	}

	public function test_w3c_geo_pair_is_read(): void {
		$this->assertSame( '-33.9,18.4', GeoRss::from_geo( '-33.9', '18.4' ) );
		$this->assertSame( '', GeoRss::from_geo( '', '18.4' ) );
	}

	public function test_fixture_items_carry_their_positions(): void {
		$xml   = (string) file_get_contents( __DIR__ . '/../fixtures/georss/quake-sample.xml' );
		$items = GeoRss::items( $xml );
		$this->assertCount( 4, $items );
		$this->assertSame( '46.5,13.25', $items[0]['geo'] );
		$this->assertSame( '-33.9,18.4', $items[1]['geo'] );
		$this->assertSame( '', $items[2]['geo'] );
		$this->assertSame( '', $items[3]['geo'] );
		$this->assertSame( 'M 1.5 - ohne Position', $items[3]['title'] );
	}
}
