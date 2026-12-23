<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Collector;
use Factchecker\Stats\Compute;
use Factchecker\Stats\Evaluation;
use Factchecker\Stats\Table;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/MirrorWpStubs.php';

/**
 * Database stand-in for the evaluation: answers the queries by table name and records the writes.
 */
final class EvaluationFakeWpdb {

	public string $prefix = 'wp_';

	/**
	 * Daily counters (fc_stats).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $stats = array();

	/**
	 * Article rows of the daily counter query (fc_articles, ARRAY_A).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $article_rows = array();

	/**
	 * Durable per-claim rows (fc_stat_claims).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $claims = array();

	/**
	 * Durable cluster rows (fc_stat_clusters).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $clusters = array();

	/**
	 * Stored evaluation (fc_stat_report).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $report = array();

	/**
	 * Raw claim rows of the fallback query.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $raw_claims = array();

	/**
	 * Raw check rows of the fallback queries.
	 *
	 * @var object[]
	 */
	public array $checks = array();

	/**
	 * Raw article rows of the fallback queries.
	 *
	 * @var object[]
	 */
	public array $articles = array();

	/**
	 * Event rows for the section lookup.
	 *
	 * @var object[]
	 */
	public array $events = array();

	public int $generated = 0;

	/**
	 * Replace calls in order.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>}>
	 */
	public array $replaces = array();

	/**
	 * Delete calls in order.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>}>
	 */
	public array $deletes = array();

	/**
	 * Insert calls in order.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>}>
	 */
	public array $inserts = array();

	/**
	 * Queries in order.
	 *
	 * @var string[]
	 */
	public array $queries = array();

	public function prepare( string $query, ...$args ): string {
		return $query;
	}

	public function get_results( $query, $mode = null ) {
		$query           = (string) $query;
		$this->queries[] = $query;
		if ( str_contains( $query, 'fc_stat_report' ) ) {
			return $this->report;
		}
		if ( str_contains( $query, 'fc_stat_claims' ) ) {
			return $this->claims;
		}
		if ( str_contains( $query, 'fc_stat_clusters' ) ) {
			return $this->clusters;
		}
		if ( str_contains( $query, 'fc_stats' ) ) {
			return $this->stats;
		}
		if ( str_contains( $query, 'FROM wp_fc_claims cl' ) ) {
			return $this->raw_claims;
		}
		if ( str_contains( $query, 'FROM wp_fc_events e JOIN' ) ) {
			return $this->events;
		}
		if ( str_contains( $query, 'FROM wp_fc_checks' ) ) {
			return $this->checks;
		}
		if ( str_contains( $query, 'SELECT id, source_id, publisher, text_origin' ) ) {
			return $this->article_rows;
		}
		if ( str_contains( $query, 'FROM wp_fc_articles' ) ) {
			return $this->articles;
		}
		return array();
	}

	public function get_var( $query ) {
		$this->queries[] = (string) $query;
		return $this->generated;
	}

	public function delete( $table, $where ) {
		$this->deletes[] = array( (string) $table, (array) $where );
		return 1;
	}

	public function replace( $table, $data ) {
		$this->replaces[] = array( (string) $table, (array) $data );
		return 1;
	}

	public function insert( $table, $data ) {
		$this->inserts[] = array( (string) $table, (array) $data );
		return 1;
	}
}

final class EvaluationTest extends TestCase {

	private EvaluationFakeWpdb $db;

	protected function setUp(): void {
		factchecker_test_reset();
		$this->db                = new EvaluationFakeWpdb();
		$GLOBALS['wpdb']         = $this->db;
		$GLOBALS['fc_scheduled'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['fc_scheduled'] );
	}

	/**
	 * Daily counter row with all columns.
	 *
	 * @param string $day      Date.
	 * @param string $ressort  Section.
	 * @param int    $articles Articles.
	 * @param int    $full     Full texts.
	 * @param int[]  $lags     Lags in minutes.
	 * @return array<string,mixed>
	 */
	private function counter( string $day, string $ressort, int $articles, int $full, array $lags, int $source = 1 ): array {
		$row = array(
			'day'       => $day,
			'source_id' => $source,
			'ressort'   => $ressort,
			'publisher' => 'Quelle A',
			'lags'      => $lags,
		);
		foreach ( Table::COUNTERS as $column ) {
			$row[ $column ] = 0;
		}
		$row['articles']  = $articles;
		$row['full_text'] = $full;
		return $row;
	}

