<?php
namespace Factchecker\Tests;

use Factchecker\Admin\ResetPage;
use Factchecker\Maintenance\Reset;
use Factchecker\Maintenance\ResetBackend;
use Factchecker\Maintenance\WpResetBackend;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AdminWpStubs.php';

/**
 * Backend with numbers only: nothing is deleted, calls are recorded.
 */
final class FakeResetBackend implements ResetBackend {
	/** @var array<string,int> */
	public array $left = array( 'images' => 30, 'posts' => 60, 'events' => 4, 'articles' => 9, 'queues' => 2, 'counters' => 3, 'stats' => 5 );
	/** @var string[] */
	public array $touched = array();
	public bool $permanent_seen = false;

	public function count( string $group, bool $permanent ): int {
		return $this->left[ $group ] + ( $permanent && 'posts' === $group ? 7 : 0 );
	}

	public function run( string $group, bool $permanent, int $limit ): int {
		$this->touched[]      = $group;
		$this->permanent_seen = $this->permanent_seen || $permanent;
		$n                    = min( $limit, $this->left[ $group ] );
		if ( ! in_array( $group, array( 'posts', 'images' ), true ) ) {
			$n = $this->left[ $group ];
		}
		$this->left[ $group ] -= $n;
		return $n;
	}
}

final class ResetTest extends TestCase {

	private FakeResetBackend $backend;

	protected function setUp(): void {
		factchecker_test_reset();
		$GLOBALS['fc_wp']['can'] = true;
		$this->backend           = new FakeResetBackend();
		Reset::$backend          = $this->backend;
		update_option( Reset::MODE_OPTION, '1' );
	}

	protected function tearDown(): void {
		Reset::$backend = null;
	}

	private function run_all(): array {
		$job = array();
		for ( $i = 0; $i < 100 && 'running' === ( $job['status'] ?? 'running' ); $i++ ) {
			$job = Reset::step( 1000 + $i );
		}
		return $job;
	}

	public function test_not_available_without_test_mode(): void {
		update_option( Reset::MODE_OPTION, '0' );
		$this->assertFalse( Reset::enabled() );
		$this->assertFalse( Reset::allowed() );
		$this->assertSame( array(), Reset::start( array( 'posts' ), false, 'NULL', 1, 1000 ) );
		$this->assertSame( array(), $this->backend->touched );
	}

	public function test_only_administrators(): void {
		$GLOBALS['fc_wp']['can'] = false;
		$this->assertTrue( Reset::enabled() );
		$this->assertFalse( Reset::allowed() );
		$this->assertSame( array(), Reset::start( array( 'posts' ), false, 'NULL', 1, 1000 ) );
	}

	public function test_word_must_match_and_a_group_must_be_chosen(): void {
		$this->assertSame( array(), Reset::start( array( 'posts' ), false, 'null', 1, 1000 ) );
		$this->assertSame( array(), Reset::start( array( 'posts' ), false, '', 1, 1000 ) );
		$this->assertSame( array(), Reset::start( array(), false, 'NULL', 1, 1000 ) );
		$this->assertSame( array(), Reset::start( array( 'unknown', 'options' ), false, 'NULL', 1, 1000 ) );
		$this->assertFalse( Reset::running() );
		$this->assertNotSame( array(), Reset::start( array( 'posts' ), false, ' NULL ', 1, 1000 ) );
	}

	public function test_preview_counts_each_group_and_the_trash_variant(): void {
		$counts = Reset::preview( false );
		$this->assertSame( array_keys( Reset::groups() ), array_keys( $counts ) );
		$this->assertSame( 60, $counts['posts'] );
		$this->assertSame( 67, Reset::preview( true )['posts'] );
		$this->assertSame( 0, count( $this->backend->touched ), 'The preview removes nothing.' );
	}

