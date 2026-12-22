<?php
namespace Factchecker\Tests;

use Factchecker\Focus\FocusList;
use PHPUnit\Framework\TestCase;

final class FocusListTest extends TestCase {

	public function test_defaults_when_nothing_is_given(): void {
		$opt = FocusList::options( array() );
		$this->assertSame( 12, $opt['count'] );
		$this->assertSame( 'reports', $opt['order'] );
		$this->assertSame( 'all', $opt['status'] );
		$this->assertSame( 'grid', $opt['layout'] );
		$this->assertSame( 3, $opt['columns'] );
		$this->assertFalse( $opt['image'] );
		$this->assertSame( 'wide', $opt['image_shape'] );
		$this->assertTrue( $opt['title'] );
		$this->assertFalse( $opt['subtitle'] );
		$this->assertTrue( $opt['count_show'] );
		$this->assertFalse( $opt['date'] );
	}

	public function test_every_field_has_a_matching_option(): void {
		$opt = FocusList::options( array() );
		$this->assertSame( array_keys( FocusList::FIELDS ), array_keys( $opt ) );
	}

	public function test_unknown_choices_fall_back_to_the_default(): void {
		$opt = FocusList::options(
			array(
				'order'       => 'random',
				'status'      => 'closed',
				'layout'      => 'table',
				'image_shape' => 'hexagon',
			)
		);
		$this->assertSame( 'reports', $opt['order'] );
		$this->assertSame( 'all', $opt['status'] );
		$this->assertSame( 'grid', $opt['layout'] );
		$this->assertSame( 'wide', $opt['image_shape'] );
	}

	public function test_numbers_are_clamped(): void {
		$opt = FocusList::options(
			array(
				'count'   => '500',
				'columns' => '9',
			)
		);
		$this->assertSame( 50, $opt['count'] );
		$this->assertSame( 4, $opt['columns'] );
		$opt = FocusList::options(
			array(
				'count'   => '0',
				'columns' => '-2',
			)
		);
		$this->assertSame( 1, $opt['count'] );
		$this->assertSame( 1, $opt['columns'] );
	}

	public function test_shortcode_strings_are_read_as_yes_and_no(): void {
		$on  = FocusList::options(
			array(
				'image'    => '1',
				'subtitle' => 'yes',
				'title'    => 'true',
			)
		);
		$off = FocusList::options(
			array(
				'image'      => '0',
				'count_show' => 'no',
				'title'      => '',
			)
		);
		$this->assertTrue( $on['image'] );
		$this->assertTrue( $on['subtitle'] );
		$this->assertTrue( $on['title'] );
		$this->assertFalse( $off['image'] );
		$this->assertFalse( $off['count_show'] );
		$this->assertFalse( $off['title'] );
	}

	public function test_block_values_and_shortcode_values_give_the_same_options(): void {
		$block     = FocusList::options(
			array(
				'layout'  => 'list',
				'image'   => true,
				'columns' => 2,
			)
		);
		$shortcode = FocusList::options(
			array(
				'layout'  => 'list',
				'image'   => '1',
				'columns' => '2',
			)
		);
		$this->assertSame( $block, $shortcode );
	}

	public function test_running_topics_keep_the_plain_list_without_appearance_attributes(): void {
		$this->assertSame( 'simple', \Factchecker\Focus\Page::running_layout( array() ) );
		$this->assertSame(
			'simple',
			\Factchecker\Focus\Page::running_layout(
				array(
					'count'      => '3',
					'count_show' => '0',
				)
			)
		);
		$this->assertSame(
			'simple',
			\Factchecker\Focus\Page::running_layout(
				array(
					'layout' => 'simple',
					'image'  => '1',
				)
			)
		);
	}

	public function test_running_topics_take_the_list_layouts(): void {
		$this->assertSame( 'cards', \Factchecker\Focus\Page::running_layout( array( 'layout' => 'cards' ) ) );
		$this->assertSame( 'grid', \Factchecker\Focus\Page::running_layout( array( 'image' => '1' ) ) );
	}

	public function test_running_block_shares_the_list_fields_except_the_status(): void {
		$fields = array_keys( FocusList::FIELDS );
		$block  = array_keys( \Factchecker\Focus\Page::running_attributes() );
		$this->assertSame( array_values( array_diff( $fields, array( 'status' ) ) ), $block );
	}
}
