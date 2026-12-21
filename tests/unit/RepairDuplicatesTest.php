<?php

namespace Factchecker\Tests;

use Factchecker\Publish\Repair;
use PHPUnit\Framework\TestCase;

final class RepairDuplicatesTest extends TestCase {

	private static function row( int $id, int $event, array $over = array() ): array {
		return $over + array( 'id' => $id, 'event' => $event, 'follow_up' => false, 'locked' => false );
	}

	public function test_oldest_post_of_an_event_stays(): void {
		$rows = array( self::row( 10, 1 ), self::row( 11, 1 ), self::row( 12, 1 ), self::row( 13, 2 ) );
		$this->assertSame( array( 11, 12 ), Repair::surplus( $rows ) );
	}

	public function test_follow_ups_and_hand_edited_posts_are_kept(): void {
		$rows = array(
			self::row( 10, 1 ),
			self::row( 11, 1, array( 'follow_up' => true ) ),
			self::row( 12, 1, array( 'locked' => true ) ),
			self::row( 13, 1 ),
		);
		$this->assertSame( array( 13 ), Repair::surplus( $rows ) );
	}

	public function test_posts_without_event_and_a_locked_oldest_are_handled(): void {
		$rows = array( self::row( 10, 0 ), self::row( 11, 0 ), self::row( 12, 3, array( 'locked' => true ) ), self::row( 13, 3 ) );
		$this->assertSame( array( 13 ), Repair::surplus( $rows ), 'the oldest stays even when edited, the copy goes' );
	}

	public function test_nothing_to_do(): void {
		$this->assertSame( array(), Repair::surplus( array() ) );
		$this->assertSame( array(), Repair::surplus( array( self::row( 1, 1 ), self::row( 2, 2 ) ) ) );
	}
}
