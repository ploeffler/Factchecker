<?php

namespace Factchecker\Tests;

use Factchecker\Check\Length;
use Factchecker\Settings\Dials;
use PHPUnit\Framework\TestCase;

/**
 * Fixed keys and defaults of the Pro dials (#382): constants only, nothing
 * stored, every default the behaviour of 1.17.1.
 */
final class DialsTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	public function test_every_key_is_an_option_name_and_nothing_is_stored_yet(): void {
		$keys = array( Dials::CAUTION_RATINGS, Dials::STRICTNESS_SOURCES, Dials::TONE, Dials::DETAIL, Dials::UNCERTAIN_CLAIMS );
		$this->assertCount( 5, array_unique( $keys ) );
		foreach ( $keys as $key ) {
			$this->assertStringStartsWith( 'factchecker_dial_', $key );
			$this->assertArrayNotHasKey( $key, $GLOBALS['factchecker_test_options'] );
		}
		$this->assertSame( array(), $GLOBALS['factchecker_test_options'] );
	}

	public function test_every_key_has_a_default(): void {
		$keys = array( Dials::CAUTION_RATINGS, Dials::STRICTNESS_SOURCES, Dials::TONE, Dials::DETAIL, Dials::UNCERTAIN_CLAIMS );
		$this->assertSame( $keys, array_keys( Dials::DEFAULTS ) );
		foreach ( $keys as $key ) {
			$this->assertNotSame( '', Dials::DEFAULTS[ $key ] );
		}
	}

	public function test_defaults_are_the_behaviour_of_1_17_1(): void {
		$this->assertSame( 'neutral', Dials::DEFAULTS[ Dials::TONE ] );
		$this->assertSame( Length::DEFAULT_LEVEL, Dials::DEFAULTS[ Dials::DETAIL ], 'the length level of today' );
		$this->assertSame( 'short', Dials::DEFAULTS[ Dials::DETAIL ], 'summary only, as before' );
		$this->assertSame( 'standard', Dials::DEFAULTS[ Dials::CAUTION_RATINGS ] );
		$this->assertSame( 'standard', Dials::DEFAULTS[ Dials::STRICTNESS_SOURCES ] );
		$this->assertSame( 'mark', Dials::DEFAULTS[ Dials::UNCERTAIN_CLAIMS ] );
	}
}
