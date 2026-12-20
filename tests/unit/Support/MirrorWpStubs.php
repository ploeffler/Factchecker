<?php
// WordPress stand-ins for the display-instance tests: post meta, cron and a few helpers, in memory.
$GLOBALS['fc_test_meta'] = array();
$GLOBALS['fc_cron']      = array();
$GLOBALS['fc_scheduled'] = array();
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post, $key, $single = false ) {
		return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post, $key, $value ) {
		$GLOBALS['fc_test_meta'][ $post ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post, $key ) {
		unset( $GLOBALS['fc_test_meta'][ $post ][ $key ] );
		return true;
	}
}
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
if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post ) {
		return $GLOBALS['fc_post_type'][ $post ] ?? 'post';
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'test-salt-' . $scheme;
	}
}
if ( ! function_exists( 'wp_is_post_revision' ) ) {
	function wp_is_post_revision( $id ) {
		return false;
	}
}
if ( ! function_exists( 'wp_is_post_autosave' ) ) {
	function wp_is_post_autosave( $id ) {
		return false;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 1;
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['fc_transients'][ $key ] ?? false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['fc_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['fc_transients'][ $key ] );
		return true;
	}
}
