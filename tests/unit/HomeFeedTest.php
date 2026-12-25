<?php
/**
 * Tests for the attributes of the front page feed (issue #416, package 4-A):
 * order and kind of the rows, number per row, visible parts, columns and the
 * filters for ressort and focus topic.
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
	if ( ! function_exists( 'get_the_title' ) ) {
		function get_the_title( $post = 0 ) {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return (string) ( $GLOBALS['fc_home_feed_titles'][ $id ] ?? $GLOBALS['fc_test_title'] ?? '' );
		}
	}
	if ( ! function_exists( 'get_the_excerpt' ) ) {
		function get_the_excerpt( $post = null ) {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return (string) ( $GLOBALS['fc_home_feed_excerpts'][ $id ] ?? $GLOBALS['fc_test_excerpt'] ?? '' );
		}
	}
	if ( ! function_exists( 'wp_trim_words' ) ) {
		function wp_trim_words( $text, $num_words = 55, $more = null ) {
			return (string) $text;
		}
	}
	if ( ! function_exists( 'has_post_thumbnail' ) ) {
		function has_post_thumbnail( $post = null ) {
			return ! empty( $GLOBALS['fc_home_feed_thumb'] ) || ! empty( $GLOBALS['fc_test_thumbnail'] );
		}
	}
	if ( ! function_exists( 'get_the_post_thumbnail' ) ) {
		function get_the_post_thumbnail( $post = null, $size = 'post-thumbnail', $attr = array() ) {
			$style = isset( $attr['style'] ) ? ' style="' . $attr['style'] . '"' : '';
			return '<img src="https://example.test/bild.jpg" alt=""' . $style . '>';
		}
	}
	if ( ! function_exists( 'get_the_date' ) ) {
		function get_the_date( $format = '', $post = null ) {
			return 'c' === $format ? '2026-12-23T10:00:00+00:00' : '23.12.2026';
		}
	}
	if ( ! function_exists( 'get_post_meta' ) ) {
		function get_post_meta( $post, $key = '', $single = false ) {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return $GLOBALS['fc_test_meta'][ $id ][ $key ] ?? '';
		}
	}
	if ( ! function_exists( 'get_the_category' ) ) {
		function get_the_category( $post = 0 ) {
			$id    = is_object( $post ) ? (int) $post->ID : (int) $post;
			$terms = array();
			foreach ( $GLOBALS['fc_home_feed_cats'][ $id ] ?? array() as $name ) {
				$terms[] = (object) array( 'name' => $name );
			}
			return $terms;
		}
	}
	if ( ! function_exists( 'wp_enqueue_style' ) ) {
		function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
			$GLOBALS['fc_home_feed_styles'][] = $handle;
		}
	}
	if ( ! function_exists( 'sanitize_title' ) ) {
		function sanitize_title( $title, $fallback_title = '', $context = 'save' ) {
			$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
			return '' === $slug ? (string) $fallback_title : $slug;
		}
	}
	if ( ! function_exists( 'get_posts' ) ) {
		function get_posts( $args = array() ) {
			if ( isset( $GLOBALS['fc_home_feed_posts'] ) ) {
				return $GLOBALS['fc_home_feed_posts'];
			}
			// Same stand-in as the retention tests: attachments by parent.
			return $GLOBALS['fc_attachments'][ (int) ( $args['post_parent'] ?? 0 ) ] ?? array();
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\Display\HomeFeed;
	use Factchecker\Display\PostMeta;
	use PHPUnit\Framework\TestCase;

	final class HomeFeedTest extends TestCase {

		protected function setUp(): void {
			HomeFeed::reset();
			$GLOBALS['fc_test_title']         = 'Titel';
			$GLOBALS['fc_test_excerpt']       = 'Teaser';
			$GLOBALS['fc_test_thumbnail']     = true;
			$GLOBALS['fc_home_feed_thumb']    = true;
			$GLOBALS['fc_home_feed_titles']   = array();
			$GLOBALS['fc_home_feed_excerpts'] = array();
			$GLOBALS['fc_home_feed_styles']   = array();
			$GLOBALS['fc_home_feed_cats']     = array();
			$GLOBALS['fc_home_feed_times']    = array();
			$GLOBALS['fc_home_feed_today']    = '2026-12-23';
			$GLOBALS['fc_test_meta']          = array();
		}

		protected function tearDown(): void {
			HomeFeed::reset();
			unset(
				$GLOBALS['fc_test_title'],
				$GLOBALS['fc_test_excerpt'],
				$GLOBALS['fc_test_thumbnail'],
				$GLOBALS['fc_home_feed_thumb'],
				$GLOBALS['fc_home_feed_titles'],
				$GLOBALS['fc_home_feed_excerpts'],
				$GLOBALS['fc_home_feed_styles'],
				$GLOBALS['fc_home_feed_posts'],
				$GLOBALS['fc_home_feed_cats'],
				$GLOBALS['fc_home_feed_times'],
				$GLOBALS['fc_home_feed_today'],
				$GLOBALS['fc_test_meta'],
				$GLOBALS['fc_attachments']
			);
		}

		/**
		 * Articles in the order the query would hand them over.
		 *
		 * @return \WP_Post[]
		 */
		private static function posts( int $count, int $from = 1 ): array {
			$posts = array();
			for ( $id = $from; $id < $from + $count; $id++ ) {
				$posts[] = new \WP_Post( $id );
			}
			return $posts;
		}

		private static function meta( string $class, string $tag, int $id, bool $auto = false, bool $source = false, bool $time = true ): string {
			$parts = array();
			if ( $auto ) {
				$parts[] = '<span class="' . $class . '__auto">Created automatically</span>';
			}
			$text    = $time ? PostMeta::when( new \WP_Post( $id ) ) : '23.12.2026';
			$parts[] = '<time class="' . $class . '__date" datetime="2026-12-23T10:00:00+00:00">' . $text . '</time>';
			if ( $source ) {
				$parts[] = '<span class="' . $class . '__source">' . implode( ', ', $GLOBALS['fc_home_feed_cats'][ $id ] ?? array() ) . '</span>';
			}
			return '<' . $tag . ' class="' . $class . '__meta">' . implode( ' · ', $parts ) . '</' . $tag . '>';
		}

		private static function card( int $id, bool $image = true, bool $title = true, bool $subtitle = false, bool $auto = false, bool $source = false, bool $time = true ): string {
			$link  = 'https://site.example/?p=' . $id;
			$html  = '<article class="fc-feed-card">';
			$html .= $image ? '<a class="fc-feed-card__media" href="' . $link . '"><img src="https://example.test/bild.jpg" alt=""></a>' : '';
			$html .= $title ? '<h3 class="fc-feed-card__title"><a href="' . $link . '">Titel</a></h3>' : '';
			$html .= $subtitle ? '<p class="fc-feed-card__sub">Teaser</p>' : '';
			$html .= self::meta( 'fc-feed-card', 'p', $id, $auto, $source, $time );
			return $html . '</article>';
		}

		private static function item( int $id, bool $title = true, bool $subtitle = true, bool $auto = false, bool $source = false, bool $time = true ): string {
			$html  = '<li>';
			$html .= $title ? '<a class="fc-feed-list__title" href="https://site.example/?p=' . $id . '">Titel</a>' : '';
			$html .= self::meta( 'fc-feed-list', 'span', $id, $auto, $source, $time );
			$html .= $subtitle ? '<span class="fc-feed-list__sub">Teaser</span>' : '';
			return $html . '</li>';
		}

		public function test_defaults_keep_the_look_of_the_previous_feed(): void {
			$opt = HomeFeed::options( array() );
			$this->assertSame( 9, $opt['rows'] );
			$this->assertSame( 'cards3,list5,cards4', $opt['cycle'] );
			$this->assertSame( 0, $opt['columns'], 'auto keeps three and two columns' );
			$this->assertTrue( $opt['image'] );
			$this->assertTrue( $opt['title'] );
			$this->assertSame( 'auto', $opt['subtitle'] );
			$this->assertTrue( $opt['date'] );
			$this->assertTrue( $opt['time'], 'the hour shows by default' );
			$this->assertTrue( $opt['auto'], 'the marker of an automatically created post shows by default' );
			$this->assertTrue( $opt['source'], 'the source and folder line shows by default' );
			$this->assertSame( '', $opt['ressort'] );
			$this->assertSame( '', $opt['focus'] );
		}

		public function test_every_field_has_a_matching_option(): void {
			$this->assertSame( array_keys( HomeFeed::FIELDS ), array_keys( HomeFeed::options( array() ) ) );
		}

		public function test_card_and_list_parts_follow_the_options(): void {
			$html = HomeFeed::render_posts(
				self::posts( 4 ),
				HomeFeed::options(
					array(
						'rows'     => '2',
						'cycle'    => 'cards2,list2',
						'columns'  => '4',
						'image'    => '1',
						'title'    => '1',
						'subtitle' => '1',
						'date'     => '1',
					)
				)
			);
			$this->assertStringContainsString( 'fc-feed-row--cols-4', $html );
			$this->assertStringContainsString( '<p class="fc-feed-card__sub">Teaser</p>', $html );
			$this->assertStringContainsString( '<ul class="fc-feed-list">', $html );
			$this->assertStringNotContainsString( 'fc-feed-row--three', $html );
		}

		public function test_plan_repeats_the_cycle_and_carries_the_number_of_each_row(): void {
			$plan = HomeFeed::plan( HomeFeed::options( array( 'rows' => '4' ) ) );
			$this->assertSame(
				array(
					array( 'kind' => 'cards', 'count' => 3 ),
					array( 'kind' => 'list', 'count' => 5 ),
					array( 'kind' => 'cards', 'count' => 4 ),
					array( 'kind' => 'cards', 'count' => 3 ),
				),
				$plan
			);
			$own = HomeFeed::plan(
				HomeFeed::options(
					array(
						'rows'  => '3',
						'cycle' => 'list2,cards6',
					)
				)
			);
			$this->assertSame(
				array(
					array( 'kind' => 'list', 'count' => 2 ),
					array( 'kind' => 'cards', 'count' => 6 ),
					array( 'kind' => 'list', 'count' => 2 ),
				),
				$own
			);
		}

		public function test_cycle_accepts_spaces_german_words_and_short_forms(): void {
			$this->assertSame( 'cards3,list2', HomeFeed::options( array( 'cycle' => 'Cards 3; liste2' ) )['cycle'] );
			$this->assertSame( 'cards4,list1', HomeFeed::options( array( 'cycle' => 'karten4 liste1' ) )['cycle'] );
			$this->assertSame( 'cards3,list5', HomeFeed::options( array( 'cycle' => 'cards,list' ) )['cycle'] );
		}

		public function test_unknown_cycle_tokens_are_skipped_and_clamped(): void {
			$this->assertSame( 'cards3,list5,cards4', HomeFeed::options( array( 'cycle' => 'gallery' ) )['cycle'] );
			$this->assertSame( 'cards3,list2', HomeFeed::options( array( 'cycle' => 'cards3,foo,list2' ) )['cycle'] );
			$this->assertSame( 'cards12,list1', HomeFeed::options( array( 'cycle' => 'cards99,list0' ) )['cycle'] );
		}

		public function test_rows_are_clamped(): void {
			$this->assertSame( 1, HomeFeed::options( array( 'rows' => '0' ) )['rows'] );
			$this->assertSame( 30, HomeFeed::options( array( 'rows' => '500' ) )['rows'] );
		}

		public function test_columns_are_two_three_four_or_auto(): void {
			foreach ( array( '2' => 2, '3' => 3, '4' => 4, '1' => 0, '9' => 4, 'auto' => 0, '' => 0, 'x' => 0 ) as $value => $expected ) {
				$this->assertSame( $expected, HomeFeed::options( array( 'columns' => (string) $value ) )['columns'], (string) $value );
			}
		}

		public function test_ressort_and_focus_are_both_allowed(): void {
			$args = HomeFeed::query_args(
				HomeFeed::options(
					array(
						'rows'    => '1',
						'cycle'   => 'cards2',
						'ressort' => 'Politik',
						'focus'   => 'Krieg in Europa',
					)
				)
			);
			$this->assertSame( 'politik', $args['category_name'] );
			$this->assertSame(
				array(
					array(
						'taxonomy' => 'fc_focus',
						'field'    => 'slug',
						'terms'    => 'krieg-in-europa',
					),
				),
				$args['tax_query']
			);
		}

		public function test_query_asks_only_for_the_articles_the_plan_needs(): void {
			$args = HomeFeed::query_args( HomeFeed::options( array() ) );
			$this->assertSame( 36, $args['posts_per_page'] );
			$this->assertSame( 'post', $args['post_type'] );
			$this->assertSame( 'publish', $args['post_status'] );
			$this->assertArrayNotHasKey( 'category_name', $args );
			$this->assertArrayNotHasKey( 'tax_query', $args );
		}

		public function test_default_feed_renders_the_rows_with_the_meta_line(): void {
			$html     = HomeFeed::render_posts( self::posts( 12 ), HomeFeed::options( array() ) );
			$expected = '<div class="fc-feed">';
			$expected .= '<div class="fc-feed-row fc-feed-row--three">' . self::card( 1 ) . self::card( 2 ) . self::card( 3 ) . '</div>';
			$expected .= '<ul class="fc-feed-list">';
			for ( $id = 4; $id <= 8; $id++ ) {
				$expected .= self::item( $id );
			}
			$expected .= '</ul>';
			$expected .= '<div class="fc-feed-row fc-feed-row--four">';
			for ( $id = 9; $id <= 12; $id++ ) {
				$expected .= self::card( $id );
			}
			$expected .= '</div></div>';
			$this->assertSame( $expected, $html );
		}

		public function test_row_types_and_numbers_are_free(): void {
			$html = HomeFeed::render_posts(
				self::posts( 5 ),
				HomeFeed::options(
					array(
						'rows'  => '2',
						'cycle' => 'list2,cards3',
					)
				)
			);
			$expected = '<div class="fc-feed"><ul class="fc-feed-list">' . self::item( 1 ) . self::item( 2 ) . '</ul>';
			$expected .= '<div class="fc-feed-row fc-feed-row--three">' . self::card( 3 ) . self::card( 4 ) . self::card( 5 ) . '</div></div>';
			$this->assertSame( $expected, $html );
		}

		public function test_columns_apply_to_card_rows_only(): void {
			$html = HomeFeed::render_posts(
				self::posts( 4 ),
				HomeFeed::options(
					array(
						'rows'    => '2',
						'cycle'   => 'cards2,list2',
						'columns' => '2',
					)
				)
			);
			$this->assertStringContainsString( '<div class="fc-feed-row fc-feed-row--cols-2">', $html );
			$this->assertSame( 1, substr_count( $html, 'fc-feed-row--cols-2' ) );
			$this->assertMatchesRegularExpression( '/<ul class="fc-feed-list">/', $html );
		}

		public function test_visible_parts_can_be_switched_off(): void {
			$html = HomeFeed::render_posts(
				self::posts( 2 ),
				HomeFeed::options(
					array(
						'rows'     => '2',
						'cycle'    => 'cards1,list1',
						'image'    => '0',
						'title'    => '0',
						'subtitle' => '0',
						'date'     => '0',
						'time'     => '0',
					)
				)
			);
			$this->assertStringContainsString( '<article class="fc-feed-card"></article>', $html );
			$this->assertStringContainsString( '<ul class="fc-feed-list"><li></li></ul>', $html );
			$this->assertStringNotContainsString( 'fc-feed-card__media', $html );
			$this->assertStringNotContainsString( 'fc-feed-card__title', $html );
			$this->assertStringNotContainsString( 'fc-feed-card__date', $html );
			$this->assertStringNotContainsString( 'fc-feed-card__sub', $html );
		}

		public function test_subtitle_auto_shows_the_excerpt_in_lists_only(): void {
			$html = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( array( 'rows' => '2', 'cycle' => 'cards1,list1' ) ) );
			$this->assertStringNotContainsString( 'fc-feed-card__sub', $html );
			$this->assertStringContainsString( 'fc-feed-list__sub', $html );
		}

		public function test_subtitle_on_and_off_applies_to_both_row_kinds(): void {
			$atts = array(
				'rows'  => '2',
				'cycle' => 'cards1,list1',
			);
			$on   = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( $atts + array( 'subtitle' => '1' ) ) );
			$this->assertStringContainsString( '<p class="fc-feed-card__sub">Teaser</p>', $on );
			$this->assertStringContainsString( '<span class="fc-feed-list__sub">Teaser</span>', $on );

			HomeFeed::reset();
			$off = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( $atts + array( 'subtitle' => '0' ) ) );
			$this->assertStringNotContainsString( 'fc-feed-list__sub', $off );
		}

		public function test_image_off_leaves_the_card_without_media(): void {
			$html = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => '1', 'cycle' => 'cards1', 'image' => '0' ) ) );
			$this->assertSame( '<div class="fc-feed"><div class="fc-feed-row fc-feed-row--three">' . self::card( 1, false ) . '</div></div>', $html );
		}

		public function test_article_without_thumbnail_has_no_media_block(): void {
			$GLOBALS['fc_home_feed_thumb']    = false;
			$GLOBALS['fc_test_thumbnail']     = false;
			$html                             = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => '1', 'cycle' => 'cards1' ) ) );
			$this->assertStringNotContainsString( 'fc-feed-card__media', $html );
		}

		public function test_nothing_to_show_renders_nothing(): void {
			$this->assertSame( '', HomeFeed::render_posts( array(), HomeFeed::options( array() ) ) );
			$this->assertSame( array(), $GLOBALS['fc_home_feed_styles'] );
		}

		public function test_the_feed_stops_when_the_articles_run_out(): void {
			$html = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( array( 'rows' => '3' ) ) );
			$this->assertSame( 1, substr_count( $html, '<div class="fc-feed-row ' ) );
			$this->assertSame( 2, substr_count( $html, '<article class="fc-feed-card">' ) );
		}

		public function test_an_article_is_shown_only_once_per_page(): void {
			$opt = HomeFeed::options( array( 'rows' => '1', 'cycle' => 'cards3' ) );
			$one = HomeFeed::render_posts( self::posts( 6 ), $opt );
			$two = HomeFeed::render_posts( self::posts( 6 ), $opt );
			$this->assertStringContainsString( '?p=1', $one );
			$this->assertStringContainsString( '?p=3', $one );
			$this->assertStringContainsString( '?p=4', $two );
			$this->assertStringContainsString( '?p=6', $two );
			$this->assertSame( array( 1, 2, 3, 4, 5, 6 ), HomeFeed::shown_ids() );
		}

		public function test_shortcode_and_block_render_the_same_feed(): void {
			$GLOBALS['fc_home_feed_posts'] = self::posts( 8 );
			$GLOBALS['fc_attachments']     = array( 0 => self::posts( 8 ) );

			HomeFeed::reset();
			$shortcode = HomeFeed::render(
				array(
					'rows'     => '3',
					'cycle'    => 'cards2,list2',
					'columns'  => '3',
					'image'    => '1',
					'title'    => '1',
					'subtitle' => '1',
					'date'     => '1',
					'time'     => '1',
					'auto'     => '1',
					'source'   => '1',
					'ressort'  => '',
					'focus'    => '',
				)
			);
			HomeFeed::reset();
			$block = HomeFeed::block(
				array(
					'rows'     => 3,
					'cycle'    => 'cards2,list2',
					'columns'  => 3,
					'image'    => true,
					'title'    => true,
					'subtitle' => true,
					'date'     => true,
					'time'     => true,
					'auto'     => true,
					'source'   => true,
					'ressort'  => '',
					'focus'    => '',
				)
			);
			$this->assertNotSame( '', $shortcode );
			$this->assertSame( $shortcode, $block );
		}

		public function test_shortcode_without_articles_renders_nothing(): void {
			$GLOBALS['fc_home_feed_posts'] = array();
			$this->assertSame( '', HomeFeed::render() );
			$this->assertSame( '', HomeFeed::render( array( 'rows' => '3' ) ) );
		}

		public function test_meta_line_marks_an_automatically_created_post_in_card_and_list(): void {
			$GLOBALS['fc_test_meta'][1]['_fc_event_id'] = 42;
			$GLOBALS['fc_test_meta'][2]['_fc_event_id'] = 42;
			$html = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( array( 'rows' => 2, 'cycle' => 'cards1,list1' ) ) );

			$this->assertStringContainsString( '<span class="fc-feed-card__auto">Created automatically</span>', $html );
			$this->assertStringContainsString( '<span class="fc-feed-list__auto">Created automatically</span>', $html );
		}

		public function test_meta_line_leaves_the_marker_out_for_a_post_written_by_hand(): void {
			$html = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1' ) ) );

			$this->assertStringNotContainsString( '__auto', $html );
		}

		public function test_meta_line_lists_the_sections_as_source_and_folder(): void {
			$sections = array( 'Landkreis Mecklenburgische Seenplatte', 'Papenbergstrasse', 'Polizei', 'Waren (Müritz)' );
			$GLOBALS['fc_home_feed_cats'][1] = $sections;
			$GLOBALS['fc_home_feed_cats'][2] = $sections;
			$html = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( array( 'rows' => 2, 'cycle' => 'cards1,list1' ) ) );
			$text = implode( ', ', $sections );

			$this->assertStringContainsString( '<span class="fc-feed-card__source">' . $text . '</span>', $html );
			$this->assertStringContainsString( '<span class="fc-feed-list__source">' . $text . '</span>', $html );
		}

		public function test_meta_line_keeps_the_order_marker_time_source(): void {
			$GLOBALS['fc_test_meta'][1]['_fc_event_id'] = 42;
			$GLOBALS['fc_home_feed_cats'][1] = array( 'Polizei', 'Waren (Müritz)' );
			$html = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1' ) ) );

			$this->assertMatchesRegularExpression(
				'/<p class="fc-feed-card__meta"><span class="fc-feed-card__auto">Created automatically<\/span> · <time class="fc-feed-card__date"[^>]*>[^<]*<\/time> · <span class="fc-feed-card__source">Polizei, Waren \(Müritz\)<\/span><\/p>/',
				$html
			);
		}

		public function test_meta_line_shows_only_the_time_for_today_and_date_and_time_before(): void {
			$this->assertSame( '07:12', PostMeta::time_text( '23.12.2026', '07:12', true ) );
			$this->assertSame( '23.12.2026, 07:12', PostMeta::time_text( '23.12.2026', '07:12', false ) );
			$this->assertSame( '07:12', PostMeta::time_text( '', '07:12', false ) );
			$this->assertSame( '23.12.2026', PostMeta::time_text( '23.12.2026', '', false ) );
		}

		public function test_time_switch_turns_the_hour_off_but_keeps_the_date(): void {
			$with_time = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1' ) ) );
			HomeFeed::reset();
			$without = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1', 'time' => '0' ) ) );

			$this->assertStringContainsString( 'fc-feed-card__date', $with_time );
			$this->assertStringNotContainsString( '>23.12.2026</time>', $with_time );
			$this->assertStringContainsString( '>23.12.2026</time>', $without );
		}

		public function test_time_switch_alone_shows_the_hour_without_the_date(): void {
			$GLOBALS['fc_home_feed_times'][1] = '2026-12-23 07:12:00';
			$html = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1', 'date' => '0' ) ) );

			$this->assertStringContainsString( '<time class="fc-feed-card__date" datetime="2026-12-23T10:00:00+00:00">07:12</time>', $html );
			$this->assertStringNotContainsString( '23.12.2026', $html );
		}

		public function test_date_switch_alone_shows_the_date_without_the_hour(): void {
			$GLOBALS['fc_home_feed_times'][1] = '2026-12-23 07:12:00';
			$html = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1', 'time' => '0' ) ) );

			$this->assertStringContainsString( '<time class="fc-feed-card__date" datetime="2026-12-23T10:00:00+00:00">23.12.2026</time>', $html );
			$this->assertStringNotContainsString( '07:12', $html );
		}

		public function test_marker_ignores_an_empty_or_zero_event_id(): void {
			$GLOBALS['fc_test_meta'][1]['_fc_event_id'] = '0';
			$GLOBALS['fc_test_meta'][2]['_fc_event_id'] = '';
			$html = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( array( 'rows' => 2, 'cycle' => 'cards1,list1' ) ) );

			$this->assertStringNotContainsString( '__auto', $html );
		}

		public function test_meta_line_parts_follow_the_switches(): void {
			$GLOBALS['fc_test_meta'][1]['_fc_event_id'] = 42;
			$GLOBALS['fc_home_feed_cats'][1] = array( 'Politik' );
			$html = HomeFeed::render_posts( self::posts( 2 ), HomeFeed::options( array( 'rows' => 2, 'cycle' => 'cards1,list1', 'auto' => '0', 'source' => '0', 'time' => '0' ) ) );

			$this->assertStringNotContainsString( '__auto', $html );
			$this->assertStringNotContainsString( '__source', $html );
			$this->assertStringContainsString( '>23.12.2026</time>', $html );
		}

		public function test_meta_line_is_left_out_when_all_its_parts_are_off(): void {
			$GLOBALS['fc_test_meta'][1]['_fc_event_id'] = 42;
			$GLOBALS['fc_home_feed_cats'][1] = array( 'Politik' );
			$html = HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => 1, 'cycle' => 'cards1', 'date' => '0', 'time' => '0', 'auto' => '0', 'source' => '0' ) ) );

			$this->assertStringNotContainsString( '__meta', $html );
			$this->assertStringContainsString( '<article class="fc-feed-card">', $html );
		}

		public function test_folders_returns_the_category_names(): void {
			$GLOBALS['fc_home_feed_cats'][7] = array( 'Polizei', '', 'Waren (Müritz)' );

			$this->assertSame( array( 'Polizei', 'Waren (Müritz)' ), PostMeta::folders( new \WP_Post( 7 ) ) );
		}

		public function test_stylesheet_is_loaded_once_articles_are_shown(): void {
			HomeFeed::render_posts( self::posts( 1 ), HomeFeed::options( array( 'rows' => '1', 'cycle' => 'cards1' ) ) );
			$this->assertContains( 'factchecker-frontend', $GLOBALS['fc_home_feed_styles'] );
		}
	}
}
