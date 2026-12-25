<?php
/**
 * Tests for the focus topic list (issue #495): every event stands in the table,
 * the accordion only appears with the shortcode attribute visible.
 */

namespace Factchecker\Tests {

	use Factchecker\Display\EventList;
	use Factchecker\Focus\Page;
	use PHPUnit\Framework\TestCase;

	/**
	 * Stand-in for the database: the lists of a focus topic have no claims,
	 * articles or confirmations.
	 */
	final class FocusVisibleFakeWpdb {

		public string $prefix = 'wp_';

		/**
		 * @param string $query SQL.
		 * @param mixed  $output Output format.
		 * @return array<int,object>
		 */
		public function get_results( $query, $output = null ) {
			return array();
		}

		/**
		 * @param string $query SQL.
		 */
		public function get_row( $query ) {
			return null;
		}

		/**
		 * @param string $query SQL with placeholders.
		 * @param mixed  ...$args Values.
		 */
		public function prepare( $query, ...$args ) {
			return (string) $query;
		}
	}

	final class FocusVisibleTest extends TestCase {

		protected function setUp(): void {
			factchecker_test_reset();
			// The stand-ins of the neighbouring tests read these globals: get_posts
			// (HomeFeedTest, FocusSuggestionsQueueTest) and get_term_by (FocusSuggestionsQueueTest).
			$GLOBALS['fc_home_feed_posts'] = array();
			$GLOBALS['fc_suggest_terms']   = array();
			$GLOBALS['fc_test_meta']       = array();
			$GLOBALS['fc_test_title']      = '';
			$GLOBALS['wpdb']               = new FocusVisibleFakeWpdb();
			unset( $_GET['fc_ressort'], $_GET['fc_rating'], $_GET['fc_country'] );
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['fc_home_feed_posts'],
				$GLOBALS['fc_suggest_terms'],
				$GLOBALS['fc_test_meta'],
				$GLOBALS['fc_test_title'],
				$GLOBALS['wpdb']
			);
		}

		/**
		 * Focus topic "Ukraine" with a number of events and one title for every row.
		 *
		 * @param int $count Number of events.
		 */
		private function focus_with_events( int $count ): void {
			$term = new class( 7, 'Ukraine', 'ukraine' ) extends \WP_Term {
				public string $description = 'Der Schwerpunkt läuft seit 2022.';
			};
			$GLOBALS['fc_suggest_terms']['ukraine'] = $term;
			$posts                                  = array();
			for ( $i = 1; $i <= $count; $i++ ) {
				$posts[]                             = new \WP_Post( 100 + $i );
				$GLOBALS['fc_test_meta'][ 100 + $i ] = array( '_fc_event_id' => 0 );
			}
			$GLOBALS['fc_home_feed_posts'] = $posts;
			$GLOBALS['fc_test_title']      = 'Zugunglück in Graz';
		}

		/**
		 * Rows of the event table in the output.
		 *
		 * @param string $html Output.
		 */
		private static function rows( string $html ): int {
			return substr_count( $html, '<tr><td class="fc-events-title">' );
		}

		public function test_a_focus_topic_shows_every_event_without_an_accordion(): void {
			$this->focus_with_events( 5 );

			$html = Page::render( array( 'slug' => 'ukraine' ) );

			$this->assertSame( 5, self::rows( $html ), 'every event has its own row' );
			$this->assertStringNotContainsString( 'fc-events-more', $html, 'no accordion "N more"' );
			$this->assertStringContainsString( 'Zugunglück in Graz', $html );
		}

		public function test_the_visible_attribute_keeps_the_accordion(): void {
			$this->focus_with_events( 5 );

			$html = Page::render(
				array(
					'slug'    => 'ukraine',
					'visible' => 3,
				)
			);

			$this->assertSame( 5, self::rows( $html ), 'the further events stay in the accordion' );
			$this->assertStringContainsString( '<details class="fc-accordion fc-events-more"><summary>2 more</summary>', $html );
		}

		public function test_attributes_default_to_all_events_and_twenty_in_total(): void {
			$this->assertSame(
				array(
					'slug'    => '',
					'count'   => 20,
					'design'  => 'b',
					'visible' => 0,
				),
				Page::atts( array() )
			);
			$this->assertSame( 0, Page::atts( array() )['visible'], 'no accordion by default' );
		}

		public function test_attributes_take_visible_count_and_design(): void {
			$atts = Page::atts(
				array(
					'slug'    => 'ukraine',
					'count'   => '7',
					'design'  => 'c',
					'visible' => '3',
				)
			);

			$this->assertSame( 'ukraine', $atts['slug'] );
			$this->assertSame( 7, $atts['count'], 'count stays the total limit' );
			$this->assertSame( 'c', $atts['design'] );
			$this->assertSame( 3, $atts['visible'] );
			$this->assertSame( 0, Page::atts( array( 'visible' => -2 ) )['visible'], 'a negative number means all events' );
			$this->assertSame( 'b', Page::atts( array( 'design' => 'unknown' ) )['design'] );
		}

		public function test_rows_split_the_events_for_the_accordion(): void {
			$posts = array( new \WP_Post( 1 ), new \WP_Post( 2 ), new \WP_Post( 3 ), new \WP_Post( 4 ), new \WP_Post( 5 ) );

			$all = EventList::rows( $posts, 0 );
			$this->assertCount( 5, $all[0], 'without a limit every event is visible' );
			$this->assertSame( array(), $all[1], 'the accordion stays empty' );

			$split = EventList::rows( $posts, 3 );
			$this->assertSame( array( 1, 2, 3 ), array_map( static fn( $p ) => $p->ID, $split[0] ) );
			$this->assertSame( array( 4, 5 ), array_map( static fn( $p ) => $p->ID, $split[1] ) );

			$more = EventList::rows( $posts, 9 );
			$this->assertCount( 5, $more[0], 'a limit above the number of events shows them all' );
			$this->assertSame( array(), $more[1] );
		}

		public function test_the_hard_cap_of_fifty_events_stays(): void {
			$filters = array(
				'ressort' => '',
				'rating'  => '',
				'country' => '',
			);

			$this->assertSame( 50, EventList::MAX_EVENTS );
			$this->assertSame( 50, EventList::query_args( 80, $filters )['posts_per_page'], 'one query without paging stays bounded' );
			$this->assertSame( 12, EventList::query_args( 12, $filters )['posts_per_page'] );
		}
	}
}
