<?php
use Factchecker\Admin\SettingsPage;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class SettingsPageTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	public function test_the_four_presets_are_still_offered_and_saved(): void {
		$this->assertSame( array( 'ai_first', 'source_ai', 'source', 'off' ), array_keys( Images::modes() ) );
		$src = $this->settings_source();
		$this->assertMatchesRegularExpression( '/register_setting\(.*?Images::MODE_OPTION/s', $src );
		$this->assertStringContainsString( 'Images::modes()', $src );
	}

	public function test_stage_checkboxes_are_shown_in_the_fixed_order(): void {
		$row = $this->stages_row_source();
		$source  = strpos( $row, "'source'" );
		$commons = strpos( $row, "'commons'" );
		$ai      = strpos( $row, "'ai'" );
		$this->assertNotFalse( $source );
		$this->assertNotFalse( $commons );
		$this->assertNotFalse( $ai );
		$this->assertLessThan( $commons, $source, 'source image first' );
		$this->assertLessThan( $ai, $commons, 'Commons before the AI scene' );
		$this->assertStringContainsString( '1. Image of a source (only with approved image rights)', $row );
		$this->assertStringContainsString( '2. Free image from Wikimedia Commons', $row );
		$this->assertStringContainsString( '3. AI scene', $row );
		$this->assertStringContainsString( '4. Default image (always at the end)', $row );
		$this->assertStringContainsString( 'Images::STAGES_OPTION', $row );
		$this->assertStringContainsString( 'checked disabled', $row, 'the default image is always the last stage' );
	}

	public function test_stage_checkboxes_are_registered_and_saved_as_booleans(): void {
		$this->assertSame(
			array(
				'source'  => true,
				'commons' => false,
				'ai'      => false,
			),
			SettingsPage::sanitize_stages(
				array(
					'source'  => '1',
					'commons' => '0',
				)
			)
		);
		$this->assertSame(
			array(
				'source'  => false,
				'commons' => false,
				'ai'      => false,
			),
			SettingsPage::sanitize_stages( 'not an array' )
		);
		$saved = SettingsPage::sanitize_stages(
			array(
				'source'  => '1',
				'commons' => '1',
				'ai'      => '0',
			)
		);
		update_option( Images::STAGES_OPTION, $saved );
		$this->assertSame(
			array(
				'source'  => true,
				'commons' => true,
				'ai'      => false,
				'focus'   => true,
			),
			Images::stages(),
			'the focus stage has no checkbox yet and follows the preset'
		);
	}

	public function test_violence_keeps_the_ai_stage_off(): void {
		$this->assertSame( array( 'source' ), Images::order( 'source_ai', array( 'source' => true, 'commons' => true, 'ai' => true ), true ) );
		$this->assertSame( array(), Images::order( 'source_ai', array( 'commons' => true, 'ai' => true ), true ) );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, true, true, true, true ) );
		$this->assertStringContainsString( 'violence', SettingsPage::info()[ Images::STAGES_OPTION ][0] );
	}

	public function test_the_stage_option_is_registered_with_the_settings_api(): void {
		$GLOBALS['fc_registered_settings'] = array();
		if ( ! function_exists( 'register_setting' ) ) {
			eval( 'function register_setting( $group, $option, $args = array() ) { $GLOBALS["fc_registered_settings"][ $option ] = $args; }' );
		}
		SettingsPage::settings();
		$this->assertArrayHasKey( Images::STAGES_OPTION, $GLOBALS['fc_registered_settings'] );
		$this->assertSame( array( SettingsPage::class, 'sanitize_stages' ), $GLOBALS['fc_registered_settings'][ Images::STAGES_OPTION ]['sanitize_callback'] );
		$this->assertArrayHasKey( Images::MODE_OPTION, $GLOBALS['fc_registered_settings'] );
	}

	private function stages_row_source(): string {
		$src   = $this->settings_source();
		$start = strpos( $src, 'private static function stages_row' );
		$this->assertNotFalse( $start );
		$end = strpos( $src, 'private static function tab_images', $start );
		$this->assertNotFalse( $end );
		return substr( $src, $start, $end - $start );
	}

	private function settings_source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
	}
}
