<?php
/**
 * Tests for P19-16 (#416 part B): the Customizer choice "FactChecker Start
 * Page" next to "Blog Posts" and the output of the feed on the Blocksy start
 * page through "blocksy:posts-listing:canvas:custom-output".
 */

namespace {
	require_once __DIR__ . '/Support/BlocksyHomeStubs.php';
}

namespace Factchecker\Tests {

	use Factchecker\Display\HomeFeed;
	use Factchecker\Frontend\BlocksyHome;
	use Factchecker\Frontend\BlocksyPost;
	use Factchecker\Frontend\TileRadio;
	use PHPUnit\Framework\TestCase;

	final class BlocksyHomeTest extends TestCase {

		protected function setUp(): void {
			factchecker_test_reset();
			HomeFeed::reset();
			$this->front_page( true );
			$GLOBALS['fc_theme_mods']         = array();
			$GLOBALS['fc_home_feed_posts']    = array( new \WP_Post( 1 ), new \WP_Post( 2 ), new \WP_Post( 3 ) );
			$GLOBALS['fc_test_title']         = 'Titel';
			$GLOBALS['fc_test_excerpt']       = 'Teaser';
			$GLOBALS['fc_test_thumbnail']     = true;
			$GLOBALS['fc_home_feed_thumb']    = true;
			$GLOBALS['fc_home_feed_titles']   = array();
			$GLOBALS['fc_home_feed_excerpts'] = array();
			$GLOBALS['fc_home_feed_styles']   = array();
		}

		protected function tearDown(): void {
			HomeFeed::reset();
			unset(
				$GLOBALS['fc_front_page'],
				$GLOBALS['fc_dedupe_front_page'],
				$GLOBALS['fc_theme_mods'],
				$GLOBALS['fc_home_feed_posts'],
				$GLOBALS['fc_test_title'],
				$GLOBALS['fc_test_excerpt'],
				$GLOBALS['fc_test_thumbnail'],
				$GLOBALS['fc_home_feed_thumb'],
				$GLOBALS['fc_home_feed_titles'],
				$GLOBALS['fc_home_feed_excerpts'],
				$GLOBALS['fc_home_feed_styles'],
				$GLOBALS['fc_attachments']
			);
			factchecker_test_reset();
		}

		/**
		 * Sets the stand-in of is_front_page(); both stubs used in the suite read it.
		 */
		private function front_page( bool $front ): void {
			$GLOBALS['fc_front_page']        = $front;
			$GLOBALS['fc_dedupe_front_page'] = $front;
		}

		/**
		 * Stores the choice as the Customizer would.
		 */
		private function select( string $layout, string $auto = '1' ): void {
			$GLOBALS['fc_theme_mods'][ BlocksyHome::LAYOUT ] = $layout;
			$GLOBALS['fc_theme_mods'][ BlocksyHome::AUTO ]   = $auto;
		}

		private static function plugin_dir(): string {
			return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check';
		}

		public function test_register_wires_customizer_and_canvas_filter(): void {
			BlocksyHome::register();

			$this->assertArrayHasKey( 'customize_register', $GLOBALS['factchecker_test_filters'] );
			$this->assertArrayHasKey( 'customize_controls_enqueue_scripts', $GLOBALS['factchecker_test_filters'] );
			$this->assertArrayHasKey( BlocksyHome::FILTER, $GLOBALS['factchecker_test_filters'] );
			$this->assertContains( array( BlocksyHome::class, 'output' ), $GLOBALS['factchecker_test_filters'][ BlocksyHome::FILTER ] );
		}

		public function test_registered_filter_replaces_the_listing_on_the_front_page(): void {
			BlocksyHome::register();
			$this->select( 'feed' );

			$html = apply_filters( BlocksyHome::FILTER, null );

			$this->assertIsString( $html );
			$this->assertStringContainsString( 'class="fc-home-feed ct-container"', $html );
		}

		public function test_plugin_boot_registers_the_blocksy_home_class(): void {
			$plugin = (string) file_get_contents( self::plugin_dir() . '/src/Plugin.php' );
			$this->assertStringContainsString( 'Frontend\BlocksyHome::register();', $plugin );
		}

