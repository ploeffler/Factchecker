<?php
use Factchecker\Admin\SourcesDrawer;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		return gmdate( $format, (int) $timestamp );
	}
}

final class SourcesDrawerTest extends TestCase {

	public function test_status_sentences(): void {
		$this->assertSame( 'Not fetched yet.', SourcesDrawer::status_text( 0, '', 0 ) );
		$this->assertStringContainsString( ': ok.', SourcesDrawer::status_text( 1800000000, '', 0 ) );
		$this->assertStringContainsString( 'failed, trying again – HTTP 500', SourcesDrawer::status_text( 1800000000, 'HTTP 500', 1 ) );
		$this->assertStringContainsString( 'error – HTTP 500', SourcesDrawer::status_text( 1800000000, 'HTTP 500', 3 ) );
	}

	public function test_script_and_style_ship_with_the_plugin(): void {
		$dir = dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/';
		$js  = (string) file_get_contents( $dir . 'admin-sources.js' );
		$this->assertFileExists( $dir . 'admin-sources.css' );
		$this->assertStringContainsString( "'Escape' === event.key", $js, 'Escape closes the panel' );
		$this->assertStringContainsString( "'Tab' === event.key", $js, 'focus stays in the panel' );
		$this->assertStringContainsString( 'opener.focus()', $js, 'focus goes back to the row' );
		$this->assertStringNotContainsString( 'innerHTML', $js, 'no markup from the server is inserted' );
	}
}
