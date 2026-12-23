<?php
/**
 * Tests for assigning alert reports to existing events (P19-10, issue #213).
 *
 * No HTTP call and no model call: a stand-in for the database feeds the real
 * Store and AlertAssign code paths.
 */

namespace {
	if ( ! function_exists( 'get_post_meta' ) ) {
		$GLOBALS['fc_test_meta'] = array();

		/**
		 * Post meta of the other unit tests, in memory.
		 *
		 * @param int    $post   Post id.
		 * @param string $key    Meta key.
		 * @param bool   $single Single value.
		 */
		function get_post_meta( $post, $key = '', $single = false ) {
			return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\Data\Store;
	use Factchecker\Grouping\AlertAssign;
	use PHPUnit\Framework\TestCase;

	/**
	 * Stand-in for $wpdb: records every statement and returns the rows of the table.
	 */
	final class AlertFakeWpdb {

		public string $prefix   = 'wp_';
		public string $postmeta = 'wp_postmeta';

		/**
		 * Rows for the alert selection and other article reads.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		public array $alerts = array();

		/**
		 * Rows for the event selection.
		 *
		 * @var object[]
		 */
		public array $events = array();

		/**
		 * Rows for the reports of the events.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		public array $articles = array();

		/**
		 * Every prepared read, placeholders filled.
		 *
		 * @var string[]
		 */
		public array $prepared = array();

		/**
		 * Every query() statement.
		 *
		 * @var string[]
		 */
		public array $queries = array();

		/**
		 * Rows the next UPDATE reports as changed.
		 */
		public int $affected = 1;

		/**
		 * Fills the placeholders so the tests can read the statement.
		 *
		 * @param string $query SQL with placeholders.
		 * @param mixed  ...$args Values.
		 */
		public function prepare( $query, ...$args ) {
			$sql = (string) $query;
			foreach ( $args as $arg ) {
				$sql = (string) preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . (string) $arg . "'", $sql, 1 );
			}
			return $sql;
		}

		/**
		 * Rows of the table the query names.
		 *
		 * @param string $query  SQL.
		 * @param string $output Fetch mode.
		 */
		public function get_results( $query, $output = null ) {
			$sql              = (string) $query;
			$this->prepared[] = $sql;
			if ( str_contains( $sql, 'fc_events' ) ) {
				return $this->events;
			}
			if ( str_contains( $sql, 'event_id IN' ) ) {
				return $this->articles;
			}
			return $this->alerts;
		}

		/**
		 * Records a write and reports the configured number of changed rows.
		 *
		 * @param string $query SQL.
		 */
		public function query( $query ) {
			$this->queries[] = (string) $query;
			return $this->affected;
		}

		/**
		 * First recorded statement that contains a fragment.
		 *
		 * @param string $fragment Fragment.
		 */
		public function statement( string $fragment ): string {
			foreach ( array_merge( $this->prepared, $this->queries ) as $sql ) {
				if ( str_contains( $sql, $fragment ) ) {
					return $sql;
				}
			}
			return '';
		}
	}

	/**
	 * Alert reports confirm existing events; they never become events of their own.
	 */
	final class AlertAssignTest extends TestCase {

		private const NOW = 1800000000;

		/**
		 * Database stand-in of this test.
		 *
		 * @var AlertFakeWpdb
		 */
		private AlertFakeWpdb $db;

		protected function setUp(): void {
			$this->db        = new AlertFakeWpdb();
			$GLOBALS['wpdb'] = $this->db;
		}

		protected function tearDown(): void {
			unset( $GLOBALS['wpdb'] );
		}

		/**
		 * Alert article row as the store returns it.
		 *
		 * @param string $title   Headline.
		 * @param int    $minutes Minutes before NOW.
		 */
		private static function alert( string $title, int $minutes = 10 ): array {
			$time = self::NOW - $minutes * 60;
			return array(
				'id'            => 10,
				'event_id'      => 0,
				'source_id'     => 5,
				'publisher'     => 'DWD',
				'url'           => 'https://dwd.example/warnung',
				'title'         => $title,
				'text'          => $title . '.',
				'published_at'  => $time,
				'first_seen_at' => $time,
			);
		}

		/**
		 * Event row as the store returns it.
		 *
		 * @param int $id      Event id.
		 * @param int $minutes Minutes before NOW.
		 */
		private static function event( int $id, int $minutes = 30 ): object {
			$time = self::NOW - $minutes * 60;
			return (object) array(
				'id'       => $id,
				'first_at' => $time,
				'last_at'  => $time,
			);
		}

		/**
		 * Report of an event as the store returns it.
		 *
		 * @param string $title    Headline.
		 * @param int    $event_id Event id.
		 * @param int    $minutes  Minutes before NOW.
		 */
		private static function report( string $title, int $event_id = 7, int $minutes = 40 ): array {
			$time = self::NOW - $minutes * 60;
			return array(
				'id'            => 1,
				'event_id'      => $event_id,
				'source_id'     => 9,
				'publisher'     => 'orf.at',
				'title'         => $title,
				'text'          => $title . '.',
				'published_at'  => $time,
				'first_seen_at' => $time,
			);
		}

		public function test_matching_alert_is_linked_to_the_event_as_confirmation(): void {
			$title              = 'Unwetter in München: Straßen gesperrt';
			$this->db->alerts   = array( self::alert( $title ) );
			$this->db->events   = array( self::event( 7 ) );
			$this->db->articles = array( self::report( $title ) );

			$summary = AlertAssign::run( self::NOW, 48 );

			$this->assertSame( array( 'alerts' => 1, 'assigned' => 1 ), $summary );
			$update = $this->db->statement( 'UPDATE wp_fc_articles' );
			$this->assertStringContainsString( 'SET confirm_event = 7, event_id = 0', $update );
			$this->assertStringContainsString( "meta_value = 'alert'", $update );
		}

		public function test_unrelated_alert_is_not_linked(): void {
			$this->db->alerts   = array( self::alert( 'Erdbeben in Tokio: Gebäude beschädigt' ) );
			$this->db->events   = array( self::event( 7 ) );
			$this->db->articles = array( self::report( 'Zugunglück in Graz: Zehn Verletzte' ) );

			$summary = AlertAssign::run( self::NOW, 48 );

			$this->assertSame( array( 'alerts' => 1, 'assigned' => 0 ), $summary );
			$this->assertSame( array(), $this->db->queries, 'nothing was written' );
		}

		public function test_a_report_the_database_did_not_change_does_not_count_as_assigned(): void {
			$title              = 'Unwetter in München: Straßen gesperrt';
			$this->db->alerts   = array( self::alert( $title ) );
			$this->db->events   = array( self::event( 7 ) );
			$this->db->articles = array( self::report( $title ) );
			$this->db->affected = 0;

			$summary = AlertAssign::run( self::NOW, 48 );

			$this->assertSame( array( 'alerts' => 1, 'assigned' => 0 ), $summary );
			$this->assertCount( 1, $this->db->queries, 'the update was tried once' );
		}

		public function test_only_ungrouped_alerts_of_the_alert_role_are_candidates(): void {
			$title              = 'Unwetter in München: Straßen gesperrt';
			$this->db->alerts   = array( self::alert( $title ) );
			$this->db->events   = array( self::event( 7 ) );
			$this->db->articles = array( self::report( $title ) );

			AlertAssign::run( self::NOW, 48 );

			$select = $this->db->statement( 'GREATEST(' );
			$this->assertStringContainsString( 'event_id = 0', $select );
			$this->assertStringContainsString( 'confirm_event = 0', $select );
			$this->assertStringContainsString( "meta_value = 'alert'", $select );
		}

		public function test_alerts_never_enter_the_grouping_input(): void {
			$this->db->alerts = array( self::alert( 'Unwetter in München: Straßen gesperrt' ) );

			$articles = Store::recent_articles( self::NOW - HOUR_IN_SECONDS );

			$this->assertCount( 1, $articles );
			$this->assertSame( 'de', $articles[0]['language'] );
			$select = $this->db->prepared[0];
			$this->assertStringContainsString( 'NOT IN', $select );
			$this->assertStringContainsString( "meta_value = 'alert'", $select );
		}

		public function test_without_events_nothing_is_linked(): void {
			$this->db->alerts = array( self::alert( 'Unwetter in München: Straßen gesperrt' ) );

			$summary = AlertAssign::run( self::NOW, 48 );

			$this->assertSame( array( 'alerts' => 1, 'assigned' => 0 ), $summary );
			$this->assertSame( array(), $this->db->queries );
		}

		public function test_confirm_ignores_empty_arguments(): void {
			$this->assertSame( 0, Store::confirm( array(), 7 ) );
			$this->assertSame( 0, Store::confirm( array( 10 ), 0 ) );
			$this->assertSame( array(), $this->db->queries );
		}

		public function test_confirm_keeps_the_alert_out_of_the_event(): void {
			$this->assertSame( 1, Store::confirm( array( 10, 11 ), 7 ) );

			$sql = $this->db->queries[0];
			$this->assertStringContainsString( 'SET confirm_event = 7, event_id = 0', $sql );
			$this->assertStringContainsString( 'AND event_id = 0 AND confirm_event = 0', $sql );
		}
	}
}
