<?php

namespace Factchecker\Tests;

use Factchecker\Grouping\Stemmer;
use PHPUnit\Framework\TestCase;

final class StemmerTest extends TestCase {

	public function test_folds_german_endings(): void {
		$this->assertSame( Stemmer::stem( 'niederlande' ), Stemmer::stem( 'niederlanden' ) );
	}

	public function test_keeps_short_words(): void {
		$this->assertSame( 'haus', Stemmer::stem( 'haus' ) );
	}

	public function test_drops_stop_and_number_words(): void {
		$this->assertSame( array( 'tote', 'unwetter', 'bayern' ), Stemmer::words( 'Zwei Tote nach Unwetter in Bayern' ) );
	}

	public function test_word_order_does_not_matter(): void {
		$this->assertEquals( Stemmer::stems( 'Brand in Wien gelöscht' ), Stemmer::stems( 'Wien: Brand gelöscht' ) );
	}
}
