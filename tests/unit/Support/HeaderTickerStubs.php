<?php
// Stand-ins for the BlocksyHeaderTickerTest. Every definition is guarded, so
// the other test files keep their own stubs.
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return 'https://site.example/?p=' . $id;
	}
}
if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post = 0 ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return (string) ( $GLOBALS['fc_home_feed_titles'][ $id ] ?? $GLOBALS['fc_test_title'] ?? '' );
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post, $key = '', $single = false ) {
		return $GLOBALS['fc_test_meta'][ $post ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		$GLOBALS['fc_home_feed_styles'][] = $handle;
	}
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = false ) {
		$GLOBALS['fc_header_ticker_scripts'][] = $handle;
	}
}
if ( ! function_exists( 'blocksy_rand_md5' ) ) {
	function blocksy_rand_md5() {
		$GLOBALS['fc_blocksy_rand'] = (int) ( $GLOBALS['fc_blocksy_rand'] ?? 0 ) + 1;
		return 'fc_block_' . $GLOBALS['fc_blocksy_rand'];
	}
}
if ( ! function_exists( 'blocksy_default_akg' ) ) {
	function blocksy_default_akg( $keys, $array_or_object, $default_value ) {
		$key = is_array( $keys ) ? (string) reset( $keys ) : (string) $keys;
		if ( is_array( $array_or_object ) && array_key_exists( $key, $array_or_object ) ) {
			return $array_or_object[ $key ];
		}
		if ( is_object( $array_or_object ) && isset( $array_or_object->{$key} ) ) {
			return $array_or_object->{$key};
		}
		return $default_value;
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
if ( ! function_exists( 'blocksy_attr_to_html' ) ) {
	function blocksy_attr_to_html( $attributes ) {
		$out = array();
		foreach ( (array) $attributes as $name => $value ) {
			$out[] = $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return implode( ' ', $out );
	}
}
