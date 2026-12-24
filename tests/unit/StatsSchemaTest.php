<?php

namespace Factchecker\Tests;

use Factchecker\Data\Schema;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-admin/includes/upgrade.php';

/**
 * Stand-in for $wpdb with just what Schema needs.
 */
final class SchemaFakeWpdb {

	public string $prefix = 'wp_';

	/**
	 * Statements sent through query().
	 *
	 * @var string[]
	 */
	public array $queries = array();

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	public function query( $query ) {
		$this->queries[] = (string) $query;
		return 1;
	}
}

final class StatsSchemaTest extends TestCase {

	private SchemaFakeWpdb $db;

	protected function setUp(): void {
		factchecker_test_reset();
		$this->db              = new SchemaFakeWpdb();
		$GLOBALS['wpdb']       = $this->db;
		$GLOBALS['fc_dbdelta'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['fc_dbdelta'] );
	}

	public function test_schema_eleven_adds_the_durable_evaluation_tables_and_the_report(): void {
		$this->assertSame( '13', Schema::VERSION );
		Schema::install();
		$sql = (string) ( $GLOBALS['fc_dbdelta'][0] ?? '' );
		$this->assertStringContainsString( "geo varchar(60) NOT NULL DEFAULT ''", $sql );
		$this->assertStringContainsString( 'alert_breaking tinyint(1) NOT NULL DEFAULT 0', $sql );
		$this->assertStringContainsString( 'expires_at int(10) unsigned NOT NULL DEFAULT 0', $sql );
		$this->assertStringContainsString( 'KEY expires_at (expires_at)', $sql );
		$this->assertStringContainsString( 'CREATE TABLE wp_fc_stat_claims', $sql );
		$this->assertStringContainsString( 'quote_found tinyint(1) NOT NULL DEFAULT 0', $sql );
		$this->assertStringContainsString( 'claim_key char(64)', $sql );
		$this->assertStringContainsString( 'CREATE TABLE wp_fc_stat_clusters', $sql );
		$this->assertStringContainsString( 'cluster_no int(10) unsigned', $sql );
		$this->assertSame( 4, substr_count( $sql, 'ressort varchar(60)' ), 'daily counters, both durable tables and the stored report carry the section' );
		$this->assertStringContainsString( 'CREATE TABLE wp_fc_stat_report', $sql );
		$this->assertStringContainsString( 'period smallint(5) unsigned', $sql );
		$this->assertStringContainsString( 'generated_at int(10) unsigned', $sql );
		$this->assertSame( '13', get_option( Schema::OPTION ) );
	}

	public function test_maybe_install_only_runs_for_an_old_version(): void {
		update_option( Schema::OPTION, '9' );
		Schema::maybe_install();
		$this->assertCount( 1, $GLOBALS['fc_dbdelta'] );
		Schema::maybe_install();
		$this->assertCount( 1, $GLOBALS['fc_dbdelta'], 'the current version is not installed again' );
	}

	public function test_drop_removes_the_new_tables(): void {
		update_option( Schema::OPTION, Schema::VERSION );
		Schema::drop();
		$this->assertContains( 'DROP TABLE IF EXISTS wp_fc_stat_claims', $this->db->queries );
		$this->assertContains( 'DROP TABLE IF EXISTS wp_fc_stat_clusters', $this->db->queries );
		$this->assertContains( 'DROP TABLE IF EXISTS wp_fc_stat_report', $this->db->queries );
		$this->assertFalse( get_option( Schema::OPTION ) );
	}
}
