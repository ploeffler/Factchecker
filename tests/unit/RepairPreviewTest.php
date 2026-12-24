<?php
namespace Factchecker\Tests;

use Factchecker\Publish\Repair;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/AdminWpStubs.php';

/**
 * Preview of the repair tab per AJAX (#439): capability and nonce are checked in the endpoint,
 * the task comes from a fixed list, and only the area right of the table is refilled. Applying
 * stays a normal form with nonce.
 */
final class RepairPreviewTest extends TestCase {

        protected function setUp(): void {
                factchecker_test_reset();
                unset( $_GET['task'], $_GET['nonce'] );
                $this->stub( 'get_current_user_id', 'function get_current_user_id() { return (int) ( $GLOBALS["fc_test_user"] ?? 1 ); }' );
                $this->stub( 'wp_create_nonce', 'function wp_create_nonce( $action = -1 ) { return "nonce-" . $action; }' );
                $this->stub( 'wp_nonce_url', 'function wp_nonce_url( $url ) { return $url; }' );
                $this->stub( 'add_query_arg', 'function add_query_arg( $args, $url = "" ) { return $url . "?" . http_build_query( $args ); }' );
                $this->stub( 'check_ajax_referer', 'function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) { unset( $action, $query_arg, $stop ); return (bool) ( $GLOBALS["fc_test_nonce"] ?? false ); }' );
                $this->stub( 'wp_send_json_error', 'function wp_send_json_error( $data = null, $status = null ) { throw new \Factchecker\Tests\JsonAnswer( false, (int) $status, $data ); }' );
                $this->stub( 'wp_send_json_success', 'function wp_send_json_success( $data = null, $status = null ) { throw new \Factchecker\Tests\JsonAnswer( true, (int) $status, $data ); }' );
                $GLOBALS['fc_wp']['can']  = false;
                $GLOBALS['fc_test_nonce'] = false;
                $GLOBALS['fc_test_apply'] = null;
        }

        protected function tearDown(): void {
                $GLOBALS['fc_test_user'] = 1;
                unset( $_GET['task'], $_GET['nonce'] );
        }

        private function stub( string $name, string $code ): void {
                if ( ! function_exists( $name ) ) {
                        eval( $code );
                }
        }

        /**
         * Adds a task with the given preview count; a form makes it a task with its own options.
         */
        private function task( string $key, int $count, string $form = '' ): void {
                add_filter(
                        'factchecker_repair_tasks',
                        static function ( array $tasks ) use ( $key ): array {
                                $tasks[ $key ] = array(
                                        'label' => 'My task',
                                        'text'  => 'Text of my task.',
                                );
                                return $tasks;
                        }
                );
                add_filter(
                        'factchecker_repair_run_' . $key,
                        static function ( $value, $apply = false ) use ( $count ): int {
                                unset( $value );
                                $GLOBALS['fc_test_apply'] = $apply;
                                return $count;
                        },
                        10,
                        2
                );
                if ( '' !== $form ) {
                        add_filter( 'factchecker_repair_form_' . $key, static fn( string $html ): string => $html . $form );
                }
        }

        public function test_the_preview_endpoint_is_hooked(): void {
                Repair::register();
                $this->assertArrayHasKey( 'wp_ajax_' . Repair::AJAX_ACTION, $GLOBALS['factchecker_test_filters'] );
        }

        public function test_preview_returns_the_result_area_and_the_apply_control(): void {
                $this->task( 'mine', 3 );
                $data = Repair::preview( 'mine' );
                $this->assertSame( 3, $data['count'] );
                $this->assertStringContainsString( '<h4 class="fc-repair-result-title">My task</h4>', $data['result'] );
                $this->assertStringContainsString( '<p role="status">3 posts would change.</p>', $data['result'] );
                $this->assertStringNotContainsString( '<table', $data['result'], 'the table is not part of the answer' );
                $this->assertStringContainsString( 'data-fc-repair-apply="1"', $data['apply'] );
                $this->assertStringContainsString( 'Apply</a>', $data['apply'] );
        }

