<?php

namespace Factchecker\Tests;

use Factchecker\Stats\Compute;
use Factchecker\Stats\Coverage;
use PHPUnit\Framework\TestCase;

/**
 * W5: section coverage per source and sections with a single source (#116, P19-15).
 */
final class StatsCoverageTest extends TestCase {

		/**
		 * One counter row in the shape of Compute::blank().
		 */
	private function row( int $source_id, string $ressort, string $publisher, int $articles ): array {
			$row             = Compute::blank( $source_id, $ressort, $publisher );
			$row['articles'] = $articles;
			return $row;
	}

	public function test_matrix_counts_articles_per_source_and_section(): void {
			$table = Coverage::table(
				array(
					$this->row( 1, 'Politik', 'A', 5 ),
					$this->row( 1, 'Sport', 'A', 2 ),
					$this->row( 2, 'Sport', 'B', 8 ),
				)
			);
			$this->assertSame( array( 'Politik', 'Sport' ), $table['sections'] );
			$this->assertCount( 2, $table['sources'] );
			$this->assertSame( 'B', $table['sources'][0]['name'], 'most articles first' );
			$this->assertSame( 8, $table['sources'][0]['total'] );
			$this->assertSame( 'A', $table['sources'][1]['name'] );
			$this->assertSame(
				array(
					'Politik' => 5,
					'Sport'   => 2,
				),
				$table['sources'][1]['counts']
			);
			$this->assertSame( 7, $table['sources'][1]['total'] );
	}

	public function test_gap_is_a_section_with_one_source_only(): void {
			$table = Coverage::table(
				array(
					$this->row( 1, 'Politik', 'A', 4 ),
					$this->row( 2, 'Politik', 'B', 3 ),
					$this->row( 1, 'Sport', 'A', 2 ),
				)
			);
			$this->assertSame( array( 'Sport' => array( 'A' ) ), $table['gaps'] );
	}

	public function test_rows_without_articles_are_ignored(): void {
			$table = Coverage::table(
				array(
					$this->row( 1, 'Politik', 'A', 0 ),
					$this->row( 2, 'Sport', 'B', 3 ),
				)
			);
			$this->assertSame( array( 'Sport' ), $table['sections'] );
			$this->assertCount( 1, $table['sources'] );
			$this->assertSame( array( 'Sport' => array( 'B' ) ), $table['gaps'] );
	}

	public function test_source_without_name_gets_its_id(): void {
			$table = Coverage::table( array( $this->row( 9, 'Politik', '', 2 ) ) );
			$this->assertSame( '#9', $table['sources'][0]['name'] );
	}
}
