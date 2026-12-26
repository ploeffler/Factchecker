<?php
namespace Factchecker\Tests;

use Factchecker\Admin\Branding;
use PHPUnit\Framework\TestCase;

/**
 * Look of the core admin areas (settings, sources, connections): WCAG AA
 * contrast in the light and the dark variant, visible keyboard focus, narrow
 * screens without sideways scrolling, and the body classes that scope the
 * styles to the plugin's screens.
 */
final class AdminThemeTest extends TestCase {

	private const FILES = array( 'admin.css', 'admin-connections.css', 'admin-sources.css' );

	private function stylesheet( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/' . $file );
	}

	/**
	 * Colour tokens of the light block and, when asked, of the dark block.
	 *
	 * @return array<string,string>
	 */
	private function tokens( bool $dark = false ): array {
		$css = $this->stylesheet( 'admin.css' );
		$this->assertSame( 2, preg_match_all( '/:root\s*\{(.*?)\}/s', $css, $matches ), 'one token block for light, one for dark' );
		$block = $matches[1][ $dark ? 1 : 0 ];
		preg_match_all( '/--fc-([a-z-]+)\s*:\s*(#[0-9a-f]{3,6})\s*;/i', $block, $found, PREG_SET_ORDER );
		$tokens = array();
		foreach ( $found as $match ) {
			$hex = strtolower( $match[2] );
			if ( 4 === strlen( $hex ) ) {
				$hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
			}
			$tokens[ $match[1] ] = $hex;
		}
		return $tokens;
	}

	/**
	 * WCAG 2 contrast ratio of two hex colours.
	 */
	private function contrast( string $one, string $two ): float {
		$light = $this->luminance( $one );
		$dark  = $this->luminance( $two );
		return ( max( $light, $dark ) + 0.05 ) / ( min( $light, $dark ) + 0.05 );
	}

