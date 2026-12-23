<?php
/**
 * Stage 3, package 251-B: the cache key over post text, source state and rule
 * version, and the pending state while the daily limit blocks the check.
 *
 * @package Factchecker
 */

namespace Factchecker\Tests {

	use Factchecker\Check\CheckStage;
	use PHPUnit\Framework\TestCase;

	/**
	 * In-memory stand-in for the tables the check stage touches.
	 */
	final class CheckStageFakeWpdb {

		public string $prefix = 'wp_';
		public array $events  = array();
		public array $checks  = array();
		public array $inserted = array();
		public array $updated  = array();
		public int $insert_id = 0;

		public function prepare( string $query, ...$args ): string {
			return $query;
		}

		public function get_row( string $query ) {
			return str_contains( $query, 'wp_fc_events' ) ? ( $this->events[1] ?? null ) : null;
		}

		public function get_results( string $query ): array {
			if ( ! str_contains( $query, 'wp_fc_checks' ) ) {
				return array();
			}
			$rows = array();
			foreach ( $this->checks as $id => $row ) {
				$rows[] = (object) array(
					'id'      => $id,
					'details' => (string) ( $row['details'] ?? '' ),
				);
			}
			return $rows;
		}

		public function get_var( string $query ) {
			return 0;
		}

		public function insert( string $table, array $data ): int {
			++$this->insert_id;
			$this->inserted[] = array( $table, $data );
			if ( str_contains( $table, 'wp_fc_checks' ) ) {
				$this->checks[ $this->insert_id ] = $data;
			}
			return 1;
		}

		public function update( string $table, array $data, array $where ): int {
			$this->updated[] = array( $table, $data, $where );
			return 1;
		}

		public function delete( string $table, array $where ): int {
			return 1;
		}

		public function query( string $query ): int {
			return 0;
		}
	}

	final class CheckStageCacheTest extends TestCase {

		private CheckStageFakeWpdb $db;

		protected function setUp(): void {
			$this->db         = new CheckStageFakeWpdb();
			$GLOBALS['wpdb']  = $this->db;
			$this->db->events[1] = (object) array(
				'id'            => 1,
				'status'        => 'new',
				'check_id'      => 0,
				'article_count' => 2,
				'post_id'       => 0,
			);
		}

		protected function tearDown(): void {
			delete_transient( 'factchecker_check_error_1' );
			unset( $GLOBALS['wpdb'] );
		}

		public function test_pending_event_stores_pending_without_a_claim_or_a_new_count(): void {
			$result = CheckStage::pending_event( 1, 'abc' );

			$this->assertSame( 'pending', $result['status'] );
			$this->assertTrue( $result['pending'] );
			$this->assertSame( array(), $result['claims'] );
			$this->assertCount( 1, $this->db->inserted );

			[ $table, $row ] = $this->db->inserted[0];
			$this->assertStringContainsString( 'wp_fc_checks', $table );
			$this->assertSame( 'pending', $row['status'] );
			$this->assertSame( 1, $row['started_at'], 'a pending row is not a call' );
			$this->assertSame( 'abc', json_decode( $row['details'], true )['fingerprint'] );

			$this->assertCount( 1, $this->db->updated );
			[ $updated_table, $columns ] = $this->db->updated[0];
			$this->assertStringContainsString( 'wp_fc_events', $updated_table );
			$this->assertSame( 'pending', $columns['status'] );
			$this->assertArrayNotHasKey( 'checked_count', $columns, 'the event stays due for the next run' );
			$this->assertArrayNotHasKey( 'summary', $columns, 'the published summary stays' );
			$this->assertArrayNotHasKey( 'rating', $columns, 'the published rating stays' );
		}

		public function test_unchanged_pending_state_does_not_write_again(): void {
			CheckStage::pending_event( 1, 'abc' );
			$this->db->events[1]->status   = 'pending';
			$this->db->events[1]->check_id = 1;

			CheckStage::pending_event( 1, 'abc' );
			$this->assertCount( 1, $this->db->inserted, 'the same pending state is not stored twice' );

			CheckStage::pending_event( 1, 'xyz' );
			$this->assertCount( 2, $this->db->inserted, 'a changed state is stored' );
		}

		public function test_cached_skips_only_an_unchanged_finished_check(): void {
			$this->db->checks[1] = array(
				'details' => (string) json_encode( array( 'fingerprint' => 'abc' ) ),
			);
			$this->db->events[1]->status   = 'checked';
			$this->db->events[1]->check_id = 1;
			$event                         = $this->db->events[1];

			$this->assertTrue( CheckStage::cached( $event, 'abc' ) );
			$this->assertFalse( CheckStage::cached( $event, 'xyz' ), 'changed sources or rules run again' );

			$event->status = 'pending';
			$this->assertFalse( CheckStage::cached( $event, 'abc' ), 'a pending check always runs again' );

			$event->status   = 'held';
			$event->check_id = 1;
			$this->assertTrue( CheckStage::cached( $event, 'abc' ) );

			set_transient( 'factchecker_check_error_1', time(), 60 );
			$this->assertFalse( CheckStage::cached( $event, 'abc' ), 'a failed check retries even with the same state' );
			delete_transient( 'factchecker_check_error_1' );

			$event->check_id = 0;
			$this->assertFalse( CheckStage::cached( $event, 'abc' ), 'a check without a stored key runs again' );
		}

		public function test_fingerprint_has_the_same_key_as_the_checker(): void {
			$sources = array(
				array(
					'id'        => 'a',
					'publisher' => 'a.at',
					'title'     => 'Zugunglück',
					'text'      => 'Bei dem Zugunglück wurden zehn Menschen verletzt.',
					'tier'      => 'full',
					'secured'   => false,
				),
			);
			$key = CheckStage::fingerprint( $sources, 'Beitragstext' );

			$this->assertSame( \Factchecker\Check\Checker::fingerprint( $sources, 'Beitragstext' ), $key );
			$this->assertTrue( CheckStage::unchanged( $key, $key ) );
			$this->assertFalse( CheckStage::unchanged( '', $key ) );
		}
	}
}
