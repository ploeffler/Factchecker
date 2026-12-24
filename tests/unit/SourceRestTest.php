<?php

use Factchecker\Sources\SourcePostType;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'register_post_type' ) ) {
        function register_post_type( $name, $args = array() ) {
                $GLOBALS['factchecker_test_post_types'][ $name ] = $args;
                return true;
        }
}

if ( ! function_exists( 'register_post_meta' ) ) {
        function register_post_meta( $type, $key, $args = array() ) {
                $GLOBALS['factchecker_test_post_meta'][ $type ][ $key ] = $args;
                return true;
        }
}

/**
 * Source fields in the REST API: feed address, fetch error and failure count (#469).
 */
final class SourceRestTest extends TestCase {

        protected function setUp(): void {
                $GLOBALS['factchecker_test_post_types'] = array();
                $GLOBALS['factchecker_test_post_meta']  = array();
                SourcePostType::register();
        }

        public function test_source_post_type_supports_custom_fields_for_rest_meta(): void {
                $type = $GLOBALS['factchecker_test_post_types'][ SourcePostType::NAME ] ?? array();

                $this->assertTrue( $type['show_in_rest'], 'the source type is available through REST' );
                $this->assertContains( 'custom-fields', $type['supports'], 'without custom-fields WordPress hides all registered meta in REST' );
        }

        public function test_error_fields_are_readable_through_rest(): void {
                $meta   = $GLOBALS['factchecker_test_post_meta'][ SourcePostType::NAME ] ?? array();
                $fields = array(
                        'fc_feed_url'   => array( 'string', '' ),
                        'fc_last_error' => array( 'string', '' ),
                        'fc_fail_count' => array( 'integer', 0 ),
                );

                foreach ( $fields as $key => $spec ) {
                        $this->assertArrayHasKey( $key, $meta, $key );
                        $this->assertTrue( $meta[ $key ]['show_in_rest'], $key );
                        $this->assertSame( $spec[0], $meta[ $key ]['type'], $key );
                        $this->assertSame( $spec[1], $meta[ $key ]['default'], $key );
                }
        }

        public function test_every_source_field_is_exposed_with_its_own_type(): void {
                $meta = $GLOBALS['factchecker_test_post_meta'][ SourcePostType::NAME ] ?? array();

                $this->assertSame( array_keys( SourcePostType::fields() ), array_keys( $meta ) );
                foreach ( SourcePostType::fields() as $key => $spec ) {
                        $this->assertTrue( $meta[ $key ]['show_in_rest'], $key );
                        $this->assertSame( $spec[0], $meta[ $key ]['type'], $key );
                }
        }
}
