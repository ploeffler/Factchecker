<?php
/**
 * Tests for P19-17 (#416 part C): the Customizer choice "FactChecker Post"
 * next to "Blog Posts" and the output of the FactChecker layout on single
 * posts through "blocksy:single:canvas:custom-output".
 */

namespace {
	require_once __DIR__ . '/Support/BlocksyPostStubs.php';
}

namespace Factchecker\Tests {

	use Factchecker\Frontend\BlocksyPost;
	use Factchecker\Frontend\TileRadio;
	use PHPUnit\Framework\TestCase;

	final class BlocksyPostTest extends TestCase {

		protected function setUp(): void {
			factchecker_test_reset();
			$GLOBALS['fc_theme_mods']       = array();
			$GLOBALS['fc_singular_type']    = 'post';
			$GLOBALS['fc_test_title']       = 'Ein Beitrag';
			$GLOBALS['fc_the_content']      = '<p>Bericht</p>';
			$GLOBALS['fc_the_author']       = 'Redaktion';
			$GLOBALS['fc_test_thumbnail']   = false;
			$GLOBALS['fc_home_feed_thumb']  = false;
			$GLOBALS['fc_home_feed_styles'] = array();
			$GLOBALS['fc_test_excerpt']   = '';
		}

		protected function tearDown(): void {
			unset(
				$GLOBALS['fc_theme_mods'],
				$GLOBALS['fc_singular_type'],
				$GLOBALS['fc_test_title'],
				$GLOBALS['fc_the_content'],
				$GLOBALS['fc_the_author'],
				$GLOBALS['fc_test_thumbnail'],
				$GLOBALS['fc_home_feed_thumb'],
				$GLOBALS['fc_home_feed_styles'],
				$GLOBALS['fc_test_excerpt']
			);
			factchecker_test_reset();
		}

		/**
		 * Stores the choice as the Customizer would.
		 */
		private function select( string $layout ): void {
			$GLOBALS['fc_theme_mods'][ BlocksyPost::LAYOUT ] = $layout;
		}

		private static function plugin_dir(): string {
			return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check';
		}

		public function test_hook_names_match_blocksy(): void {
			$this->assertSame( 'blocksy:single:canvas:custom-output', BlocksyPost::FILTER );
			$this->assertSame( 'blocksy:single:content:custom-output', BlocksyPost::CONTENT_FILTER );
		}

		public function test_register_wires_customizer_and_single_filter(): void {
			BlocksyPost::register();

			$this->assertArrayHasKey( 'customize_register', $GLOBALS['factchecker_test_filters'] );
			$this->assertArrayHasKey( 'customize_controls_enqueue_scripts', $GLOBALS['factchecker_test_filters'] );
			$this->assertArrayHasKey( BlocksyPost::FILTER, $GLOBALS['factchecker_test_filters'] );
			$this->assertContains( array( BlocksyPost::class, 'output' ), $GLOBALS['factchecker_test_filters'][ BlocksyPost::FILTER ] );
		}

		public function test_plugin_boot_registers_the_blocksy_post_class(): void {
			$plugin = (string) file_get_contents( self::plugin_dir() . '/src/Plugin.php' );
			$this->assertStringContainsString( 'Frontend\BlocksyPost::register();', $plugin );
		}

		public function test_blocksy_post_remains_the_default(): void {
			$this->assertSame( 'theme', BlocksyPost::layout() );
			$this->assertFalse( BlocksyPost::active() );
			$this->assertNull( BlocksyPost::output( null ) );
		}

		public function test_factchecker_layout_replaces_the_single_post(): void {
			$this->select( 'factchecker' );

			$html = BlocksyPost::output( null );

			$this->assertIsString( $html );
			$this->assertStringContainsString( '<div class="fc-single ct-container">', $html );
			$this->assertStringContainsString( '<h1 class="fc-single-post__title">Ein Beitrag</h1>', $html );
			$this->assertStringContainsString( '<div class="entry-content fc-single-post__content"><p>Bericht</p></div>', $html );
		}

