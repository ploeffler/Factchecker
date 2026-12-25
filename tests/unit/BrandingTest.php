<?php
/**
 * Tests for the brand elements: menu icon, top bar and the title above the
 * source and folder list screens (#489). No HTTP call is made.
 */

namespace {
        if ( ! defined( 'FACTCHECKER_FILE' ) ) {
                define( 'FACTCHECKER_FILE', __DIR__ . '/../../plugin/cross-source-fact-check/cross-source-fact-check.php' );
        }
        if ( ! function_exists( 'plugins_url' ) ) {
                function plugins_url( $path = '', $plugin = '' ) {
                        return 'https://example.org/wp-content/plugins/cross-source-fact-check/' . ltrim( (string) $path, '/' );
                }
        }
        if ( ! function_exists( 'get_current_screen' ) ) {
                function get_current_screen() {
                        return $GLOBALS['factchecker_test_screen'] ?? null;
                }
        }
}

namespace Factchecker\Tests {

        use Factchecker\Admin\Branding;
        use Factchecker\Admin\ConnectionsPage;
        use Factchecker\Admin\EventsPage;
        use Factchecker\Admin\HelpPage;
        use Factchecker\Admin\SettingsPage;
        use Factchecker\Admin\SourcesAdmin;
        use Factchecker\Admin\StatsPage;
        use Factchecker\Sources\Folders;
        use Factchecker\Sources\SourcePostType;
        use Factchecker\Update\GitHubUpdater;
        use PHPUnit\Framework\TestCase;

        final class BrandingTest extends TestCase {

                private const SOURCES_KEY = 'edit.php?post_type=' . SourcePostType::NAME;
                private const FOLDERS_KEY = 'edit-tags.php?taxonomy=' . Folders::TAXONOMY . '&post_type=' . SourcePostType::NAME;

                protected function tearDown(): void {
                        unset( $GLOBALS['factchecker_test_screen'] );
                }

                public function test_menu_icon_is_a_valid_svg_data_uri(): void {
                        $uri = Branding::menu_icon();
                        $this->assertStringStartsWith( 'data:image/svg+xml;base64,', $uri );
                        $svg = base64_decode( substr( $uri, strlen( 'data:image/svg+xml;base64,' ) ), true );
                        $this->assertNotFalse( simplexml_load_string( $svg ) );
                        $this->assertStringNotContainsString( '<script', $svg );
                }

                public function test_top_bar_lists_the_work_areas_in_order_without_a_folder_tab(): void {
                        $pages = Branding::pages();

                        $this->assertSame(
                                array(
                                        EventsPage::SLUG,
                                        self::SOURCES_KEY,
                                        SourcesAdmin::IMPORT_SLUG,
                                        ConnectionsPage::SLUG,
                                        ConnectionsPage::COSTS_SLUG,
                                        SettingsPage::SLUG,
                                ),
                                array_keys( $pages ),
                                'Events, Sources & folders, Import / export, Connections, Costs, Settings'
                        );
                        $this->assertSame( 'Sources & folders', $pages[ self::SOURCES_KEY ] );
                        $this->assertArrayNotHasKey( self::FOLDERS_KEY, $pages, 'Folders have no tab of their own (#489)' );
                        $this->assertArrayNotHasKey( HelpPage::SLUG, $pages );
                        $this->assertArrayNotHasKey( StatsPage::SLUG, $pages );
                        $this->assertSame( array( HelpPage::SLUG, StatsPage::SLUG ), array_keys( Branding::reference_pages() ) );
                }

                public function test_nav_marks_the_source_area_and_links_the_reference_pages(): void {
                        ob_start();
                        Branding::nav( self::SOURCES_KEY );
                        $html = (string) ob_get_clean();

                        $this->assertStringContainsString( 'fc-nav__label screen-reader-text', $html, 'The label is for screen readers, not a visible tab (no empty tab)' );
                        $this->assertStringContainsString( 'Sources &amp; folders', $html );
                        $this->assertMatchesRegularExpression( '/<a href="[^"]*post_type=' . preg_quote( SourcePostType::NAME, '/' ) . '"[^>]*class="current"/', $html );
                        $this->assertStringNotContainsString( 'taxonomy=' . Folders::TAXONOMY, $this->nav_part( $html ), 'Folders have no tab of their own (#489)' );

                        $connections = strpos( $html, 'page=' . ConnectionsPage::SLUG );
                        $costs       = strpos( $html, 'page=' . ConnectionsPage::COSTS_SLUG );
                        $settings    = strpos( $html, 'page=' . SettingsPage::SLUG );
                        $this->assertLessThan( $costs, $connections, 'Connections before Costs, like the left menu' );
                        $this->assertLessThan( $settings, $costs, 'Costs before Settings, like the left menu' );

                        $note = substr( $html, (int) strpos( $html, 'fc-nav__note' ) );
                        $this->assertStringContainsString( 'page=' . HelpPage::SLUG, $note );
                        $this->assertStringContainsString( 'page=' . StatsPage::SLUG, $note );
                }

