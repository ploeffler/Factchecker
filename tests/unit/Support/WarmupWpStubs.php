<?php
// Cron, action and spawn stand-ins for the warm-up tests, in memory.
$GLOBALS['fc_scheduled'] = $GLOBALS['fc_scheduled'] ?? array();
$GLOBALS['fc_spawned']   = $GLOBALS['fc_spawned'] ?? 0;
if ( ! function_exists( 'wp_next_scheduled' ) ) {
        function wp_next_scheduled( $hook ) {
                return $GLOBALS['fc_scheduled'][ $hook ] ?? false;
        }
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
        function wp_schedule_single_event( $time, $hook ) {
                $GLOBALS['fc_scheduled'][ $hook ] = $time;
                return true;
        }
}
if ( ! function_exists( 'spawn_cron' ) ) {
        function spawn_cron() {
                ++$GLOBALS['fc_spawned'];
                return true;
        }
}
if ( ! function_exists( 'do_action' ) ) {
        function do_action( $hook, ...$args ) {
                foreach ( $GLOBALS['factchecker_test_filters'][ $hook ] ?? array() as $callback ) {
                        $callback( ...$args );
                }
        }
}
