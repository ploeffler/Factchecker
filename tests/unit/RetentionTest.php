<?php
/**
 * Tests for the deadlines of trash and check logs (issue #373).
 */

namespace {
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( $hook, ...$args ) {
			foreach ( $GLOBALS['factchecker_test_filters'][ $hook ] ?? array() as $callback ) {
				$callback( ...$args );
			}
		}
	}
	if ( ! function_exists( 'wp_delete_post' ) ) {
		function wp_delete_post( $post_id = 0, $force_delete = false ) {
			$GLOBALS['fc_deleted_posts'][] = array( (int) $post_id, (bool) $force_delete );
			do_action( 'before_delete_post', (int) $post_id );
			return true;
		}
	}
	if ( ! function_exists( 'get_posts' ) ) {
		function get_posts( $args = array() ) {
			return $GLOBALS['fc_attachments'][ (int) ( $args['post_parent'] ?? 0 ) ] ?? array();
		}
	}
	if ( ! function_exists( 'wp_delete_attachment' ) ) {
		function wp_delete_attachment( $post_id = 0, $force_delete = false ) {
			$GLOBALS['fc_deleted_images'][] = array( (int) $post_id, (bool) $force_delete );
			return true;
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\AI\TokenLog;
	use Factchecker\Connections\Usage;
	use Factchecker\Connectors\Budget;
	use Factchecker\Data\Store;
	use Factchecker\Publish\Images;
	use Factchecker\Stats\Nightly;
	use PHPUnit\Framework\TestCase;

	/**
	 * Database stand-in that hands out fixed results and records every statement.
	 */
	final class RetentionFakeWpdb {

		public string $prefix   = 'wp_';
		public string $posts    = 'wp_posts';
		public string $postmeta = 'wp_postmeta';

		/**
		 * Statements in the order they were sent.
		 *
		 * @var string[]
		 */
		public array $queries = array();

		/**
		 * Query and arguments of every prepare().
		 *
		 * @var array<int,array{0:string,1:array<int,mixed>}>
		 */
		public array $prepared = array();

		/**
		 * Results of update().
		 *
		 * @var array<int,array{0:string,1:array<string,mixed>,2:array<string,mixed>}>
		 */
		public array $updates = array();

		/**
		 * Answers for get_col(), one per call.
		 *
		 * @var array<int,array<int,int>>
		 */
		public array $col = array();

		/**
		 * Answers for query(), one per call (default: 1).
		 *
		 * @var array<int,int>
		 */
		public array $result = array();

		public function prepare( string $query, ...$args ): string {
			$this->prepared[] = array( $query, $args );
			return $query;
		}

		public function get_col( $query ) {
			$this->queries[] = (string) $query;
			return $this->col ? (array) array_shift( $this->col ) : array();
		}

		public function query( $query ) {
			$this->queries[] = (string) $query;
			return $this->result ? (int) array_shift( $this->result ) : 1;
		}

		public function update( $table, $data, $where ) {
			$this->queries[] = 'UPDATE ' . $table;
			$this->updates[] = array( (string) $table, (array) $data, (array) $where );
			return 1;
		}
	}

	final class RetentionTest extends TestCase {

		private RetentionFakeWpdb $db;

		protected function setUp(): void {
			factchecker_test_reset();
			$this->db                     = new RetentionFakeWpdb();
			$GLOBALS['wpdb']              = $this->db;
			$GLOBALS['fc_deleted_posts']  = array();
			$GLOBALS['fc_deleted_images'] = array();
			$GLOBALS['fc_attachments']    = array();
		}

		protected function tearDown(): void {
			unset( $GLOBALS['wpdb'], $GLOBALS['fc_deleted_posts'], $GLOBALS['fc_deleted_images'], $GLOBALS['fc_attachments'] );
		}

		public function test_defaults_and_ranges(): void {
			$this->assertSame( 90, Store::trash_days() );
			$this->assertSame( 90, Store::log_days() );

			update_option( Store::TRASH_OPTION, 5 );
			$this->assertSame( 7, Store::trash_days(), 'below the range becomes the smallest deadline' );
			update_option( Store::TRASH_OPTION, 1000 );
			$this->assertSame( 365, Store::trash_days(), 'above the range becomes the largest deadline' );
			update_option( Store::TRASH_OPTION, 0 );
			$this->assertSame( 0, Store::trash_days() );

			update_option( Store::LOG_OPTION, 0 );
			$this->assertSame( 0, Store::log_days() );
			update_option( Store::LOG_OPTION, 5000 );
			$this->assertSame( 3650, Store::log_days() );
		}

		public function test_posts_in_trash_past_the_deadline_are_deleted_with_checks_and_images(): void {
			$now                = 1700000000;
			$this->db->col      = array( array( 7, 9 ), array( 5 ), array( 6 ) );
			$GLOBALS['fc_attachments'] = array( 7 => array( 101, 102 ) );
			add_action( 'before_delete_post', array( Images::class, 'cleanup' ) );

			$this->assertSame( 2, Store::purge_trash( $now ) );

			$this->assertSame( gmdate( 'Y-m-d H:i:s', $now - 90 * DAY_IN_SECONDS ), $this->db->prepared[0][1][0], 'cut-off is the deadline before now' );
			$this->assertStringContainsString( '_fc_event_id', $this->db->prepared[0][0], 'only posts of the plugin' );
			$this->assertStringContainsString( "p.post_status = 'trash'", $this->db->prepared[0][0], 'only posts in the trash' );

			$this->assertSame( array( array( 7, true ), array( 9, true ) ), $GLOBALS['fc_deleted_posts'], 'deleted for good' );
			$this->assertSame( array( array( 101, true ), array( 102, true ) ), $GLOBALS['fc_deleted_images'], 'images of the post go with it' );

			$deleted = array();
			foreach ( $this->db->prepared as $entry ) {
				if ( str_starts_with( $entry[0], 'DELETE' ) ) {
					$deleted[] = array( $entry[0], $entry[1] );
				}
			}
			$this->assertCount( 6, $deleted, 'evidence, claims and checks of both events' );
			$this->assertSame( array( array( 5 ), array( 5 ), array( 5 ), array( 6 ), array( 6 ), array( 6 ) ), array_column( $deleted, 1 ) );
			$this->assertStringContainsString( 'evidence', $deleted[0][0] );
			$this->assertStringContainsString( 'claims', $deleted[1][0] );
			$this->assertStringContainsString( 'checks', $deleted[2][0] );

			$this->assertSame( array( 'wp_fc_events', array( 'post_id' => 0, 'check_id' => 0 ), array( 'id' => 5 ) ), $this->db->updates[0], 'the event no longer points at the post' );
			$this->assertSame( array( 'wp_fc_events', array( 'post_id' => 0, 'check_id' => 0 ), array( 'id' => 6 ) ), $this->db->updates[1] );
		}

		public function test_a_deadline_of_zero_deletes_nothing(): void {
			update_option( Store::TRASH_OPTION, 0 );
			update_option( Store::LOG_OPTION, 0 );

			$this->assertSame( 0, Store::purge_trash( 1700000000 ) );
			$this->assertSame( 0, Store::purge_logs( 1700000000 ) );

			$this->assertSame( array(), $this->db->queries );
			$this->assertSame( array(), $GLOBALS['fc_deleted_posts'] );
		}

		public function test_old_checks_are_deleted_and_the_cost_counters_stay(): void {
			$now = 1700000000;
			update_option( Usage::OPTION, array( 'day' => '2026-11-01', 'c1' => array( 'calls' => 3, 'usd' => 1.5 ) ) );
			update_option(
				TokenLog::OPTION,
				array( 'c1' => array( 'm' => array( 'calls' => 2, 'input' => 10, 'output' => 20, 'thinking' => 0, 'since' => 1690000000 ) ) )
			);
			update_option( Budget::USAGE_OPTION, array( 'day' => '2026-11-01', 'total_checks' => 4 ) );
			$this->db->result = array( 4 );

			$this->assertSame( 4, Store::purge_logs( $now ) );

			$this->assertStringContainsString( 'DELETE FROM wp_fc_checks', $this->db->prepared[0][0] );
			$this->assertStringContainsString( 'started_at', $this->db->prepared[0][0] );
			$this->assertSame( $now - 90 * DAY_IN_SECONDS, $this->db->prepared[0][1][0] );

			$this->assertSame( 3, get_option( Usage::OPTION )['c1']['calls'], 'usage counter stays' );
			$this->assertSame( 2, get_option( TokenLog::OPTION )['c1']['m']['calls'], 'token counter stays' );
			$this->assertSame( 4, get_option( Budget::USAGE_OPTION )['total_checks'], 'budget counter stays' );
		}

		public function test_the_nightly_hook_applies_both_deadlines(): void {
			Nightly::register();
			$this->assertContains( array( Nightly::class, 'cleanup' ), $GLOBALS['factchecker_test_filters'][ Nightly::HOOK ] );

			$this->db->col    = array( array( 7 ), array() );
			$this->db->result = array( 3 );
			Nightly::cleanup();

			$all = implode( "\n", $this->db->queries );
			$this->assertStringContainsString( 'wp_posts', $all, 'trash deadline runs' );
			$this->assertStringContainsString( 'DELETE FROM wp_fc_checks WHERE started_at', $all, 'log deadline runs' );
			$this->assertSame( array( array( 7, true ) ), $GLOBALS['fc_deleted_posts'] );
		}
	}
}
