<?php
namespace Factchecker\Tests;

use PHPUnit\Framework\TestCase;

final class LimitsListTest extends TestCase {
	public function test_event_list_arguments_exist_in_shortcode_and_block(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Display/EventList.php' );
		foreach ( array( 'per_source', 'per_ressort', 'mix' ) as $key ) {
			$this->assertGreaterThanOrEqual( 3, substr_count( $src, "'" . $key . "'" ), $key );
		}
	}

	public function test_source_archive_is_never_limited(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Display/Limits.php' );
		$this->assertMatchesRegularExpression( '/function applies.*?is_home\(\)/s', $src, 'limits apply to the posts page only' );
		$this->assertStringNotContainsString( 'is_tax', $src );
	}
}
