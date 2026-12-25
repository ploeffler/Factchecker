<?php
// Stand-ins for BlocksyPostTest. Reuses the BlocksyHome stubs (guarded) and
// adds the single post calls. Every definition is guarded, so the other test
// files keep their own stubs.
require_once __DIR__ . '/BlocksyHomeStubs.php';

if ( ! function_exists( 'is_singular' ) ) {
	function is_singular( $types = '' ) {
		$type = (string) ( $GLOBALS['fc_singular_type'] ?? '' );
		if ( '' === $type ) {
			return false;
		}
		if ( '' === $types ) {
			return true;
		}
		return in_array( $type, (array) $types, true );
	}
}
if ( ! function_exists( 'get_the_content' ) ) {
	function get_the_content( $more_link_text = null, $strip_teaser = false ) {
		return (string) ( $GLOBALS['fc_the_content'] ?? '' );
	}
}
if ( ! function_exists( 'get_the_author' ) ) {
	function get_the_author() {
		return (string) ( $GLOBALS['fc_the_author'] ?? '' );
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $t ) {
		return strip_tags( (string) $t, '<p><a><strong><em><ul><li>' );
	}
}
