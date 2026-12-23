<?php
namespace Factchecker\Tests;

use Factchecker\Publish\Repair;
use PHPUnit\Framework\TestCase;

/**
 * Layout of the repair tab: tasks and their buttons in the table, the result of
 * the last preview in its own area to the right of the table.
 */
final class RepairLayoutTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
		if ( ! function_exists( 'get_current_user_id' ) ) {
			eval( 'function get_current_user_id() { return 1; }' );
		}
		if ( ! function_exists( 'wp_nonce_url' ) ) {
			eval( 'function wp_nonce_url( $url ) { return $url; }' );
		}
		if ( ! function_exists( 'add_query_arg' ) ) {
			eval( 'function add_query_arg( $args, $url = "" ) { return $url . "?" . http_build_query( $args ); }' );
		}
		if ( ! function_exists( 'wp_create_nonce' ) ) {
			eval( 'function wp_create_nonce( $action = -1 ) { return "nonce"; }' );
		}
	}

	private function preview( string $task, int $count, bool $apply = false ): void {
		$GLOBALS['factchecker_test_transients'][ Repair::ACTION . '_1' ] = array(
			'task'  => $task,
			'apply' => $apply,
			'count' => $count,
		);
	}

	private function results( string $html ): string {
		$this->assertSame( 1, preg_match( '/<div class="fc-repair-results"[^>]*>(.*)<\/div><\/div>$/', $html, $m ) );
		return $m[1];
	}

	public function test_buttons_sit_in_their_own_cell_below_each_other(): void {
		$this->preview( 'headings', 3 );
		$html = Repair::render();
		$this->assertSame( 1, preg_match( '/<td class="fc-repair-task">(.*?)<\/td><td class="fc-repair-actions">(.*?)<\/td>/s', $html, $m ) );
		$this->assertStringNotContainsString( 'class="button', $m[1], 'the task cell holds the description, not the buttons' );
		$this->assertSame( 1, preg_match( '/<a class="button" [^>]*>Preview<\/a>\s*<a class="button button-primary" [^>]*>Apply<\/a>/', $m[2] ) );
	}

	public function test_apply_button_is_only_on_the_previewed_task(): void {
		$this->preview( 'headings', 3 );
		$html = Repair::render();
		$this->assertSame( 1, substr_count( $html, 'class="button button-primary"' ) );
	}

	public function test_result_of_the_last_preview_sits_right_of_the_table(): void {
		$this->preview( 'headings', 3 );
		$html   = Repair::render();
		$result = $this->results( $html );
		$this->assertStringContainsString( '<h4 class="fc-repair-result-title">Fix headings in posts</h4>', $result );
		$this->assertStringContainsString( '<p role="status">3 posts would change.</p>', $result );
		$this->assertStringNotContainsString( 'fc-repair-result-title', substr( $html, 0, (int) strpos( $html, '</table>' ) ) );
	}

	public function test_result_area_stays_empty_without_hits(): void {
		$this->preview( 'headings', 0 );
		$html = Repair::render();
		$this->assertStringContainsString( '<div class="fc-repair-results" aria-live="polite"></div>', $html );
		$this->assertStringNotContainsString( 'would change', $html );
	}

	public function test_after_preview_result_is_listed_in_the_result_area(): void {
		add_filter( 'factchecker_repair_after_headings', static fn( string $html ): string => $html . '<ul class="fc-test-list"><li>Post A – reason A</li></ul>' );
		$this->preview( 'headings', 1 );
		$html   = Repair::render();
		$result = $this->results( $html );
		$this->assertStringContainsString( '<ul class="fc-test-list"><li>Post A – reason A</li></ul>', $result );
		$this->assertStringNotContainsString( 'fc-test-list', substr( $html, 0, (int) strpos( $html, '</table>' ) ) );
	}

	public function test_apply_result_replaces_the_apply_button(): void {
		$this->preview( 'headings', 2, true );
		$html = Repair::render();
		$this->assertStringContainsString( '<p role="status">2 posts corrected.</p>', $this->results( $html ) );
		$this->assertStringNotContainsString( 'button-primary', $html );
	}

	public function test_fields_of_a_task_stay_in_the_task_cell(): void {
		add_filter( 'factchecker_repair_tasks', static fn( array $tasks ): array => $tasks + array( 'withopts' => array( 'label' => 'L', 'text' => 'T' ) ) );
		add_filter( 'factchecker_repair_form_withopts', static fn( string $html ): string => $html . '<select name="days"><option value="7">7</option></select>' );
		$html = Repair::render();
		$this->assertSame( 1, preg_match( '/<td class="fc-repair-task"><strong>L<\/strong>(.*?)<\/td><td class="fc-repair-actions">(.*?)<\/td>/s', $html, $m ) );
		$this->assertStringContainsString( 'fc-repair-fields', $m[1] );
		$this->assertStringContainsString( '<select form="fc-repair-form-withopts" name="days">', $m[1] );
		$this->assertStringContainsString( '>Preview</button>', $m[2] );
	}

	public function test_styles_place_the_result_beside_the_table_and_below_it_on_small_screens(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/admin.css' );
		$this->assertStringContainsString( '.fc-repair-grid { display: grid; grid-template-columns: minmax(0, 50em) minmax(0, 1fr);', $css );
		$this->assertStringContainsString( '.fc-repair-results:empty { display: none; }', $css );
		$this->assertSame( 1, preg_match( '/@media \(max-width: 1180px\) \{\s*\.fc-repair-grid \{ grid-template-columns: minmax\(0, 1fr\); \}/', $css ) );
	}
}
