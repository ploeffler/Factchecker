<?php
/**
 * Tests for P19-22 (#416, header widget): the language switch lists the language
 * versions of the current page that Polylang or WPML reports. The providers are
 * replaced by small fixtures; no HTTP call is made.
 */

namespace {
        if ( ! function_exists( 'blocksy_default_akg' ) ) {
                function blocksy_default_akg( $key, $source, $default = null ) {
                        return is_array( $source ) && array_key_exists( $key, $source ) ? $source[ $key ] : $default;
                }
        }
        if ( ! function_exists( 'blocksy_visibility_classes' ) ) {
                function blocksy_visibility_classes( $visibility ) {
                        return is_array( $visibility ) && isset( $visibility['mobile'] ) && ! $visibility['mobile'] ? 'ct-hidden-sm' : '';
                }
        }
        if ( ! function_exists( 'blocksy_attr_to_html' ) ) {
                function blocksy_attr_to_html( array $attributes ) {
                        $html = '';
                        foreach ( $attributes as $name => $value ) {
                                if ( false === $value ) {
                                        continue;
                                }
                                $html .= $name . '="' . htmlspecialchars( (string) $value, ENT_QUOTES ) . '" ';
                        }
                        return trim( $html );
                }
        }
        if ( ! function_exists( 'plugins_url' ) ) {
                function plugins_url( $path = '', $plugin = '' ) {
                        return 'https://example.org/wp-content/plugins/cross-source-fact-check/' . ltrim( (string) $path, '/' );
                }
        }
        if ( ! function_exists( 'wp_enqueue_style' ) ) {
                function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
                        $GLOBALS['factchecker_test_styles'][] = $handle;
                }
        }
}

namespace Factchecker\Tests {

        use Factchecker\Frontend\BlocksyHeader;
        use Factchecker\Frontend\HeaderItems\LanguageSwitcher;
        use PHPUnit\Framework\TestCase;

        final class LanguageSwitcherTest extends TestCase {

                protected function setUp(): void {
                        factchecker_test_reset();
                }

                protected function tearDown(): void {
                        factchecker_test_reset();
                        unset( $GLOBALS['factchecker_test_styles'] );
                }

                private static function plugin_dir(): string {
                        return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check';
                }

                private static function element_dir(): string {
                        return BlocksyHeader::items_root() . '/factchecker-language-switcher';
                }

                /**
                 * Two harmless language versions.
                 *
                 * @return array<int,array<string,mixed>>
                 */
                private static function fixture(): array {
                        return array(
                                array(
                                        'slug'    => 'de',
                                        'locale'  => 'de_DE',
                                        'label'   => 'Deutsch',
                                        'url'     => 'https://example.org/',
                                        'current' => true,
                                ),
                                array(
                                        'slug'    => 'en',
                                        'locale'  => 'en_US',
                                        'label'   => 'English',
                                        'url'     => 'https://example.org/en/',
                                        'current' => false,
                                ),
                        );
                }

                private function use_links( array $links ): void {
                        add_filter(
                                LanguageSwitcher::FILTER,
                                static function () use ( $links ) {
                                        return $links;
                                }
                        );
                }

                /**
                 * Value of a setting file in the element folder.
                 */
                private function setting( string $file, string $variable ): array {
                        $path = self::element_dir() . '/' . $file;
                        $this->assertFileExists( $path );
                        include $path;
                        return is_array( ${$variable} ) ? ${$variable} : array();
                }

                /**
                 * Runs view.php with the variables Blocksy provides.
                 *
                 * @param array<string,mixed> $atts Element settings.
                 * @return string Output.
                 */
                private function view( array $atts ): string {
                        $attr       = array( 'data-id' => 'factchecker-language-switcher' );
                        $panel_type = 'header';
                        $section_id = 'middle-row';
                        $item_id    = 'factchecker-language-switcher';
                        $device     = 'desktop';

                        ob_start();
                        include self::element_dir() . '/view.php';
                        return (string) ob_get_clean();
                }