                public function test_source_list_shows_the_plugin_title_and_links_the_folders(): void {
                        $html = self::screen_nav( 'edit', '' );

                        $this->assertStringContainsString( 'fc-nav-wrap', $html );
                        $this->assertMatchesRegularExpression( '/<h1 class="factchecker-title">.*Sources &amp; folders<\/h1>/', $html );
                        $this->assertStringContainsString( 'logo-mark.svg', $html );
                        $this->assertMatchesRegularExpression( '/post_type=' . preg_quote( SourcePostType::NAME, '/' ) . '"[^>]*class="current"/', $html );
                        $this->assertStringNotContainsString( 'taxonomy=' . Folders::TAXONOMY, $this->nav_part( $html ) );

                        $this->assertStringContainsString( 'fc-nav__more', $html );
                        $this->assertStringContainsString( 'taxonomy=' . Folders::TAXONOMY . '&post_type=' . SourcePostType::NAME, $html, 'Folders stay reachable from the source list' );
                }

                public function test_folder_screen_shows_the_plugin_title_and_marks_the_source_area(): void {
                        $html = self::screen_nav( 'edit-tags', Folders::TAXONOMY );

                        $this->assertStringContainsString( 'fc-nav-wrap', $html );
                        $this->assertMatchesRegularExpression( '/<h1 class="factchecker-title">.*Folders<\/h1>/', $html );
                        $this->assertStringContainsString( 'logo-mark.svg', $html );
                        $this->assertMatchesRegularExpression( '/post_type=' . preg_quote( SourcePostType::NAME, '/' ) . '"[^>]*class="current"/', $html, 'The source area is the current tab on the folder screen' );
                        $this->assertStringNotContainsString( 'fc-nav__more', $html, 'No self link on the folder screen' );
                }

                public function test_other_screens_get_no_title_and_no_bar(): void {
                        $this->assertSame( '', self::screen_nav_for( null ) );
                        $this->assertSame( '', self::screen_nav_for( (object) array( 'post_type' => 'post', 'base' => 'edit', 'taxonomy' => '' ) ) );
                        $this->assertSame( '', self::screen_nav_for( (object) array( 'post_type' => SourcePostType::NAME, 'base' => 'post', 'taxonomy' => '' ) ) );
                        $this->assertSame( '', self::screen_nav_for( (object) array( 'post_type' => SourcePostType::NAME, 'base' => 'edit-tags', 'taxonomy' => 'post_tag' ) ) );
                }

                public function test_updater_icons_point_to_the_repo_assets(): void {
                        $icons = GitHubUpdater::icons();
                        $this->assertStringEndsWith( '/assets/icon-128x128.png', $icons['1x'] );
                        $this->assertStringEndsWith( '/assets/icon-256x256.png', $icons['2x'] );
                }

                /**
                 * Runs screen_nav() for a source screen of the given base and taxonomy.
                 */
                private static function screen_nav( string $base, string $taxonomy ): string {
                        return self::screen_nav_for(
                                (object) array(
                                        'post_type' => SourcePostType::NAME,
                                        'base'      => $base,
                                        'taxonomy'  => $taxonomy,
                                )
                        );
                }

                /**
                 * Runs screen_nav() with a fixed screen and returns what it prints.
                 *
                 * @param object|null $screen Screen as WordPress reports it.
                 */
                private static function screen_nav_for( ?object $screen ): string {
                        $GLOBALS['factchecker_test_screen'] = $screen;
                        ob_start();
                        Branding::screen_nav();
                        return (string) ob_get_clean();
                }

                /**
                 * The nav element of a rendered bar, without the notes around it.
                 */
                private function nav_part( string $html ): string {
                        $start = strpos( $html, '<nav' );
                        $end   = strpos( $html, '</nav>' );
                        if ( false === $start || false === $end ) {
                                return '';
                        }
                        return substr( $html, $start, $end - $start );
                }
        }
}