		public function test_blog_posts_remains_the_default(): void {
			$this->assertSame( 'blog', BlocksyHome::layout() );
			$this->assertTrue( BlocksyHome::automatic() );
			$this->assertFalse( BlocksyHome::active() );
			$this->assertNull( BlocksyHome::output( null ) );
		}

		public function test_feed_replaces_the_blocksy_listing_on_the_front_page(): void {
			$this->select( 'feed' );

			$html = BlocksyHome::output( null );

			$this->assertIsString( $html );
			$this->assertStringContainsString( '<div class="fc-home-feed ct-container">', $html );
			$this->assertStringContainsString( '<div class="fc-feed">', $html );
			$this->assertSame( 3, substr_count( $html, '<article class="fc-feed-card">' ) );
		}

		public function test_manual_placement_leaves_the_theme_in_charge(): void {
			$this->select( 'feed', '0' );

			$this->assertFalse( BlocksyHome::automatic() );
			$this->assertFalse( BlocksyHome::active() );
			$this->assertNull( BlocksyHome::output( null ) );
		}

		public function test_feed_stays_off_other_pages(): void {
			$this->select( 'feed' );
			$this->front_page( false );

			$this->assertNull( BlocksyHome::output( null ) );
		}

		public function test_output_of_another_filter_wins(): void {
			$this->select( 'feed' );

			$this->assertSame( '<p>content block</p>', BlocksyHome::output( '<p>content block</p>' ) );
		}

		public function test_without_articles_the_theme_falls_back_to_its_listing(): void {
			$this->select( 'feed' );
			$GLOBALS['fc_home_feed_posts'] = array();

			$this->assertNull( BlocksyHome::output( null ) );
		}

		public function test_sanitizers_keep_known_values(): void {
			$this->assertSame( 'feed', BlocksyHome::sanitize_layout( 'feed' ) );
			$this->assertSame( 'blog', BlocksyHome::sanitize_layout( 'blog' ) );
			$this->assertSame( 'blog', BlocksyHome::sanitize_layout( 'gallery' ) );
			$this->assertSame( 'blog', BlocksyHome::sanitize_layout( null ) );

			foreach ( array( '1' => '1', 'yes' => '1', true => '1', '0' => '0', 'no' => '0', '' => '0', false => '0' ) as $value => $expected ) {
				$this->assertSame( $expected, BlocksyHome::sanitize_auto( $value ), (string) $value );
			}
		}

		public function test_customizer_adds_panel_section_settings_and_tile_control(): void {
			$manager = new \WP_Customize_Manager();
			BlocksyHome::customize( $manager );

			$this->assertArrayHasKey( BlocksyHome::PANEL, $manager->panels );
			$this->assertSame( 2, $manager->panels[ BlocksyHome::PANEL ]['priority'], 'same group as Blog Posts' );
			$this->assertArrayHasKey( BlocksyHome::SECTION, $manager->sections );
			$this->assertSame( BlocksyHome::PANEL, $manager->sections[ BlocksyHome::SECTION ]['panel'] );

			$this->assertSame( 'blog', $manager->settings[ BlocksyHome::LAYOUT ]['default'] );
			$this->assertSame( array( BlocksyHome::class, 'sanitize_layout' ), $manager->settings[ BlocksyHome::LAYOUT ]['sanitize_callback'] );
			$this->assertSame( '1', $manager->settings[ BlocksyHome::AUTO ]['default'] );
			$this->assertSame( array( BlocksyHome::class, 'sanitize_auto' ), $manager->settings[ BlocksyHome::AUTO ]['sanitize_callback'] );

			$this->assertInstanceOf( TileRadio::class, $manager->controls[ BlocksyHome::LAYOUT ] );
			$this->assertSame( 'checkbox', $manager->controls[ BlocksyHome::AUTO ]['type'] );
		}