                public function test_render_lists_the_other_language_and_marks_the_current_one(): void {
                        $this->use_links( self::fixture() );

                        $html = LanguageSwitcher::render();

                        $this->assertStringContainsString( '<nav class="fc-language fc-language--name"', $html );
                        $this->assertStringContainsString( '<details class="fc-language__details">', $html );
                        $this->assertStringContainsString( '<summary class="fc-language__summary">Deutsch</summary>', $html );
                        $this->assertStringContainsString( 'href="https://example.org/en/"', $html );
                        $this->assertStringContainsString( 'hreflang="en" lang="en_US">English</a>', $html );
                        $this->assertStringContainsString( 'aria-current="true" lang="de_DE">Deutsch</span>', $html );
                        $this->assertStringNotContainsString( '<a class="fc-language__link" href="https://example.org/"', $html );
                }

                public function test_render_shows_nothing_with_less_than_two_languages(): void {
                        $this->assertSame( '', LanguageSwitcher::render() );

                        $this->use_links( array( self::fixture()[0] ) );
                        $this->assertSame( '', LanguageSwitcher::render() );
                }

                public function test_code_mode_uses_the_language_code(): void {
                        $this->use_links( self::fixture() );

                        $html = LanguageSwitcher::render( array( 'factchecker_language_label' => 'code' ) );

                        $this->assertStringContainsString( 'fc-language--code', $html );
                        $this->assertStringContainsString( '<summary class="fc-language__summary">DE</summary>', $html );
                        $this->assertStringContainsString( '>EN</a>', $html );
                        $this->assertStringContainsString( '>DE</span>', $html );
                        $this->assertStringNotContainsString( 'English', $html );
                }

                public function test_labels_are_escaped(): void {
                        $this->use_links(
                                array(
                                        array( 'slug' => 'de', 'label' => 'A & <script>B</script>', 'url' => 'https://example.org/' ),
                                        array( 'slug' => 'en', 'label' => 'English', 'url' => 'https://example.org/en/' ),
                                )
                        );

                        $html = LanguageSwitcher::render();

                        $this->assertStringContainsString( 'A &amp; &lt;script&gt;B&lt;/script&gt;', $html );
                        $this->assertStringNotContainsString( '<script>', $html );
                }

                public function test_normalize_keeps_one_entry_per_language_and_only_safe_links(): void {
                        $links = LanguageSwitcher::normalize(
                                array(
                                        array( 'slug' => 'en', 'label' => 'English', 'url' => 'https://example.org/en/' ),
                                        array( 'code' => 'en', 'label' => 'Doppelt', 'url' => 'https://example.org/again/' ),
                                        array( 'slug' => 'de', 'url' => '/de/' ),
                                        array( 'slug' => 'fr', 'url' => 'javascript:alert(1)' ),
                                        array( 'slug' => 'it', 'url' => '//evil.example/it/' ),
                                        array( 'slug' => 'pl', 'url' => 'mailto:redaktion@example.org' ),
                                        array( 'slug' => '', 'url' => 'https://example.org/empty/' ),
                                        array( 'slug' => 'cs', 'url' => '' ),
                                )
                        );

                        $this->assertSame( array( 'en', 'de' ), array_column( $links, 'slug' ) );
                        $this->assertSame( 'English', $links[0]['label'] );
                        $this->assertSame( 'de', $links[1]['label'], 'Without a name the slug is the label.' );
                        $this->assertSame( '/de/', $links[1]['url'] );
                }

                public function test_polylang_entries_without_a_translation_are_left_out(): void {
                        $links = LanguageSwitcher::from_polylang(
                                array(
                                        array( 'slug' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'url' => 'https://example.org/', 'current_lang' => true ),
                                        array( 'slug' => 'en', 'locale' => 'en_US', 'name' => 'English', 'url' => 'https://example.org/en/', 'current_lang' => false ),
                                        array( 'slug' => 'fr', 'locale' => 'fr_FR', 'name' => 'Français', 'url' => 'https://example.org/fr/', 'no_translation' => true ),
                                )
                        );

                        $this->assertSame( array( 'de', 'en' ), array_column( $links, 'slug' ) );
                        $this->assertTrue( $links[0]['current'] );
                        $this->assertFalse( $links[1]['current'] );
                }

