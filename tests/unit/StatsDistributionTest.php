<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Compute;
use Factchecker\Stats\Distribution;
use PHPUnit\Framework\TestCase;

/**
 * W6: distribution by country, owner, funding and type (#116, P19-15).
 */
final class StatsDistributionTest extends TestCase {

	private function row( int $source_id, string $ressort, int $articles, int $events = 0 ): array {
			$row             = Compute::blank( $source_id, $ressort );
			$row['articles'] = $articles;
			$row['events']   = $events;
			return $row;
	}

	private function attributes(): array {
			return array(
				1 => array(
					'country'   => 'AT',
					'owner'     => 'Owner A',
					'financing' => 'private',
					'genre'     => 'news',
				),
				2 => array(
					'country'   => 'DE',
					'owner'     => 'Owner A',
					'financing' => 'public',
					'genre'     => 'news',
				),
				3 => array(),
			);
	}

	public function test_by_value_counts_articles_events_and_sources(): void {
			$rows = Distribution::by_value(
				array(
					$this->row( 1, 'Politik', 6, 2 ),
					$this->row( 2, 'Politik', 4, 1 ),
				),
				$this->attributes(),
				'country'
			);
			$this->assertSame( 'AT', $rows[0]['value'] );
			$this->assertSame( 6, $rows[0]['articles'] );
			$this->assertSame( 2, $rows[0]['events'] );
			$this->assertSame( 1, $rows[0]['sources'] );
			$this->assertNull( $rows[0]['share'], 'ten articles: below the minimum' );
	}

	public function test_share_from_twenty_articles(): void {
			$rows = Distribution::by_value(
				array(
					$this->row( 1, 'Politik', 15 ),
					$this->row( 2, 'Politik', 5 ),
				),
				$this->attributes(),
				'country'
			);
			$this->assertEqualsWithDelta( 0.75, $rows[0]['share'], 0.0001 );
			$this->assertEqualsWithDelta( 0.25, $rows[1]['share'], 0.0001 );
	}

	public function test_missing_attribute_counts_as_not_set(): void {
			$rows = Distribution::by_value( array( $this->row( 3, 'Sport', 2 ) ), $this->attributes(), 'owner' );
			$this->assertSame( '', $rows[0]['value'] );
			$this->assertSame( 2, $rows[0]['articles'] );
	}

	public function test_by_section_groups_and_sorts_largest_first(): void {
			$groups = Distribution::by_section(
				array(
					$this->row( 1, 'Politik', 3 ),
					$this->row( 2, 'Sport', 5 ),
					$this->row( 1, 'Sport', 2 ),
				),
				$this->attributes(),
				'country'
			);
			$this->assertSame( 'Sport', $groups[0]['ressort'] );
			$this->assertSame( 7, $groups[0]['total'] );
			$this->assertSame( 'DE', $groups[0]['values'][0]['value'] );
			$this->assertSame( 'Politik', $groups[1]['ressort'] );
	}

	public function test_rows_without_articles_are_ignored(): void {
		$rows   = array( $this->row( 1, 'Politik', 0 ) );
		$values = Distribution::by_value( $rows, $this->attributes(), 'country' );
		$this->assertSame( array(), $values );
		$this->assertSame( array(), Distribution::by_section( $rows, $this->attributes(), 'country' ) );

		$day        = $this->row( 1, 'Politik', 0 );
		$day['day'] = '2026-01-05';
		$this->assertSame( array(), Distribution::by_week( array( $day ), $this->attributes(), 'country' ) );
	}

	public function test_by_week_buckets_days_into_iso_weeks(): void {
			$first         = $this->row( 1, 'Politik', 3 );
			$first['day']  = '2026-01-05';
			$second        = $this->row( 2, 'Politik', 2 );
			$second['day'] = '2026-01-06';
			$third         = $this->row( 1, 'Politik', 4 );
			$third['day']  = '2026-01-12';
			$weeks         = Distribution::by_week( array( $first, $second, $third ), $this->attributes(), 'country' );
			$this->assertCount( 2, $weeks );
			$this->assertSame( '2026-W02', $weeks[0]['week'] );
			$this->assertSame( 5, $weeks[0]['total'] );
			$this->assertSame(
				array(
					'AT' => 3,
					'DE' => 2,
				),
				$weeks[0]['values']
			);
			$this->assertSame( '2026-W03', $weeks[1]['week'] );
			$this->assertSame( array( 'AT' => 4 ), $weeks[1]['values'] );
	}
}
