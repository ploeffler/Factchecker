<?php
namespace Factchecker\Tests;

use Factchecker\Check\Checker;
use Factchecker\Focus\Suggest;
use PHPUnit\Framework\TestCase;

final class FocusSuggestTest extends TestCase {
	public function test_schema_has_a_focus_field_only_with_running_focus_topics(): void {
		$plain = Checker::schema( array( 'Politik' ) );
		$this->assertArrayNotHasKey( 'focus', $plain['properties'] );
		$with = Checker::schema( array( 'Politik' ), false, array( 'ukraine', 'wahl' ) );
		$this->assertContains( 'focus', $with['required'] );
		$this->assertSame( array( 'ukraine', 'wahl' ), $with['properties']['focus']['items']['enum'] );
	}

	public function test_verify_keeps_only_known_slugs(): void {
		$result = Checker::verify( array( 'focus' => array( 'ukraine', 'erfunden' ) ), array(), array( 'Politik' ), array( 'ukraine', 'wahl' ) );
		$this->assertSame( array( 'ukraine' ), $result['focus'] );
		$this->assertSame( array(), Checker::verify( array( 'focus' => array( 'x' ) ), array(), array( 'Politik' ) )['focus'] );
	}

	public function test_instruction_lists_the_focus_topics_and_is_empty_without_them(): void {
		$text = Suggest::instruction( array( 'ukraine' => 'Ukraine war: the war since 2022' ) );
		$this->assertStringContainsString( 'ukraine = Ukraine war', $text );
		$this->assertStringContainsString( '"focus"', $text );
		$this->assertSame( '', Suggest::instruction( array() ) );
	}

	public function test_no_focus_options_outside_wordpress(): void {
		$this->assertSame( array(), Suggest::options() );
	}
}