        public function test_preview_never_applies(): void {
                $this->task( 'mine', 1 );
                Repair::preview( 'mine' );
                $this->assertFalse( $GLOBALS['fc_test_apply'], 'the endpoint only counts' );
        }

        public function test_preview_keeps_the_result_for_the_next_page_load(): void {
                $this->task( 'mine', 2 );
                Repair::preview( 'mine' );
                $this->assertSame(
                        array(
                                'task'  => 'mine',
                                'apply' => false,
                                'count' => 2,
                        ),
                        get_transient( Repair::ACTION . '_' . get_current_user_id() )
                );
                $html = Repair::render();
                $this->assertStringContainsString( '<p role="status">2 posts would change.</p>', $html );
                $this->assertStringContainsString( 'data-fc-repair-apply="1"', $html );
                $this->assertSame( 1, substr_count( $html, 'data-fc-repair-apply="1"' ), 'only the previewed task offers apply' );
        }

        public function test_unknown_task_has_no_preview(): void {
                $this->assertSame(
                        array(
                                'count'  => 0,
                                'result' => '',
                                'apply'  => '',
                        ),
                        Repair::preview( 'nope' )
                );
        }

        public function test_ajax_preview_needs_manage_options(): void {
                $this->task( 'mine', 1 );
                $GLOBALS['fc_test_nonce'] = true;
                $_GET['task']             = 'mine';
                $answer                   = $this->answer();
                $this->assertFalse( $answer->success );
                $this->assertSame( 403, $answer->status );
                $this->assertFalse( get_transient( Repair::ACTION . '_' . get_current_user_id() ), 'nothing ran' );
        }

        public function test_ajax_preview_needs_a_valid_nonce(): void {
                $this->task( 'mine', 1 );
                $GLOBALS['fc_wp']['can'] = true;
                $_GET['task']           = 'mine';
                $answer                 = $this->answer();
                $this->assertFalse( $answer->success );
                $this->assertSame( 403, $answer->status );
        }

        public function test_ajax_preview_sanitises_the_task_and_accepts_only_known_ones(): void {
                $this->task( 'mine', 2 );
                $GLOBALS['fc_wp']['can']   = true;
                $GLOBALS['fc_test_nonce'] = true;

                $_GET['task'] = 'mine<script>';
                $answer       = $this->answer();
                $this->assertFalse( $answer->success );
                $this->assertSame( 400, $answer->status );

                $_GET['task'] = ' MINE ';
                $answer       = $this->answer();
                $this->assertTrue( $answer->success );
                $this->assertSame( 2, $answer->data['count'] );
        }

        public function test_ajax_preview_answers_with_the_preview(): void {
                $this->task( 'mine', 4 );
                add_filter( 'factchecker_repair_after_mine', static fn( string $html ): string => $html . '<ul class="fc-detail"><li>Post A</li></ul>' );
                $GLOBALS['fc_wp']['can']   = true;
                $GLOBALS['fc_test_nonce'] = true;
                $_GET['task']             = 'mine';
                $answer                   = $this->answer();
                $this->assertTrue( $answer->success );
                $this->assertSame( 4, $answer->data['count'] );
                $this->assertStringContainsString( '4 posts would change.', $answer->data['result'] );
                $this->assertStringContainsString( '<ul class="fc-detail"><li>Post A</li></ul>', $answer->data['result'] );
                $this->assertStringContainsString( 'data-fc-repair-apply="1"', $answer->data['apply'] );
        }

        public function test_preview_without_hits_offers_no_apply(): void {
                $this->task( 'mine', 0 );
                $data = Repair::preview( 'mine' );
                $this->assertSame( '', $data['result'] );
                $this->assertSame( '', $data['apply'] );
        }

