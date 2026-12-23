<?php
/**
 * Tests for P19-21 (#416): the focus topic choice as a Blocksy header element.
 * No HTTP calls; the topics are small fixtures.
 */

namespace {
        if ( ! function_exists( 'get_terms' ) ) {
                function get_terms( $args = array() ) {
                        return $GLOBALS['fc_test_terms'] ?? array();
                }
        }
        if ( ! function_exists( 'get_term_meta' ) ) {
                function get_term_meta( $id, $key = '', $single = false ) {
                        return $GLOBALS['fc_test_term_meta'][ $id ][ $key ] ?? '';
                }
        }
        if ( ! function_exists( 'get_term_link' ) ) {
                function get_term_link( $term, $taxonomy = '' ) {
                        return 'https://site.example/focus/' . ( $term->slug ?? $term->term_id );
                }
        }
        if ( ! function_exists( 'wp_enqueue_style' ) ) {
                function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
                        $GLOBALS['fc_header_focus_styles'][] = $handle;
                }
        }
        if ( ! function_exists( 'blocksy_attr_to_html' ) ) {
                function blocksy_attr_to_html( array $attrs ) {
                        $out = '';
                        foreach ( $attrs as $name => $value ) {
                                $out .= ' ' . $name . '="' . htmlspecialchars( (string) $value, ENT_QUOTES ) . '"';
                        }
                        return trim( $out );
                }
        }
        if ( ! function_exists( 'blocksy_rand_md5' ) ) {
                function blocksy_rand_md5() {
                        static $number = 0;
                        ++$number;
                        return 'fc_test_tab_' . $number;
                }
        }
        if ( ! function_exists( 'blocksy_default_responsive_value' ) ) {
                function blocksy_default_responsive_value( array $value ) {
                        return $value;
                }
        }
        if ( ! function_exists( 'blocksy_ordered_keys' ) ) {
                function blocksy_ordered_keys( array $keys ) {
                        return $keys;
                }
        }
        if ( ! function_exists( 'blocksy_default_akg' ) ) {
                function blocksy_default_akg( $key, $array, $default = null ) {
                        return $array[ $key ] ?? $default;
                }
        }
        if ( ! function_exists( 'blocksy_translate_dynamic' ) ) {
                function blocksy_translate_dynamic( $text, $key = null ) {
                        return $text;
                }
        }
        if ( ! function_exists( 'blocksy_visibility_classes' ) ) {
                function blocksy_visibility_classes( $data, $args = array() ) {
                        $classes = array();
                        if ( isset( $data['mobile'] ) && ! $data['mobile'] ) {
                                $classes[] = 'ct-hidden-sm';
                        }
                        if ( isset( $data['tablet'] ) && ! $data['tablet'] ) {
                                $classes[] = 'ct-hidden-md';
                        }
                        if ( isset( $data['desktop'] ) && ! $data['desktop'] ) {
                                $classes[] = 'ct-hidden-lg';
                        }
                        return implode( ' ', $classes );
                }
        }
}

namespace Factchecker\Tests {

        use Factchecker\Frontend\BlocksyHeader;
        use Factchecker\Frontend\HeaderItems\FocusSelect;
        use PHPUnit\Framework\TestCase;

        final class HeaderFocusSelectTest extends TestCase {

                protected function setUp(): void {
                        factchecker_test_reset();
                        $GLOBALS['fc_test_terms']          = array();
                        $GLOBALS['fc_test_term_meta']      = array();
                        $GLOBALS['fc_header_focus_styles'] = array();
                }

                protected function tearDown(): void {
                        unset( $GLOBALS['fc_test_terms'], $GLOBALS['fc_test_term_meta'], $GLOBALS['fc_header_focus_styles'] );
                        factchecker_test_reset();
                }

                private static function element_dir(): string {
                        return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Frontend/HeaderItems/focus-select';
                }

                private static function term( int $id, string $name, string $slug, int $count ): \stdClass {
                        $term          = new \stdClass();
                        $term->term_id = $id;
                        $term->name    = $name;
                        $term->slug    = $slug;
                        $term->count   = $count;
                        return $term;
                }

