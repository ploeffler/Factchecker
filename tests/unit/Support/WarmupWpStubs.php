<?php
// Action stand-in for the run tests, in memory.
if ( ! function_exists( 'do_action' ) ) {
        function do_action( $hook, ...$args ) {
                foreach ( $GLOBALS['factchecker_test_filters'][ $hook ] ?? array() as $callback ) {
                        $callback( ...$args );
                }
        }
}
