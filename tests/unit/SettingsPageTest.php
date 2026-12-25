<?php
use Factchecker\Admin\SettingsPage;
use Factchecker\Display\EventList;
use Factchecker\Breaking\Detector;
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class SettingsPageTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
		if ( ! function_exists( 'checked' ) ) {
			eval( 'function checked( $a, $b = true, $echo = true ) { return (string) $a === (string) $b ? " checked=\"checked\"" : ""; }' );
		}
	}

	public function test_the_three_modes_are_offered_and_saved(): void {
		$this->assertSame( array( 'list', 'default', 'none' ), array_keys( Images::modes() ) );
		$src = $this->settings_source();
		$this->assertMatchesRegularExpression( '/register_setting\(.*?Images::MODE_OPTION/s', $src );
		$this->assertStringContainsString( 'Images::modes()', $src );
		$this->assertMatchesRegularExpression( "/'default'\\s+=> 'list'/", $src, 'the default mode is the list' );
	}

	public function test_the_stage_list_follows_the_stored_order_and_the_default_image_stays_last(): void {
		update_option( Images::STAGES_OPTION, array( 'ai' => true, 'source' => true, 'commons' => false, 'focus' => false ) );
		$html = $this->stages_html();
		$this->assertStringContainsString( 'id="fc-image-stages"', $html, 'the sortable list' );
		$this->assertStringContainsString( 'fc-stage-up', $html );
		$this->assertStringContainsString( 'fc-stage-down', $html );
		$this->assertLessThan( (int) strpos( $html, 'data-stage="source"' ), (int) strpos( $html, 'data-stage="ai"' ), 'the stored order decides' );
		$this->assertGreaterThan( (int) strrpos( $html, 'data-stage="' ), (int) strpos( $html, 'fc-stage-fixed' ), 'the default image is the last row' );
		$this->assertStringContainsString( 'checked disabled', $html, 'the default image cannot be switched off' );
		$this->assertStringContainsString( 'name="' . Images::STAGES_OPTION . '[ai]"', $html );
	}

	public function test_the_stage_list_shows_the_chain_as_preview(): void {
		$html = $this->stages_html();
		$this->assertStringContainsString( 'fc-stage-preview', $html );
		$this->assertStringContainsString( esc_html( Images::preview() ), $html );
		$this->assertStringContainsString( 'Default image', $html );
	}

	public function test_the_stage_list_is_registered_and_saved_as_booleans(): void {
		$this->assertSame(
			array(
				'source'  => true,
				'commons' => false,
			),
			SettingsPage::sanitize_stages(
				array(
					'source'  => '1',
					'commons' => '0',
				)
			)
		);
		$this->assertSame( array(), SettingsPage::sanitize_stages( 'not an array' ) );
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
			'the focus stage has no checkbox in an old form and follows the preset'
		);
	}

	public function test_the_submitted_order_counts_and_unknown_stages_are_dropped(): void {
		$this->assertSame(
			array(
				'ai'      => true,
				'source'  => true,
				'commons' => false,
			),
			SettingsPage::sanitize_stages(
				array(
					'ai'      => '1',
					'source'  => '1',
					'commons' => '0',
				)
			),
			'the order of the form is the order of the chain'
		);
		$this->assertSame(
			array( 'source' => true ),
			SettingsPage::sanitize_stages(
				array(
					'default' => '1',
					'unknown' => '1',
					'source'  => '1',
				)
			),
			'only known stages; the default image is no stage of the list'
		);
	}

	public function test_violence_keeps_the_ai_stage_off(): void {
		$this->assertSame( array( 'source' ), Images::order( 'list', array( 'source' => true, 'commons' => true, 'ai' => true ), true ) );
		$this->assertSame( array(), Images::order( 'list', array( 'commons' => true, 'ai' => true ), true ) );
		$this->assertSame( 'default', Images::plan( 'list', false, true, true, true, true ) );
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

	public function test_the_list_no_longer_shows_a_preset_note(): void {
		$html = $this->stages_html();
		$this->assertStringContainsString( 'id="fc-image-stages"', $html );
		$this->assertStringNotContainsString( 'fc-image-state', $html, 'the note of 2.0.1 is gone' );
		$this->assertStringNotContainsString( 'The list counts', $html );
		$src = $this->settings_source();
		$this->assertStringNotContainsString( 'own_list', $src );
		$this->assertStringNotContainsString( 'Images::presets()', $src );
		$this->assertStringNotContainsString( 'imagePresets', $src );
	}

	public function test_the_modes_name_the_three_choices(): void {
		$modes = Images::modes();
		$this->assertSame( 'as in the list', $modes['list'] );
		$this->assertSame( 'always the default image', $modes['default'] );
		$this->assertSame( 'no featured image', $modes['none'] );
	}

	public function test_the_list_has_no_preset_comparison_in_the_browser(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/assets/admin-settings.js' );
		$this->assertStringContainsString( 'fc-image-stages', $js );
		$this->assertStringNotContainsString( 'fc-image-state', $js );
		$this->assertStringNotContainsString( 'cfg.imagePresets', $js );
	}

	public function test_the_breaking_tab_offers_all_word_lists(): void {
		$this->assertSame(
			array( 'marked_words', 'death_words', 'serious_words', 'office_words', 'prominent_words', 'office_change_words', 'urgent_words' ),
			array_keys( SettingsPage::breaking_texts() )
		);
		$this->assertStringContainsString( 'verstorben', SettingsPage::breaking_texts()['death_words'][1] );
		$this->assertStringContainsString( 'Schauspieler', SettingsPage::breaking_texts()['prominent_words'][1] );
	}

	public function test_breaking_word_lists_are_saved_and_missing_ones_keep_the_defaults(): void {
		if ( ! function_exists( 'sanitize_textarea_field' ) ) {
			eval( 'function sanitize_textarea_field( $v ) { return trim( strip_tags( (string) $v ) ); }' );
		}
		$saved = SettingsPage::sanitize_breaking(
			array(
				'enabled'             => '1',
				'death_words'         => "Tote*\nverstorben",
				'prominent_words'     => "Schauspieler*\nSänger*",
				'office_change_words' => 'gestorben',
				'urgent_words'        => '',
			)
		);
		$this->assertSame( "Tote*\nverstorben", $saved['death_words'] );
		$this->assertSame( "Schauspieler*\nSänger*", $saved['prominent_words'] );
		$this->assertSame( 'gestorben', $saved['office_change_words'] );
		$this->assertSame( '', $saved['urgent_words'], 'an empty list is kept: it turns the rule off' );
		$this->assertSame( Detector::DEFAULT_MARKED, $saved['marked_words'], 'a field missing from the form keeps the default' );
		$this->assertArrayNotHasKey( 'breaking_sources', $saved );
	}

	public function test_the_small_image_switch_is_off_by_default_and_sits_in_the_focus_tab(): void {
		$switches = SettingsPage::switches();
		$this->assertArrayHasKey( EventList::IMAGES_OPTION, $switches );
		$this->assertFalse( $switches[ EventList::IMAGES_OPTION ][0], 'the small images are off by default' );
		$this->assertArrayHasKey( EventList::IMAGES_OPTION, SettingsPage::info(), 'the switch has a help text' );

		$method = new \ReflectionMethod( SettingsPage::class, 'tab_of' );
		$method->setAccessible( true );
		$this->assertSame( 'focus', $method->invoke( null, EventList::IMAGES_OPTION ) );
		$this->assertStringContainsString( 'switch_row( EventList::IMAGES_OPTION', $this->settings_source(), 'the switch is drawn on the focus tab' );
	}

	private function stages_html(): string {
		$method = new \ReflectionMethod( SettingsPage::class, 'stages_row' );
		$method->setAccessible( true );
		ob_start();
		$method->invoke( null );
		return (string) ob_get_clean();
	}

	private function settings_source(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Admin/SettingsPage.php' );
	}
}
