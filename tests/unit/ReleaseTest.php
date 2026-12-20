<?php

namespace Factchecker\Tests;

use Factchecker\AI\Registry;
use Factchecker\Connections\Repository;
use Factchecker\Fetch\Providers;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

/**
 * Release consistency: the three version numbers agree and every connection driver is named under "External services".
 */
final class ReleaseTest extends TestCase {

	private const DIR = __DIR__ . '/../../plugin/cross-source-fact-check/';

	public function test_versions_agree(): void {
		$main   = (string) file_get_contents( self::DIR . 'cross-source-fact-check.php' );
		$readme = (string) file_get_contents( self::DIR . 'readme.txt' );
		preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $main, $header );
		preg_match( "/'FACTCHECKER_VERSION',\s*'([^']+)'/", $main, $constant );
		preg_match( '/^Stable tag:\s*(\S+)/m', $readme, $stable );
		$this->assertNotEmpty( $header[1] ?? '' );
		$this->assertSame( $header[1], $constant[1] ?? '', 'plugin header and FACTCHECKER_VERSION' );
		$this->assertSame( $header[1], $stable[1] ?? '', 'plugin header and Stable tag' );
		$this->assertStringContainsString( '= ' . $header[1] . ' =', $readme, 'changelog entry' );
		$this->assertSame( 2, substr_count( $readme, '= ' . $header[1] . ' =' ), 'changelog and upgrade notice' );
		$pot = (string) file_get_contents( self::DIR . 'languages/cross-source-fact-check.pot' );
		$this->assertStringContainsString( 'Project-Id-Version: Cross-Source Fact Check ' . $header[1], $pot );
	}

	public function test_every_driver_is_named_under_external_services(): void {
		factchecker_test_reset();
		Registry::register();
		Providers::register();
		Images::register();
		$readme   = (string) file_get_contents( self::DIR . 'readme.txt' );
		$services = substr( $readme, (int) strpos( $readme, '== External services ==' ) );
		$services = substr( $services, 0, (int) strpos( $services, '== Screenshots ==' ) );
		$drivers  = Repository::drivers();
		$this->assertGreaterThanOrEqual( 10, count( $drivers ) );
		foreach ( $drivers as $id => $class ) {
			$name = $class::external_service()['name'];
			if ( preg_match( '#https://([a-z0-9.-]+)#i', $name, $m ) ) {
				$this->assertStringContainsString( $m[1], $services, "$id: host $m[1] is not under External services" );
			} else {
				$this->assertStringContainsString( explode( ' ', $class::label() )[0], $services, "$id is not under External services" );
			}
		}
	}
}