                public function test_options_default_to_five_topics_and_visible_counts(): void {
                        $opt = FocusSelect::options( array() );

                        $this->assertSame( 'Focus topics', $opt['label'] );
                        $this->assertSame( 5, $opt['count'] );
                        $this->assertTrue( $opt['show_count'] );
                }

                public function test_options_clamp_the_count_and_fall_back_for_an_empty_label(): void {
                        $high = FocusSelect::options( array( 'header_focus_count' => '999' ) );
                        $low  = FocusSelect::options( array( 'header_focus_count' => '-3' ) );
                        $none = FocusSelect::options(
                                array(
                                        'header_focus_label'      => '   ',
                                        'header_focus_show_count' => 'no',
                                )
                        );

                        $this->assertSame( FocusSelect::MAX_TOPICS, $high['count'] );
                        $this->assertSame( 0, $low['count'] );
                        $this->assertSame( 'Focus topics', $none['label'] );
                        $this->assertFalse( $none['show_count'] );
                        $this->assertTrue( FocusSelect::options( array( 'header_focus_show_count' => '1' ) )['show_count'] );
                }

                public function test_markup_lists_the_topics_with_links_and_counts_in_the_given_order(): void {
                        $terms = array(
                                self::term( 1, 'Konflikt A', 'konflikt-a', 7 ),
                                self::term( 2, 'Wahl B', 'wahl-b', 3 ),
                        );

                        $html = FocusSelect::markup( array( 'header_focus_count' => 0 ), $terms );

                        $this->assertStringContainsString( '<details class="fc-header-focus">', $html );
                        $this->assertStringContainsString( '<summary class="fc-header-focus__toggle">Focus topics</summary>', $html );
                        $this->assertStringContainsString( 'href="https://site.example/focus/konflikt-a"', $html );
                        $this->assertStringContainsString( '7 reports', $html );
                        $this->assertStringContainsString( '3 reports', $html );
                        $this->assertLessThan( (int) strpos( $html, 'Wahl B' ), (int) strpos( $html, 'Konflikt A' ) );
                }

                public function test_markup_respects_the_number_of_topics(): void {
                        $terms = array(
                                self::term( 1, 'Konflikt A', 'konflikt-a', 7 ),
                                self::term( 2, 'Wahl B', 'wahl-b', 3 ),
                        );

                        $html = FocusSelect::markup( array( 'header_focus_count' => 1 ), $terms );

                        $this->assertStringContainsString( 'Konflikt A', $html );
                        $this->assertStringNotContainsString( 'Wahl B', $html );
                }

                public function test_markup_hides_the_counts_when_switched_off(): void {
                        $terms = array( self::term( 1, 'Konflikt A', 'konflikt-a', 7 ) );

                        $html = FocusSelect::markup( array( 'header_focus_show_count' => 'no' ), $terms );

                        $this->assertStringContainsString( 'Konflikt A', $html );
                        $this->assertStringNotContainsString( 'fc-header-focus__count', $html );
                        $this->assertStringNotContainsString( 'reports', $html );
                }

                public function test_markup_is_empty_without_topics(): void {
                        $this->assertSame( '', FocusSelect::markup( array(), array() ) );
                }

                public function test_markup_escapes_the_label_and_the_topic_names(): void {
                        $terms = array( self::term( 1, '<b>Fokus</b>', 'fokus', 1 ) );

                        $html = FocusSelect::markup( array( 'header_focus_label' => '<i>Auswahl</i>' ), $terms );

                        $this->assertStringContainsString( '&lt;i&gt;Auswahl&lt;/i&gt;', $html );
                        $this->assertStringContainsString( '&lt;b&gt;Fokus&lt;/b&gt;', $html );
                        $this->assertStringNotContainsString( '<b>Fokus</b>', $html );
                }

