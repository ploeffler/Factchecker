<?php
namespace Factchecker\Tests;

use Factchecker\Admin\SettingsPage;
use Factchecker\Maintenance\WpResetBackend;
use Factchecker\Run\Runner;
use Factchecker\Run\RunLog;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/WarmupWpStubs.php';

/**
 * Run history: one row per stage run, kept up to the configured limit.
 */
final class RunLogTest extends TestCase {

        protected function setUp(): void {
                factchecker_test_reset();
        }

        public function test_every_pipeline_stage_has_a_kind(): void {
                $this->assertEqualsCanonicalizing( Runner::STAGES, array_keys( RunLog::types() ) );
        }

        public function test_one_row_per_run_with_time_kind_numbers_and_error(): void {
                RunLog::record(
                        'fetch',
                        array(
                                'sources' => 3,
                                'new'     => 12,
                                'updated' => 2,
                                'texts'   => 5,
                                'removed' => 1,
                                'at'      => 1000,
                        )
                );
                RunLog::record(
                        'group',
                        array(
                                'articles' => 20,
                                'events'   => 4,
                                'judged'   => 2,
                                'alerts'   => 1,
                                'error'    => 'AI offline',
                                'at'       => 1060,
                        )
                );

                $rows = RunLog::all();
                $this->assertCount( 2, $rows );
                $this->assertSame( 'group', $rows[0]['type'], 'newest first' );
                $this->assertSame( 1060, $rows[0]['at'] );
                $this->assertSame(
                        array(
                                'articles' => 20,
                                'events'   => 4,
                                'judged'   => 2,
                                'alerts'   => 1,
                        ),
                        $rows[0]['counts']
                );
                $this->assertSame( 'AI offline', $rows[0]['error'] );
                $this->assertSame( 'fetch', $rows[1]['type'] );
                $this->assertSame(
                        array(
                                'sources' => 3,
                                'new'     => 12,
                                'updated' => 2,
                                'texts'   => 5,
                                'removed' => 1,
                        ),
                        $rows[1]['counts']
                );
                $this->assertSame( '', $rows[1]['error'] );
        }

        public function test_only_the_result_numbers_of_the_kind_are_stored(): void {
                RunLog::record(
                        'publish',
                        array(
                                'created'   => 2,
                                'updated'   => 1,
                                'follow_up' => 0,
                                'event'     => 99,
                                'at'        => 1000,
                        )
                );

                $row = RunLog::all()[0];
                $this->assertSame(
                        array(
                                'created'   => 2,
                                'updated'   => 1,
                                'follow_up' => 0,
                        ),
                        $row['counts']
                );
        }

        public function test_an_unknown_kind_is_ignored(): void {
                RunLog::record( 'warmup', array( 'at' => 1000 ) );
                $this->assertSame( array(), RunLog::all() );
        }

        public function test_the_history_keeps_only_the_last_x_runs(): void {
                update_option( RunLog::LIMIT_OPTION, 3 );
                foreach ( range( 1, 6 ) as $n ) {
                        RunLog::record(
                                'check',
                                array(
                                        'checked' => $n,
                                        'at'      => $n,
                                )
                        );
                }

                $rows = RunLog::all();
                $this->assertCount( 3, $rows );
                $this->assertSame( array( 6, 5, 4 ), array_column( $rows, 'at' ) );
                $this->assertSame( array( 6, 5, 4 ), array_map( static fn( array $row ): int => $row['counts']['checked'], $rows ) );
        }

        public function test_the_default_limit_applies_without_a_setting(): void {
                $count = RunLog::DEFAULT_LIMIT + 5;
                for ( $n = 1; $n <= $count; $n++ ) {
                        RunLog::record(
                                'fetch',
                                array(
                                        'sources' => 1,
                                        'at'      => $n,
                                )
                        );
                }

                $rows = RunLog::all();
                $this->assertCount( RunLog::DEFAULT_LIMIT, $rows );
                $this->assertSame( $count, $rows[0]['at'] );
        }

        public function test_the_limit_stays_within_its_bounds(): void {
                update_option( RunLog::LIMIT_OPTION, 0 );
                $this->assertSame( 1, RunLog::limit() );
                update_option( RunLog::LIMIT_OPTION, RunLog::MAX_LIMIT + 100 );
                $this->assertSame( RunLog::MAX_LIMIT, RunLog::limit() );
        }

        public function test_the_time_falls_back_to_now_and_long_errors_are_shortened(): void {
                $before = time();
                RunLog::record(
                        'check',
                        array(
                                'checked' => 1,
                                'error'   => str_repeat( 'x', 400 ),
                        )
                );

                $row = RunLog::all()[0];
                $this->assertGreaterThanOrEqual( $before, $row['at'] );
                $this->assertSame( 300, mb_strlen( $row['error'] ) );
        }

        public function test_the_reset_removes_the_history(): void {
                $this->assertContains( RunLog::OPTION, WpResetBackend::queue_options() );
        }

        public function test_the_settings_offer_the_runs_tab_with_the_limit(): void {
                $this->assertArrayHasKey( 'runs', SettingsPage::tabs() );
                $this->assertSame( RunLog::DEFAULT_LIMIT, SettingsPage::numbers()[ RunLog::LIMIT_OPTION ][0] );
                $src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
                $this->assertStringContainsString( 'function tab_runs(', $src );
                $this->assertMatchesRegularExpression( "/RunLog::LIMIT_OPTION\\s*=>\\s*'runs'/", $src );
        }

        public function test_a_stage_that_throws_leaves_an_error_row_and_the_exception_surfaces(): void {
                add_filter(
                        'factchecker_stage_group',
                        static function (): void {
                                throw new \RuntimeException( 'kaputt' );
                        }
                );

                try {
                        Runner::run( 'test', array( 'group' ) );
                        $this->fail( 'The exception of the stage must surface.' );
                } catch ( \RuntimeException $error ) {
                        $this->assertSame( 'kaputt', $error->getMessage() );
                }

                $rows = RunLog::all();
                $this->assertCount( 1, $rows );
                $this->assertSame( 'group', $rows[0]['type'] );
                $this->assertSame( 'kaputt', $rows[0]['error'] );
                $this->assertFalse( get_transient( 'factchecker_run_lock' ), 'The lock is released after the error.' );
        }

	public function test_a_stage_that_never_finished_is_reported_by_the_next_run(): void {
		update_option( Runner::CURRENT, 'group', false );

		Runner::run( 'test', array() );

		$rows = RunLog::all();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'group', $rows[0]['type'] );
		$this->assertStringContainsString( 'without a message', $rows[0]['error'] );
		$this->assertSame( '', (string) get_option( Runner::CURRENT, '' ) );
	}

	public function test_the_fatal_error_page_of_wordpress_leaves_the_reason(): void {
		update_option( Runner::CURRENT, 'group', false );

		$this->assertSame( 'page', Runner::on_wp_error_message( 'page', array( 'message' => 'Allowed memory size exhausted' ) ) );

		$this->assertSame( 'Allowed memory size exhausted', RunLog::all()[0]['error'] );
	}
}
