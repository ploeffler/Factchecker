<?php
namespace Factchecker\Tests;

use Factchecker\Breaking\Ticker;
use PHPUnit\Framework\TestCase;

final class TickerTest extends TestCase {
	private function items( int $n ): array {
		$out = array();
		for ( $i = 1; $i <= $n; $i++ ) {
			$out[] = array(
				'url'  => 'https://example.org/p' . $i,
				'text' => 'Storm <b>' . $i . '</b> & more',
				'meta' => 'Preliminary',
			);
		}
		return $out;
	}

	public function test_empty_without_items(): void {
		$this->assertSame( '', Ticker::markup( array() ) );
	}

	public function test_single_item_is_static(): void {
		$html = Ticker::markup( $this->items( 1 ) );
		$this->assertStringNotContainsString( 'fc-ticker-moving', $html );
		$this->assertStringNotContainsString( 'fc-ticker-copy', $html );
		$this->assertStringNotContainsString( 'fc-ticker-pause', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
	}

	public function test_several_items_loop_with_hidden_copy_and_pause_button(): void {
		$html = Ticker::markup( $this->items( 3 ) );
		$this->assertStringContainsString( 'fc-ticker-moving', $html );
		$this->assertSame( 6, substr_count( $html, '<a ' ), 'the copy repeats the links' );
		$this->assertSame( 3, substr_count( $html, 'tabindex="-1"' ), 'links of the copy are not focusable' );
		$this->assertStringContainsString( 'aria-hidden="true" inert', $html );
		$this->assertStringContainsString( 'fc-ticker-pause', $html );
		$this->assertStringNotContainsString( 'aria-live', $html );
	}

	public function test_text_is_escaped_and_links_kept(): void {
		$html = Ticker::markup( $this->items( 2 ) );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'Storm &lt;b&gt;1&lt;/b&gt; &amp; more', $html );
		$this->assertStringContainsString( 'href="https://example.org/p2"', $html );
	}

	public function test_commemoration_is_recognised_for_exclusion(): void {
		$this->assertTrue( \Factchecker\Breaking\Detector::retrospect( 'Gedenken an die Opfer des Anschlags' ) );
		$this->assertFalse( \Factchecker\Breaking\Detector::retrospect( 'Sturm legt Strom lahm' ) );
	}

	public function test_running_text_prefers_longer_headline(): void {
		$this->assertSame( 'Ten people were injured in a crash on the A1.', Ticker::text( 'Crash on A1', ' Ten people were injured in a crash on the A1. ' ) );
		$this->assertSame( 'Crash on A1', Ticker::text( 'Crash on A1', '' ) );
		$this->assertSame( 'Crash on A1', Ticker::text( 'Crash on A1', '   ' ) );
	}

	public function test_blocksy_hook_exists_in_theme_header(): void {
		// Documented for Blocksy 2.1.66 (header.php): header:after runs between header and main content.
		$this->assertStringContainsString( 'blocksy:header:after', (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Breaking/Ticker.php' ) );
	}
}
