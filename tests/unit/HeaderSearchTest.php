<?php
/**
 * Tests for P19-23 (#416, #424): search with prefilter (section, focus topic)
 * as a Blocksy header element. No HTTP calls; the choices are small fixtures.
 */

namespace {
        if ( ! function_exists( 'get_terms' ) ) {
                function get_terms( $args = array() ) {
                        return $GLOBALS['fc_test_terms'] ?? array();
                }
        }
        if ( ! function_exists( 'home_url' ) ) {
                function home_url( $path = '' ) {
                        return 'https://site.example/' . ltrim( (string) $path, '/' );
                }
        }
        if ( ! function_exists( 'sanitize_text_field' ) ) {
                function sanitize_text_field( $value ) {
                        return trim( strip_tags( (string) $value ) );
                }
        }
        if ( ! function_exists( 'wp_unslash' ) ) {
                function wp_unslash( $value ) {
                        return $value;
                }
        }
        if ( ! function_exists( 'sanitize_title' ) ) {
                function sanitize_title( $title, $fallback_title = '', $context = 'save' ) {
                        $slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
                        return '' === $slug ? (string) $fallback_title : $slug;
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
                        return 'fc_search_tab_' . $number;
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
        use Factchecker\Frontend\HeaderItems\HeaderSearch;
        use PHPUnit\Framework\TestCase;

        final class HeaderSearchTest extends TestCase {

                protected function setUp(): void {
                        factchecker_test_reset();
                        $GLOBALS['fc_test_terms'] = array();
                }

                protected function tearDown(): void {
                        unset( $GLOBALS['fc_test_terms'] );
                        factchecker_test_reset();
                }

                private static function element_dir(): string {
                        return dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Frontend/HeaderItems/' . HeaderSearch::ID;
                }

                private static function term( int $id, string $name, string $slug ): \stdClass {
                        $term          = new \stdClass();
                        $term->term_id = $id;
                        $term->name    = $name;
                        $term->slug    = $slug;
                        return $term;
                }

                /**
                 * Small fixture instead of the whole term list.
                 *
                 * @return array{ressorts:array<int,array{label:string,value:string}>,focus:array<int,array{label:string,value:string}>}
                 */
                private static function fixture(): array {
                        return array(
                                'ressorts' => array(
                                        array(
                                                'label' => 'Politics',
                                                'value' => '12',
                                        ),
                                        array(
                                                'label' => 'Sports',
                                                'value' => '13',
                                        ),
                                ),
                                'focus'    => array(
                                        array(
                                                'label' => 'Election',
                                                'value' => 'election',
                                        ),
                                ),
                        );
                }

                public function test_element_folder_contains_the_three_blocksy_files(): void {
                        $this->assertDirectoryExists( self::element_dir() );

                        foreach ( array( 'config.php', 'options.php', 'view.php' ) as $file ) {
                                $this->assertFileExists( self::element_dir() . '/' . $file );
                        }

                        $this->assertSame( BlocksyHeader::items_root() . '/' . HeaderSearch::ID, self::element_dir() );
                }

                public function test_element_id_does_not_take_the_search_element_of_the_theme(): void {
                        $this->assertSame( 'factchecker-search', HeaderSearch::ID );
                        $this->assertNotSame( 'search', HeaderSearch::ID );
                        $this->assertSame( HeaderSearch::ID, basename( self::element_dir() ) );
                }

                public function test_config_names_the_element(): void {
                        include self::element_dir() . '/config.php';

                        $this->assertSame( 'Search with prefilter', $config['name'] );
                        $this->assertNotSame( '', $config['description'] );
                        $this->assertSame(
                                array( array( 'key' => 'fc_search_placeholder' ), array( 'key' => 'fc_search_button' ) ),
                                $config['translation_keys']
                        );
                }

                public function test_options_expose_placeholder_button_and_both_filters(): void {
                        $panel_type = 'header';
                        include self::element_dir() . '/options.php';

                        $tab    = $options[ array_key_first( $options ) ];
                        $fields = $tab['options'];

                        $this->assertSame(
                                array( 'fc_search_placeholder', 'fc_search_button', 'fc_search_ressort', 'fc_search_focus' ),
                                array_keys( $fields )
                        );
                        $this->assertSame( 'text', $fields['fc_search_placeholder']['type'] );
                        $this->assertSame( 'Search', $fields['fc_search_placeholder']['value'] );
                        $this->assertSame( 'text', $fields['fc_search_button']['type'] );
                        $this->assertSame( 'ct-switch', $fields['fc_search_ressort']['type'] );
                        $this->assertSame( 'yes', $fields['fc_search_ressort']['value'] );
                        $this->assertSame( 'ct-switch', $fields['fc_search_focus']['type'] );
                        $this->assertSame( 'yes', $fields['fc_search_focus']['value'] );
                }

                public function test_options_add_the_visibility_block_for_the_header(): void {
                        $panel_type = 'header';
                        include self::element_dir() . '/options.php';

                        $visibility = null;
                        foreach ( $options as $tab ) {
                                if ( isset( $tab['options']['visibility'] ) ) {
                                        $visibility = $tab['options']['visibility'];
                                }
                        }

                        $this->assertNotNull( $visibility );
                        $this->assertSame( 'ct-visibility', $visibility['type'] );
                        $this->assertSame( array( 'tablet' => true, 'mobile' => true ), $visibility['value'] );
                }

                public function test_settings_fall_back_for_empty_texts_and_read_the_switches(): void {
                        $default = HeaderSearch::settings( array() );

                        $this->assertSame( 'Search', $default['placeholder'] );
                        $this->assertSame( 'Search', $default['button'] );
                        $this->assertTrue( $default['ressort'] );
                        $this->assertTrue( $default['focus'] );

                        $custom = HeaderSearch::settings(
                                array(
                                        'fc_search_placeholder' => '  Suche im Archiv  ',
                                        'fc_search_button'      => '   ',
                                        'fc_search_ressort'     => 'no',
                                        'fc_search_focus'       => '1',
                                )
                        );

                        $this->assertSame( 'Suche im Archiv', $custom['placeholder'] );
                        $this->assertSame( 'Search', $custom['button'] );
                        $this->assertFalse( $custom['ressort'] );
                        $this->assertTrue( $custom['focus'] );
                }

                public function test_markup_renders_the_search_form_with_both_filters(): void {
                        $html = HeaderSearch::markup( array(), self::fixture(), array() );

                        $this->assertStringContainsString( '<form class="fc-header-search" role="search" method="get" action="https://site.example/"', $html );
                        $this->assertStringContainsString( '<input type="search" name="s"', $html );
                        $this->assertStringContainsString( 'name="cat"', $html );
                        $this->assertStringContainsString( '<option value="12">Politics</option>', $html );
                        $this->assertStringContainsString( 'name="fc_focus"', $html );
                        $this->assertStringContainsString( '<option value="election">Election</option>', $html );
                        $this->assertStringContainsString( 'All sections', $html );
                        $this->assertStringContainsString( 'All focus topics', $html );
                        $this->assertStringContainsString( 'type="submit"', $html );
                }

                public function test_markup_keeps_the_running_values(): void {
                        $current = array(
                                'query'   => 'Klima',
                                'ressort' => '13',
                                'focus'   => 'election',
                        );

                        $html = HeaderSearch::markup( array(), self::fixture(), $current );

                        $this->assertStringContainsString( 'value="Klima"', $html );
                        $this->assertStringContainsString( '<option value="13" selected="selected">Sports</option>', $html );
                        $this->assertStringContainsString( '<option value="election" selected="selected">Election</option>', $html );
                        $this->assertStringNotContainsString( '<option value="12" selected="selected">', $html );
                }

                public function test_markup_leaves_out_a_filter_that_is_switched_off(): void {
                        $html = HeaderSearch::markup(
                                array(
                                        'fc_search_ressort' => 'no',
                                        'fc_search_focus'   => 'no',
                                ),
                                self::fixture(),
                                array()
                        );

                        $this->assertStringContainsString( 'name="s"', $html );
                        $this->assertStringNotContainsString( 'name="cat"', $html );
                        $this->assertStringNotContainsString( 'name="fc_focus"', $html );
                }

                public function test_markup_leaves_out_a_filter_without_choices(): void {
                        $html = HeaderSearch::markup( array(), array(), array() );

                        $this->assertStringContainsString( 'name="s"', $html );
                        $this->assertStringNotContainsString( '<select', $html );
                }

                public function test_markup_escapes_the_choices_the_texts_and_the_query(): void {
                        $choices = array(
                                'ressorts' => array(
                                        array(
                                                'label' => '<b>Sport</b>',
                                                'value' => '13',
                                        ),
                                ),
                                'focus'    => array(),
                        );

                        $html = HeaderSearch::markup(
                                array( 'fc_search_placeholder' => '<i>Titel</i>' ),
                                $choices,
                                array( 'query' => '" onmouseover="alert(1)' )
                        );

                        $this->assertStringContainsString( '&lt;b&gt;Sport&lt;/b&gt;', $html );
                        $this->assertStringContainsString( '&lt;i&gt;Titel&lt;/i&gt;', $html );
                        $this->assertStringContainsString( '&quot; onmouseover=&quot;alert(1)', $html );
                        $this->assertStringNotContainsString( '<b>Sport</b>', $html );
                        $this->assertStringNotContainsString( 'placeholder="<i>Titel</i>"', $html );
                }

                public function test_current_reads_and_cleans_the_request(): void {
                        $now = HeaderSearch::current(
                                array(
                                        's'        => '  <b>Klima</b>  ',
                                        'cat'      => '12',
                                        'fc_focus' => 'Wahl B',
                                )
                        );

                        $this->assertSame( 'Klima', $now['query'] );
                        $this->assertSame( '12', $now['ressort'] );
                        $this->assertSame( 'wahl-b', $now['focus'] );

                        $invalid = HeaderSearch::current(
                                array(
                                        'cat'      => '-3',
                                        'fc_focus' => '<script>',
                                )
                        );

                        $this->assertSame( '', $invalid['ressort'] );
                        $this->assertSame( 'script', $invalid['focus'] );
                        $this->assertSame( array( 'query' => '', 'ressort' => '', 'focus' => '' ), HeaderSearch::current( array() ) );
                }

                public function test_choices_use_section_ids_and_focus_slugs(): void {
                        $GLOBALS['fc_test_terms'] = array(
                                self::term( 7, 'Politik', 'politik' ),
                                self::term( 8, 'Sport', 'sport' ),
                        );

                        $choices = HeaderSearch::choices();

                        $this->assertSame( array( '7', '8' ), array_column( $choices['ressorts'], 'value' ) );
                        $this->assertSame( array( 'politik', 'sport' ), array_column( $choices['focus'], 'value' ) );
                        $this->assertSame( array( 'Politik', 'Sport' ), array_column( $choices['ressorts'], 'label' ) );
                }

                public function test_choices_can_come_from_the_filter(): void {
                        add_filter( 'factchecker_header_search_choices', static fn() => self::fixture() );

                        $this->assertSame( self::fixture(), HeaderSearch::choices() );
                }

                public function test_view_renders_the_blocksy_wrapper_and_the_form(): void {
                        $atts = array(
                                'fc_search_placeholder' => 'Archiv',
                                'visibility'            => array(
                                        'tablet' => false,
                                        'mobile' => true,
                                ),
                        );
                        $attr = array( 'data-id' => HeaderSearch::ID );

                        ob_start();
                        include self::element_dir() . '/view.php';
                        $html = (string) ob_get_clean();

                        $this->assertStringContainsString( '<div class="ct-header-fc-search ct-hidden-md"', $html );
                        $this->assertStringContainsString( 'data-id="factchecker-search"', $html );
                        $this->assertStringContainsString( '<form class="fc-header-search"', $html );
                        $this->assertStringContainsString( 'placeholder="Archiv"', $html );
                }

                public function test_view_outputs_the_form_without_choices_and_filters(): void {
                        $atts = array(
                                'fc_search_ressort' => 'no',
                                'fc_search_focus'   => 'no',
                        );
                        $attr = array();

                        ob_start();
                        include self::element_dir() . '/view.php';
                        $html = (string) ob_get_clean();

                        $this->assertStringContainsString( '<form class="fc-header-search"', $html );
                        $this->assertStringContainsString( 'name="s"', $html );
                        $this->assertStringNotContainsString( '<select', $html );
                }

                public function test_element_sources_make_no_http_calls(): void {
                        foreach ( array( 'HeaderSearch.php', 'factchecker-search/config.php', 'factchecker-search/options.php', 'factchecker-search/view.php' ) as $file ) {
                                $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/Frontend/HeaderItems/' . $file );
                                $this->assertStringNotContainsString( 'wp_remote_', $source, $file );
                                $this->assertStringNotContainsString( 'curl_', $source, $file );
                        }
                }
        }
}
