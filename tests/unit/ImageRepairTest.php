<?php
namespace Factchecker\Tests;

use Factchecker\Publish\ImageRepair;
use Factchecker\Publish\Images;
use Factchecker\Publish\Repair;
use PHPUnit\Framework\TestCase;

final class ImageRepairTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
		if ( ! function_exists( 'get_current_user_id' ) ) {
			eval( 'function get_current_user_id() { return 1; }' );
		}
		if ( ! function_exists( 'number_format_i18n' ) ) {
			eval( 'function number_format_i18n( $n, $decimals = 0 ) { return number_format( (float) $n, (int) $decimals ); }' );
		}
		if ( ! function_exists( 'get_permalink' ) ) {
			eval( 'function get_permalink( $id = 0 ) { return "https://site.example/?p=" . (int) $id; }' );
		}
	}

	protected function tearDown(): void {
		$_GET = array();
	}

	private function row( array $over = array() ): array {
		return $over + array(
			'has_thumb'  => false,
			'is_default' => false,
			'mark'       => '',
			'locked'     => false,
		);
	}

	public function test_posts_without_image_take_part_but_edited_and_hand_set_ones_do_not(): void {
		$now = 1000000;
		$this->assertTrue( ImageRepair::eligible( $this->row(), false, $now ) );
		$this->assertFalse( ImageRepair::eligible( $this->row( array( 'locked' => true ) ), false, $now ) );
		$this->assertFalse( ImageRepair::eligible( $this->row( array( 'has_thumb' => true ) ), true, $now ), 'image set by hand' );
	}

	public function test_default_images_are_only_replaced_with_the_tick(): void {
		$now     = 1000000;
		$default = $this->row(
			array(
				'has_thumb'  => true,
				'is_default' => true,
			)
		);
		$this->assertFalse( ImageRepair::eligible( $default, false, $now ) );
		$this->assertTrue( ImageRepair::eligible( $default, true, $now ) );
		$recent = array( 'mark' => (string) ( $now - 3600 ) ) + $default;
		$this->assertFalse( ImageRepair::eligible( $recent, true, $now ), 'tried an hour ago' );
		$old = array( 'mark' => (string) ( $now - 13 * 3600 ) ) + $default;
		$this->assertTrue( ImageRepair::eligible( $old, true, $now ) );
	}

	public function test_a_default_image_set_by_an_earlier_click_waits_for_a_better_one_without_the_tick(): void {
		$pending = $this->row(
			array(
				'has_thumb'  => true,
				'is_default' => true,
				'mark'       => 'pending',
			)
		);
		$this->assertTrue( ImageRepair::eligible( $pending, false, 1000000 ) );
		$this->assertFalse( ImageRepair::eligible( array( 'locked' => true ) + $pending, false, 1000000 ) );
	}

	public function test_room_counts_calls_and_amount_and_never_goes_below_zero(): void {
		$this->assertNull( ImageRepair::room( null, 3, null, 0.0, 0.02 ), 'no limit' );
		$this->assertSame( 7, ImageRepair::room( 10, 3, null, 0.0, 0.02 ) );
		$this->assertSame( 0, ImageRepair::room( 10, 12, null, 0.0, 0.02 ) );
		$this->assertSame( 10, ImageRepair::room( null, 0, 0.5, 0.3, 0.02 ) );
		$this->assertSame( 4, ImageRepair::room( 4, 0, 0.5, 0.0, 0.02 ), 'the smaller limit wins' );
		$this->assertSame( 0, ImageRepair::room( null, 0, 0.5, 0.6, 0.02 ) );
		$this->assertSame( 0, ImageRepair::room( null, 0, 0.5, 0.0, null ), 'amount limit without a price: nothing' );
		$this->assertSame( 5, ImageRepair::room( 5, 0, 0.5, 0.0, null ), 'call limit counts when the price is unknown' );
	}

	public function test_summary_keeps_ai_images_within_the_room_and_prices_them(): void {
		$ai     = array(
			'plan'          => 'ai',
			'topic_blocked' => false,
		);
		$routes = array(
			1 => $ai,
			2 => $ai,
			3 => $ai,
			4 => array(
				'plan'          => 'source',
				'topic_blocked' => false,
			),
			5 => array(
				'plan'          => 'default',
				'topic_blocked' => false,
			),
			6 => array(
				'plan'          => 'none',
				'topic_blocked' => true,
			),
			7 => array(
				'plan'          => 'none',
				'topic_blocked' => false,
			),
		);
		$sum    = ImageRepair::summarize( $routes, 2, 0.02 );
		$this->assertSame( 2, $sum['ai'] );
		$this->assertSame( 1, $sum['ai_over'] );
		$this->assertSame( 1, $sum['source'] );
		$this->assertSame( 1, $sum['default'] );
		$this->assertSame( 1, $sum['topic'] );
		$this->assertSame( 1, $sum['none'] );
		$this->assertEqualsWithDelta( 0.04, $sum['usd'], 1e-9 );
		$this->assertSame( 3, ImageRepair::summarize( $routes, null, null )['ai'] );
		$this->assertNull( ImageRepair::summarize( $routes, null, null )['usd'] );
		$this->assertSame( 0, ImageRepair::summarize( $routes, 0, 0.02 )['ai'] );
	}

	public function test_label_names_the_way_and_the_topic_filter(): void {
		$this->assertSame(
			'source image',
			ImageRepair::label(
				array(
					'plan'          => 'source',
					'topic_blocked' => false,
				)
			)
		);
		$this->assertSame(
			'AI image',
			ImageRepair::label(
				array(
					'plan'          => 'ai',
					'topic_blocked' => false,
				)
			)
		);
		$this->assertStringContainsString(
			'topic filter',
			ImageRepair::label(
				array(
					'plan'          => 'default',
					'topic_blocked' => true,
				)
			)
		);
		$this->assertSame(
			'no image possible',
			ImageRepair::label(
				array(
					'plan'          => 'none',
					'topic_blocked' => false,
				)
			)
		);
	}

	private function rights_row( array $over = array() ): array {
		return $over + array(
			'kind'   => 'source',
			'rights' => 'unknown',
			'mark'   => '',
			'locked' => false,
		);
	}

	public function test_hand_set_and_foreign_images_are_protected_in_the_rights_task(): void {
		$now = 1000000;
		$this->assertTrue( ImageRepair::unclear( $this->rights_row(), $now ), 'source image without approved rights' );
		$this->assertFalse( ImageRepair::unclear( array( 'locked' => true ) + $this->rights_row(), $now ), 'edited post' );
		$this->assertFalse( ImageRepair::unclear( array( 'rights' => 'approved' ) + $this->rights_row(), $now ), 'approved source' );
		$this->assertFalse( ImageRepair::unclear( array( 'kind' => 'commons' ) + $this->rights_row(), $now ), 'Commons image stays' );
		$this->assertFalse( ImageRepair::unclear( array( 'kind' => 'ai' ) + $this->rights_row(), $now ), 'AI image stays' );
		$this->assertFalse( ImageRepair::unclear( array( 'kind' => '' ) + $this->rights_row(), $now ), 'image set by hand' );
	}

	public function test_the_rights_task_retries_pending_posts_at_once_and_others_after_half_a_day(): void {
		$now = 1000000;
		$this->assertTrue( ImageRepair::unclear( array( 'mark' => 'pending' ) + $this->rights_row(), $now ) );
		$this->assertFalse( ImageRepair::unclear( array( 'mark' => (string) ( $now - 3600 ) ) + $this->rights_row(), $now ), 'tried an hour ago' );
		$this->assertTrue( ImageRepair::unclear( array( 'mark' => (string) ( $now - 13 * 3600 ) ) + $this->rights_row(), $now ) );
		$this->assertFalse( ImageRepair::unclear( array( 'mark' => 'pending', 'locked' => true ) + $this->rights_row(), $now ) );
	}

	public function test_the_click_options_come_from_the_form_and_are_clamped(): void {
		$_GET = array();
		$this->assertSame(
			array(
				'days'    => 30,
				'replace' => false,
			),
			ImageRepair::options()
		);
		$_GET = array(
			'days'    => '7',
			'replace' => '1',
		);
		$this->assertSame(
			array(
				'days'    => 7,
				'replace' => true,
			),
			ImageRepair::options()
		);
		$_GET = array( 'days' => '-5' );
		$this->assertSame( 0, ImageRepair::options()['days'] );
		$_GET = array( 'days' => '99999' );
		$this->assertSame( 3650, ImageRepair::options()['days'] );
		$_GET = array( 'replace' => 'yes' );
		$this->assertFalse( ImageRepair::options()['replace'], 'only 1 ticks the box' );
	}

	public function test_the_form_offers_the_period_and_the_replace_tick(): void {
		$html = ImageRepair::form_html( '<p>davor</p>' );
		$this->assertStringContainsString( '<p>davor</p>', $html, 'markup so far is kept' );
		$this->assertStringContainsString( '<select name="days">', $html );
		foreach ( array( 7, 30, 90, 0 ) as $days ) {
			$this->assertStringContainsString( '<option value="' . $days . '">', $html );
		}
		$this->assertStringContainsString( '>Last 7 days</option>', $html );
		$this->assertStringContainsString( '>Last 90 days</option>', $html );
		$this->assertStringContainsString( '>All</option>', $html );
		$this->assertStringContainsString( '<input type="checkbox" name="replace" value="1">', $html );
		$this->assertStringContainsString( 'Replace default images by AI images', $html );
	}

	public function test_preview_lists_the_way_of_each_post_with_counts_cost_and_room(): void {
		set_transient(
			'factchecker_image_repair_1',
			array(
				'apply'   => false,
				'rows'    => array(
					array(
						'id'    => 11,
						'title' => 'Titel A',
						'label' => 'source image',
					),
					array(
						'id'    => 12,
						'title' => 'Titel B',
						'label' => 'AI image',
					),
				),
				'total'   => 3,
				'sum'     => array(
					'source'  => 1,
					'commons' => 1,
					'default' => 0,
					'ai'      => 1,
					'ai_over' => 0,
					'none'    => 0,
					'topic'   => 0,
					'usd'     => 0.02,
				),
				'room'    => 4,
				'ai_able' => true,
			),
			HOUR_IN_SECONDS
		);
		$html = ImageRepair::detail_html( '<p>davor</p>' );
		$this->assertStringContainsString( '<p>davor</p>', $html, 'markup so far is kept' );
		$this->assertStringContainsString( '3 posts without a featured image', $html );
		$this->assertStringContainsString( '1 get a source image', $html );
		$this->assertStringContainsString( '1 an AI image', $html );
		$this->assertStringContainsString( 'about 0.020 USD', $html );
		$this->assertStringContainsString( 'AI images still possible today: 4', $html );
		$this->assertStringContainsString( '1 get a Commons image.', $html );
		$this->assertStringContainsString( '<a href="https://site.example/?p=11">Titel A</a>', $html );
		$this->assertStringContainsString( '<td>AI image</td>', $html );
		$this->assertStringContainsString( 'The first 2 posts are listed.', $html );
		$this->assertStringNotContainsString( 'No image connection can run now', $html );
	}

	public function test_preview_says_when_no_image_connection_can_run(): void {
		set_transient(
			'factchecker_image_repair_1',
			array(
				'apply'   => false,
				'rows'    => array(),
				'total'   => 1,
				'sum'     => array(
					'source'  => 0,
					'commons' => 0,
					'default' => 1,
					'ai'      => 0,
					'ai_over' => 0,
					'none'    => 0,
					'topic'   => 0,
					'usd'     => null,
				),
				'room'    => 0,
				'ai_able' => false,
			),
			HOUR_IN_SECONDS
		);
		$html = ImageRepair::detail_html( '' );
		$this->assertStringContainsString( 'price unknown', $html );
		$this->assertStringContainsString( 'AI images still possible today: 0', $html );
		$this->assertStringContainsString( 'only default and source images are possible', $html );
		$this->assertStringNotContainsString( '<table', $html, 'no rows, no table' );
	}

	public function test_apply_reports_default_and_better_images_and_the_posts_left(): void {
		set_transient(
			'factchecker_image_repair_1',
			array(
				'apply'  => true,
				'set'    => 2,
				'better' => 1,
				'left'   => 3,
			),
			HOUR_IN_SECONDS
		);
		$html = ImageRepair::detail_html( '' );
		$this->assertStringContainsString( 'Default image set on 2 posts, better image (source or AI) on 1. 3 posts still wait', $html );
		$this->assertStringContainsString( 'click Apply again to go on', $html );
	}

	public function test_rights_preview_lists_the_counts_and_the_missing_connection(): void {
		set_transient(
			'factchecker_image_repair_rights_1',
			array(
				'apply'   => false,
				'rows'    => array(
					array(
						'id'    => 21,
						'title' => 'Titel C',
						'label' => 'Commons image',
					),
				),
				'total'   => 5,
				'sum'     => array(
					'source'  => 1,
					'commons' => 2,
					'default' => 1,
					'ai'      => 0,
					'ai_over' => 1,
					'none'    => 0,
					'topic'   => 0,
					'usd'     => null,
				),
				'room'    => 0,
				'ai_able' => false,
			),
			HOUR_IN_SECONDS
		);
		$html = ImageRepair::rights_detail_html( '' );
		$this->assertStringContainsString( '5 posts with a source image without approved image rights', $html );
		$this->assertStringContainsString( '1 get an image of an approved source', $html );
		$this->assertStringContainsString( '2 a Commons image', $html );
		$this->assertStringContainsString( 'price unknown', $html );
		$this->assertStringContainsString( 'only default, source and Commons images are possible', $html );
		$this->assertStringContainsString( '<a href="https://site.example/?p=21">Titel C</a>', $html );
	}

	public function test_rights_apply_reports_the_new_images_and_that_the_original_stays(): void {
		set_transient(
			'factchecker_image_repair_rights_1',
			array(
				'apply'        => true,
				'done'         => 3,
				'better'       => 1,
				'default_only' => 2,
				'left'         => 0,
			),
			HOUR_IN_SECONDS
		);
		$html = ImageRepair::rights_detail_html( '' );
		$this->assertStringContainsString( 'New image on 3 posts (the original stays in the media library)', $html );
		$this->assertStringContainsString( '1 got a source, Commons or AI image, 2 only the default image', $html );
		$this->assertStringContainsString( '0 posts still wait', $html );
	}

	public function test_switched_off_images_make_both_tasks_preview_and_apply_nothing(): void {
		update_option( Images::MODE_OPTION, 'none' );
		$options = array(
			'days'    => 30,
			'replace' => false,
		);
		$this->assertSame( 0, ImageRepair::run( false, $options ) );
		$this->assertStringContainsString( 'Featured images are switched off', ImageRepair::detail_html( '' ) );
		$this->assertSame( 0, ImageRepair::run( true, $options ) );
		$this->assertStringContainsString( 'Featured images are switched off', ImageRepair::detail_html( '' ) );
		$this->assertSame( 0, ImageRepair::run_rights( false ) );
		$this->assertStringContainsString( 'Featured images are switched off', ImageRepair::rights_detail_html( '' ) );
		$this->assertSame( 0, ImageRepair::run_rights( true ) );
		$this->assertStringContainsString( 'Featured images are switched off', ImageRepair::rights_detail_html( '' ) );
	}

	public function test_both_tasks_appear_in_the_repair_list_and_run_through_their_filters(): void {
		ImageRepair::register();
		$tasks = Repair::tasks();
		$this->assertArrayHasKey( ImageRepair::TASK, $tasks );
		$this->assertArrayHasKey( ImageRepair::TASK_RIGHTS, $tasks );
		$this->assertStringContainsString( 'Images you set yourself and posts you edited are skipped', $tasks[ ImageRepair::TASK ]['text'] );
		$this->assertStringContainsString( 'the original image stays in the media library', $tasks[ ImageRepair::TASK_RIGHTS ]['text'] );

		update_option( Images::MODE_OPTION, 'none' );
		$this->assertSame( 0, (int) apply_filters( 'factchecker_repair_run_' . ImageRepair::TASK, 0, false ) );
		$this->assertSame( 0, (int) apply_filters( 'factchecker_repair_run_' . ImageRepair::TASK_RIGHTS, 0, true ) );
		$this->assertStringContainsString( 'Featured images are switched off', ImageRepair::rights_detail_html( '' ) );
	}

}
