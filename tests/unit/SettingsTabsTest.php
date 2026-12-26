<?php
namespace Factchecker\Tests;

use Factchecker\Admin\SettingsPage;
use Factchecker\Focus\Reassign;
use Factchecker\Publish\ImageRepair;
use Factchecker\Publish\Images;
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
		if ( ! function_exists( 'wp_nonce_field' ) ) {
			eval( 'function wp_nonce_field( $action = -1, $name = "_wpnonce", $referer = true, $display = true ) { return \'<input type="hidden" name="\' . $name . \'" value="nonce"><input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php">\'; }' );
		}
		if ( ! function_exists( 'get_terms' ) ) {
			eval( 'function get_terms( $args = array() ) { return $GLOBALS["fc_test_terms"] ?? array(); }' );
		}
		if ( ! function_exists( 'get_term_meta' ) ) {
			eval( 'function get_term_meta( $id, $key = "", $single = false ) { return ""; }' );
		}
		if ( ! function_exists( 'get_edit_term_link' ) ) {
			eval( 'function get_edit_term_link( $term, $taxonomy = "" ) { return "https://example.test/edit-term/" . (int) $term->term_id; }' );
		}
	}

	/**
	 * The sortable list of the image stages lives inside the settings form: it must print no form of its own,
	 * and the default image must stay the last row.
	 */
	public function test_the_image_stage_list_prints_no_form_and_keeps_the_default_image_last(): void {
		update_option( Images::STAGES_OPTION, array( 'focus' => true, 'ai' => true, 'source' => true, 'commons' => false ) );
		$html = $this->stages_html();
		$this->assertStringNotContainsString( '<form', $html, 'a form here would sit inside the settings form' );
		$this->assertStringNotContainsString( '</form', $html );
		$this->assertStringContainsString( 'id="fc-image-stages"', $html );
		$this->assertStringContainsString( 'fc-stage-up', $html );
		$this->assertStringContainsString( 'fc-stage-down', $html );
		$this->assertLessThan( (int) strpos( $html, 'data-stage="ai"' ), (int) strpos( $html, 'data-stage="focus"' ), 'the stored order decides' );
		$this->assertGreaterThan( (int) strrpos( $html, 'data-stage="' ), (int) strpos( $html, 'fc-stage-fixed' ), 'the default image is the last row' );
		$this->assertStringContainsString( 'checked disabled', $html, 'the default image cannot be switched off' );
		$this->assertStringContainsString( esc_html( Images::preview() ), $html );
	}

	public function test_the_stage_list_script_never_moves_the_fixed_last_row(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/admin-settings.js' );
		$this->assertStringContainsString( "form.querySelector('#fc-image-stages')", $js );
		$this->assertStringContainsString( 'all.length - 2', $js, 'the last row is fixed and has no arrows' );
		$this->assertStringContainsString( 'fc-image-preview', $js, 'the preview follows the list' );
	}

	private function stages_html(): string {
		$method = new \ReflectionMethod( SettingsPage::class, 'stages_row' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( null );
		return (string) ob_get_clean();
	}

	/**
	 * Regression 1.11.1: the focus tab printed the forms of "Check existing posts with AI" inside the settings form. Their
	 * hidden "action" field then replaced the settings action, and the save landed on options.php.
	 */
	public function test_focus_reassign_controls_are_bound_to_their_own_forms(): void {
		$GLOBALS['fc_test_terms'] = array(
			(object) array(
				'term_id' => 7,
				'name'    => 'Krieg',
				'slug'    => 'krieg',
				'count'   => 0,
			),
		);
		$html                     = Reassign::render();
		$this->assertStringNotContainsString( '<form', $html, 'a form here would sit inside the settings form' );
		$this->assertStringNotContainsString( '</form', $html );
		$this->assertSame( 1, preg_match( '/<input form="fc-reassign-t7" type="hidden" name="action" value="factchecker_focus_ai"/', $html ) );
		$this->assertStringContainsString( '<button form="fc-reassign-t7" type="submit"', $html );
		$forms = Reassign::forms();
		$this->assertSame( 1, substr_count( $forms, '<form' ) );
		$this->assertStringContainsString( 'id="fc-reassign-t7"', $forms );
		$this->assertStringContainsString( 'method="post"', $forms );
		unset( $GLOBALS['fc_test_terms'] );
	}

	/**
	 * Name, status, posts and the controls of the AI check share one table, one row per focus topic.
	 */
	public function test_focus_topics_and_ai_controls_share_one_table(): void {
		$GLOBALS['fc_test_terms'] = array(
			(object) array(
				'term_id' => 7,
				'name'    => 'Krieg',
				'slug'    => 'krieg',
				'count'   => 12,
			),
			(object) array(
				'term_id' => 8,
				'name'    => 'Wahl',
				'slug'    => 'wahl',
				'count'   => 3,
			),
		);
		$html                     = Reassign::render();
		$this->assertSame( 1, substr_count( $html, '<table' ) );
		$this->assertSame( 2, substr_count( $html, '<tr>' ) - 1, 'one body row per focus topic besides the header' );
		$this->assertStringContainsString( '<th style="width:22%">', $html );
		$this->assertStringContainsString( '<td>12</td>', $html );
		$this->assertStringContainsString( 'href="https://example.test/edit-term/8"', $html );
		$this->assertSame( 1, preg_match( '/<input form="fc-reassign-t8" type="date" id="fc-ai-8-from"/', $html ) );
		unset( $GLOBALS['fc_test_terms'] );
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

	public function test_repair_tasks_are_striped_table_rows(): void {
		$html = Repair::render();
		$this->assertStringContainsString( 'class="widefat striped fc-repair-list"', $html );
		$this->assertStringNotContainsString( '<li>', $html );
	}

	/**
	 * Regression 1.16.0: the repair buttons redirected to the old "Sections" tab, so the repair tab never stayed open.
	 * The redirect target and the link on the Focus tab must both point to the tab that holds the repair tools.
	 */
	public function test_repair_redirect_and_links_point_to_the_repair_tab(): void {
		$this->assertSame( 'page=factchecker-settings&tab=repair#fc-repair', Repair::SETTINGS_QUERY );
		$this->assertArrayHasKey( 'repair', SettingsPage::tabs() );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Publish/Repair.php' );
		$this->assertStringContainsString( "admin_url( 'admin.php?' . self::SETTINGS_QUERY )", $src );
		$this->assertStringNotContainsString( 'tab=sections', $src );
		$focus = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
		$this->assertStringNotContainsString( 'tab=sections#fc-repair', $focus );
	}
}
