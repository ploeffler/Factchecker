<?php
namespace Factchecker\Tests;

use Factchecker\Related\Scorer;
use PHPUnit\Framework\TestCase;

final class RelatedTest extends TestCase {
	private function post( array $over = array() ): array {
		return $over + array(
			'tags'      => array(),
			'section'   => 'politik',
			'sub'       => '',
			'countries' => array(),
			'focus'     => array(),
			'time'      => 1000000,
		);
	}

	public function test_a_shared_focus_topic_outweighs_everything_else(): void {
		$a = $this->post( array( 'focus' => array( 5 ) ) );
		$b = $this->post( array( 'focus' => array( 5 ), 'section' => 'sport' ) );
		$this->assertGreaterThanOrEqual( 10.0, Scorer::score( $a, $b, array(), 20 ) );
	}

	public function test_rare_keywords_count_more_than_common_ones(): void {
		$rare   = Scorer::tag_points( array( 'a' ), array( 'a' => 2 ), 100 );
		$common = Scorer::tag_points( array( 'a' ), array( 'a' => 15 ), 100 );
		$this->assertGreaterThan( $common, $rare );
		$this->assertSame( 0.0, Scorer::tag_points( array( 'a' ), array( 'a' => 30 ), 100 ), 'in more than a fifth of the posts: no points' );
	}

	public function test_one_common_keyword_does_not_reach_the_minimum(): void {
		$a     = $this->post( array( 'tags' => array( 'polizei' ) ) );
		$b     = $this->post( array( 'tags' => array( 'polizei' ), 'section' => 'chronik' ) );
		$score = Scorer::score( $a, $b, array( 'polizei' => 12 ), 100 );
		$this->assertLessThan( Scorer::MIN_POINTS, $score );
	}

	public function test_two_shared_keywords_and_the_section_reach_it(): void {
		$a     = $this->post( array( 'tags' => array( 'wien', 'brand' ) ) );
		$b     = $this->post( array( 'tags' => array( 'wien', 'brand' ) ) );
		$score = Scorer::score( $a, $b, array( 'wien' => 3, 'brand' => 3 ), 50 );
		$this->assertGreaterThanOrEqual( Scorer::MIN_POINTS, $score );
	}

	public function test_time_factor_falls_with_age(): void {
		$this->assertSame( 1.0, Scorer::time_factor( 2 ) );
		$this->assertEqualsWithDelta( 0.4, Scorer::time_factor( 200 ), 0.0001 );
		$this->assertLessThan( Scorer::time_factor( 10 ), Scorer::time_factor( 40 ) );
		$this->assertSame( Scorer::time_factor( 10 ), Scorer::time_factor( -10 ) );
	}

	public function test_rank_applies_minimum_order_limit_and_source_cap(): void {
		$scores  = array(
			1 => 9.0,
			2 => 9.0,
			3 => 8.0,
			4 => 3.0,
			5 => 7.0,
			6 => 6.0,
		);
		$times   = array(
			1 => 100,
			2 => 200,
			3 => 50,
			4 => 999,
			5 => 10,
			6 => 5,
		);
		$sources = array(
			1 => 7,
			2 => 7,
			3 => 7,
			5 => 8,
			6 => 8,
		);
		$this->assertSame( array( 2, 1, 5, 6 ), Scorer::rank( $scores, $times, $sources, 4.0, 4 ), 'tie: newer first; third post of source 7 skipped; below the minimum left out' );
		$this->assertSame( array( 2, 1 ), Scorer::rank( $scores, $times, $sources, 4.0, 2 ) );
		$this->assertSame( array(), Scorer::rank( array( 1 => 1.0 ), array(), array(), 4.0, 4 ), 'nothing above the minimum: empty' );
	}
}
