<?php
/**
 * Tests for P19-20 (#416): the fact check traffic light as a Blocksy header
 * element. The traffic light itself comes from the 1.18 summary.
 */

namespace Factchecker\Tests;

require_once __DIR__ . '/Support/HeaderAmpelStubs.php';

use Factchecker\Check\ClaimStatus;
use Factchecker\Display\SidebarWidget;
use Factchecker\Frontend\BlocksyHeader;
use Factchecker\Frontend\HeaderAmpel;
use PHPUnit\Framework\TestCase;

final class HeaderAmpelTest extends TestCase {

	private const COUNTS = array(
		'covered'      => 4,
		'partial'      => 1,
		'contradicted' => 2,
		'unverifiable' => 0,
	);

	protected function setUp(): void {
		factchecker_test_reset();
	}

	protected function tearDown(): void {
		factchecker_test_reset();
	}

	private static function plugin_dir(): string {
		return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check';
	}

	private static function item_dir(): string {
		return self::plugin_dir() . '/src/Frontend/HeaderItems/' . HeaderAmpel::ITEM;
	}

	/**
	 * Config of the element, as Blocksy loads it.
	 *
	 * @return array<string,mixed>
	 */
	private static function config(): array {
		$file = self::item_dir() . '/config.php';
		return ( static function () use ( $file ): array {
			require $file;
			return $config;
		} )();
	}

	/**
	 * Options of the element, as Blocksy loads them.
	 *
	 * @return array<string,mixed>
	 */
	private static function options(): array {
		$file = self::item_dir() . '/options.php';
		return ( static function () use ( $file ): array {
			require $file;
			return $options;
		} )();
	}

	public function test_element_folder_carries_the_three_blocksy_files(): void {
		$this->assertSame( 'factchecker-ampel', basename( self::item_dir() ) );
		$this->assertDirectoryExists( BlocksyHeader::items_root() . '/' . HeaderAmpel::ITEM );
		foreach ( array( 'config.php', 'options.php', 'view.php' ) as $file ) {
			$this->assertFileExists( self::item_dir() . '/' . $file );
		}
	}

	public function test_config_names_the_element_and_its_scope(): void {
		$config = self::config();

		$this->assertSame( 'Fact Check Traffic Light', $config['name'] );
		$this->assertStringContainsString( 'single view of a checked event', $config['description'] );
		$this->assertSame( array( 'desktop', 'mobile' ), $config['devices'] );
	}

	public function test_options_offer_label_written_labels_counts_and_compact(): void {
		$options = self::options();
		$group   = $options['factchecker_ampel_general'];

		$this->assertSame( 'tab', $group['type'] );
		$this->assertSame( array( 'ampel_title', 'ampel_labels', 'ampel_counts', 'ampel_compact' ), array_keys( $group['options'] ) );
		$this->assertSame( 'text', $group['options']['ampel_title']['type'] );
		$this->assertSame( 'yes', $group['options']['ampel_labels']['value'] );
		$this->assertSame( 'yes', $group['options']['ampel_counts']['value'] );
		$this->assertSame( 'no', $group['options']['ampel_compact']['value'] );
	}

	public function test_view_hands_the_builder_values_to_the_element(): void {
		$view = (string) file_get_contents( self::item_dir() . '/view.php' );

		$this->assertStringContainsString( 'HeaderAmpel::output', $view );
		$this->assertStringContainsString( '$atts', $view );
		$this->assertStringContainsString( '$attr', $view );
	}

	public function test_render_is_empty_without_a_checked_claim(): void {
		$this->assertSame( '', HeaderAmpel::render( array() ) );
		$this->assertSame(
			'',
			HeaderAmpel::render(
				array(
					'covered'      => 0,
					'partial'      => 0,
					'contradicted' => 0,
					'unverifiable' => 0,
				)
			)
		);
	}

	public function test_render_lists_the_four_levels_with_symbol_label_and_count(): void {
		$html = HeaderAmpel::render( self::COUNTS );

		$this->assertSame( 4, substr_count( $html, '<li class="fc-header-ampel-' ), 'one entry per level' );
		$this->assertStringContainsString( 'aria-label="Fact check status"', $html );
		foreach ( array( '✓', '◐', '✕', '?' ) as $symbol ) {
			$this->assertStringContainsString( $symbol, $html );
		}
		foreach ( array( 'Covered', 'Partially covered', 'Contradicted', 'Not verifiable' ) as $label ) {
			$this->assertStringContainsString( $label, $html );
		}
		foreach ( array( '>4<', '>1<', '>2<', '>0<' ) as $count ) {
			$this->assertStringContainsString( $count, $html );
		}
		$this->assertStringContainsString( 'fc-r-official', $html );
		$this->assertStringContainsString( 'fc-r-single', $html );
		$this->assertStringContainsString( 'fc-r-contradictory', $html );
	}

