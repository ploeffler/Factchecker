<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Ratings;
use PHPUnit\Framework\TestCase;

/**
 * W8: distribution of the overall ratings per week and section (#116, P19-15).
 */
final class StatsRatingsTest extends TestCase {

	private function event( int $at, string $rating, string $ressort = 'Politik' ): array {
			return array(
				'at'      => $at,
				'rating'  => $rating,
				'ressort' => $ressort,
			);
	}

	public function test_week_buckets_and_counts(): void {
			$monday    = gmmktime( 12, 0, 0, 1, 5, 2026 );
			$tuesday   = gmmktime( 12, 0, 0, 1, 6, 2026 );
			$next_week = gmmktime( 12, 0, 0, 1, 12, 2026 );
			$weeks     = Ratings::by_week(
				array(
					$this->event( $monday, 'multiple' ),
					$this->event( $tuesday, 'single' ),
					$this->event( $next_week, 'multiple' ),
				)
			);
			$this->assertCount( 2, $weeks );
			$this->assertSame( '2026-W02', $weeks[0]['week'] );
			$this->assertSame( 2, $weeks[0]['total'] );
			$this->assertSame(
				array(
					'multiple' => 1,
					'single'   => 1,
				),
				$weeks[0]['counts']
			);
			$this->assertNull( $weeks[0]['shares']['multiple'], 'two events: below the minimum' );
			$this->assertSame( '2026-W03', $weeks[1]['week'] );
	}

	public function test_shares_from_twenty_events(): void {
			$at     = gmmktime( 12, 0, 0, 1, 5, 2026 );
			$events = array();
		for ( $i = 0; $i < 20; $i++ ) {
				$events[] = $this->event( $at, $i < 5 ? 'contradictory' : 'multiple' );
		}
			$weeks = Ratings::by_week( $events );
			$this->assertEqualsWithDelta( 0.25, $weeks[0]['shares']['contradictory'], 0.0001 );
			$this->assertEqualsWithDelta( 0.75, $weeks[0]['shares']['multiple'], 0.0001 );
	}

	public function test_events_without_rating_are_skipped(): void {
			$weeks = Ratings::by_week( array( $this->event( gmmktime( 12, 0, 0, 1, 5, 2026 ), '' ) ) );
			$this->assertSame( array(), $weeks );
	}

	public function test_sections_are_grouped_and_sorted(): void {
			$sections = Ratings::by_section(
				array(
					$this->event( 1, 'multiple', 'Sport' ),
					$this->event( 2, 'single', 'Politik' ),
					$this->event( 3, 'multiple', 'Sport' ),
				)
			);
			$this->assertSame( 'Sport', $sections[0]['ressort'] );
			$this->assertSame( 2, $sections[0]['total'] );
			$this->assertSame( 'Politik', $sections[1]['ressort'] );
	}

	public function test_keys_keep_unknown_ratings_visible(): void {
			$weeks = Ratings::by_week( array( $this->event( gmmktime( 12, 0, 0, 1, 5, 2026 ), 'new_rating' ) ) );
			$keys  = Ratings::keys( $weeks );
			$this->assertContains( 'multiple', $keys );
			$this->assertContains( 'new_rating', $keys );
	}
}
