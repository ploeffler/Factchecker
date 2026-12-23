<?php
/**
 * Tests for P19-18 (#416 part B): the header builder scaffold registers the
 * plugin's element folder through "blocksy:header:items-paths" and keeps the
 * paths of other plugins.
 */

namespace Factchecker\Tests;

use Factchecker\Frontend\BlocksyHeader;
use PHPUnit\Framework\TestCase;

final class BlocksyHeaderTest extends TestCase {

	protected function setUp(): void {
		factchecker_test_reset();
	}

	protected function tearDown(): void {
		factchecker_test_reset();
	}

	private static function plugin_dir(): string {
		return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check';
	}

	public function test_filter_name_matches_blocksy(): void {
		$this->assertSame( 'blocksy:header:items-paths', BlocksyHeader::FILTER );
	}

	public function test_register_wires_the_items_paths_filter(): void {
		BlocksyHeader::register();

		$this->assertArrayHasKey( BlocksyHeader::FILTER, $GLOBALS['factchecker_test_filters'] );
		$this->assertContains( array( BlocksyHeader::class, 'paths' ), $GLOBALS['factchecker_test_filters'][ BlocksyHeader::FILTER ] );
	}

	public function test_paths_adds_the_plugin_element_folder(): void {
		$paths = BlocksyHeader::paths( array( '/theme/inc/panel-builder/header' ) );

		$this->assertSame(
			array( '/theme/inc/panel-builder/header', BlocksyHeader::items_root() ),
			$paths
		);
	}

	public function test_paths_keeps_foreign_paths_and_their_order(): void {
		$paths = BlocksyHeader::paths(
			array(
				'/theme/inc/panel-builder/header',
				'/other-plugin/header-items',
			)
		);

		$this->assertSame( '/theme/inc/panel-builder/header', $paths[0] );
		$this->assertSame( '/other-plugin/header-items', $paths[1] );
		$this->assertSame( BlocksyHeader::items_root(), $paths[2] );
	}

	public function test_paths_does_not_add_the_folder_twice(): void {
		$paths = array( BlocksyHeader::items_root() );

		$this->assertSame( $paths, BlocksyHeader::paths( $paths ) );
	}

	public function test_paths_leaves_other_types_untouched(): void {
		$this->assertSame( '', BlocksyHeader::paths( '' ) );
		$this->assertNull( BlocksyHeader::paths( null ) );
		$this->assertSame( 'foreign', BlocksyHeader::paths( 'foreign' ) );
	}

	public function test_element_folder_is_in_frontend_and_readable(): void {
		$this->assertSame(
			self::plugin_dir() . '/src/Frontend/HeaderItems',
			BlocksyHeader::items_root()
		);
		$this->assertDirectoryExists( BlocksyHeader::items_root() );
		$this->assertDirectoryIsReadable( BlocksyHeader::items_root() );
	}

	public function test_plugin_boot_registers_the_header_class(): void {
		$plugin = (string) file_get_contents( self::plugin_dir() . '/src/Plugin.php' );

		$this->assertStringContainsString( 'Frontend\BlocksyHeader::register();', $plugin );
	}

	public function test_filter_result_contains_the_folder_after_register(): void {
		BlocksyHeader::register();

		$paths = apply_filters( BlocksyHeader::FILTER, array( '/theme/inc/panel-builder/header' ) );

		$this->assertSame(
			array( '/theme/inc/panel-builder/header', BlocksyHeader::items_root() ),
			$paths
		);
	}
}