		public function test_meta_line_shows_date_and_author(): void {
			$this->select( 'factchecker' );

			$html = BlocksyPost::output( null );

			$this->assertStringContainsString( 'class="fc-single-post__meta"', $html );
			$this->assertStringContainsString( 'fc-single-post__author">Redaktion', $html );
			$this->assertStringContainsString( '<time datetime="2026-12-23T10:00:00+00:00">', $html );
		}

		public function test_meta_line_leaves_out_an_empty_author(): void {
			$this->select( 'factchecker' );
			$GLOBALS['fc_the_author'] = '';

			$html = BlocksyPost::output( null );

			$this->assertIsString( $html );
			$this->assertStringNotContainsString( 'fc-single-post__author', $html );
		}

		public function test_header_puts_the_image_left_and_title_and_excerpt_right(): void {
			$this->select( 'factchecker' );
			$GLOBALS['fc_test_thumbnail'] = true;
			$GLOBALS['fc_test_excerpt']   = 'Kurzfassung';

			$html = BlocksyPost::output( null );

			$this->assertIsString( $html );
			$this->assertLessThan( strpos( $html, 'fc-single-post__text' ), strpos( $html, 'fc-single-post__media' ), 'the image comes first' );
			$this->assertStringContainsString( '<div class="fc-single-post__text">', $html );
			$this->assertStringContainsString( '<p class="fc-single-post__excerpt">Kurzfassung</p>', $html );
			$this->assertGreaterThan( strpos( $html, '</header>' ), strpos( $html, 'fc-single-post__content' ), 'the content stays below the header' );
		}

		public function test_featured_image_is_shown_when_the_post_has_one(): void {
			$this->select( 'factchecker' );
			$GLOBALS['fc_test_thumbnail'] = true;

			$html = BlocksyPost::output( null );

			$this->assertStringContainsString( '<figure class="fc-single-post__media">', $html );
			$this->assertStringContainsString( '<img src="https://example.test/bild.jpg"', $html );
		}

		public function test_layout_leaves_other_singular_views_alone(): void {
			$this->select( 'factchecker' );
			$GLOBALS['fc_singular_type'] = 'page';

			$this->assertNull( BlocksyPost::output( null ) );
		}

		public function test_output_of_another_filter_wins(): void {
			$this->select( 'factchecker' );

			$this->assertSame( '<p>content block</p>', BlocksyPost::output( '<p>content block</p>' ) );
		}

		public function test_empty_post_falls_back_to_the_theme(): void {
			$this->select( 'factchecker' );
			$GLOBALS['fc_test_title']  = '';
			$GLOBALS['fc_the_content'] = '';

			$this->assertNull( BlocksyPost::output( null ) );
		}

		public function test_sanitizer_keeps_known_values(): void {
			$this->assertSame( 'factchecker', BlocksyPost::sanitize_layout( 'factchecker' ) );
			$this->assertSame( 'theme', BlocksyPost::sanitize_layout( 'theme' ) );
			$this->assertSame( 'theme', BlocksyPost::sanitize_layout( 'blocksy' ) );
			$this->assertSame( 'theme', BlocksyPost::sanitize_layout( null ) );
		}

		public function test_customizer_adds_panel_section_setting_and_tile_control(): void {
			$manager = new \WP_Customize_Manager();
			BlocksyPost::customize( $manager );

			$this->assertArrayHasKey( BlocksyPost::PANEL, $manager->panels );
			$this->assertSame( 2, $manager->panels[ BlocksyPost::PANEL ]['priority'], 'same group as Blog Posts' );
			$this->assertArrayHasKey( BlocksyPost::SECTION, $manager->sections );
			$this->assertSame( BlocksyPost::PANEL, $manager->sections[ BlocksyPost::SECTION ]['panel'] );

			$this->assertSame( 'theme', $manager->settings[ BlocksyPost::LAYOUT ]['default'] );
			$this->assertSame( array( BlocksyPost::class, 'sanitize_layout' ), $manager->settings[ BlocksyPost::LAYOUT ]['sanitize_callback'] );
			$this->assertInstanceOf( TileRadio::class, $manager->controls[ BlocksyPost::LAYOUT ] );
		}