	/**
	 * Daily counter row as the database returns it: lags as a comma list.
	 *
	 * @param string $day      Date.
	 * @param string $ressort  Section.
	 * @param int    $articles Articles.
	 * @param int    $full     Full texts.
	 * @param int[]  $lags     Lags in minutes.
	 * @return array<string,mixed>
	 */
	private function db_counter( string $day, string $ressort, int $articles, int $full, array $lags ): array {
		$row         = $this->counter( $day, $ressort, $articles, $full, $lags );
		$row['lags'] = implode( ',', $lags );
		return $row;
	}

	/**
	 * Stored report row as the database returns it.
	 *
	 * @param string $day      Date.
	 * @param string $ressort  Section.
	 * @param int    $articles Articles.
	 * @param int    $full     Full texts.
	 * @param int[]  $lags     Lags in minutes.
	 * @return array<string,mixed>
	 */
	private function report_row( string $day, string $ressort, int $articles, int $full, array $lags ): array {
		$row                 = $this->db_counter( $day, $ressort, $articles, $full, $lags );
		$row['period']       = 30;
		$row['generated_at'] = 1234;
		return $row;
	}

	public function test_periods_default_to_thirty_days_and_compare_ninety(): void {
		$now = (int) strtotime( '2026-12-20 12:00:00 UTC' );
		$this->assertSame( array( 7, 30, 90 ), Evaluation::PERIODS );
		$this->assertSame( 30, Evaluation::DEFAULT_DAYS );
		$this->assertSame( 90, Evaluation::COMPARE_DAYS );
		$this->assertSame( array( '2026-11-20', '2026-12-19', 30 ), Evaluation::period( 5, $now ), 'unknown periods use 30 days' );
		$this->assertSame( array( '2026-09-21', '2026-12-19', 90 ), Evaluation::period( 90, $now ) );
		$this->assertSame( array( '2026-12-13', '2026-12-19', 7 ), Evaluation::period( 7, $now ) );
	}

	public function test_sum_adds_sections_and_a_total_and_can_cut_a_day(): void {
		$rows = array(
			$this->counter( '2026-12-18', 'Politik', 3, 2, array( 10, 20 ) ),
			$this->counter( '2026-12-19', 'Politik', 2, 1, array( 30 ) ),
			$this->counter( '2026-12-19', 'Sport', 1, 0, array() ),
		);
		$sum  = Evaluation::sum( $rows );
		$this->assertSame( array( '1|Politik', '1|Sport' ), array_keys( $sum ) );
		$this->assertSame( 5, $sum['1|Politik']['articles'] );
		$this->assertSame( 3, $sum['1|Politik']['full_text'] );
		$this->assertSame( array( 10, 20, 30 ), $sum['1|Politik']['lags'] );
		$this->assertSame( 1, $sum['1|Sport']['articles'] );
		$this->assertSame( 'Quelle A', $sum['1|Politik']['publisher'] );
		$cut = Evaluation::sum( $rows, '2026-12-19' );
		$this->assertSame( 2, $cut['1|Politik']['articles'], 'the older day is left out' );
		$this->assertSame( array( 30 ), $cut['1|Politik']['lags'] );
	}

	public function test_a_row_without_section_stays_one_row(): void {
		$sum = Evaluation::sum( array( $this->counter( '2026-12-19', '', 4, 1, array( 5 ) ) ) );
		$this->assertSame( array( '1|' ), array_keys( $sum ) );
		$this->assertSame( 4, $sum['1|']['articles'] );
		$this->assertSame( array( 5 ), $sum['1|']['lags'] );
	}

	public function test_stored_prefers_the_nightly_result(): void {
		$this->db->generated = 1234;
		$this->db->report    = array( $this->report_row( '2026-12-19', '', 7, 3, array( 9 ) ) );
		$this->db->stats     = array( $this->db_counter( '2026-12-19', '', 99, 99, array( 99 ) ) );
		$rows                = Evaluation::stored( 30 );
		$this->assertSame( 7, $rows[0]['articles'] );
		$this->assertSame( 1234, Evaluation::generated( 30 ) );
	}

