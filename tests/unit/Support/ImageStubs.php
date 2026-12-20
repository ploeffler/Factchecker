<?php
// Stand-ins used by ImageDriversTest.
if ( ! function_exists( 'wp_tempnam' ) ) {
	function wp_tempnam( $name = '' ) {
		return tempnam( sys_get_temp_dir(), 'fc' );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
