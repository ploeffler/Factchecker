<?php

namespace Factchecker\Tests;

use Factchecker\Display\Confirmations;
use PHPUnit\Framework\TestCase;

/**
 * The hint "Official confirmation by …" for an event post.
 */
final class ConfirmationsTest extends TestCase {

	public function test_no_confirmation_renders_nothing(): void {
		$this->assertSame( '', Confirmations::html( array() ) );
	}

	public function test_confirmation_names_the_official_source_with_its_link(): void {
		$html = Confirmations::html(
			array(
				array(
					'publisher' => 'DWD',
					'url'       => 'https://example.org/warnung',
				),
			)
		);
		$this->assertStringContainsString( 'fc-confirmed', $html );
		$this->assertStringContainsString( 'Official confirmation by', $html );
		$this->assertStringContainsString( 'DWD', $html );
		$this->assertStringContainsString( 'href="https://example.org/warnung"', $html );
	}

	public function test_the_same_source_is_named_once(): void {
		$html = Confirmations::html(
			array(
				array(
					'publisher' => 'BBK',
					'url'       => 'https://example.org/a',
				),
				array(
					'publisher' => 'BBK',
					'url'       => 'https://example.org/b',
				),
			)
		);
		$this->assertSame( 1, substr_count( $html, 'BBK' ) );
	}

	public function test_source_names_are_escaped(): void {
		$html = Confirmations::html( array( array( 'publisher' => '<script>alert(1)</script>' ) ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_objects_from_the_store_are_accepted(): void {
		$row = (object) array(
			'publisher' => 'Polizei München',
			'url'       => '',
		);
		$this->assertStringContainsString( 'Polizei München', Confirmations::html( array( $row ) ) );
	}

	public function test_the_hint_goes_inside_the_report(): void {
		$content = '<div class="fc-report"><p>Report</p></div>';
		$html    = '<p class="fc-confirmed">Hint</p>';
		$this->assertSame( '<div class="fc-report"><p>Report</p>' . $html . '</div>', Confirmations::inject( $content, $html ) );
		$this->assertSame( $content, Confirmations::inject( $content, '' ) );
		$this->assertSame( 'Report' . $html, Confirmations::inject( 'Report', $html ) );
	}
}
