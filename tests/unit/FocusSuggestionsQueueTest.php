<?php
/**
 * Tests for the confirmation queue on the settings tab: it is read on every
 * load but the list appears only after a click (issue #434).
 */

namespace {
	if ( ! class_exists( 'WP_Term' ) ) {
		class WP_Term {
			public $term_id;
			public $name;
			public $slug;

			public function __construct( int $term_id = 0, string $name = '', string $slug = '' ) {
				$this->term_id = $term_id;
				$this->name    = $name;
				$this->slug    = $slug;
			}
		}
	}
	if ( ! function_exists( 'get_posts' ) ) {
		function get_posts( $args = array() ) {
			if ( isset( $GLOBALS['fc_home_feed_posts'] ) ) {
				return $GLOBALS['fc_home_feed_posts'];
			}
			return $GLOBALS['fc_attachments'][ (int) ( $args['post_parent'] ?? 0 ) ] ?? array();
		}
	}
	if ( ! function_exists( 'get_term_by' ) ) {
		function get_term_by( $field, $value, $taxonomy = '' ) {
			return $GLOBALS['fc_suggest_terms'][ $value ] ?? false;
		}
	}
	if ( ! function_exists( 'get_the_title' ) ) {
		function get_the_title( $post = 0 ) {
			return (string) ( $GLOBALS['fc_test_title'] ?? '' );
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
	if ( ! function_exists( 'wp_nonce_url' ) ) {
		function wp_nonce_url( $url, $action = -1 ) {
			return $url . '&_wpnonce=nonce';
		}
	}
	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( $args, $url = '' ) {
			return $url . '?' . http_build_query( $args );
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\Focus\Proposals;
	use Factchecker\Focus\Suggest;
	use PHPUnit\Framework\TestCase;

	final class FocusSuggestionsQueueTest extends TestCase {

		protected function setUp(): void {
			factchecker_test_reset();
			unset( $_GET[ Suggest::SHOW_ARG ], $_GET[ Proposals::SHOW_ARG ] );
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['fc_home_feed_posts'],
				$GLOBALS['fc_suggest_terms'],
				$GLOBALS['fc_test_meta'],
				$GLOBALS['fc_test_title']
			);
		}

		private function queue(): void {
			$GLOBALS['fc_home_feed_posts']                = array( 12 );
			$GLOBALS['fc_test_meta'][12][ Suggest::META ] = array( 'ukraine' );
			$GLOBALS['fc_test_title']                     = 'Streik bei der Bahn';
			$GLOBALS['fc_suggest_terms']['ukraine']       = new \WP_Term( 5, 'Ukraine', 'ukraine' );
		}

		public function test_render_is_empty_without_waiting_suggestions(): void {
			$GLOBALS['fc_home_feed_posts'] = array();
			$this->assertSame( '', Suggest::render() );
		}

		public function test_plain_page_load_shows_only_the_button_and_no_list(): void {
			$this->queue();
			$html = Suggest::render();
			$this->assertStringContainsString( 'Suggestions of the AI', $html );
			$this->assertStringContainsString( 'Show (1)', $html );
			$this->assertStringContainsString( Suggest::SHOW_ARG . '=1', $html );
			$this->assertStringNotContainsString( '<table', $html );
			$this->assertStringNotContainsString( 'Streik bei der Bahn', $html );
			$this->assertStringNotContainsString( 'do=confirm', $html );
		}

		public function test_click_shows_the_queue_with_confirm_and_reject(): void {
			$this->queue();
			$_GET[ Suggest::SHOW_ARG ] = '1';
			$html                      = Suggest::render();
			$this->assertStringContainsString( '<table', $html );
			$this->assertStringContainsString( 'Streik bei der Bahn', $html );
			$this->assertStringContainsString( 'Ukraine', $html );
			$this->assertStringContainsString( 'do=confirm', $html );
			$this->assertStringContainsString( 'do=reject', $html );
			$this->assertStringNotContainsString( 'Show (1)', $html );
		}

		public function test_screen_url_carries_the_marker(): void {
			$url = Suggest::screen_url();
			$this->assertStringContainsString( 'tab=focus', $url );
			$this->assertStringContainsString( Suggest::SHOW_ARG . '=1', $url );
		}

		public function test_requested_reads_only_the_marker_value(): void {
			$this->assertFalse( Suggest::requested( array() ) );
			$this->assertFalse( Suggest::requested( array( Suggest::SHOW_ARG => '0' ) ) );
			$this->assertFalse( Suggest::requested( array( Suggest::SHOW_ARG => 'yes' ) ) );
			$this->assertTrue( Suggest::requested( array( Suggest::SHOW_ARG => '1' ) ) );
			$this->assertTrue( Suggest::requested( array( Suggest::SHOW_ARG => 1 ) ) );
		}
	}
}