	public function test_stored_falls_back_to_the_daily_counters_before_the_first_night(): void {
		$this->db->generated = 0;
		$this->db->stats     = array( $this->db_counter( '2026-12-19', 'Politik', 5, 2, array( 10 ) ) );
		$rows                = Evaluation::stored( 30 );
		$this->assertCount( 1, $rows, 'one row per source and section' );
		$this->assertSame( 5, $rows[0]['articles'] );
		$this->assertSame( 0, Evaluation::generated( 30 ) );
	}

	public function test_refresh_stores_seven_thirty_and_ninety_days_with_the_older_day_only_in_the_long_period(): void {
		$now             = (int) strtotime( '2026-12-20 04:00:00 UTC' );
		$this->db->stats = array(
			$this->db_counter( '2026-12-19', '', 2, 1, array( 10 ) ),
			$this->db_counter( '2026-10-01', 'Politik', 5, 4, array( 20 ) ),
		);
		$written         = Evaluation::refresh( $now );
		$this->assertSame( 4, $written, 'one row per period, plus the section row of the older day in the 90-day view' );
		$periods = array();
		foreach ( $this->db->replaces as $replace ) {
			$this->assertSame( 'wp_fc_stat_report', $replace[0] );
			$periods[ (int) $replace[1]['period'] ][] = (int) $replace[1]['articles'];
		}
		$this->assertSame( array( 7, 30, 90 ), array_keys( $periods ) );
		$this->assertSame( array( 2 ), $periods[7] );
		$this->assertSame( array( 2 ), $periods[30] );
		$this->assertSame( array( 2, 5 ), $periods[90], 'the day in October only counts in the 90-day comparison' );
		$this->assertSame( $now, (int) $this->db->replaces[0][1]['generated_at'] );
		$this->assertSame(
			array(
				'at'   => $now,
				'rows' => 4,
			),
			get_option( Evaluation::STATE )
		);
	}

	public function test_day_claims_reads_the_durable_rows_and_feeds_the_quality_counters(): void {
		$this->db->claims = array(
			array(
				'event_id'  => 7,
				'ressort'   => 'Politik',
				'claim_key' => 'k1',
				'source_id' => 101,
				'rating'    => 'multiple',
				'stance'    => 'stuetzt',
			),
			array(
				'event_id'  => 7,
				'ressort'   => 'Politik',
				'claim_key' => 'k1',
				'source_id' => 102,
				'rating'    => 'multiple',
				'stance'    => 'widerspricht',
			),
			array(
				'event_id'  => 7,
				'ressort'   => 'Politik',
				'claim_key' => 'k2',
				'source_id' => 101,
				'rating'    => 'contradictory',
				'stance'    => 'stuetzt',
			),
		);
		$claims           = Evaluation::day_claims( '2026-12-20' );
		$this->assertCount( 2, $claims );
		$this->assertSame( 'Politik', $claims[0]['ressort'] );
		$this->assertSame( 'multiple', $claims[0]['rating'] );
		$this->assertCount( 2, $claims[0]['evidence'] );
		$rows = array();
		Compute::claims( $rows, $claims );
		$this->assertSame( 2, $rows['101|Politik']['supports'] );
		$this->assertSame( 1, $rows['101|Politik']['confirmed'] );
		$this->assertSame( 1, $rows['101|Politik']['contradicted'] );
		$this->assertSame( 1, $rows['102|Politik']['disputes'] );
	}

	public function test_day_claims_falls_back_to_the_raw_tables(): void {
		$this->db->claims     = array();
		$this->db->raw_claims = array(
			array(
				'id'        => 1,
				'event_id'  => 7,
				'rating'    => 'multiple',
				'stance'    => 'stuetzt',
				'source_id' => 101,
				'publisher' => 'Quelle A',
			),
			array(
				'id'        => 1,
				'event_id'  => 7,
				'rating'    => 'multiple',
				'stance'    => 'widerspricht',
				'source_id' => 102,
				'publisher' => 'Quelle B',
			),
		);
		$this->db->events     = array(
			(object) array(
				'id'      => 7,
				'details' => (string) wp_json_encode( array( 'ressort' => 'Sport' ) ),
			),
		);
		$claims               = Evaluation::day_claims( '2026-12-20' );
		$this->assertCount( 1, $claims );
		$this->assertSame( 'Sport', $claims[0]['ressort'] );
		$this->assertCount( 2, $claims[0]['evidence'] );
		$this->assertSame( 'Quelle B', $claims[0]['evidence'][1]['publisher'] );
	}