                public function test_element_folder_contains_the_three_blocksy_files(): void {
                        $this->assertDirectoryExists( self::element_dir() );

                        foreach ( array( 'config.php', 'options.php', 'view.php' ) as $file ) {
                                $this->assertFileExists( self::element_dir() . '/' . $file );
                        }

                        $this->assertSame( BlocksyHeader::items_root() . '/focus-select', self::element_dir() );
                }

                public function test_config_names_the_element(): void {
                        include self::element_dir() . '/config.php';

                        $this->assertSame( 'Focus topics', $config['name'] );
                        $this->assertSame( array( array( 'key' => 'header_focus_label' ) ), $config['translation_keys'] );
                }

                public function test_options_file_exposes_the_settings(): void {
                        $panel_type = 'header';
                        include self::element_dir() . '/options.php';

                        $first  = $options[ array_key_first( $options ) ];
                        $fields = $first['options'];

                        $this->assertSame(
                                array( 'header_focus_label', 'header_focus_count', 'header_focus_show_count' ),
                                array_keys( $fields )
                        );
                        $this->assertSame( 'ct-number', $fields['header_focus_count']['type'] );
                        $this->assertSame( 'ct-switch', $fields['header_focus_show_count']['type'] );

                        $visibility = null;
                        foreach ( $options as $tab ) {
                                if ( isset( $tab['options']['visibility'] ) ) {
                                        $visibility = $tab['options']['visibility'];
                                }
                        }
                        $this->assertNotNull( $visibility );
                        $this->assertSame( 'ct-visibility', $visibility['type'] );
                }

                public function test_view_renders_the_blocksy_wrapper_and_the_choice(): void {
                        $GLOBALS['fc_test_terms'] = array( self::term( 1, 'Konflikt A', 'konflikt-a', 4 ) );
                        $atts                     = array( 'header_focus_count' => 0 );
                        $attr                     = array( 'data-id' => 'focus-select' );

                        ob_start();
                        include self::element_dir() . '/view.php';
                        $html = (string) ob_get_clean();

                        $this->assertStringContainsString( '<div class="ct-header-focus-select"', $html );
                        $this->assertStringContainsString( 'data-id="focus-select"', $html );
                        $this->assertStringContainsString( '<details class="fc-header-focus">', $html );
                        $this->assertStringContainsString( 'Konflikt A', $html );
                }

                public function test_view_uses_the_configured_label(): void {
                        $GLOBALS['fc_test_terms'] = array( self::term( 1, 'Konflikt A', 'konflikt-a', 4 ) );
                        $atts                     = array(
                                'header_focus_count' => 0,
                                'header_focus_label' => 'Themen',
                        );
                        $attr                     = array();

                        ob_start();
                        include self::element_dir() . '/view.php';
                        $html = (string) ob_get_clean();

                        $this->assertStringContainsString( '>Themen</summary>', $html );
                }

                public function test_view_takes_the_blocksy_visibility_classes(): void {
                        $GLOBALS['fc_test_terms'] = array( self::term( 1, 'Konflikt A', 'konflikt-a', 4 ) );
                        $atts                     = array(
                                'header_focus_count' => 0,
                                'visibility'         => array(
                                        'tablet' => false,
                                        'mobile' => true,
                                ),
                        );
                        $attr                     = array();

                        ob_start();
                        include self::element_dir() . '/view.php';
                        $html = (string) ob_get_clean();

                        $this->assertStringContainsString( 'class="ct-header-focus-select ct-hidden-md"', $html );
                }

                public function test_view_outputs_nothing_without_topics(): void {
                        $atts = array();
                        $attr = array();

                        ob_start();
                        include self::element_dir() . '/view.php';
                        $html = (string) ob_get_clean();

                        $this->assertSame( '', $html );
                }

                public function test_element_sources_make_no_http_calls(): void {
                        foreach ( array( 'FocusSelect.php', 'focus-select/config.php', 'focus-select/options.php', 'focus-select/view.php' ) as $file ) {
                                $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Frontend/HeaderItems/' . $file );
                                $this->assertStringNotContainsString( 'wp_remote_', $source, $file );
                                $this->assertStringNotContainsString( 'curl_', $source, $file );
                        }
                }
        }
}
