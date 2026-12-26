<?php
/**
 * Tests for the automatic description of focus topics (issue #497): a new post
 * only marks the text as stale, the nightly job asks the model at most once per
 * topic and day, and text written by hand stays untouched.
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
	if ( ! function_exists( 'get_terms' ) ) {
		function get_terms( $args = array() ) {
			return $GLOBALS['fc_test_terms'] ?? array();
		}
	}
	if ( ! function_exists( 'get_term_meta' ) ) {
		function get_term_meta( $id, $key = '', $single = false ) {
			return $GLOBALS['fc_test_term_meta'][ $id ][ $key ] ?? '';
		}
	}
	if ( ! function_exists( 'update_term_meta' ) ) {
		function update_term_meta( $id, $key, $value ) {
			$GLOBALS['fc_test_term_meta'][ $id ][ $key ] = $value;
			return true;
		}
	}
	if ( ! function_exists( 'delete_term_meta' ) ) {
		function delete_term_meta( $id, $key ) {
			unset( $GLOBALS['fc_test_term_meta'][ $id ][ $key ] );
			return true;
		}
	}
	if ( ! function_exists( 'get_term' ) ) {
		function get_term( $id, $taxonomy = '' ) {
			return $GLOBALS['fc_test_term_objects'][ $id ] ?? null;
		}
	}
	if ( ! function_exists( 'get_term_by' ) ) {
		function get_term_by( $field, $value, $taxonomy = '' ) {
			return $GLOBALS['fc_suggest_terms'][ $value ] ?? false;
		}
	}
	if ( ! function_exists( 'get_post_meta' ) ) {
		function get_post_meta( $post, $key = '', $single = false ) {
			return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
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
	if ( ! function_exists( 'get_the_title' ) ) {
		function get_the_title( $post = 0 ) {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return (string) ( $GLOBALS['fc_home_feed_titles'][ $id ] ?? $GLOBALS['fc_test_title'] ?? '' );
		}
	}
	if ( ! function_exists( 'get_post' ) ) {
		function get_post( $post = 0 ) {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return $GLOBALS['fc_test_post_objects'][ $id ] ?? null;
		}
	}
	if ( ! function_exists( 'wp_update_term' ) ) {
		function wp_update_term( $term_id, $taxonomy, $args = array() ) {
			if ( isset( $GLOBALS['fc_test_term_objects'][ $term_id ] ) && isset( $args['description'] ) ) {
				$GLOBALS['fc_test_term_objects'][ $term_id ]->description = (string) $args['description'];
			}
			return array(
				'term_id'          => $term_id,
				'term_taxonomy_id' => $term_id,
			);
		}
	}
	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return $value;
		}
	}
	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $value ) {
			return trim( strip_tags( (string) $value ) );
		}
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $x ) {
			return $x instanceof \WP_Error;
		}
	}
	if ( ! function_exists( 'wp_next_scheduled' ) ) {
		function wp_next_scheduled( $hook ) {
			return $GLOBALS['fc_scheduled'][ $hook ] ?? false;
		}
	}
	if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
		function wp_clear_scheduled_hook( $hook ) {
			unset( $GLOBALS['fc_scheduled'][ $hook ] );
		}
	}
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		function wp_schedule_single_event( $time, $hook ) {
			$GLOBALS['fc_scheduled'][ $hook ] = $time;
			return true;
		}
	}
}

namespace Factchecker\Tests {

	use Factchecker\AI\Provider;
	use Factchecker\Focus\DescribeNow;
	use Factchecker\Focus\Description;
	use PHPUnit\Framework\TestCase;

	final class FocusDescriptionTest extends TestCase {

		protected function setUp(): void {
			factchecker_test_reset();
			$GLOBALS['fc_test_terms']        = array();
			$GLOBALS['fc_test_term_meta']    = array();
			$GLOBALS['fc_test_term_objects'] = array();
			$GLOBALS['fc_test_post_objects'] = array();
			$GLOBALS['fc_test_meta']         = array();
			$GLOBALS['fc_suggest_terms']     = array();
			$GLOBALS['fc_home_feed_posts']   = array();
			$GLOBALS['fc_home_feed_titles']  = array();
			$GLOBALS['fc_scheduled']         = array();
			unset( $_POST[ Description::META_MANUAL ], $_POST[ Description::META_AUTO ] );
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['fc_test_terms'],
				$GLOBALS['fc_test_term_meta'],
				$GLOBALS['fc_test_term_objects'],
				$GLOBALS['fc_test_post_objects'],
				$GLOBALS['fc_test_meta'],
				$GLOBALS['fc_suggest_terms'],
				$GLOBALS['fc_home_feed_posts'],
				$GLOBALS['fc_home_feed_titles'],
				$GLOBALS['fc_scheduled']
			);
			unset( $_POST[ Description::META_MANUAL ], $_POST[ Description::META_AUTO ] );
		}

		private function term( int $id, string $name = 'Ukraine', string $description = '' ): \WP_Term {
			$term = new class( $id, $name, 'focus-' . $id, $description ) extends \WP_Term {
				public string $description;

				public function __construct( int $term_id, string $name, string $slug, string $description = '' ) {
					parent::__construct( $term_id, $name, $slug );
					$this->description = $description;
				}
			};
			$GLOBALS['fc_test_term_objects'][ $id ] = $term;
			$GLOBALS['fc_test_terms'][]            = $term;
			return $term;
		}

		private function provider( string $text ): Provider {
			return new class( $text ) implements Provider {
				public int $calls = 0;
				public array $seen = array();
				private string $text;

				public function __construct( string $text ) {
					$this->text = $text;
				}

				public static function id(): string {
					return 'fake';
				}

				public static function label(): string {
					return 'Fake';
				}

				public static function fields(): array {
					return array();
				}

				public function complete( string $system, string $user, array $schema ): array {
					++$this->calls;
					$this->seen = array( $system, $user, $schema );
					return array( 'description' => $this->text );
				}

				public function test(): string {
					return 'ok';
				}
			};
		}

		private function posts( array $titles, string $summary = 'Kurzfassung.' ): void {
			$GLOBALS['fc_home_feed_posts'] = array_keys( $titles );
			foreach ( $titles as $id => $title ) {
				$GLOBALS['fc_home_feed_titles'][ $id ] = $title;
				$GLOBALS['fc_test_meta'][ $id ]['_fc_summary'] = $summary;
			}
		}

		public function test_switches_default_to_on_and_can_be_switched_off(): void {
			$this->assertTrue( Description::enabled(), 'global switch on by default' );
			$this->assertTrue( Description::enabled_for( 7 ), 'per focus topic on by default' );
			update_option( Description::OPTION, false );
			$this->assertFalse( Description::enabled() );
			$GLOBALS['fc_test_term_meta'][7][ Description::META_AUTO ] = '0';
			$this->assertFalse( Description::enabled_for( 7 ) );
		}

		public function test_touch_marks_terms_and_due_is_once_per_day(): void {
			Description::touch( array( 5, 5, 6 ) );
			$this->assertTrue( Description::dirty( 5 ) );
			$this->assertTrue( Description::dirty( 6 ) );
			$this->assertFalse( Description::dirty( 7 ) );

			$noon = (int) strtotime( '2026-01-02 12:00 UTC' );
			$this->assertTrue( Description::due( 0, $noon ) );
			$this->assertTrue( Description::due( (int) strtotime( '2026-01-01 12:00 UTC' ), $noon ) );
			$this->assertFalse( Description::due( (int) strtotime( '2026-01-02 08:00 UTC' ), $noon ) );
		}

		public function test_prompt_lists_titles_and_summaries_without_full_texts(): void {
			$prompt = Description::prompt(
				'Ukraine-Krieg',
				array(
					array( 'title' => 'Gespräche in Genf', 'summary' => 'Delegationen trafen sich.' ),
					array( 'title' => 'Neue Sanktionen', 'summary' => '' ),
				)
			);
			$this->assertStringContainsString( 'Focus topic: Ukraine-Krieg', $prompt );
			$this->assertStringContainsString( '1. Gespräche in Genf', $prompt );
			$this->assertStringContainsString( 'Delegationen trafen sich.', $prompt );
			$this->assertStringContainsString( '2. Neue Sanktionen', $prompt );
			$this->assertStringContainsString( 'in German', Description::system( 'German' ) );
			$this->assertSame( array( 'description' ), Description::schema()['required'] );
		}

		public function test_parse_takes_plain_text_and_keeps_at_most_three_sentences(): void {
			$this->assertSame( 'Eins. Zwei. Drei.', Description::parse( array( 'description' => 'Eins. Zwei. Drei. Vier.' ) ) );
			$this->assertSame( 'Eine. Zwei.', Description::parse( array( 'beschreibung' => 'Eine. Zwei.' ) ) );
			$this->assertSame( '', Description::parse( array() ) );
			$this->assertSame( '', Description::parse( array( 'description' => '   ' ) ) );
		}

		public function test_generate_asks_once_and_returns_the_cleaned_answer(): void {
			$fake = $this->provider( 'Eins. Zwei.' );
			$text = Description::generate( 'Ukraine', array( array( 'title' => 'A', 'summary' => 'B' ) ), $fake );
			$this->assertSame( 'Eins. Zwei.', $text );
			$this->assertSame( 1, $fake->calls );
			$this->assertStringContainsString( 'Ukraine', $fake->seen[1] );
			$this->assertSame( Description::schema(), $fake->seen[2] );
		}

		public function test_an_assignment_marks_only_focus_topics_dirty(): void {
			$focus  = $this->term( 16, 'Ukraine' );
			$other  = $this->term( 17, 'Wahlen' );
			$GLOBALS['fc_suggest_terms'][99] = $focus;
			$GLOBALS['fc_suggest_terms'][98] = $other;

			Description::on_terms( 1, array( 16 ), array( 99 ), 'fc_focus' );
			$this->assertTrue( Description::dirty( 16 ) );

			Description::on_terms( 1, array( 17 ), array( 98 ), 'category' );
			$this->assertFalse( Description::dirty( 17 ), 'other taxonomies do not count' );
		}

		public function test_the_button_describes_topics_without_new_posts_and_keeps_the_others(): void {
			$this->term( 31, 'Ukraine' );
			$this->term( 32, 'Iran', 'Von Hand.' );
			$this->term( 33, 'USA' );
			$GLOBALS['fc_test_term_meta'][32][ Description::META_MANUAL ] = '1';
			$GLOBALS['fc_test_term_meta'][33][ Description::META_AUTO ]   = '0';
			$this->posts( array( 301 => 'Gespräche in Genf' ) );
			$fake = $this->provider( 'Eins. Zwei.' );
			$now  = (int) strtotime( '2026-01-02 12:00 UTC' );

			$this->assertTrue( DescribeNow::start( $now ) );
			$this->assertFalse( DescribeNow::start( $now ), 'a second click while running does nothing' );
			$this->assertSame( 1, DescribeNow::step( $fake, static fn(): int => $now ) );
			$this->assertSame( 1, $fake->calls );
			$this->assertSame( 'Eins. Zwei.', $GLOBALS['fc_test_term_objects'][31]->description );
			$this->assertSame( 'Von Hand.', $GLOBALS['fc_test_term_objects'][32]->description );
			$this->assertSame( 'done', DescribeNow::state()['status'] );
			$this->assertArrayNotHasKey( DescribeNow::HOOK, $GLOBALS['fc_scheduled'] );
			$this->assertFalse( DescribeNow::start( $now ), 'once per day' );
		}

		public function test_the_button_respects_the_global_switch(): void {
			$this->term( 34 );
			$this->posts( array( 302 => 'Gespräche in Genf' ) );
			update_option( Description::OPTION, false );
			$this->assertFalse( DescribeNow::start( 1000 ) );
		}

		public function test_the_run_goes_on_in_steps_and_stops_at_the_ai_limit(): void {
			$this->term( 35 );
			$this->term( 36 );
			$this->posts( array( 303 => 'Gespräche in Genf' ) );
			$now  = (int) strtotime( '2026-01-02 12:00 UTC' );
			$time = $now;
			DescribeNow::start( $now );
			// The clock moves on with every look, so one topic fills the step.
			$clock = static function () use ( &$time ): int {
				$time += 15;
				return $time;
			};
			DescribeNow::step( $this->provider( 'Eins.' ), $clock );
			$this->assertSame( 'running', DescribeNow::state()['status'] );
			$this->assertSame( array( 36 ), DescribeNow::state()['queue'] );
			$this->assertArrayHasKey( DescribeNow::HOOK, $GLOBALS['fc_scheduled'] );

			$limit = new class() implements Provider {
				public static function id(): string {
					return 'limit';
				}

				public static function label(): string {
					return 'Limit';
				}

				public static function fields(): array {
					return array();
				}

				public function complete( string $system, string $user, array $schema ): array {
					throw new \RuntimeException( 'Daily limit reached.' );
				}

				public function test(): string {
					return 'ok';
				}
			};
			$this->assertSame( 0, DescribeNow::step( $limit, static fn(): int => $now ) );
			$this->assertSame( 'stopped', DescribeNow::state()['status'] );
			$this->assertSame( 'Daily limit reached.', DescribeNow::state()['error'] );
			$this->assertSame( 1, DescribeNow::state()['written'] );
		}

		public function test_run_writes_the_description_and_clears_the_marker(): void {
			$this->term( 11, 'Ukraine' );
			$this->posts( array( 101 => 'Gespräche in Genf' ) );
			Description::touch( array( 11 ) );
			$fake = $this->provider( 'Eins. Zwei.' );
			$now  = (int) strtotime( '2026-01-02 04:20 UTC' );

			$this->assertSame( 1, Description::run( $fake, static fn(): int => $now ) );
			$this->assertSame( 'Eins. Zwei.', $GLOBALS['fc_test_term_objects'][11]->description );
			$this->assertSame( 'Eins. Zwei.', get_term_meta( 11, Description::META_BASE, true ) );
			$this->assertSame( '0', get_term_meta( 11, Description::META_MANUAL, true ) );
			$this->assertSame( (string) $now, get_term_meta( 11, Description::META_AT, true ) );
			$this->assertFalse( Description::dirty( 11 ) );
		}

		public function test_run_needs_new_entries_and_both_switches(): void {
			$this->term( 12, 'Ukraine' );
			$this->posts( array( 102 => 'Gespräche in Genf' ) );
			$fake = $this->provider( 'Eins. Zwei.' );
			$now  = (int) strtotime( '2026-01-02 04:20 UTC' );

			$this->assertSame( 0, Description::run( $fake, static fn(): int => $now ), 'no new entry' );
			$this->assertSame( 0, $fake->calls );

			Description::touch( array( 12 ) );
			update_option( Description::OPTION, false );
			$this->assertSame( 0, Description::run( $fake, static fn(): int => $now ), 'global switch off' );
			$this->assertSame( 0, $fake->calls );

			update_option( Description::OPTION, true );
			$GLOBALS['fc_test_term_meta'][12][ Description::META_MANUAL ] = '1';
			$this->assertSame( 0, Description::run( $fake, static fn(): int => $now ), 'manual text' );
			$this->assertSame( 0, $fake->calls );

			$GLOBALS['fc_test_term_meta'][12][ Description::META_MANUAL ] = '0';
			$GLOBALS['fc_test_term_meta'][12][ Description::META_AUTO ]   = '0';
			$this->assertSame( 0, Description::run( $fake, static fn(): int => $now ), 'focus topic switch off' );
			$this->assertSame( 0, $fake->calls );
		}

		public function test_run_generates_once_per_day(): void {
			$this->term( 13, 'Ukraine' );
			$this->posts( array( 103 => 'Gespräche in Genf' ) );
			$fake = $this->provider( 'Eins. Zwei.' );
			$day1 = (int) strtotime( '2026-01-02 04:20 UTC' );
			$late = (int) strtotime( '2026-01-02 20:00 UTC' );
			$day2 = (int) strtotime( '2026-01-03 04:20 UTC' );

			Description::touch( array( 13 ) );
			$this->assertSame( 1, Description::run( $fake, static fn(): int => $day1 ) );
			Description::touch( array( 13 ) );
			$this->assertSame( 0, Description::run( $fake, static fn(): int => $late ), 'same day' );
			Description::touch( array( 13 ) );
			$this->assertSame( 1, Description::run( $fake, static fn(): int => $day2 ), 'next day' );
			$this->assertSame( 2, $fake->calls );
		}

		public function test_a_description_written_by_hand_is_protected_and_the_flag_can_be_cleared(): void {
			$term = $this->term( 14, 'Ukraine', 'Alt.' );
			Description::remember( 14, 'fc_focus' );
			$term->description = 'Neu von Hand.';
			Description::on_saved( 14 );
			$this->assertTrue( Description::manual( 14 ), 'a hand edit protects the text' );

			$_POST[ Description::META_MANUAL ] = '0';
			$_POST[ Description::META_AUTO ]   = '1';
			Description::remember( 14, 'fc_focus' );
			Description::on_saved( 14 );
			$this->assertFalse( Description::manual( 14 ), 'clearing the option allows the automatic text again' );
			$this->assertTrue( Description::enabled_for( 14 ) );
		}

		public function test_clearing_the_description_by_hand_allows_the_automatic_text(): void {
			$term = $this->term( 15, 'Ukraine', 'Alt.' );
			$GLOBALS['fc_test_term_meta'][15][ Description::META_MANUAL ] = '1';
			Description::remember( 15, 'fc_focus' );
			$term->description = '';
			Description::on_saved( 15 );
			$this->assertFalse( Description::manual( 15 ) );
		}
	}
}
