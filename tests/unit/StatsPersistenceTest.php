<?php

namespace Factchecker\Tests;

use Factchecker\Check\Review;
use Factchecker\Data\Store;
use PHPUnit\Framework\TestCase;

/**
 * Database stand-in that records the statements of Store::save_check().
 */
final class StatsPersistenceFakeWpdb {

	public string $prefix = 'wp_';
	public int $insert_id = 0;

	/**
	 * Inserts in order.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>}>
	 */
	public array $inserts = array();

	/**
	 * Deletes in order.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>}>
	 */
	public array $deletes = array();

	/**
	 * Updates in order.
	 *
	 * @var array<int,array{0:string,1:array<string,mixed>,2:array<string,mixed>}>
	 */
	public array $updates = array();

	/**
	 * Statements sent through query().
	 *
	 * @var string[]
	 */
	public array $queries = array();

	/**
	 * Article rows returned by articles_of().
	 *
	 * @var object[]
	 */
	public array $articles = array();

	public function prepare( string $query, ...$args ): string {
		return $query;
	}

	public function query( $query ) {
		$this->queries[] = (string) $query;
		return 1;
	}

	public function insert( $table, $data ) {
		++$this->insert_id;
		$this->inserts[] = array( (string) $table, (array) $data );
		return 1;
	}

	public function delete( $table, $where ) {
		$this->deletes[] = array( (string) $table, (array) $where );
		return 1;
	}

	public function update( $table, $data, $where ) {
		$this->updates[] = array( (string) $table, (array) $data, (array) $where );
		return 1;
	}

	public function get_results( $query ) {
		$this->queries[] = (string) $query;
		return $this->articles;
	}
}

final class StatsPersistenceTest extends TestCase {

	private StatsPersistenceFakeWpdb $db;

	protected function setUp(): void {
		factchecker_test_reset();
		$this->db        = new StatsPersistenceFakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->db->articles = array(
			(object) array( 'id' => 11, 'event_id' => 7, 'source_id' => 101, 'publisher' => 'Quelle A', 'published_at' => 1000, 'first_seen_at' => 1100 ),
			(object) array( 'id' => 12, 'event_id' => 7, 'source_id' => 102, 'publisher' => 'Quelle B', 'published_at' => 0, 'first_seen_at' => 1200 ),
			(object) array( 'id' => 13, 'event_id' => 7, 'source_id' => 103, 'publisher' => 'Quelle C', 'published_at' => 900, 'first_seen_at' => 1300 ),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	private function rows( string $table ): array {
		return array_values( array_filter( $this->db->inserts, static fn( array $i ): bool => $i[0] === $table ) );
	}

	public function test_a_check_stores_claim_source_results_and_clusters_durably(): void {
		$check = array(
			'provider'   => 'test',
			'model'      => 'test',
			'started_at' => (int) strtotime( '2026-12-20 04:00:00 UTC' ),
			'status'     => 'checked',
			'details'    => (string) wp_json_encode(
				array(
					'ressort'  => 'Politik',
					'clusters' => array( 11 => 1, 12 => 1, 13 => 2 ),
				)
			),
		);
		$claims = array(
			array(
				'text'     => 'Erste Aussage',
				'kind'     => 'tatsache',
				'rating'   => 'multiple',
				'flags'    => array(),
				'evidence' => array(
					array( 'source_id' => 11, 'stance' => 'stuetzt', 'quote' => 'Zitat A' ),
					array( 'source_id' => 12, 'stance' => 'widerspricht', 'quote' => 'Zitat B' ),
				),
			),
			array(
				'text'     => 'Zweite Aussage',
				'kind'     => 'tatsache',
				'rating'   => 'single',
				'flags'    => array(),
				'evidence' => array(),
			),
		);

		Store::save_check( 7, $check, $claims, array( 'rating' => 'multiple' ) );

		$this->assertContains( array( 'wp_fc_stat_claims', array( 'event_id' => 7 ) ), $this->db->deletes );
		$this->assertContains( array( 'wp_fc_stat_clusters', array( 'event_id' => 7 ) ), $this->db->deletes );

		$claim_rows = $this->rows( 'wp_fc_stat_claims' );
		$this->assertCount( 2, $claim_rows, 'one row per found quote and source' );
		$this->assertSame( '2026-12-20', $claim_rows[0][1]['day'] );
			$this->assertSame( 'Politik', $claim_rows[0][1]['ressort'], 'the section is kept for the per-section figures' );
		$this->assertSame( 1, $claim_rows[0][1]['check_id'] );
		$this->assertSame( Review::key( 7, 'Erste Aussage' ), $claim_rows[0][1]['claim_key'] );
		$this->assertSame( 101, $claim_rows[0][1]['source_id'], 'the row names the source, not the article' );
		$this->assertSame( 'multiple', $claim_rows[0][1]['rating'] );
		$this->assertSame( 'stuetzt', $claim_rows[0][1]['stance'] );
		$this->assertSame( 1, $claim_rows[0][1]['quote_found'] );
		$this->assertSame( 102, $claim_rows[1][1]['source_id'] );
		$this->assertSame( Review::key( 7, 'Erste Aussage' ), $claim_rows[1][1]['claim_key'] );
		$this->assertSame( 'multiple', $claim_rows[1][1]['rating'] );
		$this->assertSame( 'widerspricht', $claim_rows[1][1]['stance'] );
		$this->assertSame( 1, $claim_rows[1][1]['quote_found'] );

		$cluster_rows = $this->rows( 'wp_fc_stat_clusters' );
		$this->assertCount( 3, $cluster_rows );
		$this->assertSame( 'Politik', $cluster_rows[0][1]['ressort'], 'the section is kept for the per-section figures' );
			$this->assertSame( 11, $cluster_rows[0][1]['article_id'] );
		$this->assertSame( 101, $cluster_rows[0][1]['source_id'] );
		$this->assertSame( 'Quelle A', $cluster_rows[0][1]['publisher'] );
		$this->assertSame( 1, $cluster_rows[0][1]['cluster_no'] );
		$this->assertSame( 1000, $cluster_rows[0][1]['published_at'] );
		$this->assertSame( 1100, $cluster_rows[0][1]['first_seen_at'] );
		$this->assertSame( 2, $cluster_rows[2][1]['cluster_no'] );
	}

	public function test_an_error_check_writes_no_evaluation_rows(): void {
		$check = array(
			'provider'   => 'test',
			'model'      => 'test',
			'started_at' => (int) strtotime( '2026-12-20 04:00:00 UTC' ),
			'status'     => 'error',
			'details'    => '{}',
		);
		Store::save_check( 7, $check, array(), array( 'rating' => 'held' ) );
		$this->assertSame( array(), $this->rows( 'wp_fc_stat_claims' ) );
		$this->assertSame( array(), $this->rows( 'wp_fc_stat_clusters' ) );
	}
}
