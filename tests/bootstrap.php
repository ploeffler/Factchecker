<?php
// Minimal constants so plugin classes load outside WordPress in unit tests.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
require dirname( __DIR__ ) . '/vendor/autoload.php';
// Stand-ins for the few WordPress functions the parsers touch.
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}
foreach ( array( '__', 'esc_html__', 'esc_attr__', 'esc_attr', 'esc_url' ) as $factchecker_fn ) {
	if ( ! function_exists( $factchecker_fn ) ) {
		eval( 'function ' . $factchecker_fn . '( $text, $domain = null ) { return "esc_url" === __FUNCTION__ || "__" === __FUNCTION__ ? (string) $text : htmlspecialchars( (string) $text, ENT_QUOTES ); }' );
	}
}
if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = null ) {
		return 1 === (int) $number ? $single : $plural;
	}
}
if ( ! function_exists( 'absint' ) ) {
        function absint( $value ) {
                return abs( (int) $value );
        }
}
if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( $class ) {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'get_the_time' ) ) {
	function get_the_time( $format = '', $post = null ) {
		$id    = is_object( $post ) ? (int) $post->ID : (int) $post;
		$value = $GLOBALS['fc_home_feed_times'][ $id ] ?? '2026-12-23 10:00:00';
		if ( 'c' === $format ) {
			return '2026-12-23T10:00:00+00:00';
		}
		if ( 'Y-m-d' === $format ) {
			return substr( $value, 0, 10 );
		}
		if ( 'H:i' === $format ) {
			return substr( $value, 11, 5 );
		}
		if ( '' === $format ) {
			return $value;
		}
		return gmdate( (string) $format, (int) strtotime( $value ) );
	}
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		if ( null === $timestamp ) {
			return (string) ( $GLOBALS['fc_home_feed_today'] ?? '2026-12-23' );
		}
		return gmdate( (string) $format, (int) $timestamp );
	}
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
		return json_encode( $data, $flags, $depth );
	}
}

// In-memory options, filters and locale for tests that need them (Connections).
$GLOBALS['factchecker_test_options'] = array();
$GLOBALS['factchecker_test_filters'] = array();
$GLOBALS['factchecker_test_locale']  = 'de_DE';
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $GLOBALS['factchecker_test_options'][ $name ] ?? $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['factchecker_test_options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		unset( $GLOBALS['factchecker_test_options'][ $name ] );
		return true;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['factchecker_test_filters'][ $hook ][] = $callback;
		return true;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		return add_filter( $hook, $callback, $priority, $args );
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		foreach ( $GLOBALS['factchecker_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}
if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() {
		return $GLOBALS['factchecker_test_locale'];
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://site.example/wp-admin/' . $path;
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return $GLOBALS['factchecker_test_transients'][ $key ] ?? false;
	}
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['factchecker_test_transients'][ $key ] = $value;
		return true;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['factchecker_test_transients'][ $key ] );
		return true;
	}
}
/**
 * Clears options, filters and locale between tests.
 */
function factchecker_test_reset(): void {
	$GLOBALS['factchecker_test_options'] = array();
	$GLOBALS['factchecker_test_filters'] = array();
	$GLOBALS['factchecker_test_locale']  = 'de_DE';
	$GLOBALS['factchecker_test_transients'] = array();
}
