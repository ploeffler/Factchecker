<?php
/**
 * Tests for the event accordions (P17-1) and the list attributes image,
 * subtitle and link (P17-3).
 */

namespace {
	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public $ID;

			public function __construct( int $id = 0 ) {
				$this->ID = $id;
			}
		}
	}
	if ( ! function_exists( 'get_permalink' ) ) {
		function get_permalink( $post = 0 ) {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return 'https://site.example/?p=' . $id;
		}
	}
	if ( ! function_exists( 'get_post_meta' ) ) {
		function get_post_meta( $post, $key = '', $single = false ) {
			return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
		}
	}
	if ( ! function_exists( 'get_the_title' ) ) {
		function get_the_title( $post = 0 ) {
			return (string) ( $GLOBALS['fc_test_title'] ?? '' );
		}
	}
	if ( ! function_exists( 'get_the_excerpt' ) ) {
		function get_the_excerpt( $post = null ) {
			return (string) ( $GLOBALS['fc_test_excerpt'] ?? '' );
		}
	}
	if ( ! function_exists( 'wp_trim_words' ) ) {
		function wp_trim_words( $text, $num_words = 55, $more = null ) {
			return (string) $text;
		}
	}
	if ( ! function_exists( 'has_post_thumbnail' ) ) {
		function has_post_thumbnail( $post = null ) {
			return ! empty( $GLOBALS['fc_test_thumbnail'] );
		}
	}
	if ( ! function_exists( 'get_the_post_thumbnail' ) ) {
		function get_the_post_thumbnail( $post = null, $size = 'post-thumbnail', $attr = array() ) {
			$style = isset( $attr['style'] ) ? ' style="' . $attr['style'] . '"' : '';
			return '<img src="https://example.test/bild.jpg" alt=""' . $style . '>';
		}
	}
	if ( ! function_exists( 'get_the_time' ) ) {
		function get_the_time( $format = '', $post = null ) {
			return 'c' === $format ? '2026-12-23T09:00:00+00:00' : '2026-12-23';
		}
	}
	if ( ! function_exists( 'wp_date' ) ) {
		function wp_date( $format, $timestamp = null, $timezone = null ) {
			return '2026-12-23';
		}
	}
	if ( ! function_exists( 'wp_get_post_terms' ) ) {
		function wp_get_post_terms( $post_id = 0, $taxonomy = '', $args = array() ) {
			return array();
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\Display\EventAccordion;
	use Factchecker\Display\EventList;
	use PHPUnit\Framework\TestCase;
	use ReflectionMethod;

	/**
	 * Stand-in for the database: returns prepared rows per table.
	 */
	final class FakeWpdb {

		public string $prefix = 'wp_';

		/**
		 * Rows by table name.
		 *
		 * @var array<string,array<int,object>>
		 */
		public array $rows = array();

		/**
		 * Rows of the table that the query names.
		 *
		 * @param string $query SQL.
		 * @return array<int,object>
		 */
		public function get_results( $query ) {
			foreach ( array( 'evidence', 'claims', 'articles' ) as $table ) {
				if ( str_contains( (string) $query, 'fc_' . $table ) ) {
					return $this->rows[ $table ] ?? array();
				}
			}
			return array();
		}

		/**
		 * Leaves the placeholders; the tests only check the layout.
		 *
		 * @param string $query SQL with placeholders.
		 * @param mixed  ...$args Values.
		 */
		public function prepare( $query, ...$args ) {
			return (string) $query;
		}

		/**
		 * No event row for the single-event lookup.
		 *
		 * @param string $query SQL.
		 */
		public function get_row( $query ) {
			return null;
		}
	}

	final class EventAccordionTest extends TestCase {

		protected function setUp(): void {
			$GLOBALS['fc_test_meta'] = array();
			$GLOBALS['wpdb']         = new FakeWpdb();
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['wpdb'],
				$GLOBALS['fc_test_meta'],
				$GLOBALS['fc_test_title'],
				$GLOBALS['fc_test_excerpt'],
				$GLOBALS['fc_test_thumbnail']
			);
		}

		private static function article( int $id, string $title, string $publisher, string $url = '' ): object {
			return (object) array(
				'id'        => $id,
				'title'     => $title,
				'publisher' => $publisher,
				'url'       => '' !== $url ? $url : 'https://' . $publisher . '/' . $id,
			);
		}

		private static function claim( string $text, string $rating, array $evidence ): object {
			return (object) array(
				'claim'    => $text,
				'rating'   => $rating,
				'evidence' => $evidence,
			);
		}

		private static function quote( string $quote, int $article_id = 0, string $stance = '' ): object {
			return (object) array(
				'quote'      => $quote,
				'article_id' => $article_id,
				'stance'     => $stance,
			);
		}

		private static function title_cell( \WP_Post $post, bool $image, bool $subtitle, bool $link, string $messages = '', bool $thumb = false ): string {
			return self::call( 'title_cell', $post, $image, $subtitle, $link, $messages, $thumb );
		}

		private static function table( array $posts, array $events, array $claims, array $articles, bool $image, bool $subtitle, bool $link ): string {
			return self::call( 'table', $posts, $events, $claims, $articles, $image, $subtitle, $link );
		}

		private static function more_accordion( array $posts, array $events, array $claims, array $articles, bool $image, bool $subtitle, bool $link ): string {
			return self::call( 'more_accordion', $posts, $events, $claims, $articles, $image, $subtitle, $link );
		}

		/**
		 * Calls a private method of the event list.
		 *
		 * @param string $name Method name.
		 * @param mixed  ...$args Arguments.
		 */
		private static function call( string $name, ...$args ): string {
			$method = new ReflectionMethod( EventList::class, $name );
			$method->setAccessible( true );
			return (string) $method->invoke( null, ...$args );
		}

		public function test_empty_accordion_renders_nothing(): void {
			$this->assertSame( '', EventAccordion::render( 0 ) );
			$this->assertSame( '', EventAccordion::render( -5 ) );
			$this->assertSame( '', EventAccordion::render( 7 ), 'no reports and no claims: no accordion at all' );
			$this->assertSame( '', EventAccordion::messages_from( array() ) );
			$this->assertSame( '', EventAccordion::claims_from( array() ) );
		}

		public function test_messages_accordion_lists_the_reports(): void {
			$html = EventAccordion::messages_from(
				array(
					self::article( 1, 'Zugunglück in Graz', 'orf.at' ),
					self::article( 2, 'Zugunglück: Zehn Verletzte', 'derstandard.at' ),
				)
			);
			$this->assertStringContainsString( '<details class="fc-accordion fc-accordion--messages">', $html );
			$this->assertStringContainsString( '<summary aria-label="Show 2 reports"></summary>', $html, 'the summary is a symbol with an accessible name only' );
			$this->assertStringContainsString( '<a href="https://orf.at/1" rel="nofollow noopener">Zugunglück in Graz</a>', $html );
			$this->assertStringContainsString( '<span class="fc-accordion__meta">orf.at</span>', $html );
			$this->assertStringContainsString( 'derstandard.at', $html );
		}

		public function test_one_report_uses_the_singular_summary(): void {
			$html = EventAccordion::messages_from( array( self::article( 1, 'Zugunglück in Graz', 'orf.at' ) ) );
			$this->assertStringContainsString( '<summary aria-label="Show 1 report"></summary>', $html );
		}

		public function test_reports_without_title_and_url_are_left_out(): void {
			$html = EventAccordion::messages_from(
				array(
					(object) array(
						'title'     => '',
						'url'       => '',
						'publisher' => 'orf.at',
					),
				)
			);
			$this->assertSame( '', $html );
		}

		public function test_report_without_url_is_text_only(): void {
			$html = EventAccordion::messages_from(
				array(
					(object) array(
						'title'     => 'Zugunglück in Graz',
						'url'       => '',
						'publisher' => 'orf.at',
					),
				)
			);
			$this->assertStringContainsString( '<span>Zugunglück in Graz</span>', $html );
			$this->assertStringNotContainsString( '<a href', $html );
		}

		public function test_report_text_is_escaped(): void {
			$html = EventAccordion::messages_from( array( self::article( 1, 'Unfall <b>Graz</b>', 'orf.at' ) ) );
			$this->assertStringContainsString( 'Unfall &lt;b&gt;Graz&lt;/b&gt;', $html );
			$this->assertStringNotContainsString( '<b>', $html );
		}

		public function test_claims_without_evidence_are_not_shown(): void {
			$this->assertSame( '', EventAccordion::claims_from( array( self::claim( 'Zehn Verletzte.', 'official', array() ) ) ) );
			$this->assertSame(
				'',
				EventAccordion::claims_from( array( self::claim( 'Zehn Verletzte.', 'official', array( self::quote( '   ' ) ) ) ) ),
				'a blank quote is no evidence'
			);
		}

		public function test_claims_accordion_shows_evidence_and_rating(): void {
			$articles = array( self::article( 11, 'Meldung', 'polizei.gv.at' ) );
			$html     = EventAccordion::claims_from(
				array(
					self::claim( 'Zehn Menschen verletzt.', 'official', array( self::quote( 'Zehn Personen verletzt.', 11, 'stuetzt' ) ) ),
					self::claim( 'Ohne Beleg.', 'single', array() ),
				),
				$articles
			);
			$this->assertStringContainsString( '<details class="fc-accordion fc-accordion--claims">', $html );
			$this->assertStringContainsString( '<summary aria-label="Show 1 claim with evidence"></summary>', $html );
			$this->assertStringContainsString( '<span class="fc-accordion__claim">Zehn Menschen verletzt.</span>', $html );
			$this->assertStringContainsString( '<span class="fc-accordion__rating">Officially confirmed</span>', $html );
			$this->assertStringContainsString( 'supports: ', $html );
			$this->assertStringContainsString( '<strong>polizei.gv.at</strong>', $html );
			$this->assertStringContainsString( '<q>Zehn Personen verletzt.</q>', $html );
			$this->assertStringContainsString( '<a href="https://polizei.gv.at/11" rel="nofollow noopener">Article</a>', $html );
			$this->assertStringNotContainsString( 'Ohne Beleg.', $html );
		}

		public function test_evidence_of_an_unknown_article_has_no_link_or_publisher(): void {
			$html = EventAccordion::claims_from(
				array( self::claim( 'Zehn Menschen verletzt.', '', array( self::quote( 'Zehn Personen verletzt.' ) ) ) ),
				array( self::article( 11, 'Meldung', 'polizei.gv.at' ) )
			);
			$this->assertStringContainsString( '<q>Zehn Personen verletzt.</q>', $html );
			$this->assertStringNotContainsString( '<strong>', $html );
			$this->assertStringNotContainsString( 'Article</a>', $html );
			$this->assertStringNotContainsString( 'fc-accordion__rating', $html );
		}

		public function test_render_wraps_only_filled_accordions(): void {
			$db                    = $GLOBALS['wpdb'];
			$db->rows['articles'] = array(
				(object) array(
					'id'        => 1,
					'event_id'  => 7,
					'title'     => 'Zugunglück in Graz',
					'publisher' => 'orf.at',
					'url'       => 'https://orf.at/1',
				),
			);
			$html = EventAccordion::render( 7 );
			$this->assertStringStartsWith( '<div class="fc-accordions">', $html );
			$this->assertStringContainsString( 'fc-accordion--messages', $html );
			$this->assertStringNotContainsString( 'fc-accordion--claims', $html );
		}

		public function test_render_with_claims_only(): void {
			$db                  = $GLOBALS['wpdb'];
			$db->rows['claims']   = array(
				(object) array(
					'id'       => 3,
					'event_id' => 7,
					'claim'    => 'Zehn Menschen verletzt.',
					'rating'   => 'official',
				),
			);
			$db->rows['evidence'] = array(
				(object) array(
					'claim_id'   => 3,
					'quote'      => 'Zehn Personen verletzt.',
					'article_id' => 0,
					'stance'     => '',
				),
			);
			$html = EventAccordion::render( 7 );
			$this->assertStringStartsWith( '<div class="fc-accordions">', $html );
			$this->assertStringContainsString( 'fc-accordion--claims', $html );
			$this->assertStringNotContainsString( 'fc-accordion--messages', $html );
		}

		public function test_title_cell_links_the_title_unless_switched_off(): void {
			$GLOBALS['fc_test_title'] = 'Zugunglück in Graz';
			$post                     = new \WP_Post( 42 );

			$linked = self::title_cell( $post, false, false, true );
			$this->assertStringContainsString( '<a href="https://site.example/?p=42">Zugunglück in Graz</a>', $linked );

			$plain = self::title_cell( $post, false, false, false );
			$this->assertStringContainsString( '<span class="fc-events-name">Zugunglück in Graz</span>', $plain );
			$this->assertStringNotContainsString( '<a href', $plain );
		}

		public function test_title_cell_shows_the_image_only_when_asked(): void {
			$GLOBALS['fc_test_title']     = 'Zugunglück in Graz';
			$GLOBALS['fc_test_thumbnail'] = true;
			$post                         = new \WP_Post( 42 );

			$with_image = self::title_cell( $post, true, false, true );
			$this->assertStringContainsString( '<span class="fc-events-media"', $with_image );
			$this->assertStringContainsString( '<img src="https://example.test/bild.jpg" alt="" style="display:block;width:4em;height:auto">', $with_image );

			$without_image = self::title_cell( $post, false, false, true );
			$this->assertStringNotContainsString( 'fc-events-media', $without_image );
			$this->assertStringNotContainsString( '<img', $without_image );
			$this->assertStringNotContainsString( 'fc-events-row', $without_image );
		}

		public function test_title_cell_without_thumbnail_has_no_media_block(): void {
			$GLOBALS['fc_test_title']     = 'Zugunglück in Graz';
			$GLOBALS['fc_test_thumbnail'] = false;
			$html                         = self::title_cell( new \WP_Post( 42 ), true, false, true );
			$this->assertStringNotContainsString( 'fc-events-media', $html );
			$this->assertStringNotContainsString( '<img', $html );
		}

		public function test_title_cell_takes_the_subtitle_from_the_excerpt(): void {
			$GLOBALS['fc_test_title']   = 'Zugunglück in Graz';
			$GLOBALS['fc_test_excerpt'] = 'Bei dem Zugunglück wurden zehn Menschen verletzt.';
			$post                       = new \WP_Post( 42 );

			$with_subtitle = self::title_cell( $post, false, true, true );
			$this->assertStringContainsString( '<span class="fc-events-sub"', $with_subtitle );
			$this->assertStringContainsString( 'Bei dem Zugunglück wurden zehn Menschen verletzt.', $with_subtitle );

			$without_subtitle = self::title_cell( $post, false, false, true );
			$this->assertStringNotContainsString( 'fc-events-sub', $without_subtitle );
			$this->assertStringNotContainsString( 'Bei dem Zugunglück wurden zehn Menschen verletzt.', $without_subtitle );
		}

		public function test_title_cell_without_excerpt_has_no_subtitle(): void {
			$GLOBALS['fc_test_title']   = 'Zugunglück in Graz';
			$GLOBALS['fc_test_excerpt'] = '';
			$html                       = self::title_cell( new \WP_Post( 42 ), false, true, true );
			$this->assertStringNotContainsString( 'fc-events-sub', $html );
		}

		public function test_title_cell_has_no_accordions(): void {
			$GLOBALS['fc_test_title'] = 'Zugunglück in Graz';
			$post                     = new \WP_Post( 42 );

			$html = self::title_cell( $post, false, false, true );
			$this->assertStringNotContainsString( 'fc-accordions', $html );
			$this->assertStringNotContainsString( 'fc-events-row', $html );
			$this->assertStringContainsString( '<a href="https://site.example/?p=42">Zugunglück in Graz</a>', $html );
		}

		public function test_accordion_symbols_sit_next_to_the_title_and_the_backed_count(): void {
			$GLOBALS['fc_test_title'] = 'Zugunglück in Graz';
			$post                     = new \WP_Post( 42 );
			$claims                   = array( self::claim( 'Zehn Menschen verletzt.', 'official', array( self::quote( 'Zehn Personen verletzt.', 11, 'stuetzt' ) ) ) );
			$articles                 = array( self::article( 11, 'Meldung', 'orf.at' ) );

			$html = self::table( array( $post ), array( 42 => 0 ), array( 0 => $claims ), array( 0 => $articles ), false, false, true );

			preg_match( '~<td class="fc-events-title">(.*?)</td>~s', $html, $title );
			$this->assertStringContainsString( 'fc-accordion--messages', $title[1] ?? '', 'the reports open next to the title' );
			$this->assertStringContainsString( '<summary aria-label="Show 1 report"></summary>', $title[1] ?? '', 'the summary is only a symbol with an accessible name' );
			preg_match( '~<td class="fc-nowrap">1/1(.*?)</td>~s', $html, $backed );
			$this->assertStringContainsString( 'fc-accordion--claims', $backed[1] ?? '', 'the claims open next to n/m' );
			$this->assertStringContainsString( '<summary aria-label="Show 1 claim with evidence"></summary>', $backed[1] ?? '' );
			$this->assertStringNotContainsString( 'fc-accordions', $html, 'no accordions block of its own' );
			$this->assertStringNotContainsString( 'fc-events-details-row', $html, 'no details row without a confirmation' );
		}

		public function test_a_row_without_accordions_has_no_details_row(): void {
			$GLOBALS['fc_test_title'] = 'Zugunglück in Graz';

			$html = self::table( array( new \WP_Post( 42 ) ), array( 42 => 0 ), array(), array(), false, false, true );
			$this->assertStringContainsString( '<tr><td class="fc-events-title">', $html );
			$this->assertStringNotContainsString( 'fc-events-has-details', $html );
			$this->assertStringNotContainsString( 'fc-events-details-row', $html );
			$this->assertStringNotContainsString( 'fc-accordions', $html );
		}

		public function test_more_accordion_is_empty_without_further_events(): void {
			$this->assertSame( '', self::more_accordion( array(), array(), array(), array(), false, false, true ) );
		}

		public function test_more_accordion_labels_the_rest_and_keeps_the_full_table(): void {
			$GLOBALS['fc_test_title'] = 'Zugunglück in Graz';

			$html = self::more_accordion( array( new \WP_Post( 42 ) ), array( 42 => 0 ), array(), array(), false, false, true );
			$this->assertStringContainsString( '<details class="fc-accordion fc-events-more"><summary>1 more</summary>', $html );
			$this->assertStringContainsString( '<thead><tr><th scope="col">Event</th>', $html );
			$this->assertStringContainsString( '<tbody>', $html );
		}

		public function test_event_list_shows_the_official_confirmation_of_an_alert(): void {
			$GLOBALS['fc_test_title'] = 'Unwetter in München';
			$confirm                  = array( 7 => array( array( 'publisher' => 'DWD', 'url' => 'https://dwd.example/warnung' ) ) );

			$html = self::call( 'table', array( new \WP_Post( 42 ) ), array( 42 => 7 ), array(), array(), false, false, true, $confirm );

			$this->assertStringContainsString( '<p class="fc-confirmed">', $html );
			$this->assertStringContainsString( 'Official confirmation by', $html );
			$this->assertStringContainsString( 'DWD', $html );
			$this->assertStringContainsString( 'fc-events-details-row', $html );
		}

		public function test_event_list_row_without_confirmation_has_no_details_row(): void {
			$GLOBALS['fc_test_title'] = 'Unwetter in München';

			$html = self::call( 'table', array( new \WP_Post( 42 ) ), array( 42 => 7 ), array(), array(), false, false, true );

			$this->assertStringNotContainsString( 'fc-confirmed', $html );
			$this->assertStringNotContainsString( 'fc-events-details-row', $html );
		}

		public function test_title_cell_shows_the_small_image_of_the_setting(): void {
			$GLOBALS['fc_test_title']     = 'Zugunglück in Graz';
			$GLOBALS['fc_test_thumbnail'] = true;
			$post                         = new \WP_Post( 42 );

			$small = self::title_cell( $post, true, false, true, '', true );
			$this->assertStringContainsString( 'width:150px;height:150px', $small );
			$this->assertStringContainsString( '<span class="fc-events-media"', $small );
			$this->assertStringContainsString( '<img src="https://example.test/bild.jpg" alt="" style="display:block;width:150px;height:150px;object-fit:cover">', $small );

			$former = self::title_cell( $post, true, false, true );
			$this->assertStringContainsString( 'width:4em', $former );
			$this->assertStringNotContainsString( '150px', $former );
		}

		public function test_the_image_setting_is_off_by_default(): void {
			$this->assertFalse( EventList::images() );

			update_option( EventList::IMAGES_OPTION, true );
			$this->assertTrue( EventList::images() );

			delete_option( EventList::IMAGES_OPTION );
			$this->assertFalse( EventList::images() );
		}
	}
}