	public function test_only_chosen_groups_are_touched_in_batches_and_in_order(): void {
		$job = Reset::start( array( 'counters', 'posts' ), false, 'NULL', 5, 1000 );
		$this->assertSame( array( 'posts', 'counters' ), $job['groups'], 'Fixed order: posts before counters.' );
		$this->assertSame( 60, $job['total']['posts'] );
		$after = Reset::step( 1001 );
		$this->assertSame( 25, $after['done']['posts'], 'One batch is 25 posts.' );
		$this->assertSame( 'running', $after['status'] );
		$final = $this->run_all();
		$this->assertSame( 'done', $final['status'] );
		$this->assertSame( 60, $final['done']['posts'] );
		$this->assertSame( 3, $final['done']['counters'] );
		$this->assertEqualsCanonicalizing( array( 'posts', 'counters' ), array_unique( $this->backend->touched ) );
		$this->assertSame( 30, $this->backend->left['images'], 'Images were not chosen.' );
		$this->assertSame( 9, $this->backend->left['articles'] );
		$this->assertFalse( $this->backend->permanent_seen, 'The trash is the default.' );
	}

	public function test_permanent_deletion_only_on_explicit_choice(): void {
		Reset::start( array( 'posts' ), true, 'NULL', 5, 1000 );
		$this->run_all();
		$this->assertTrue( $this->backend->permanent_seen );
	}

	public function test_cancel_keeps_what_is_done_and_logs_it(): void {
		Reset::start( array( 'posts', 'events' ), false, 'NULL', 5, 1000 );
		Reset::step( 1001 );
		$job = Reset::cancel( 1002 );
		$this->assertSame( 'cancelled', $job['status'] );
		$this->assertSame( 25, $job['done']['posts'] );
		$this->assertSame( 4, $this->backend->left['events'], 'The events group was never reached.' );
		$this->assertSame( 'cancelled', Reset::step( 1003 )['status'], 'A finished job is not continued.' );
		$this->assertSame( 35, $this->backend->left['posts'] );
		$this->assertCount( 1, Reset::log() );
	}

	public function test_log_records_user_time_groups_and_numbers(): void {
		Reset::start( array( 'events' ), false, 'NULL', 7, 1000 );
		$this->run_all();
		$entry = Reset::log()[0];
		$this->assertSame( 7, $entry['user'] );
		$this->assertSame( 1000, $entry['started'] );
		$this->assertSame( array( 'events' ), $entry['groups'] );
		$this->assertSame( array( 'events' => 4 ), $entry['done'] );
		$this->assertSame( 'done', $entry['status'] );
	}

	public function test_no_second_job_while_one_runs(): void {
		Reset::start( array( 'posts' ), false, 'NULL', 5, 1000 );
		$this->assertSame( array(), Reset::start( array( 'events' ), false, 'NULL', 5, 1001 ) );
	}

	public function test_steps_do_nothing_when_test_mode_is_switched_off_midway(): void {
		Reset::start( array( 'posts' ), false, 'NULL', 5, 1000 );
		update_option( Reset::MODE_OPTION, '0' );
		Reset::step( 1001 );
		$this->assertSame( array(), $this->backend->touched );
	}

	public function test_kept_data_is_not_part_of_any_group(): void {
		$keys = array_keys( Reset::groups() );
		foreach ( array( 'settings', 'connections', 'aliases', 'sources', 'source_archive', 'focus' ) as $kept ) {
			$this->assertNotContains( $kept, $keys );
		}
		$options = array_merge( WpResetBackend::counter_options(), WpResetBackend::queue_options() );
		foreach ( array( 'factchecker_connections', 'factchecker_ai_provider', 'factchecker_filter_rules', 'factchecker_breaking' ) as $kept ) {
			$this->assertNotContains( $kept, $options );
		}
		$this->assertContains( 'factchecker_connection_usage', $options );
	}

	public function test_page_report_shows_progress_numbers(): void {
		$job    = Reset::start( array( 'posts' ), false, 'NULL', 5, 1000 );
		$report = ResetPage::report( Reset::step( 1001 ) + $job );
		$this->assertSame( 'running', $report['status'] );
		$this->assertSame( 25, $report['groups']['posts']['done'] );
		$this->assertSame( 60, $report['groups']['posts']['total'] );
	}

	public function test_the_group_default_is_on_except_statistics(): void {
		$on = array_keys( array_filter( Reset::groups(), static fn( $g ) => $g[1] ) );
		$this->assertNotContains( 'stats', $on );
		$this->assertContains( 'posts', $on );
	}
}
