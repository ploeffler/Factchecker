<?php
use Factchecker\Publish\ImageRepair;
use PHPUnit\Framework\TestCase;

final class RepairTakesTest extends TestCase {

	public function test_commons_is_taken_by_the_repair(): void {
		$this->assertTrue( ImageRepair::takes( 'commons' ), 'Commons posts were skipped before and stayed on the list' );
		$this->assertTrue( ImageRepair::takes( 'source' ) );
		$this->assertTrue( ImageRepair::takes( 'ai' ) );
	}

	public function test_default_and_none_are_not_taken_but_wait_for_the_retry_pause(): void {
		$this->assertFalse( ImageRepair::takes( 'default' ) );
		$this->assertFalse( ImageRepair::takes( 'none' ) );
	}
}