        public function test_apply_stays_a_normal_form_with_nonce(): void {
                $this->task( 'withopts', 1, '<select name="days"><option value="7">7</option></select>' );
                $data = Repair::preview( 'withopts' );
                $this->assertStringContainsString( 'data-fc-repair-apply="1"', $data['apply'] );
                $this->assertStringContainsString( '<button type="submit" form="fc-repair-form-withopts"', $data['apply'] );
                $this->assertStringContainsString( 'name="apply" value="1"', $data['apply'] );
                $this->assertStringNotContainsString( '<a ', $data['apply'], 'applying is a form, not a plain call' );
        }

        public function test_apply_link_of_a_task_without_options_carries_the_nonce(): void {
                $this->task( 'mine', 1 );
                Repair::preview( 'mine' );
                $html = Repair::render();
                $this->assertMatchesRegularExpression( '/<a class="button button-primary" data-fc-repair-apply="1" href="[^"]*action=factchecker_repair[^"]*task=mine[^"]*apply=1[^"]*">Apply<\/a>/', $html );
        }

        public function test_the_preview_button_carries_the_task_and_the_marker_for_the_script(): void {
                $html = Repair::render();
                $this->assertMatchesRegularExpression( '/<a class="button" data-fc-repair-preview="1" href="[^"]*task=headings[^"]*">Preview<\/a>/', $html );
        }

        public function test_the_script_asks_the_endpoint_and_only_refills_the_result_area(): void {
                $js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/admin-repair.js' );
                $this->assertStringContainsString( 'window.factcheckerRepair', $js );
                $this->assertStringContainsString( 'cfg.ajax', $js );
                $this->assertStringContainsString( 'cfg.action', $js );
                $this->assertStringContainsString( 'cfg.nonce', $js );
                $this->assertStringContainsString( '.fc-repair-results', $js );
                $this->assertStringContainsString( 'data-fc-repair-preview', $js );
                $this->assertStringContainsString( 'data-fc-repair-apply', $js );
                $this->assertStringContainsString( 'event.preventDefault()', $js );
                $this->assertStringContainsString( 'form[id^="fc-repair-form-"]', $js, 'the task forms sit outside the table' );
                $this->assertStringContainsString( '.fc-repair-actions [data-fc-repair-apply]', $js, 'a new preview clears the apply of the last one' );
                $this->assertStringNotContainsString( 'fc-repair-list', $js, 'the table stays untouched' );
        }

        public function test_the_settings_page_hands_the_endpoint_and_the_nonce_to_the_script(): void {
                $src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
                $this->assertStringContainsString( "assets/admin-repair.js", $src );
                $this->assertStringContainsString( "'factcheckerRepair'", $src );
                $this->assertStringContainsString( 'Repair::AJAX_ACTION', $src );
                $this->assertStringContainsString( 'wp_create_nonce( \\Factchecker\\Publish\\Repair::ACTION )', $src );
                $this->assertStringContainsString( 'wp_localize_script(', $src );
        }

        /**
         * Runs the endpoint and returns what it answered.
         */
        private function answer(): JsonAnswer {
                try {
                        Repair::ajax_preview();
                } catch ( JsonAnswer $answer ) {
                        return $answer;
                }
                $this->fail( 'the endpoint answered nothing' );
        }
}

/**
 * Answer of the endpoint, thrown by the stubbed wp_send_json_*().
 */
final class JsonAnswer extends \Exception {

        /**
         * @var bool
         */
        public bool $success;

        /**
         * @var int
         */
        public int $status;

        /**
         * @var mixed
         */
        public $data;

        /**
         * @param bool  $success Success.
         * @param int   $status  HTTP status.
         * @param mixed $data    Payload.
         */
        public function __construct( bool $success, int $status, $data ) {
                parent::__construct( $success ? 'success' : 'error' );
                $this->success = $success;
                $this->status  = $status;
                $this->data    = $data;
        }
}
