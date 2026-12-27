<?php

namespace Factchecker\Tests;

use Factchecker\Publish\StoryRepair;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'get_current_user_id' ) ) {
	eval( 'function get_current_user_id() { return 1; }' );
}

/**
 * The period of "Merge posts about the same story".
 */
final class StoryRepairPeriodTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		unset( $_GET['hours'] );
	}

	protected function tearDown(): void {
		unset( $_GET['hours'] );
	}

	public function test_default_is_72_hours_and_odd_values_are_ignored(): void {
		$this->assertSame( 72, StoryRepair::hours() );
		$_GET['hours'] = '5';
		$this->assertSame( 72, StoryRepair::hours() );
	}

	public function test_the_chosen_period_is_kept_for_apply(): void {
		$_GET['hours'] = '3';
		$this->assertSame( 3, StoryRepair::hours() );
		unset( $_GET['hours'] );
		$this->assertSame( 3, StoryRepair::hours() );
		$html = StoryRepair::form_html( '' );
		$this->assertStringContainsString( '<option value="3" selected="selected">3 h</option>', $html );
		$this->assertStringContainsString( 'name="hours"', $html );
	}
}
