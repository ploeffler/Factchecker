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
		$this->assertSame( 'ok', SourcesAdmin::state( true, $now - 10, '', $now, 5 ) );
		$this->assertSame( 'ok', SourcesAdmin::state( true, $now - 10, 'HTTP 500', $now ), 'old data with an error text but without a counter is no error' );
		$this->assertSame( 'warning', SourcesAdmin::state( true, $now - 10, 'HTTP 500', $now, 1 ) );
		$this->assertSame( 'warning', SourcesAdmin::state( true, $now - 10, 'HTTP 500', $now, 2 ) );
		$this->assertSame( 'error', SourcesAdmin::state( true, $now - 10, 'HTTP 500', $now, 3 ) );
		$this->assertSame( 'stale', SourcesAdmin::state( true, $now - 90000, '', $now ) );
		$this->assertSame( 'ok', SourcesAdmin::state( true, $now - 60, '', $now ) );
	}

	public function test_error_needs_three_failures_in_a_row(): void {
		$this->assertSame( 3, \Factchecker\Sources\FailCount::threshold() );
		$this->assertFalse( \Factchecker\Sources\FailCount::is_error( 2, 'HTTP 500' ) );
		$this->assertTrue( \Factchecker\Sources\FailCount::is_error( 3, 'HTTP 500' ) );
		$this->assertFalse( \Factchecker\Sources\FailCount::is_error( 7, '' ), 'no error text, no error' );
		update_option( \Factchecker\Sources\FailCount::THRESHOLD_OPTION, 5 );
		$this->assertTrue( \Factchecker\Sources\FailCount::is_error( 5, 'x' ) );
		$this->assertFalse( \Factchecker\Sources\FailCount::is_error( 4, 'x' ) );
		update_option( \Factchecker\Sources\FailCount::THRESHOLD_OPTION, 99 );
		$this->assertSame( 20, \Factchecker\Sources\FailCount::threshold() );
		delete_option( \Factchecker\Sources\FailCount::THRESHOLD_OPTION );
		$error = SourcesAdmin::view_meta_query( 'error', 5 );
		$this->assertSame( 'fc_fail_count', $error[2]['key'] );
		$this->assertSame( 3, $error[2]['value'] );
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
