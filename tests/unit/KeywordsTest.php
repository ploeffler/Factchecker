<?php
namespace Factchecker\Tests;

use Factchecker\Keywords\Tags;
use Factchecker\Keywords\TopKeywords;
use PHPUnit\Framework\TestCase;

final class KeywordsTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
	}

	private function row( string $name, int $count, int $id ): array {
		return array(
			'name'  => $name,
			'count' => $count,
			'id'    => $id,
		);
	}

	public function test_selection_applies_minimum_order_and_limit(): void {
		$tally = array(
			1 => $this->row( 'Wien', 3, 1 ),
			2 => $this->row( 'Graz', 3, 2 ),
			3 => $this->row( 'Zell', 1, 3 ),
			4 => $this->row( 'Alta Badia', 5, 4 ),
			5 => $this->row( 'Ägypten', 3, 5 ),
		);
		$names = array_column( TopKeywords::select( $tally, 2, 10 ), 'name' );
		$this->assertSame( array( 'Alta Badia', 'Graz', 'Wien', 'Ägypten' ), $names, 'ties are alphabetical, single mentions are dropped' );
		$this->assertSame( array( 'Alta Badia', 'Graz' ), array_column( TopKeywords::select( $tally, 2, 2 ), 'name' ) );
		$this->assertSame( array(), TopKeywords::select( array(), 2, 10 ) );
		$this->assertSame( array(), TopKeywords::select( $tally, 9, 10 ) );
	}

	public function test_key_ignores_case_punctuation_and_spaces(): void {
		$this->assertSame( Tags::key( "Val d'Isère" ), Tags::key( 'val d isère' ) );
		$this->assertSame( Tags::key( 'Straße' ), Tags::key( 'STRASSE' ) );
		$this->assertNotSame( Tags::key( 'GTA VI' ), Tags::key( 'GTA 6' ) );
	}

	public function test_aliases_resolve_to_the_first_spelling(): void {
		$aliases = Tags::parse_aliases( "GTA 6 = GTA VI = GTA6\n\nUSA = United States\nbroken line\n" );
		$this->assertSame( 'GTA 6', Tags::canonical( 'GTA VI', $aliases, array() ) );
		$this->assertSame( 'GTA 6', Tags::canonical( 'gta6', $aliases, array() ) );
		$this->assertSame( 'USA', Tags::canonical( 'United  States', $aliases, array() ) );
		$this->assertSame( 'Wien', Tags::canonical( 'Wien', $aliases, array() ) );
	}

	public function test_existing_keyword_is_reused(): void {
		$existing = array( Tags::key( 'Val d\'Isère' ) => 'Val d\'Isère' );
		$this->assertSame( 'Val d\'Isère', Tags::canonical( 'val d isère', array(), $existing ) );
		$this->assertSame( 'Neu', Tags::canonical( 'Neu', array(), $existing ) );
	}

	public function test_merge_plan_is_idempotent_and_keeps_the_most_used(): void {
		$terms   = array(
			array(
				'id'    => 1,
				'name'  => 'GTA VI',
				'count' => 2,
			),
			array(
				'id'    => 2,
				'name'  => 'GTA 6',
				'count' => 5,
			),
			array(
				'id'    => 3,
				'name'  => 'russland',
				'count' => 1,
			),
			array(
				'id'    => 4,
				'name'  => 'Russland',
				'count' => 4,
			),
			array(
				'id'    => 5,
				'name'  => 'Graz',
				'count' => 2,
			),
		);
		$aliases = Tags::parse_aliases( 'GTA 6 = GTA VI' );
		$moves   = Tags::plan( $terms, $aliases );
		$this->assertContains(
			array(
				'from' => 1,
				'into' => 2,
			),
			$moves
		);
		$this->assertContains(
			array(
				'from' => 3,
				'into' => 4,
			),
			$moves
		);
		$this->assertCount( 2, $moves );
		$left = array_values( array_filter( $terms, static fn( array $t ): bool => ! in_array( $t['id'], array_column( $moves, 'from' ), true ) ) );
		$this->assertSame( array(), Tags::plan( $left, $aliases ) );
	}

	public function test_check_instruction_is_empty_outside_wordpress(): void {
		$this->assertSame( '', Tags::instruction() );
	}
}
