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
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $file ) {
		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- test stand-in.
	}
}
