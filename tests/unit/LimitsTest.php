<?php
namespace Factchecker\Tests;

use Factchecker\Display\Limits;
use PHPUnit\Framework\TestCase;

final class LimitsTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
	}

	private function row( int $id, int $source, string $section = 'Chronik', bool $exempt = false ): array {
		return array(
			'id'      => $id,
			'source'  => $source,
			'section' => $section,
			'exempt'  => $exempt,
		);
	}

	public function test_lead_source_is_the_first_and_several_outlets_are_detected(): void {
		$lead = Limits::lead(
			array(
				array(
					'source_id' => 7,
					'publisher' => 'Polizei Wien',
				),
				array(
					'source_id' => 9,
					'publisher' => 'Kurier',
				),
			)
		);
		$this->assertSame( 7, $lead['source'] );
		$this->assertTrue( $lead['multi'] );
		$one = Limits::lead(
			array(
				array(
					'source_id' => 7,
					'publisher' => 'Polizei Wien',
				),
				array(
					'source_id' => 7,
					'publisher' => 'polizei wien',
				),
			)
		);
		$this->assertFalse( $one['multi'] );
		$this->assertSame( 0, Limits::lead( array() )['source'] );
	}

	public function test_limit_per_source_hides_the_older_posts(): void {
		$rows = array( $this->row( 1, 5 ), $this->row( 2, 5 ), $this->row( 3, 6 ), $this->row( 4, 5 ), $this->row( 5, 5 ) );
		$this->assertSame( array( 4, 5 ), Limits::hidden( $rows, static fn( int $s ): int => 2, 0 ) );
		$this->assertSame( array(), Limits::hidden( $rows, static fn( int $s ): int => 0, 0 ), '0 means no limit' );
	}

	public function test_limit_per_section_and_exemptions(): void {
		$rows = array(
			$this->row( 1, 1, 'Politik' ),
			$this->row( 2, 2, 'Politik' ),
			$this->row( 3, 3, 'Politik', true ),
			$this->row( 4, 4, 'Politik' ),
			$this->row( 5, 5, 'Sport' ),
			$this->row( 6, 0, '' ),
		);
		$this->assertSame( array( 4 ), Limits::hidden( $rows, static fn( int $s ): int => 0, 2 ), 'the exempt post does not count' );
	}

	public function test_a_hidden_post_does_not_use_up_the_section_limit(): void {
		$rows = array( $this->row( 1, 5, 'A' ), $this->row( 2, 5, 'A' ), $this->row( 3, 6, 'A' ) );
		$this->assertSame( array( 2 ), Limits::hidden( $rows, static fn( int $s ): int => 1 === $s - 4 ? 1 : 0, 2 ) );
	}

	public function test_mixing_separates_equal_sources_when_possible(): void {
		$items = array(
			array(
				'id'     => 1,
				'source' => 5,
			),
			array(
				'id'     => 2,
				'source' => 5,
			),
			array(
				'id'     => 3,
				'source' => 6,
			),
			array(
				'id'     => 4,
				'source' => 5,
			),
		);
		$this->assertSame( array( 1, 3, 2, 4 ), Limits::mix( $items ) );
		$same = array(
			array(
				'id'     => 1,
				'source' => 5,
			),
			array(
				'id'     => 2,
				'source' => 5,
			),
		);
		$this->assertSame( array( 1, 2 ), Limits::mix( $same ), 'nothing to swap with, order kept' );
	}

	public function test_sanitize_clamps_values(): void {
		$s = Limits::sanitize(
			array(
				'per_source'  => '500',
				'per_section' => '-3',
				'window_days' => '0',
			)
		);
		$this->assertSame( 100, $s['per_source'] );
		$this->assertSame( 0, $s['per_section'] );
		$this->assertSame( 1, $s['window_days'] );
		$this->assertFalse( $s['enabled'] );
	}
}
