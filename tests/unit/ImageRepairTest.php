<?php
namespace Factchecker\Tests;

use Factchecker\Publish\ImageRepair;
use PHPUnit\Framework\TestCase;

final class ImageRepairTest extends TestCase {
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
}
