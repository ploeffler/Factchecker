<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Extra;
use PHPUnit\Framework\TestCase;

final class StatsExtraTest extends TestCase {

	private function sums( float $usd ): array {
		return array(
			'calls'  => 10,
			'input'  => 1000,
			'output' => 500,
			'usd'    => $usd,
		);
	}

	public function test_cost_per_check(): void {
		$rows = Extra::cost_rows(
			array(
				'c1' => array(
					'm-a' => $this->sums( 1.0 ),
					'm-b' => $this->sums( 4.0 ),
				),
			),
			array( 'c1' => 'Claude' ),
			array(
				'm-a' => 4,
				'm-b' => 0,
			)
		);
		$this->assertSame( 'm-b', $rows[0]['model'] );
		$this->assertNull( $rows[0]['per_check'] );
		$this->assertSame( 'Claude', $rows[0]['connection'] );
		$this->assertSame( 1500, $rows[0]['tokens'] );
		$this->assertEqualsWithDelta( 0.25, $rows[1]['per_check'], 0.0001 );
	}

	public function test_unknown_price_gives_no_cost(): void {
		$s        = $this->sums( 0.0 );
		$s['usd'] = null;
		$rows     = Extra::cost_rows( array( 'c1' => array( 'x' => $s ) ), array(), array( 'x' => 3 ) );
		$this->assertNull( $rows[0]['usd'] );
		$this->assertNull( $rows[0]['per_check'] );
		$this->assertSame( 'c1', $rows[0]['connection'] );
	}

	public function test_breaking_counts_and_reasons(): void {
		$events = array(
			array(
				'reason' => 'severe',
				'rating' => 'multiple',
			),
			array(
				'reason' => 'severe',
				'rating' => 'contradictory',
			),
			array(
				'reason' => 'marked',
				'rating' => 'held',
			),
			array(
				'reason' => 'marked',
				'rating' => '',
			),
		);
		$sum    = Extra::breaking( $events );
		$this->assertSame( 4, $sum['total'] );
		$this->assertSame( 3, $sum['checked'] );
		$this->assertSame( 2, $sum['not_confirmed'] );
		$this->assertNull( $sum['share'], 'too few checked events' );
		$this->assertSame( 1, $sum['reasons']['severe']['not_confirmed'] );
		$this->assertSame( 2, $sum['reasons']['marked']['total'] );
	}

	public function test_share_from_minimum(): void {
		$events = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$events[] = array(
				'reason' => 'severe',
				'rating' => $i < 5 ? 'unverifiable' : 'single',
			);
		}
		$this->assertEqualsWithDelta( 0.25, Extra::breaking( $events )['share'], 0.0001 );
	}
}