		public function test_both_blocksy_sections_share_one_panel(): void {
			$manager = new \WP_Customize_Manager();
			BlocksyHome::customize( $manager );
			BlocksyPost::customize( $manager );

			$this->assertArrayHasKey( 'factchecker', $manager->panels );
			$this->assertCount( 1, $manager->panels, 'one panel instead of two' );
			$this->assertSame( 2, $manager->panels['factchecker']['priority'] );
			$this->assertSame( 'factchecker', $manager->sections[ BlocksyHome::SECTION ]['panel'] );
			$this->assertSame( 'factchecker', $manager->sections[ BlocksyPost::SECTION ]['panel'] );
			$this->assertSame( 10, $manager->sections[ BlocksyHome::SECTION ]['priority'] );
			$this->assertSame( 20, $manager->sections[ BlocksyPost::SECTION ]['priority'] );
		}

		public function test_choices_are_the_blog_listing_and_the_feed_with_preview_files(): void {
			$choices = BlocksyHome::choices();

			$this->assertSame( array( 'blog', 'feed' ), array_keys( $choices ) );
			$this->assertSame( 'Blog Posts', $choices['blog']['title'] );
			$this->assertSame( 'FactChecker Start Page', $choices['feed']['title'] );
			$this->assertStringEndsWith( 'assets/home-feed-blog.svg', $choices['blog']['src'] );
			$this->assertStringEndsWith( 'assets/home-feed-startseite.svg', $choices['feed']['src'] );
			$this->assertFileExists( self::plugin_dir() . '/assets/home-feed-blog.svg' );
			$this->assertFileExists( self::plugin_dir() . '/assets/home-feed-startseite.svg' );
		}

		public function test_tile_control_renders_one_preview_tile_per_choice(): void {
			$manager = new \WP_Customize_Manager();
			$control = new TileRadio(
				$manager,
				BlocksyHome::LAYOUT,
				array(
					'label'   => 'Start Page',
					'value'   => 'feed',
					'choices' => BlocksyHome::choices(),
				)
			);

			ob_start();
			$control->render_content();
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'role="radiogroup"', $html );
			$this->assertSame( 2, substr_count( $html, 'type="radio"' ) );
			$this->assertSame( 2, substr_count( $html, 'class="fc-tile"' ) );
			$this->assertStringContainsString( 'value="blog"', $html );
			$this->assertStringContainsString( 'value="feed"', $html );
			$this->assertMatchesRegularExpression( '/value="feed"[^>]*checked="checked"/', $html );
			$this->assertSame( 1, substr_count( $html, 'checked="checked"' ) );
			$this->assertStringContainsString( 'Blog Posts', $html );
			$this->assertStringContainsString( 'FactChecker Start Page', $html );
			$this->assertStringContainsString( 'home-feed-startseite.svg', $html );
		}

		public function test_tiles_share_the_control_name_so_the_customizer_links_them(): void {
			$manager = new \WP_Customize_Manager();
			$control = new TileRadio(
				$manager,
				BlocksyHome::LAYOUT,
				array(
					'label'   => 'Start Page',
					'value'   => 'blog',
					'choices' => BlocksyHome::choices(),
				)
			);

			ob_start();
			$control->render_content();
			$html = (string) ob_get_clean();

			// WP_Customize_Control::linkElements() groups radios by name; without one the choice never reaches the setting (#459).
			$this->assertSame( 2, substr_count( $html, 'name="' . BlocksyHome::LAYOUT . '"' ) );
			$this->assertMatchesRegularExpression( '/<input[^>]*name="factchecker_home_layout"[^>]*value="blog"/', $html );
			$this->assertMatchesRegularExpression( '/<input[^>]*name="factchecker_home_layout"[^>]*value="feed"/', $html );
		}

		public function test_stylesheet_for_the_tiles_is_enqueued(): void {
			BlocksyHome::styles();

			$this->assertContains( BlocksyHome::STYLE, $GLOBALS['fc_home_feed_styles'] );
			$this->assertFileExists( self::plugin_dir() . '/assets/customizer.css' );
		}

		public function test_blocksy_hook_is_checked_and_documented(): void {
			$source = (string) file_get_contents( self::plugin_dir() . '/src/Frontend/BlocksyHome.php' );
			$this->assertStringContainsString( BlocksyHome::FILTER, $source );

			$doc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/blocksy-startseite.md' );
			$this->assertStringContainsString( BlocksyHome::FILTER, $doc );
			$this->assertStringContainsString( '2.1.66', $doc );
			$this->assertStringContainsString( 'is_front_page()', $doc );
		}
	}
}
