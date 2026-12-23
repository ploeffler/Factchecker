<?php

namespace Factchecker\Tests;

use Factchecker\Admin\StatsPage;
use Factchecker\Stats\Compute;
use Factchecker\Stats\Report;
use Factchecker\Stats\Table;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	eval( 'function number_format_i18n( $number, $decimals = 0 ) { return number_format( (float) $number, (int) $decimals ); }' );
}
if ( ! function_exists( 'wp_date' ) ) {
	eval( 'function wp_date( $format, $timestamp = null, $timezone = null ) { return gmdate( (string) $format, (int) $timestamp ); }' );
}
if ( ! function_exists( 'get_permalink' ) ) {
	eval( 'function get_permalink( $post = 0 ) { return "https://example.test/?p=" . (int) $post; }' );
}

/**
 * Single-source view: history, word-equality pairs and the events a source reported first (P19-06, #116).
 * Pure functions with small fixtures; the table reads only answer from an in-memory stand-in.
 */
final class SourceDetailTest extends TestCase {

	/**
	 * Database stand-in that answers by table name.
	 */
	private SourceDetailFakeWpdb $db;

	protected function setUp(): void {
		factchecker_test_reset();
		$this->db        = new SourceDetailFakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * Daily counter row.
	 *
	 * @param string $day      Date.
	 * @param int    $source   Source.
	 * @param string $ressort  Section.
	 * @param int    $articles Articles.
	 * @param int    $full     Full texts.
	 * @param int    $supports Statements.
	 * @param int[]  $lags     Lags in minutes.
	 * @return array<string,mixed>
	 */
	private function counter( string $day, int $source, string $ressort, int $articles, int $full, int $supports, array $lags ): array {
		$row              = Compute::blank( $source, $ressort, 'Quelle ' . $source );
		$row['day']       = $day;
		$row['articles']  = $articles;
		$row['full_text'] = $full;
		$row['supports']  = $supports;
		$row['firsts']    = 1;
		$row['events']    = count( $lags );
		$row['lags']      = $lags;
		return $row;
	}

	public function test_history_sums_the_sections_of_a_day_and_leaves_other_sources_out(): void {
		$rows    = array(
			$this->counter( '2026-12-19', 1, 'Politik', 4, 3, 2, array( 10, 20 ) ),
			$this->counter( '2026-12-19', 1, 'Sport', 2, 1, 1, array( 30 ) ),
			$this->counter( '2026-12-18', 1, 'Politik', 1, 1, 0, array() ),
			$this->counter( '2026-12-19', 2, 'Politik', 9, 9, 9, array( 5 ) ),
		);
		$history = Report::history( $rows, 1 );

		$this->assertSame( array( '2026-12-18', '2026-12-19' ), array_column( $history, 'day' ), 'oldest first' );
		$this->assertSame( 6, $history[1]['articles'] );
		$this->assertSame( 4, $history[1]['full_text'] );
		$this->assertSame( 3, $history[1]['supports'] );
		$this->assertSame( 20.0, $history[1]['median_lag'] );
		$this->assertNull( $history[0]['median_lag'], 'no lag without a second source' );
	}

	public function test_pairs_split_by_direction_and_the_share_needs_the_minimum(): void {
		$pairs = array(
			array(
				'source_id' => 1,
				'from_id'   => 2,
				'n'         => 3,
			),
			array(
				'source_id' => 1,
				'from_id'   => 3,
				'n'         => 5,
			),
			array(
				'source_id' => 4,
				'from_id'   => 1,
				'n'         => 2,
			),
		);
		$names = array(
			1 => 'A',
			2 => 'B',
			3 => 'C',
			4 => 'D',
		);
		$out   = Report::pair_rows( $pairs, 1, $names, 20 );

		$this->assertSame( array( 'C', 'B' ), array_column( $out['takes'], 'name' ), 'most frequent partner first' );
		$this->assertSame( 5, $out['takes'][0]['n'] );
		$this->assertEqualsWithDelta( 0.25, $out['takes'][0]['share'], 0.0001 );
		$this->assertSame( array( 'D' ), array_column( $out['gives'], 'name' ) );

		$few = Report::pair_rows( $pairs, 1, $names, 19 );
		$this->assertNull( $few['takes'][0]['share'], 'under 20 derived articles: no share' );
	}

	public function test_first_events_need_two_sources_and_show_the_median_lag_of_the_others(): void {
		$rows   = array(
			$this->member( 1, 1, 1000, 1100, 'Erste Meldung' ),
			$this->member( 1, 2, 1600, 1700 ),
			$this->member( 1, 3, 0, 4600 ),
			$this->member( 2, 1, 5000, 5000 ),
			$this->member( 3, 1, 5000, 5000 ),
			$this->member( 3, 2, 4900, 4900 ),
		);
		$events = Report::first_events( $rows, 1 );

		$this->assertCount( 1, $events, 'single-source events and events first reported by another source are left out' );
		$this->assertSame( 1, $events[0]['event_id'] );
		$this->assertSame( 'Erste Meldung', $events[0]['headline'] );
		$this->assertSame( 3, $events[0]['sources'] );
		$this->assertSame( 35.0, $events[0]['lag'], 'median of 10 and 60 minutes' );
	}

	/**
	 * Cluster member row.
	 *
	 * @param int    $event    Event id.
	 * @param int    $source   Source id.
	 * @param int    $published Time in the feed.
	 * @param int    $seen      First retrieval.
	 * @param string $headline  Event headline.
	 * @return array<string,mixed>
	 */
	private function member( int $event, int $source, int $published, int $seen, string $headline = '' ): array {
		return array(
			'event_id'      => $event,
			'ressort'       => 'Politik',
			'source_id'     => $source,
			'published_at'  => $published,
			'first_seen_at' => $seen,
			'headline'      => $headline,
			'post_id'       => 0,
		);
	}

	public function test_table_reads_one_source_and_parses_the_lags(): void {
		$this->db->stats = array(
			array(
				'day'       => '2026-12-19',
				'source_id' => 1,
				'articles'  => 4,
				'lags'      => '10,20',
			),
		);
		$rows            = Table::source_rows( 1, '2026-12-18', '2026-12-19' );

		$this->assertSame( 4, $rows[0]['articles'] );
		$this->assertSame( array( 10, 20 ), $rows[0]['lags'] );
		$this->assertStringContainsString( 'source_id = %d', $this->db->queries[0] );
	}

	public function test_table_pairs_and_cluster_members_are_cast_to_numbers(): void {
		$this->db->pairs   = array(
			array(
				'source_id' => '1',
				'from_id'   => '2',
				'n'         => '7',
			),
		);
		$this->db->members = array(
			array(
				'event_id'  => '3',
				'source_id' => '1',
			),
		);
		$pairs             = Table::source_pairs( 1, '2026-12-18', '2026-12-19' );

		$this->assertSame( 7, $pairs[0]['n'] );
		$this->assertSame( 2, $pairs[0]['from_id'] );
		$this->assertSame( '3', Table::source_event_members( 1, '2026-12-18', '2026-12-19' )[0]['event_id'] );
	}

	public function test_detail_view_renders_history_pairs_and_first_events(): void {
		$this->db->stats   = array(
			array(
				'day'       => '2026-12-19',
				'source_id' => 1,
				'articles'  => 4,
				'full_text' => 3,
				'supports'  => 2,
				'checked'   => 4,
				'derived'   => 2,
				'events'    => 1,
				'firsts'    => 1,
				'lags'      => '10',
			),
		);
		$this->db->pairs   = array(
			array(
				'source_id' => 1,
				'from_id'   => 2,
				'n'         => 3,
			),
		);
		$this->db->members = array(
			array(
				'event_id'      => 9,
				'ressort'       => 'Politik',
				'source_id'     => 1,
				'published_at'  => 1000,
				'first_seen_at' => 1000,
				'headline'      => 'Erste Meldung',
				'post_id'       => 77,
			),
			array(
				'event_id'      => 9,
				'ressort'       => 'Politik',
				'source_id'     => 2,
				'published_at'  => 1600,
				'first_seen_at' => 1600,
				'headline'      => 'Erste Meldung',
				'post_id'       => 77,
			),
		);
		$row               = array(
			'source_id'         => 1,
			'name'              => 'Quelle A',
			'articles'          => 4,
			'full_share'        => 0.75,
			'supports'          => 2,
			'statements'        => 2,
			'enough_statements' => false,
			'hit_rate'          => null,
			'checked'           => 4,
			'copy_share'        => null,
			'derived'           => 2,
			'templates'         => 0,
			'events'            => 1,
			'firsts'            => 1,
			'first_share'       => null,
			'median_lag'        => null,
		);
		$all               = array(
			array(
				'source_id' => 1,
				'publisher' => 'Quelle A',
			),
			array(
				'source_id' => 2,
				'publisher' => 'Quelle B',
			),
		);
		$method            = new \ReflectionMethod( StatsPage::class, 'render_source' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( null, 1, '2026-12-18', '2026-12-19', array( $row ), $all, 'https://example.test/back' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'History', $html );
		$this->assertStringContainsString( 'Erste Meldung', $html );
		$this->assertStringContainsString( 'Quelle B', $html );
		$this->assertStringContainsString( '?p=77', $html );
	}
}

/**
 * Minimal wpdb stand-in for the three reads of the detail view.
 */
final class SourceDetailFakeWpdb {

	public string $prefix = 'wp_';

	/**
	 * Rows of the daily counters.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $stats = array();

	/**
	 * Rows of the pairs.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $pairs = array();

	/**
	 * Rows of the cluster members.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	public array $members = array();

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
		if ( str_contains( $query, 'fc_stat_pairs' ) ) {
			return $this->pairs;
		}
		if ( str_contains( $query, 'fc_stat_clusters' ) ) {
			return $this->members;
		}
		if ( str_contains( $query, 'fc_stats' ) ) {
			return $this->stats;
		}
		return array();
	}
}
