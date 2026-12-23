<?php

namespace Factchecker\Tests;

use Factchecker\Admin\StatsPage;
use Factchecker\Stats\Collector;
use Factchecker\Stats\Compute;
use Factchecker\Stats\Nightly;
use Factchecker\Stats\Report;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AiWpStubs.php';
require_once __DIR__ . '/Support/AdminWpStubs.php';

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

final class StatsTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	public function test_articles_are_counted_by_tier_and_section(): void {
		$rows = array();
		Compute::articles(
			$rows,
			array(
				array(
					'source_id'   => 1,
					'publisher'   => 'A',
					'text_origin' => 'linked_article',
					'title'       => 't',
					'text'        => str_repeat( 'Wort ', 80 ),
					'event_id'    => 5,
				),
				array(
					'source_id'   => 1,
					'publisher'   => 'A',
					'text_origin' => 'meta',
					'title'       => 't',
					'text'        => 'kurz',
					'event_id'    => 5,
				),
				array(
					'source_id'   => 1,
					'publisher'   => 'A',
					'text_origin' => 'rss',
					'title'       => 't',
					'text'        => '',
					'event_id'    => 0,
				),
			),
			array( 5 => 'Politik' )
		);
		$this->assertSame( 1, $rows['1|Politik']['full_text'] );
		$this->assertSame( 2, $rows['1|Politik']['articles'] );
		$this->assertSame( 1, $rows['1|']['meta'] );
	}

	public function test_speed_counts_firsts_and_lags_only_with_two_sources(): void {
		$rows = array();
		Compute::speed(
			$rows,
			array(
				array(
					'ressort'  => 'Sport',
					'articles' => array(
						array(
							'source_id' => 1,
							'publisher' => 'A',
							't'         => 1000,
						),
						array(
							'source_id' => 2,
							'publisher' => 'B',
							't'         => 1600,
						),
						array(
							'source_id' => 2,
							'publisher' => 'B',
							't'         => 900000,
						),
						array(
							'source_id' => 3,
							'publisher' => 'C',
							't'         => 1000 + 3600,
						),
					),
				),
				array(
					'ressort'  => 'Sport',
					'articles' => array(
						array(
							'source_id' => 1,
							'publisher' => 'A',
							't'         => 5000,
						),
					),
				),
			)
		);
		$this->assertSame( 1, $rows['1|Sport']['events'], 'single-source event ignored' );
		$this->assertSame( 1, $rows['1|Sport']['firsts'] );
		$this->assertSame( array( 10 ), $rows['2|Sport']['lags'], 'earliest article of the source counts: 600 s = 10 min' );
		$this->assertSame( array( 60 ), $rows['3|Sport']['lags'] );
		$this->assertSame( 0, $rows['2|Sport']['firsts'] );
	}

	public function test_claims_count_support_confirmation_and_dispute(): void {
		$rows = array();
		Compute::claims(
			$rows,
			array(
				array(
					'ressort'  => '',
					'rating'   => 'multiple',
					'evidence' => array(
						array(
							'source_id' => 1,
							'stance'    => 'stuetzt',
						),
						array(
							'source_id' => 2,
							'stance'    => 'widerspricht',
						),
					),
				),
				array(
					'ressort'  => '',
					'rating'   => 'contradictory',
					'evidence' => array(
						array(
							'source_id' => 1,
							'stance'    => 'stuetzt',
						),
					),
				),
				array(
					'ressort'  => '',
					'rating'   => 'single',
					'evidence' => array(
						array(
							'source_id' => 1,
							'stance'    => 'stuetzt',
						),
					),
				),
			)
		);
		$this->assertSame( 3, $rows['1|']['supports'] );
		$this->assertSame( 1, $rows['1|']['confirmed'] );
		$this->assertSame( 1, $rows['1|']['contradicted'] );
		$this->assertSame( 1, $rows['2|']['disputes'] );
	}

	public function test_copies_oldest_is_template_others_derived_and_pairs_are_counted(): void {
		$rows   = array();
		$checks = array(
			array(
				'ressort'  => '',
				'members'  => array(
					10 => array(
						'source_id' => 1,
						'publisher' => 'A',
						't'         => 100,
					),
					11 => array(
						'source_id' => 2,
						'publisher' => 'B',
						't'         => 200,
					),
					12 => array(
						'source_id' => 3,
						'publisher' => 'C',
						't'         => 150,
					),
					13 => array(
						'source_id' => 4,
						'publisher' => 'D',
						't'         => 50,
					),
				),
				'clusters' => array(
					10 => 0,
					11 => 0,
					12 => 0,
					13 => 1,
				),
			),
		);
		$pairs  = Compute::copies( $rows, $checks );
		$this->assertSame( 1, $rows['1|']['templates'] );
		$this->assertSame( 1, $rows['2|']['derived'] );
		$this->assertSame( 1, $rows['3|']['derived'] );
		$this->assertSame( 0, $rows['4|']['derived'] + $rows['4|']['templates'], 'alone in its cluster' );
		$this->assertEquals(
			array(
				'2|1' => 1,
				'3|1' => 1,
			),
			$pairs
		);
		$this->assertSame( 1, $rows['4|']['checked'] );
	}

	private function counters( int $supports, int $confirmed ): array {
		return array(
			array(
				'source_id'    => 1,
				'ressort'      => 'A',
				'publisher'    => 'Quelle',
				'articles'     => 30,
				'full_text'    => 15,
				'teaser'       => 10,
				'meta'         => 5,
				'checked'      => 25,
				'templates'    => 2,
				'derived'      => 5,
				'events'       => 22,
				'firsts'       => 11,
				'lags'         => array( 5, 10, 20 ),
				'supports'     => $supports,
				'confirmed'    => $confirmed,
				'contradicted' => 0,
				'disputes'     => 0,
			),
			array(
				'source_id'    => 1,
				'ressort'      => 'B',
				'publisher'    => 'Quelle',
				'articles'     => 0,
				'full_text'    => 0,
				'teaser'       => 0,
				'meta'         => 0,
				'checked'      => 0,
				'templates'    => 0,
				'derived'      => 0,
				'events'       => 0,
				'firsts'       => 0,
				'lags'         => array( 40 ),
				'supports'     => 0,
				'confirmed'    => 0,
				'contradicted' => 0,
				'disputes'     => 0,
			),
		);
	}

	public function test_report_sums_and_needs_the_minimum_amount(): void {
		$r = Report::by_source( $this->counters( 25, 20 ) )[1];
		$this->assertSame( 0.5, $r['full_share'] );
		$this->assertSame( 0.8, $r['hit_rate'] );
		$this->assertSame( 25, $r['statements'] );
		$this->assertTrue( $r['enough_statements'] );
		$this->assertSame( 0.2, $r['copy_share'] );
		$this->assertSame( 0.5, $r['first_share'] );
		$this->assertSame( 15.0, $r['median_lag'], 'median of 5,10,20,40' );
		$few = Report::by_source( $this->counters( 19, 19 ) )[1];
		$this->assertNull( $few['hit_rate'], 'under 20 statements: too little data' );
		$this->assertNull( $few['full_share'], 'under 20 statements: no figures at all' );
		$this->assertFalse( $few['enough_statements'] );
		$only = Report::by_source( $this->counters( 25, 20 ), 'B' )[1];
		$this->assertNull( $only['full_share'] );
		$this->assertSame( array( 40.0 ), array( Report::median( array( 40 ) ) ) );
		$this->assertNull( Report::median( array() ) );
	}

	public function test_sort_puts_missing_figures_last_and_csv_defuses_formulas(): void {
		$rows = array(
			array(
				'name'        => '=cmd',
				'articles'    => 5,
				'full_share'  => null,
				'hit_rate'    => null,
				'supports'    => 0,
				'checked'     => 0,
				'copy_share'  => null,
				'firsts'      => 0,
				'events'      => 0,
				'first_share' => null,
				'median_lag'  => null,
			),
			array(
				'name'        => 'Bunt "B"',
				'articles'    => 50,
				'full_share'  => 0.5,
				'hit_rate'    => 0.9,
				'supports'    => 30,
				'checked'     => 30,
				'copy_share'  => 0.1,
				'firsts'      => 3,
				'events'      => 30,
				'first_share' => 0.1,
				'median_lag'  => 12.5,
			),
		);
		$this->assertSame( 'Bunt "B"', Report::sort( $rows, 'full_share', true )[0]['name'] );
		$this->assertSame( 'Bunt "B"', Report::sort( $rows, 'full_share', false )[0]['name'], 'ascending too: missing last' );
		$csv = Report::csv( $rows );
		$this->assertStringContainsString( "\"'=cmd\"", $csv );
		$this->assertStringContainsString( '"Bunt ""B""",50,50,30,90,30,10,3,30,10,12.5', $csv );
	}

	public function test_nightly_days_are_after_the_last_one_and_capped(): void {
		$now = (int) strtotime( '2026-12-20 04:00:00 UTC' );
		$this->assertSame( array( '2026-12-18', '2026-12-19' ), Nightly::pending_days( '2026-12-17', $now ) );
		$this->assertSame( array(), Nightly::pending_days( '2026-12-19', $now ) );
		$first = Nightly::pending_days( '', $now );
		$this->assertCount( 14, $first );
		$this->assertSame( '2026-11-20', $first[0], 'first start 30 days back' );
	}

	public function test_article_time_prefers_a_plausible_feed_time(): void {
		$this->assertSame( 900, Collector::article_time( 900, 1000 ) );
		$this->assertSame( 1000, Collector::article_time( 0, 1000 ) );
		$this->assertSame( 1000, Collector::article_time( 1000 - 2 * DAY_IN_SECONDS, 1000 ), 'feed time days before: ignored' );
		$this->assertSame( 1000, Collector::article_time( 2000, 1000 ), 'feed time in the future: ignored' );
	}

	public function test_period_is_seven_thirty_or_ninety_days_ending_yesterday(): void {
		$now = (int) strtotime( '2026-12-20 12:00:00 UTC' );
		$this->assertSame( 30, StatsPage::DAYS_DEFAULT );
		$this->assertSame( 90, StatsPage::DAYS_COMPARE );
		$this->assertSame( array( '2026-11-20', '2026-12-19', 30 ), StatsPage::period( 5, $now ), 'unknown periods use the default of 30 days' );
		$this->assertSame( array( '2026-11-20', '2026-12-19', 30 ), StatsPage::period( StatsPage::DAYS_DEFAULT, $now ) );
		$this->assertSame( array( '2026-09-21', '2026-12-19', 90 ), StatsPage::period( StatsPage::DAYS_COMPARE, $now ), '90 days for the comparison' );
		$this->assertSame( array( '2026-12-13', '2026-12-19', 7 ), StatsPage::period( 7, $now ) );
		$this->assertSame( '–', StatsPage::pct( null ) );
	}

	public function test_a_source_needs_twenty_statements_before_a_rate_is_shown(): void {
		$this->assertSame( 20, Report::MIN_STATEMENTS );
		add_filter( 'factchecker_stats_min', static fn( $min ): int => 5 );
		$this->assertSame( 20, Report::min(), 'the filter cannot lower the agreed minimum' );
		$this->assertTrue( Report::enough_statements( 20 ) );
		$this->assertTrue( Report::enough_statements( 21 ) );
		$this->assertFalse( Report::enough_statements( 19 ) );
		$few = Report::by_source( $this->counters( 19, 19 ) )[1];
		$this->assertNull( $few['hit_rate'], 'under 20 statements: no figure' );
		$enough = Report::by_source( $this->counters( 20, 15 ) )[1];
		$this->assertEqualsWithDelta( 0.75, $enough['hit_rate'], 0.0001 );
	}
}
