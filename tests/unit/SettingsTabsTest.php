<?php
namespace Factchecker\Tests;

use Factchecker\Admin\SettingsPage;
use Factchecker\Publish\ImageRepair;
use Factchecker\Publish\Repair;
use PHPUnit\Framework\TestCase;

/**
 * Regression 1.11.0: the tabs after "Sections" were empty. The repair tool printed a form inside the settings form;
 * the browser dropped its start tag, its end tag closed the settings form early, and the tab script (which looks for
 * the panels inside the form) never showed the panels that lay outside.
 */
final class SettingsTabsTest extends TestCase {
	protected function setUp(): void {
		factchecker_test_reset();
		if ( ! function_exists( 'wp_create_nonce' ) ) {
			eval( 'function wp_create_nonce( $action = -1 ) { return "nonce"; }' );
		}
		if ( ! function_exists( 'get_current_user_id' ) ) {
			eval( 'function get_current_user_id() { return 1; }' );
		}
		if ( ! function_exists( 'wp_nonce_url' ) ) {
			eval( 'function wp_nonce_url( $url ) { return $url; }' );
		}
		if ( ! function_exists( 'add_query_arg' ) ) {
			eval( 'function add_query_arg( $args, $url = "" ) { return $url . "?" . http_build_query( $args ); }' );
		}
		if ( ! function_exists( 'selected' ) ) {
			eval( 'function selected( $a, $b = true, $echo = true ) { return (string) $a === (string) $b ? " selected=\"selected\"" : ""; }' );
		}
		if ( ! function_exists( 'checked' ) ) {
			eval( 'function checked( $a, $b = true, $echo = true ) { return (string) $a === (string) $b ? " checked=\"checked\"" : ""; }' );
		}
		if ( ! function_exists( 'esc_url' ) ) {
			eval( 'function esc_url( $u ) { return (string) $u; }' );
		}
		if ( ! function_exists( 'esc_textarea' ) ) {
			eval( 'function esc_textarea( $u ) { return htmlspecialchars( (string) $u ); }' );
		}
	}

	public function test_repair_tool_prints_no_form_inside_the_settings_form(): void {
		add_filter( 'factchecker_repair_tasks', static fn( array $t ): array => $t + array( 'withopts' => array( 'label' => 'L', 'text' => 'T' ) ) );
		add_filter( 'factchecker_repair_form_withopts', static fn( string $h ): string => $h . '<select name="days"><option value="7">7</option></select><input type="checkbox" name="replace" value="1">' );
		$html = Repair::render();
		$this->assertStringNotContainsString( '<form', $html, 'a form here would sit inside the settings form' );
		$this->assertStringNotContainsString( '</form', $html );
		$this->assertStringContainsString( 'form="fc-repair-form-withopts"', $html );
		$this->assertSame( 1, preg_match( '/<select form="fc-repair-form-withopts" name="days"/', $html ) );
		$this->assertSame( 1, preg_match( '/<input form="fc-repair-form-withopts" type="checkbox"/', $html ) );
		$forms = Repair::forms();
		$this->assertSame( 1, substr_count( $forms, '<form' ) );
		$this->assertStringContainsString( 'id="fc-repair-form-withopts"', $forms );
		$this->assertStringContainsString( 'method="get"', $forms );
	}

	public function test_image_repair_form_fields_are_bound_to_the_outer_form(): void {
		ImageRepair::register();
		$html = Repair::render();
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringContainsString( 'form="fc-repair-form-' . ImageRepair::TASK . '"', $html );
		$this->assertStringContainsString( 'id="fc-repair-form-' . ImageRepair::TASK . '"', Repair::forms() );
	}

	public function test_every_tab_has_a_renderer_and_no_tab_prints_its_own_form(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
		foreach ( array_keys( SettingsPage::tabs() ) as $key ) {
			$this->assertStringContainsString( 'function tab_' . $key . '(', $src, $key );
		}
		$this->assertSame( 1, substr_count( $src, '<form' ), 'the settings page has exactly one form' );
		$this->assertSame( 1, substr_count( $src, '</form>\'' ) );
	}

	public function test_tab_script_finds_panels_outside_the_form_too(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/admin-settings.js' );
		$this->assertStringContainsString( "var panels = \$\$('.fc-panel', document);", $js );
	}
}
