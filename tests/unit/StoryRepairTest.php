<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\EventMerger;
use Factchecker\Publish\StoryRepair;
use PHPUnit\Framework\TestCase;

final class StoryRepairTest extends TestCase {

	private static function post( int $id, int $event, bool $locked = false ): array {
		return array(
			'id'     => $id,
			'event'  => $event,
			'locked' => $locked,
		);
	}

	private static function ids( array $plan ): array {
		return array_map( static fn( array $s ): array => array( $s[0]['id'], $s[1]['id'] ), $plan );
	}

	public function test_oldest_post_of_a_story_stays(): void {
		$posts = array( self::post( 10, 1 ), self::post( 11, 2 ), self::post( 12, 3 ), self::post( 13, 4 ) );
		$yes   = array(
			'r:1|2' => true,
			'r:2|3' => true,
		);
		$this->assertSame( array( array( 10, 11 ), array( 10, 12 ) ), self::ids( StoryRepair::plan( $posts, $yes ) ) );
		$this->assertSame( array( array( 10, 11 ) ), self::ids( StoryRepair::plan( $posts, $yes + array( 'r:1|3' => false ) ) ) );
		$this->assertSame( array(), StoryRepair::plan( $posts, array() ) );
	}

	public function test_hand_edited_post_is_never_trashed(): void {
		$this->assertSame( array(), StoryRepair::plan( array( self::post( 10, 1 ), self::post( 11, 2, true ) ), array( 'r:1|2' => true ) ) );
		$this->assertSame( array( array( 10, 11 ) ), self::ids( StoryRepair::plan( array( self::post( 10, 1, true ), self::post( 11, 2 ) ), array( 'r:1|2' => true ) ) ) );
	}

	public function test_old_addresses_lead_to_the_kept_post(): void {
		$map = array(
			11 => array(
				'path' => '/2026/12/26/neu/',
				'to'   => 10,
			),
			10 => array(
				'path' => '/2026/12/26/alt/',
				'to'   => 9,
			),
		);
		$this->assertSame( 9, StoryRepair::target( $map, '/2026/12/26/neu', 0 ) );
		$this->assertSame( 9, StoryRepair::target( $map, '/', 11 ) );
		$this->assertSame( 0, StoryRepair::target( $map, '/anderes/', 0 ) );
		$this->assertSame( 0, StoryRepair::target( $map, '', 0 ) );
	}

	public function test_grouping_keeps_repaired_reports_together(): void {
		$report = static fn( int $id, int $event ): array => array(
			'id'       => $id,
			'event_id' => $event,
		);
		$groups = array( array( $report( 1, 5 ) ), array( $report( 2, 6 ) ), array( $report( 3, 5 ) ) );
		$merged = EventMerger::merge( $groups, array( 'j:5' => true ), array( 5 ) );
		$this->assertCount( 2, $merged );
		$this->assertSame( array( 1, 3 ), array_column( $merged[0], 'id' ) );
		$this->assertCount( 3, EventMerger::merge( $groups, array(), array( 5 ) ) );
	}
}