	private function luminance( string $hex ): float {
		$hex    = ltrim( $hex, '#' );
		$values = array();
		foreach ( array( 0, 2, 4 ) as $offset ) {
			$channel  = hexdec( substr( $hex, $offset, 2 ) ) / 255;
			$values[] = $channel <= 0.03928 ? $channel / 12.92 : pow( ( $channel + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $values[0] + 0.7152 * $values[1] + 0.0722 * $values[2];
	}

	/**
	 * Text and background token pairs that carry meaning.
	 *
	 * @return array<int,array{0:string,1:string,2:string}>
	 */
	private function text_pairs(): array {
		return array(
			array( 'text', 'surface', 'normal text on a panel' ),
			array( 'text', 'surface-alt', 'normal text on a striped row' ),
			array( 'text', 'page', 'normal text on the page' ),
			array( 'text-muted', 'surface', 'help text on a panel' ),
			array( 'text-muted', 'surface-alt', 'help text on a striped row' ),
			array( 'text-muted', 'page', 'help text on the page' ),
			array( 'link', 'surface', 'links on a panel' ),
			array( 'ok', 'ok-soft', 'status “ok”' ),
			array( 'warn', 'warn-soft', 'status “warning”' ),
			array( 'error', 'error-soft', 'status “error”' ),
		);
	}

	public function test_text_colours_meet_wcag_aa_in_light_mode(): void {
		$tokens = $this->tokens();
		foreach ( $this->text_pairs() as [ $text, $surface, $label ] ) {
			$this->assertArrayHasKey( $text, $tokens, $label );
			$this->assertArrayHasKey( $surface, $tokens, $label );
			$ratio = $this->contrast( $tokens[ $text ], $tokens[ $surface ] );
			$this->assertGreaterThanOrEqual( 4.5, $ratio, sprintf( '%s: %.2f:1', $label, $ratio ) );
		}
	}

	public function test_text_colours_meet_wcag_aa_in_dark_mode(): void {
		$tokens = $this->tokens( true );
		foreach ( $this->text_pairs() as [ $text, $surface, $label ] ) {
			$this->assertArrayHasKey( $text, $tokens, $label );
			$this->assertArrayHasKey( $surface, $tokens, $label );
			$ratio = $this->contrast( $tokens[ $text ], $tokens[ $surface ] );
			$this->assertGreaterThanOrEqual( 4.5, $ratio, sprintf( '%s: %.2f:1', $label, $ratio ) );
		}
	}

	public function test_field_borders_are_visible_in_both_modes(): void {
		foreach ( array( false, true ) as $dark ) {
			$tokens = $this->tokens( $dark );
			$ratio  = $this->contrast( $tokens['border-strong'], $tokens['surface'] );
			$this->assertGreaterThanOrEqual( 3.0, $ratio, sprintf( 'field border: %.2f:1', $ratio ) );
		}
	}

	public function test_dark_mode_defines_the_same_tokens_as_light_mode(): void {
		$light = $this->tokens();
		$dark  = $this->tokens( true );
		$this->assertSame( array(), array_diff( array_keys( $light ), array_keys( $dark ) ) );
		$this->assertNotSame( $light['surface'], $dark['surface'], 'dark mode has its own surfaces' );
	}

	public function test_every_core_stylesheet_has_a_dark_variant(): void {
		foreach ( self::FILES as $file ) {
			$this->assertStringContainsString(
				'@media (prefers-color-scheme: dark)',
				$this->stylesheet( $file ),
				$file . ' follows the system switch'
			);
		}
	}

	public function test_core_stylesheets_use_the_shared_colour_tokens(): void {
		foreach ( array( 'admin-connections.css', 'admin-sources.css' ) as $file ) {
			$css = $this->stylesheet( $file );
			$this->assertStringContainsString( 'var(--fc-surface)', $css, $file );
			$this->assertStringNotContainsString( 'background: #fff', $css, $file . ' has no fixed light surface' );
		}
	}

	public function test_keyboard_focus_stays_visible(): void {
		$css = $this->stylesheet( 'admin.css' );
		$this->assertStringContainsString( ':focus-visible', $css );
		$this->assertStringContainsString( 'outline: 2px solid var(--fc-accent)', $css );
		$this->assertStringContainsString( 'outline-offset', $css, 'the outline does not vanish behind the border' );
	}

	public function test_narrow_screens_are_covered_for_the_core_areas(): void {
		foreach ( self::FILES as $file ) {
			$this->assertStringContainsString( '@media (max-width: 782px)', $this->stylesheet( $file ), $file );
		}
		$this->assertStringContainsString( '@media (max-width: 480px)', $this->stylesheet( 'admin.css' ) );
		$this->assertStringContainsString( '@media (max-width: 480px)', $this->stylesheet( 'admin-connections.css' ) );
	}

	public function test_settings_forms_stack_instead_of_scrolling_sideways(): void {
		$css = $this->stylesheet( 'admin.css' );
		$this->assertStringContainsString( '.fc-admin .form-table th,', $css );
		$this->assertSame( 1, preg_match( '/@media \(max-width: 782px\) \{.*?\.fc-admin \.form-table th,\s*\.fc-admin \.form-table td \{\s*display: block;/s', $css ) );
	}

	public function test_connections_become_cards_on_narrow_screens(): void {
		$css = $this->stylesheet( 'admin-connections.css' );
		$this->assertSame( 1, preg_match( '/@media \(max-width: 782px\) \{.*?\.fc-conn-table,\s*\.fc-conn-table tbody,\s*\.fc-conn-table tr,/s', $css ) );
		$this->assertStringContainsString( 'clip-path: inset(50%)', $css, 'the table head is hidden for screen readers only' );
	}

	public function test_body_classes_mark_the_core_areas(): void {
		$cases = array(
			'factchecker_page_factchecker-settings'    => 'settings',
			'toplevel_page_factchecker'                => 'events',
			'factchecker_page_factchecker-connections' => 'connections',
			'factchecker_page_factchecker-costs'       => 'connections',
			'factchecker_page_factchecker-import'      => 'sources',
			'factchecker_page_factchecker-stats'       => 'stats',
			'factchecker_page_factchecker-reset'       => 'reset',
			'factchecker_page_factchecker-how'         => 'help',
		);
		foreach ( $cases as $id => $area ) {
			$screen = (object) array(
				'id'        => $id,
				'post_type' => '',
			);
			$this->assertSame( 'wp-admin fc-admin fc-area-' . $area, Branding::body_class_for( $screen, 'wp-admin' ), $id );
		}
	}

	public function test_source_screens_are_marked_without_the_page_slug(): void {
		foreach ( array( 'edit-fc_source', 'edit-tags' ) as $id ) {
			$screen = (object) array(
				'id'        => $id,
				'post_type' => 'fc_source',
			);
			$this->assertSame( 'wp-admin fc-admin fc-area-sources', Branding::body_class_for( $screen, 'wp-admin' ), $id );
		}
	}

	public function test_other_screens_stay_untouched(): void {
		$screen = (object) array(
			'id'        => 'edit-post',
			'post_type' => 'post',
		);
		$this->assertSame( 'wp-admin', Branding::body_class_for( $screen, 'wp-admin' ) );
		$this->assertSame( 'wp-admin', Branding::body_class_for( null, 'wp-admin' ) );
		$this->assertSame( '', Branding::body_class_for( null, '' ) );
	}

	public function test_connections_and_sources_load_the_shared_layer_first(): void {
		$dir = dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/';
		$this->assertStringContainsString( "array( 'factchecker-admin' )", (string) file_get_contents( $dir . 'ConnectionsPage.php' ) );
		$this->assertStringContainsString( "array( 'factchecker-admin' )", (string) file_get_contents( $dir . 'SourcesDrawer.php' ) );
	}

	public function test_plain_wordpress_tables_and_buttons_follow_the_dark_variant(): void {
		$css = $this->stylesheet( 'admin.css' );
		$this->assertStringContainsString( 'body.fc-admin .wrap table.widefat td,', $css );
		$this->assertStringContainsString( 'body.fc-admin .wrap .button:not(.button-primary):not(:disabled),', $css );
	}

	public function test_data_tables_stack_on_phones_in_events_and_source_evaluation(): void {
		$this->assertSame( array( 'events', 'stats' ), Branding::STACKED );
		$this->assertMatchesRegularExpression( '/@media \(max-width: 600px\)\s*\{\s*\.fc-admin table\.widefat\.fc-stack/', $this->stylesheet( 'admin.css' ) );
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/admin-tables.js' );
		$this->assertStringContainsString( "classList.add( 'fc-stack' )", $script );
		$this->assertStringContainsString( "setAttribute( 'data-fc-label'", $script );
	}
}