		public function test_choices_are_blocksy_and_factchecker_with_preview_files(): void {
			$choices = BlocksyPost::choices();

			$this->assertSame( array( 'theme', 'factchecker' ), array_keys( $choices ) );
			$this->assertSame( 'Blocksy Post', $choices['theme']['title'] );
			$this->assertSame( 'FactChecker Post', $choices['factchecker']['title'] );
			$this->assertStringEndsWith( 'assets/single-post-blocksy.svg', $choices['theme']['src'] );
			$this->assertStringEndsWith( 'assets/single-post-factchecker.svg', $choices['factchecker']['src'] );
			$this->assertFileExists( self::plugin_dir() . '/assets/single-post-blocksy.svg' );
			$this->assertFileExists( self::plugin_dir() . '/assets/single-post-factchecker.svg' );
		}

		public function test_tile_control_renders_the_selected_choice(): void {
			$manager = new \WP_Customize_Manager();
			$control = new TileRadio(
				$manager,
				BlocksyPost::LAYOUT,
				array(
					'label'   => 'Single Post',
					'value'   => 'factchecker',
					'choices' => BlocksyPost::choices(),
				)
			);

			ob_start();
			$control->render_content();
			$html = (string) ob_get_clean();

			$this->assertSame( 2, substr_count( $html, 'class="fc-tile"' ) );
			$this->assertMatchesRegularExpression( '/value="factchecker"[^>]*checked="checked"/', $html );
			$this->assertSame( 1, substr_count( $html, 'checked="checked"' ) );
			$this->assertStringContainsString( 'single-post-factchecker.svg', $html );
		}

		public function test_tiles_share_the_control_name_so_the_customizer_links_them(): void {
			$manager = new \WP_Customize_Manager();
			$control = new TileRadio(
				$manager,
				BlocksyPost::LAYOUT,
				array(
					'label'   => 'Single Post',
					'value'   => 'theme',
					'choices' => BlocksyPost::choices(),
				)
			);

			ob_start();
			$control->render_content();
			$html = (string) ob_get_clean();

			$this->assertSame( 2, substr_count( $html, 'name="' . BlocksyPost::LAYOUT . '"' ) );
			$this->assertMatchesRegularExpression( '/<input[^>]*name="factchecker_post_layout"[^>]*value="theme"/', $html );
			$this->assertMatchesRegularExpression( '/<input[^>]*name="factchecker_post_layout"[^>]*value="factchecker"/', $html );
		}

		public function test_stylesheet_for_the_tiles_is_enqueued(): void {
			BlocksyPost::styles();

			$this->assertContains( BlocksyPost::STYLE, $GLOBALS['fc_home_feed_styles'] );
			$this->assertFileExists( self::plugin_dir() . '/assets/customizer.css' );
		}

		public function test_hooks_are_checked_and_documented(): void {
			$source = (string) file_get_contents( self::plugin_dir() . '/src/Frontend/BlocksyPost.php' );
			$this->assertStringContainsString( BlocksyPost::FILTER, $source );
			$this->assertStringContainsString( BlocksyPost::CONTENT_FILTER, $source );

			$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/blocksy-einzelseite.md' );
			$this->assertStringContainsString( BlocksyPost::FILTER, $doc );
			$this->assertStringContainsString( BlocksyPost::CONTENT_FILTER, $doc );
			$this->assertStringContainsString( '2.1.66', $doc );
			$this->assertStringContainsString( '2.1.47', $doc );
			$this->assertStringContainsString( "is_singular( 'post' )", $doc );
		}
	}
}
