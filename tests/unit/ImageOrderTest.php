<?php
use Factchecker\Publish\Images;
use PHPUnit\Framework\TestCase;

final class ImageOrderTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	protected function tearDown(): void {
		factchecker_test_reset();
	}

	public function test_commons_first_is_the_default_order(): void {
		$all = array( 'source' => true, 'commons' => true, 'ai' => true );
		$this->assertSame( array( 'source', 'commons', 'ai' ), Images::order( 'source_ai', $all ) );
	}

	public function test_ai_first_puts_the_ai_image_before_commons(): void {
		$all = array( 'source' => true, 'commons' => true, 'ai' => true );
		$this->assertSame( array( 'source', 'ai', 'commons' ), Images::order( 'ai_first', $all ) );
	}

	public function test_ai_first_without_ai_falls_back_to_commons(): void {
		$this->assertSame( array( 'commons' ), Images::order( 'ai_first', array( 'source' => false, 'commons' => true, 'ai' => false ) ) );
	}

	public function test_minimum_relevance_is_set(): void {
		$this->assertSame( 20, \Factchecker\Publish\Image\Commons::MIN_SCORE );
	}

	public function test_the_focus_image_comes_after_the_ai_image_and_before_the_default(): void {
		$all = array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true );
		$this->assertSame( array( 'source', 'commons', 'ai', 'focus' ), Images::order( 'source_ai', $all ) );
		$this->assertSame( array( 'source', 'ai', 'commons', 'focus' ), Images::order( 'ai_first', $all ) );
		$this->assertSame( array( 'focus' ), Images::order( 'source_ai', array( 'focus' => true ) ), 'the topic image is a stage of its own' );
		$this->assertSame( 'focus', Images::plan( 'source_ai', false, false, true, false, false, true ), 'instead of the default image' );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, false, true, false, false, false ) );
		$this->assertSame( 'focus', Images::plan( 'source_ai', false, false, false, false, false, true ), 'the topic image needs no default image' );
		$this->assertSame( 'none', Images::plan( 'source_ai', false, false, false, false, false, false ) );
		$this->assertSame( array( 'source' ), Images::order( 'source', $all ), 'the preset "source only" leaves the focus stage out' );
	}

	public function test_a_sensitive_topic_never_runs_the_focus_stage(): void {
		$this->assertSame( array(), Images::order( 'source_ai', array( 'commons' => true, 'ai' => true, 'focus' => true ), true ) );
		$this->assertSame( array( 'source' ), Images::order( 'source_ai', array( 'source' => true, 'focus' => true ), true ) );
		$this->assertSame( 'default', Images::plan( 'source_ai', false, false, true, false, true, true ) );
		$this->assertSame( 'source', Images::plan( 'source_ai', true, false, true, false, true, true ) );
	}

	public function test_the_stored_list_decides_the_order(): void {
		update_option( Images::STAGES_OPTION, array( 'focus' => true, 'ai' => true, 'source' => true, 'commons' => true ) );
		$all = array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true );
		$this->assertSame( array( 'focus', 'ai', 'source', 'commons' ), Images::order( 'source_ai', $all ), 'the list is the only truth' );
		$this->assertSame( 'focus', Images::plan( 'source_ai', true, true, true, true, false, true ) );
	}

	public function test_a_stage_that_is_off_leaves_the_list(): void {
		update_option( Images::STAGES_OPTION, array( 'commons' => false, 'source' => true, 'ai' => true, 'focus' => true ) );
		$this->assertSame( array( 'source', 'ai' ), Images::order( 'source_ai', array( 'source' => true, 'commons' => true, 'ai' => true ) ) );
		$this->assertSame( array( 'source', 'ai', 'focus' ), Images::order( 'source_ai', array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) ) );
	}

	public function test_unknown_stages_are_dropped_when_read(): void {
		update_option( Images::STAGES_OPTION, array( 'default' => true, 'source' => true, 'nonsense' => true, 0 => 'ai' ) );
		$this->assertSame( array( 'source' => true, 'commons' => false, 'ai' => false, 'focus' => true ), Images::stages() );
		$this->assertSame( array( 'source', 'focus' ), Images::sequence() );
	}

	public function test_the_preview_shows_the_chain_with_the_default_image_last(): void {
		$this->assertSame( '1. Source image → 2. Wikimedia Commons → 3. AI image → 4. Focus image → 5. Default image', Images::preview() );
		update_option( Images::STAGES_OPTION, array( 'focus' => true, 'source' => true, 'commons' => false, 'ai' => false ) );
		$this->assertSame( '1. Focus image → 2. Source image → 3. Default image', Images::preview() );
		$this->assertSame( 'No featured images.', Images::preview( 'off' ) );
	}

	public function test_a_list_that_differs_from_the_preset_is_an_own_list(): void {
		$this->assertFalse( Images::own_list(), 'nothing stored, the preset is the list' );
		update_option( Images::MODE_OPTION, 'ai_first' );
		update_option( Images::STAGES_OPTION, Images::presets()['ai_first'] );
		$this->assertFalse( Images::own_list(), 'same order, same switches' );
		$this->assertTrue( Images::own_list( 'source_ai' ), 'the same list is no preset of the other mode' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => false ) );
		$this->assertTrue( Images::own_list( 'source_ai' ), 'same order, but the focus stage is off' );
		update_option( Images::STAGES_OPTION, array( 'commons' => true, 'source' => true, 'ai' => true, 'focus' => true ) );
		$this->assertTrue( Images::own_list( 'source_ai' ), 'same switches, but another order' );
	}

	public function test_the_preset_without_images_switches_the_list_off(): void {
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) );
		$this->assertSame( array(), Images::sequence( 'off' ) );
		$this->assertSame( 'none', Images::plan( 'off', true, true, true, true ) );
	}

	public function test_the_migration_keeps_the_chain_of_1_18(): void {
		update_option( Images::MODE_OPTION, 'ai_first' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true ) );
		Images::migrate();
		$this->assertSame(
			array( 'source' => true, 'ai' => true, 'commons' => true, 'focus' => true ),
			get_option( Images::STAGES_OPTION ),
			'the AI image moves before Commons, the focus stage joins'
		);
		$all = array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true );
		$this->assertSame( array( 'source', 'ai', 'commons', 'focus' ), Images::order( 'ai_first', $all ), 'the same chain as before' );
		$this->assertSame( '1', get_option( Images::MIGRATED_OPTION ) );
	}

	public function test_the_migration_runs_once_and_keeps_a_later_order(): void {
		update_option( Images::MODE_OPTION, 'ai_first' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true ) );
		Images::migrate();
		$sorted = array( 'commons' => true, 'ai' => true, 'source' => true, 'focus' => false );
		update_option( Images::STAGES_OPTION, $sorted );
		Images::migrate();
		$this->assertSame( $sorted, get_option( Images::STAGES_OPTION ), 'a chain the user sorted later stays' );
	}

	public function test_the_migration_leaves_a_site_without_stages_alone(): void {
		Images::migrate();
		$this->assertFalse( get_option( Images::STAGES_OPTION, false ), 'nothing stored, the presets keep working' );
		$this->assertSame( '1', get_option( Images::MIGRATED_OPTION ) );
	}
}