	public function test_day_events_reads_the_durable_clusters_and_feeds_speed_and_same_wording(): void {
		$this->db->clusters = array(
			array(
				'event_id'      => 7,
				'ressort'       => 'Sport',
				'article_id'    => 11,
				'source_id'     => 101,
				'publisher'     => 'Quelle A',
				'cluster_no'    => 1,
				'published_at'  => 1000,
				'first_seen_at' => 1100,
			),
			array(
				'event_id'      => 7,
				'ressort'       => 'Sport',
				'article_id'    => 12,
				'source_id'     => 102,
				'publisher'     => 'Quelle B',
				'cluster_no'    => 1,
				'published_at'  => 0,
				'first_seen_at' => 1300,
			),
		);
		$events             = Evaluation::day_events( '2026-12-20' );
		$this->assertCount( 1, $events );
		$this->assertSame( 'Sport', $events[0]['ressort'] );
		$this->assertSame( 1000, $events[0]['members'][11]['t'], 'plausible feed time' );
		$this->assertSame( 1300, $events[0]['members'][12]['t'], 'no feed time: first sight' );
		$this->assertSame(
			array(
				11 => 1,
				12 => 1,
			),
			$events[0]['clusters']
		);

		$rows = array();
		Compute::speed( $rows, $events );
		Compute::copies( $rows, $events );
		$this->assertSame( 1, $rows['101|Sport']['firsts'] );
		$this->assertSame( 1, $rows['101|Sport']['templates'] );
		$this->assertSame( 1, $rows['102|Sport']['derived'] );
		$this->assertSame( array( 5 ), $rows['102|Sport']['lags'], '300 s behind = 5 min' );
	}

	public function test_day_events_falls_back_to_the_raw_checks(): void {
		$this->db->clusters = array();
		$this->db->checks   = array(
			(object) array(
				'event_id' => 7,
				'details'  => (string) wp_json_encode(
					array(
						'ressort'  => 'Politik',
						'clusters' => array(
							11 => 1,
							12 => 2,
						),
					)
				),
			),
		);
		$this->db->articles = array(
			(object) array(
				'id'            => 11,
				'event_id'      => 7,
				'source_id'     => 101,
				'publisher'     => 'Quelle A',
				'published_at'  => 1000,
				'first_seen_at' => 1100,
			),
			(object) array(
				'id'            => 12,
				'event_id'      => 7,
				'source_id'     => 102,
				'publisher'     => 'Quelle B',
				'published_at'  => 0,
				'first_seen_at' => 1200,
			),
		);
		$events             = Evaluation::day_events( '2026-12-20' );
		$this->assertCount( 1, $events );
		$this->assertSame( 'Politik', $events[0]['ressort'] );
		$this->assertCount( 2, $events[0]['members'] );
		$this->assertSame(
			array(
				11 => 1,
				12 => 2,
			),
			$events[0]['clusters']
		);
	}

