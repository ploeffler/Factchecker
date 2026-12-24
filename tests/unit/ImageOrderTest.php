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

	public function test_exactly_three_modes_are_offered(): void {
		$this->assertSame( array( 'list', 'default', 'none' ), array_keys( Images::modes() ) );
	}

	public function test_the_list_mode_runs_the_stored_order(): void {
		update_option( Images::STAGES_OPTION, array( 'focus' => true, 'ai' => true, 'source' => true, 'commons' => true ) );
		$all = array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true );
		$this->assertSame( array( 'focus', 'ai', 'source', 'commons' ), Images::order( 'list', $all ), 'the list is the only truth' );
		$this->assertSame( 'focus', Images::plan( 'list', true, true, true, true, false, true ) );
	}

	public function test_a_stage_that_is_off_leaves_the_list(): void {
		update_option( Images::STAGES_OPTION, array( 'commons' => false, 'source' => true, 'ai' => true, 'focus' => true ) );
		$this->assertSame( array( 'source', 'ai' ), Images::order( 'list', array( 'source' => true, 'commons' => true, 'ai' => true ) ) );
		$this->assertSame( array( 'source', 'ai', 'focus' ), Images::order( 'list', array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) ) );
	}

	public function test_without_a_stored_list_every_stage_runs_in_the_default_order(): void {
		$this->assertSame( array( 'source', 'commons', 'ai', 'focus' ), Images::sequence() );
		$this->assertSame( Images::default_stages(), Images::stages() );
		$this->assertSame( array( 'source', 'commons', 'ai', 'focus' ), Images::order( 'list', array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) ) );
	}

	public function test_the_default_mode_always_uses_the_default_image(): void {
		$this->assertSame( array(), Images::order( 'default', array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) ) );
		$this->assertSame( 'default', Images::plan( 'default', true, true, true, true, false, true ) );
		$this->assertSame( 'none', Images::plan( 'default', true, true, false, true ), 'without a default image there is none' );
		$this->assertSame( '1. Default image', Images::preview( 'default' ) );
	}

	public function test_the_none_mode_adds_no_image(): void {
		$this->assertSame( array(), Images::sequence( 'none' ) );
		$this->assertSame( array(), Images::order( 'none', array( 'source' => true, 'commons' => true, 'ai' => true, 'focus' => true ) ) );
		$this->assertSame( 'none', Images::plan( 'none', true, true, true, true ) );
		$this->assertSame( 'No featured images.', Images::preview( 'none' ) );
	}

	public function test_a_sensitive_topic_only_runs_the_source_stage(): void {
		$this->assertSame( array(), Images::order( 'list', array( 'commons' => true, 'ai' => true, 'focus' => true ), true ) );
		$this->assertSame( array( 'source' ), Images::order( 'list', array( 'source' => true, 'focus' => true ), true ) );
		$this->assertSame( 'default', Images::plan( 'list', false, false, true, false, true, true ) );
		$this->assertSame( 'source', Images::plan( 'list', true, false, true, false, true, true ) );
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
	}

	public function test_the_migration_turns_a_source_list_into_the_list_mode(): void {
		update_option( Images::MODE_OPTION, 'source_ai' );
		Images::migrate_modes();
		$this->assertSame( 'list', get_option( Images::MODE_OPTION ) );
		$this->assertSame( 'source_ai', get_option( Images::MODE_LEGACY_OPTION ), 'the old preset stays for a rollback' );
		$this->assertSame( Images::default_stages(), get_option( Images::STAGES_OPTION ), 'the list is saved before the mode changes' );
		$this->assertSame( '1', get_option( Images::MODES_MIGRATED_OPTION ) );
	}

	public function test_the_migration_keeps_the_ai_first_order_in_the_list(): void {
		update_option( Images::MODE_OPTION, 'ai_first' );
		Images::migrate_modes();
		$this->assertSame( array( 'source' => true, 'ai' => true, 'commons' => true, 'focus' => true ), get_option( Images::STAGES_OPTION ) );
		$this->assertSame( 'source', Images::plan( 'list', true, true, true, true, false, true ), 'same image as before' );
	}

	public function test_the_migration_keeps_the_source_only_preset_as_list(): void {
		update_option( Images::MODE_OPTION, 'source' );
		Images::migrate_modes();
		$this->assertSame( 'list', get_option( Images::MODE_OPTION ) );
		$this->assertSame( array( 'source' => true, 'commons' => false, 'ai' => false, 'focus' => false ), get_option( Images::STAGES_OPTION ) );
		$this->assertSame( 'default', Images::plan( 'list', false, true, true, true ), 'Commons and AI stay off' );
	}

	public function test_the_migration_turns_the_off_preset_into_the_none_mode(): void {
		$list = array( 'focus' => true, 'source' => true, 'commons' => false, 'ai' => false );
		update_option( Images::MODE_OPTION, 'off' );
		update_option( Images::STAGES_OPTION, $list );
		Images::migrate_modes();
		$this->assertSame( 'none', get_option( Images::MODE_OPTION ) );
		$this->assertSame( $list, get_option( Images::STAGES_OPTION ), 'the list stays' );
		$this->assertSame( 'off', get_option( Images::MODE_LEGACY_OPTION ) );
	}

	public function test_the_migration_leaves_a_stored_list_untouched(): void {
		$list = array( 'commons' => true, 'source' => true, 'ai' => false, 'focus' => true );
		update_option( Images::MODE_OPTION, 'ai_first' );
		update_option( Images::STAGES_OPTION, $list );
		Images::migrate_modes();
		$this->assertSame( 'list', get_option( Images::MODE_OPTION ) );
		$this->assertSame( $list, get_option( Images::STAGES_OPTION ) );
	}

	public function test_the_migration_runs_once(): void {
		update_option( Images::MODE_OPTION, 'source_ai' );
		Images::migrate_modes();
		update_option( Images::MODE_OPTION, 'default' );
		Images::migrate_modes();
		$this->assertSame( 'default', get_option( Images::MODE_OPTION ), 'a later choice stays' );
		$this->assertSame( 'source_ai', get_option( Images::MODE_LEGACY_OPTION ) );
	}

	public function test_the_migration_handles_a_site_without_a_mode(): void {
		Images::migrate_modes();
		$this->assertSame( 'list', get_option( Images::MODE_OPTION ) );
		$this->assertSame( '1', get_option( Images::MODES_MIGRATED_OPTION ) );
	}

	public function test_the_migration_leaves_a_new_mode_alone(): void {
		update_option( Images::MODE_OPTION, 'none' );
		Images::migrate_modes();
		$this->assertSame( 'none', get_option( Images::MODE_OPTION ) );
		$this->assertSame( '1', get_option( Images::MODES_MIGRATED_OPTION ) );
	}

	public function test_the_migration_of_1_18_moves_the_ai_image_before_commons(): void {
		update_option( Images::MODE_OPTION, 'ai_first' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true ) );
		Images::migrate();
		$this->assertSame(
			array( 'source' => true, 'ai' => true, 'commons' => true, 'focus' => true ),
			get_option( Images::STAGES_OPTION ),
			'the AI image moves before Commons, the focus stage joins'
		);
		$this->assertSame( array( 'source', 'ai', 'commons', 'focus' ), Images::order( 'list', Images::default_stages() ), 'the same chain as before' );
		$this->assertSame( '1', get_option( Images::MIGRATED_OPTION ) );
	}

	public function test_the_migration_of_1_18_runs_once_and_keeps_a_later_order(): void {
		update_option( Images::MODE_OPTION, 'ai_first' );
		update_option( Images::STAGES_OPTION, array( 'source' => true, 'commons' => true, 'ai' => true ) );
		Images::migrate();
		$sorted = array( 'commons' => true, 'ai' => true, 'source' => true, 'focus' => false );
		update_option( Images::STAGES_OPTION, $sorted );
		Images::migrate();
		$this->assertSame( $sorted, get_option( Images::STAGES_OPTION ), 'a chain the user sorted later stays' );
	}

	public function test_the_migration_of_1_18_leaves_a_site_without_stages_alone(): void {
		Images::migrate();
		$this->assertFalse( get_option( Images::STAGES_OPTION, false ), 'nothing stored, the default list applies' );
		$this->assertSame( '1', get_option( Images::MIGRATED_OPTION ) );
	}
}
