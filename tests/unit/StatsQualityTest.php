<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Quality;
use PHPUnit\Framework\TestCase;

final class StatsQualityTest extends TestCase {

	public function test_median_and_percentile(): void {
		$this->assertNull( Quality::median( array() ) );
		$this->assertSame( 3.0, Quality::median( array( 5, 1, 3 ) ) );
		$this->assertSame( 2.5, Quality::median( array( 1, 2, 3, 4 ) ) );
		$this->assertSame( 9.0, Quality::percentile( range( 1, 10 ), 90 ) );
		$this->assertSame( 10.0, Quality::percentile( range( 1, 10 ), 100 ) );
		$this->assertSame( 9.0, Quality::percentile( range( 1, 10 ), 85 ) );
		$this->assertNull( Quality::percentile( array(), 90 ) );
	}

	public function test_error_kinds(): void {
		$this->assertSame( 'no_valid_json', Quality::error_kind( 'The answer contains no valid JSON' ) );
		$this->assertSame( 'timeout', Quality::error_kind( 'cURL error 28: Operation timed out' ) );
		$this->assertSame( 'rate_limit', Quality::error_kind( 'HTTP 429 too many' ) );
		$this->assertSame( 'auth', Quality::error_kind( 'HTTP 401 Unauthorized' ) );
		$this->assertSame( 'server', Quality::error_kind( 'HTTP 503' ) );
		$this->assertSame( 'other', Quality::error_kind( '' ) );
		$this->assertSame( 'other', Quality::error_kind( 'something odd' ) );
	}

	public function test_weak_events_group_by_section_and_sort_newest_first(): void {
		$sum = Quality::weak_events(
			array(
				array( 'id' => 1, 'at' => 100, 'ressort' => 'Sport' ),
				array( 'id' => 2, 'at' => 300, 'ressort' => 'Politik' ),
				array( 'id' => 3, 'at' => 200, 'ressort' => 'Sport' ),
			)
		);
		$this->assertSame( 3, $sum['total'] );
		$this->assertSame( array( 'Sport' => 2, 'Politik' => 1 ), $sum['by_ressort'] );
		$this->assertSame( array( 2, 3, 1 ), array_column( $sum['list'], 'id' ) );
	}

	public function test_provider_figures_hide_shares_below_the_minimum(): void {
		$rows = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$rows[] = array( 'provider' => 'a', 'model' => 'm', 'status' => 0 === $i % 5 ? 'held' : 'checked', 'rounds' => 0 === $i % 5 ? 2 : 1, 'duration_ms' => 1000 * ( $i + 1 ), 'error' => '' );
		}
		$rows[] = array( 'provider' => 'a', 'model' => 'm', 'status' => 'error', 'rounds' => 1, 'duration_ms' => 0, 'error' => 'no valid JSON' );
		$rows[] = array( 'provider' => 'b', 'model' => 'x', 'status' => 'error', 'rounds' => 1, 'duration_ms' => 0, 'error' => 'HTTP 429' );
		$out    = Quality::by_provider( $rows );
		$this->assertSame( 'a', $out[0]['provider'] );
		$this->assertSame( 26, $out[0]['checks'] );
		$this->assertSame( 5, $out[0]['held'] );
		$this->assertSame( 5, $out[0]['corrected'] );
		$this->assertSame( 1, $out[0]['no_json'] );
		$this->assertEqualsWithDelta( 5 / 26, $out[0]['share_held'], 0.0001 );
		$this->assertSame( 13.0, $out[0]['median_s'] );
		$this->assertNull( $out[1]['share_errors'], 'one check: too little data' );
		$this->assertSame( array( 'rate_limit' => 1 ), $out[1]['error_kinds'] );
	}
}