	public function test_render_keeps_the_labels_for_screen_readers_when_they_are_off(): void {
		$html = HeaderAmpel::render( self::COUNTS, array( 'labels' => false ) );

		$this->assertStringNotContainsString( 'class="fc-header-ampel-label"', $html );
		$this->assertStringContainsString( 'class="fc-sr">Covered<', $html );
		$this->assertStringContainsString( 'aria-label="Fact check status"', $html );
	}

	public function test_render_can_hide_the_counts(): void {
		$html = HeaderAmpel::render( self::COUNTS, array( 'counts' => false ) );

		$this->assertStringNotContainsString( 'fc-header-ampel-count', $html );
		$this->assertStringContainsString( 'Covered', $html );
	}

	public function test_render_shows_and_escapes_the_optional_title(): void {
		$html = HeaderAmpel::render( self::COUNTS, array( 'title' => '<b>Prüfung</b>' ) );

		$this->assertStringContainsString( '<span class="fc-header-ampel-title">&lt;b&gt;Prüfung&lt;/b&gt;</span>', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( 'fc-header-ampel-title', HeaderAmpel::render( self::COUNTS ) );
	}

	public function test_render_fills_missing_levels_with_zero(): void {
		$html = HeaderAmpel::render( array( 'covered' => 3 ) );

		$this->assertStringContainsString( '>3<', $html );
		$this->assertSame( 3, substr_count( $html, '>0<' ), 'the other three levels stay at zero' );
	}

	public function test_settings_read_blocksy_switch_values_and_defaults(): void {
		$defaults = HeaderAmpel::settings( array() );
		$this->assertSame( '', $defaults['title'] );
		$this->assertTrue( $defaults['labels'] );
		$this->assertTrue( $defaults['counts'] );
		$this->assertFalse( $defaults['compact'] );

		$settings = HeaderAmpel::settings(
			array(
				'ampel_title'   => '  Fact check  ',
				'ampel_labels'  => 'no',
				'ampel_counts'  => 'yes',
				'ampel_compact' => 'yes',
			)
		);
		$this->assertSame( 'Fact check', $settings['title'] );
		$this->assertFalse( $settings['labels'] );
		$this->assertTrue( $settings['counts'] );
		$this->assertTrue( $settings['compact'] );
	}

	public function test_levels_are_the_four_from_the_1_18_summary(): void {
		$levels = SidebarWidget::levels();

		$this->assertSame( array( 'covered', 'partial', 'contradicted', 'unverifiable' ), array_keys( $levels ) );
		$this->assertSame( '✓', $levels['covered']['symbol'] );
		$this->assertSame( '◐', $levels['partial']['symbol'] );
		$this->assertSame( '✕', $levels['contradicted']['symbol'] );
		$this->assertSame( '?', $levels['unverifiable']['symbol'] );
		$this->assertContains( ClaimStatus::CONFLICTING, $levels['contradicted']['statuses'] );
		$this->assertContains( ClaimStatus::PENDING, $levels['unverifiable']['statuses'] );
	}

	public function test_counts_for_is_public_and_empty_without_a_post(): void {
		$method = new \ReflectionMethod( SidebarWidget::class, 'counts_for' );

		$this->assertTrue( $method->isPublic() );
		$this->assertTrue( $method->isStatic() );
		$this->assertSame( array(), SidebarWidget::counts_for( 0 ) );
	}

	public function test_plugin_boot_registers_the_element(): void {
		$plugin = (string) file_get_contents( self::plugin_dir() . '/src/Plugin.php' );

		$this->assertStringContainsString( 'Frontend\HeaderAmpel::register();', $plugin );
	}

	public function test_register_hooks_the_stylesheet_for_the_head(): void {
		HeaderAmpel::register();

		$this->assertContains( array( HeaderAmpel::class, 'style' ), $GLOBALS['factchecker_test_filters']['init'] );
		$this->assertContains( array( HeaderAmpel::class, 'maybe_enqueue' ), $GLOBALS['factchecker_test_filters']['wp_enqueue_scripts'] );
	}

	public function test_stylesheet_sits_next_to_the_element(): void {
		$this->assertSame( 'factchecker-header-ampel', HeaderAmpel::STYLE );
		$file = self::plugin_dir() . '/assets/header-ampel.css';
		$this->assertFileExists( $file );
		$this->assertStringContainsString( '.fc-header-ampel-list', (string) file_get_contents( $file ) );
	}
}
