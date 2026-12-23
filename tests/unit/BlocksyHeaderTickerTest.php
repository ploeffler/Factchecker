<?php
/**
 * Tests for P19-19 (#416): the breaking news ticker as a Blocksy header
 * element. The element folder carries config.php, options.php and view.php;
 * the view reuses the ticker from 1.9.
 */

namespace {
	require_once __DIR__ . '/Support/HeaderTickerStubs.php';
}

namespace Factchecker\Tests {

	use Factchecker\Breaking\Ticker;
	use Factchecker\Frontend\HeaderTicker;
	use PHPUnit\Framework\TestCase;

	final class BlocksyHeaderTickerTest extends TestCase {

		protected function setUp(): void {
			factchecker_test_reset();
			$GLOBALS['fc_test_meta']             = array();
			$GLOBALS['fc_home_feed_titles']      = array();
			$GLOBALS['fc_test_title']            = '';
			$GLOBALS['fc_header_ticker_scripts'] = array();
			$GLOBALS['fc_blocksy_rand']          = 0;
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['fc_test_meta'],
				$GLOBALS['fc_home_feed_titles'],
				$GLOBALS['fc_test_title'],
				$GLOBALS['fc_header_ticker_scripts'],
				$GLOBALS['fc_blocksy_rand']
			);
		}

		private static function item_dir(): string {
			return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Frontend/HeaderItems/' . HeaderTicker::ID;
		}

		private function items( int $n ): array {
			$out = array();
			for ( $i = 1; $i <= $n; $i++ ) {
				$out[] = array(
					'url'  => 'https://example.org/p' . $i,
					'text' => 'Storm <b>' . $i . '</b> & more',
					'meta' => 'Preliminary',
				);
			}
			return $out;
		}

		private function view( array $atts ): string {
			$attr        = array( 'data-id' => HeaderTicker::ID );
			$panel_type  = 'header';
			$device      = 'desktop';
			$section_id  = 'fc-header';
			$row_id      = 'middle-row';
			$item_id     = HeaderTicker::ID;
			$render_args = array();

			ob_start();
			include self::item_dir() . '/view.php';
			return (string) ob_get_clean();
		}

		public function test_element_folder_has_config_options_and_view(): void {
			$this->assertDirectoryExists( self::item_dir() );
			$this->assertFileExists( self::item_dir() . '/config.php' );
			$this->assertFileExists( self::item_dir() . '/options.php' );
			$this->assertFileExists( self::item_dir() . '/view.php' );
		}

		public function test_element_id_matches_the_folder_name(): void {
			$this->assertSame( 'breaking-ticker', HeaderTicker::ID );
			$this->assertSame( HeaderTicker::ID, basename( self::item_dir() ) );
		}

		public function test_config_names_the_element_and_keeps_it_out_of_the_offcanvas(): void {
			$config = array();
			include self::item_dir() . '/config.php';

			$this->assertSame( 'Breaking News Ticker', $config['name'] );
			$this->assertNotSame( '', $config['description'] );
			$this->assertContains( 'offcanvas', $config['excluded_from'] );
			$this->assertSame( 'fc_ticker_label', $config['translation_keys'][0]['key'] );
		}

		public function test_options_expose_label_speed_and_status(): void {
			$panel_type = 'header';
			$prefix     = 'header_item_breaking_ticker_';
			$options    = array();
			include self::item_dir() . '/options.php';

			$tab = $options[ array_key_first( $options ) ];

			$this->assertSame( 'text', $tab['options']['fc_ticker_label']['type'] );
			$this->assertSame( 50, $tab['options']['fc_ticker_speed']['value'] );
			$this->assertSame( 10, $tab['options']['fc_ticker_speed']['min'] );
			$this->assertSame( 200, $tab['options']['fc_ticker_speed']['max'] );
			$this->assertSame( 'yes', $tab['options']['fc_ticker_meta']['value'] );
		}

		public function test_label_falls_back_to_the_translated_default(): void {
			$this->assertSame( 'Breaking news', HeaderTicker::label( array() ) );
			$this->assertSame( 'Eilmeldungen', HeaderTicker::label( array( 'fc_ticker_label' => '  Eilmeldungen  ' ) ) );
			$this->assertSame( 'Breaking news', HeaderTicker::label( array( 'fc_ticker_label' => '   ' ) ) );
		}

