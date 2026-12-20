<?php
namespace Factchecker\Tests;

use Factchecker\Admin\SourcesAdmin;
use Factchecker\Check\Length;
use PHPUnit\Framework\TestCase;

final class AdminTest extends TestCase {
	public function test_source_state(): void {
		$now = 1000000;
		$this->assertSame( 'inactive', SourcesAdmin::state( false, $now, '', $now ) );
		$this->assertSame( 'new', SourcesAdmin::state( true, 0, '', $now ) );
		$this->assertSame( 'error', SourcesAdmin::state( true, $now - 10, 'HTTP 500', $now ) );
		$this->assertSame( 'stale', SourcesAdmin::state( true, $now - 90000, '', $now ) );
		$this->assertSame( 'ok', SourcesAdmin::state( true, $now - 60, '', $now ) );
	}

	public function test_view_meta_queries(): void {
		foreach ( array_keys( SourcesAdmin::view_labels() ) as $view ) {
			$this->assertNotEmpty( SourcesAdmin::view_meta_query( $view, 5 ), $view );
		}
		$this->assertSame( array(), SourcesAdmin::view_meta_query( 'unknown', 5 ) );
		$stale = SourcesAdmin::view_meta_query( 'stale', 100000 );
		$this->assertSame( 100000 - DAY_IN_SECONDS, $stale[1][1]['value'] );
	}

	public function test_length_languages_accept_table_rows(): void {
		$rows = array(
			array( 'code' => 'de', 'level' => 'long' ),
			array( 'code' => '', 'level' => 'short' ),
			array( 'code' => 'en', 'level' => 'bogus' ),
		);
		$this->assertSame( array( 'de' => 'long' ), Length::sanitize_languages( $rows ) );
		$this->assertSame( array( 'fr' => 'short' ), Length::sanitize_languages( "fr=short\nxx" ) );
	}
}
