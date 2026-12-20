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

	public function test_rights_tab_sits_between_sections_and_images(): void {
		$keys = array_keys( \Factchecker\Admin\SettingsPage::tabs() );
		$pos  = array_search( 'rights', $keys, true );
		$this->assertNotFalse( $pos );
		$this->assertSame( 'sections', $keys[ $pos - 1 ] );
		$this->assertSame( 'images', $keys[ $pos + 1 ] );
		$this->assertContains( 'sections', $keys, 'the old tab key stays valid' );
	}

	public function test_default_page_creation_returns_to_the_rights_tab(): void {
		$this->assertStringContainsString( 'tab=rights', \Factchecker\Publish\Rights::SETTINGS_QUERY );
	}

	public function test_rights_table_is_not_collapsed(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
		$this->assertStringContainsString( 'function tab_rights', $src );
		$this->assertMatchesRegularExpression( '/function rights_table.*?function tab_images/s', $src );
		preg_match( '/function rights_table.*?function tab_images/s', $src, $m );
		$this->assertStringNotContainsString( '<details', $m[0] );
	}

	public function test_standard_names_are_assigned_to_existing_categories(): void {
		$found = \Factchecker\Publish\SectionNames::assign( array( 'Sport', 'Politik', 'Sports', 'Eigenes' ) );
		$this->assertSame( array( 'Sport', 'Sports' ), $found['sports'] );
		$this->assertSame( array( 'Politik' ), $found['politics'] );
		$this->assertSame( array(), $found['culture'] );
		$this->assertArrayNotHasKey( 'Eigenes', array_flip( array_merge( ...array_values( $found ) ) ) );
	}

	public function test_breaking_category_is_a_setting_of_the_sections_tab(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
		$this->assertMatchesRegularExpression( '/function tab_sections.*?Categories::BREAKING_OPTION.*?function standard_names_table/s', $src );
		$this->assertStringContainsString( 'register_setting', substr( $src, (int) strpos( $src, 'Categories::BREAKING_OPTION' ) - 120, 140 ) );
	}
}