		public function test_speed_is_limited_to_the_setting_range(): void {
			$this->assertSame( 50, HeaderTicker::speed( array() ) );
			$this->assertSame( 75, HeaderTicker::speed( array( 'fc_ticker_speed' => 75 ) ) );
			$this->assertSame( 10, HeaderTicker::speed( array( 'fc_ticker_speed' => 5 ) ) );
			$this->assertSame( 200, HeaderTicker::speed( array( 'fc_ticker_speed' => 500 ) ) );
			$this->assertSame( 10, HeaderTicker::speed( array( 'fc_ticker_speed' => 'fast' ) ) );
		}

		public function test_status_is_shown_unless_the_switch_says_no(): void {
			$this->assertTrue( HeaderTicker::show_meta( array() ) );
			$this->assertTrue( HeaderTicker::show_meta( array( 'fc_ticker_meta' => 'yes' ) ) );
			$this->assertFalse( HeaderTicker::show_meta( array( 'fc_ticker_meta' => 'no' ) ) );
		}

		public function test_markup_uses_the_header_label_and_can_hide_the_status(): void {
			$html = Ticker::markup(
				$this->items( 2 ),
				50,
				array(
					'label'     => 'Eilmeldungen <b>',
					'show_meta' => false,
				)
			);

			$this->assertStringContainsString( '<strong class="fc-ticker-label">Eilmeldungen &lt;b&gt;</strong>', $html );
			$this->assertStringNotContainsString( 'fc-ticker-meta', $html );
			$this->assertStringContainsString( 'href="https://example.org/p1"', $html );
		}

		public function test_speed_changes_the_animation_duration(): void {
			$this->assertStringContainsString( '--fc-ticker-seconds:22s', Ticker::markup( $this->items( 3 ), 100 ) );
			$this->assertStringContainsString( '--fc-ticker-seconds:43s', Ticker::markup( $this->items( 3 ), 50 ) );
		}

		public function test_view_stays_empty_without_breaking_news(): void {
			$this->assertSame( '', $this->view( array() ) );
		}

		public function test_view_renders_links_text_and_escapes_the_headline(): void {
			$GLOBALS['fc_test_meta'][7]['_fc_headline_long'] = 'Long <b>7</b>';
			$GLOBALS['fc_test_meta'][8]['_fc_headline_long'] = '';
			$GLOBALS['fc_home_feed_titles']                  = array(
				7 => 'Title 7',
				8 => 'Title & 8',
			);

			add_filter(
				'factchecker_ticker_posts',
				static function (): array {
					return array(
						(object) array( 'ID' => 7 ),
						(object) array( 'ID' => 8 ),
					);
				}
			);

			$out = $this->view(
				array(
					'fc_ticker_label' => 'Eilmeldungen',
					'fc_ticker_speed' => 100,
					'fc_ticker_meta'  => 'no',
				)
			);

			$this->assertStringStartsWith( '<div class="ct-header-fc-ticker" data-id="breaking-ticker">', $out );
			$this->assertStringContainsString( 'class="fc-ticker fc-ticker-moving"', $out );
			$this->assertStringContainsString( 'aria-label="Breaking news alerts"', $out );
			$this->assertStringContainsString( '<strong class="fc-ticker-label">Eilmeldungen</strong>', $out );
			$this->assertStringContainsString( '--fc-ticker-seconds:15s', $out );
			$this->assertStringContainsString( 'href="https://site.example/?p=7"', $out );
			$this->assertStringContainsString( 'Long &lt;b&gt;7&lt;/b&gt;', $out );
			$this->assertStringContainsString( 'Title &amp; 8', $out );
			$this->assertSame( 4, substr_count( $out, '<a ' ) );
			$this->assertStringNotContainsString( 'fc-ticker-meta', $out );
			$this->assertStringNotContainsString( 'Preliminary', $out );
		}

		public function test_element_folder_has_no_http_or_credential_calls(): void {
			foreach ( (array) glob( self::item_dir() . '/*.php' ) as $file ) {
				$source = (string) file_get_contents( $file );
				$this->assertStringNotContainsString( 'wp_remote_', $source, (string) $file );
				$this->assertStringNotContainsString( 'wp_safe_remote_', $source, (string) $file );
				$this->assertStringNotContainsString( 'curl_', $source, (string) $file );
				$this->assertStringNotContainsString( 'api_key', $source, (string) $file );
			}
		}
	}
}