                public function test_wpml_entries_use_the_native_name_and_the_active_flag(): void {
                        $links = LanguageSwitcher::from_wpml(
                                array(
                                        'de' => array( 'language_code' => 'de', 'default_locale' => 'de_DE', 'native_name' => 'Deutsch', 'url' => 'https://example.org/', 'active' => true ),
                                        'en' => array( 'language_code' => 'en', 'default_locale' => 'en_US', 'native_name' => 'English', 'url' => 'https://example.org/en/', 'active' => false ),
                                )
                        );

                        $this->assertSame( array( 'Deutsch', 'English' ), array_column( $links, 'label' ) );
                        $this->assertSame( array( true, false ), array_column( $links, 'current' ) );
                }

                public function test_filter_result_is_used_before_the_multilingual_plugins(): void {
                        $this->use_links( self::fixture() );

                        $this->assertSame( array( 'de', 'en' ), array_column( LanguageSwitcher::links(), 'slug' ) );
                }

                public function test_non_array_filter_result_leaves_the_list_empty_without_a_plugin(): void {
                        add_filter(
                                LanguageSwitcher::FILTER,
                                static function () {
                                        return 'foreign';
                                }
                        );

                        $this->assertSame( array(), LanguageSwitcher::links() );
                }

                public function test_sanitize_label_defaults_to_the_language_name(): void {
                        $this->assertSame( 'code', LanguageSwitcher::sanitize_label( ' CODE ' ) );
                        $this->assertSame( 'name', LanguageSwitcher::sanitize_label( 'anything' ) );
                        $this->assertSame( 'name', LanguageSwitcher::sanitize_label( '' ) );
                }

                public function test_element_folder_has_config_options_and_view(): void {
                        $this->assertDirectoryExists( self::element_dir() );
                        foreach ( array( 'config.php', 'options.php', 'view.php' ) as $file ) {
                                $this->assertFileExists( self::element_dir() . '/' . $file );
                        }

                        $config = $this->setting( 'config.php', 'config' );
                        $this->assertSame( 'Language switch', $config['name'] );
                        $this->assertTrue( $config['clone'] );

                        $options = $this->setting( 'options.php', 'options' );
                        $this->assertArrayHasKey( 'factchecker_language_general', $options );
                        $general = $options['factchecker_language_general']['options'];
                        $this->assertArrayHasKey( 'factchecker_language_label', $general );
                        $this->assertSame( 'name', $general['factchecker_language_label']['value'] );
                }

                public function test_header_scaffold_lists_the_element_folder(): void {
                        $folders = glob( BlocksyHeader::items_root() . '/*', GLOB_ONLYDIR ) ?: array();

                        $this->assertContains( self::element_dir(), $folders );
                }

                public function test_view_wraps_the_switch_in_the_header_element(): void {
                        $this->use_links( self::fixture() );

                        $html = $this->view( array() );

                        $this->assertStringContainsString( '<div class="ct-header-language fc-language-header"', $html );
                        $this->assertStringContainsString( 'fc-language-header" data-id="factchecker-language-switcher"', $html );
                        $this->assertStringContainsString( '<nav class="fc-language', $html );
                }

                public function test_view_hides_the_element_without_two_languages(): void {
                        $this->assertSame( '', $this->view( array() ) );
                }

                public function test_view_uses_the_blocksy_visibility_classes(): void {
                        $this->use_links( self::fixture() );

                        $html = $this->view(
                                array(
                                        'visibility' => array(
                                                'tablet' => true,
                                                'mobile' => false,
                                        ),
                                )
                        );

                        $this->assertStringContainsString( 'fc-language-header ct-hidden-sm', $html );
                }
        }
}