	public function test_the_nightly_count_reads_the_durable_results(): void {
		$day                    = '2026-12-20';
		$this->db->article_rows = array(
			array(
				'id'          => 11,
				'source_id'   => 101,
				'publisher'   => 'Quelle A',
				'text_origin' => 'linked_article',
				'title'       => 'Titel',
				'text'        => 'Volltext der Meldung',
				'event_id'    => 7,
			),
			array(
				'id'          => 12,
				'source_id'   => 102,
				'publisher'   => 'Quelle B',
				'text_origin' => 'rss',
				'title'       => 'Titel',
				'text'        => 'kurz',
				'event_id'    => 7,
			),
		);
		$this->db->events       = array(
			(object) array(
				'id'      => 7,
				'details' => (string) wp_json_encode( array( 'ressort' => 'Politik' ) ),
			),
		);
		$this->db->clusters     = array(
			array(
				'event_id'      => 7,
				'ressort'       => 'Politik',
				'article_id'    => 11,
				'source_id'     => 101,
				'publisher'     => 'Quelle A',
				'cluster_no'    => 1,
				'published_at'  => 1000,
				'first_seen_at' => 1100,
			),
			array(
				'event_id'      => 7,
				'ressort'       => 'Politik',
				'article_id'    => 12,
				'source_id'     => 102,
				'publisher'     => 'Quelle B',
				'cluster_no'    => 1,
				'published_at'  => 0,
				'first_seen_at' => 1300,
			),
		);
		$this->db->claims       = array(
			array(
				'event_id'  => 7,
				'ressort'   => 'Politik',
				'claim_key' => 'k1',
				'source_id' => 101,
				'rating'    => 'multiple',
				'stance'    => 'stuetzt',
			),
			array(
				'event_id'  => 7,
				'ressort'   => 'Politik',
				'claim_key' => 'k1',
				'source_id' => 102,
				'rating'    => 'multiple',
				'stance'    => 'widerspricht',
			),
		);
		$this->assertSame( 2, Collector::run_day( $day ) );
		$stats = array();
		$pairs = array();
		foreach ( $this->db->inserts as $insert ) {
			if ( 'wp_fc_stats' === $insert[0] ) {
				$stats[ (int) $insert[1]['source_id'] ] = $insert[1];
			}
			if ( 'wp_fc_stat_pairs' === $insert[0] ) {
				$pairs[] = $insert[1];
			}
		}
		$this->assertSame( $day, $stats[101]['day'] );
		$this->assertSame( 1, $stats[101]['articles'] );
		$this->assertSame( 1, $stats[101]['full_text'], 'linked article with text' );
		$this->assertSame( 1, $stats[101]['checked'] );
		$this->assertSame( 1, $stats[101]['templates'] );
		$this->assertSame( 1, $stats[101]['supports'] );
		$this->assertSame( 1, $stats[101]['confirmed'] );
		$this->assertSame( 1, $stats[101]['firsts'] );
		$this->assertSame( 1, $stats[102]['derived'] );
		$this->assertSame( 1, $stats[102]['disputes'] );
		$this->assertSame( '5', (string) $stats[102]['lags'], '300 s behind, stored as a comma list' );
		$this->assertSame(
			array(
				array(
					'day'       => $day,
					'source_id' => 102,
					'from_id'   => 101,
					'n'         => 1,
				),
			),
			$pairs
		);
	}

	public function test_stored_reads_only_the_report_table_and_not_the_daily_counters(): void {
		$this->db->generated = 1234;
		$this->db->report    = array( $this->report_row( '2026-12-19', '', 7, 3, array( 9 ) ) );
		Evaluation::stored( 30 );
		$on_counters = array_filter( $this->db->queries, static fn( string $q ): bool => str_contains( $q, 'wp_fc_stats' ) );
		$this->assertSame( array(), $on_counters, 'the page never sums the daily counters once the figures are stored' );
	}

	public function test_the_sum_holds_a_thousand_sources_over_a_month(): void {
		$rows = array();
		for ( $source = 1; $source <= 1000; $source++ ) {
			for ( $day = 1; $day <= 30; $day++ ) {
				$rows[] = $this->counter( sprintf( '2026-11-%02d', $day ), 'Politik', 2, 1, array( $day ), $source );
			}
		}
		$sum = Evaluation::sum( $rows );
		$this->assertCount( 1000, $sum );
		$this->assertSame( 60, $sum['1000|Politik']['articles'] );
		$this->assertSame( 30, $sum['1000|Politik']['full_text'] );
		$this->assertCount( 30, $sum['1000|Politik']['lags'] );
	}

	public function test_the_nightly_hook_is_registered_and_scheduled(): void {
		Evaluation::register();
		$this->assertContains( array( Evaluation::class, 'run' ), $GLOBALS['factchecker_test_filters'][ Evaluation::HOOK ] );
		$this->assertArrayNotHasKey( Evaluation::HOOK, $GLOBALS['fc_scheduled'] );
		Evaluation::ensure_scheduled();
		$this->assertArrayHasKey( Evaluation::HOOK, $GLOBALS['fc_scheduled'] );
		$first = $GLOBALS['fc_scheduled'][ Evaluation::HOOK ];
		Evaluation::ensure_scheduled();
		$this->assertSame( $first, $GLOBALS['fc_scheduled'][ Evaluation::HOOK ], 'a planned run is kept' );
	}
}
