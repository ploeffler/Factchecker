<?php
// WordPress stand-ins for GitHubUpdaterTest. Every definition is guarded so other tests can bring their own.
if ( ! defined( 'FACTCHECKER_VERSION' ) ) {
	define( 'FACTCHECKER_VERSION', '1.6.0' );
}
if ( ! defined( 'FACTCHECKER_FILE' ) ) {
	define( 'FACTCHECKER_FILE', '/wp/plugins/cross-source-fact-check/cross-source-fact-check.php' );
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {}
}
$GLOBALS['fc_wp'] = array(
	'transients' => array(),
	'can'        => true,
	'http'       => null,
	'http_calls' => 0,
	'updates'    => 0,
);
$fc_stubs = array(
	'plugin_basename'            => function ( $f ) {
		return 'cross-source-fact-check/cross-source-fact-check.php';
	},
	'get_site_transient'         => function ( $k ) {
		return $GLOBALS['fc_wp']['transients'][ $k ] ?? false;
	},
	'set_site_transient'         => function ( $k, $v, $ttl = 0 ) {
		$GLOBALS['fc_wp']['transients'][ $k ] = $v;
		$GLOBALS['fc_wp']['ttl'][ $k ]        = $ttl;
		return true;
	},
	'delete_site_transient'      => function ( $k ) {
		unset( $GLOBALS['fc_wp']['transients'][ $k ] );
		return true;
	},
	'current_user_can'           => function ( $c ) {
		return $GLOBALS['fc_wp']['can'];
	},
	'is_wp_error'                => function ( $x ) {
		return $x instanceof WP_Error;
	},
	'wp_remote_get'              => function ( $url, $args = array() ) {
		++$GLOBALS['fc_wp']['http_calls'];
		return $GLOBALS['fc_wp']['http'];
	},
	'wp_remote_retrieve_response_code' => function ( $r ) {
		return $r['code'];
	},
	'wp_remote_retrieve_header'  => function ( $r, $h ) {
		return $r['headers'][ $h ] ?? '';
	},
	'wp_remote_retrieve_body'    => function ( $r ) {
		return $r['body'];
	},
	'wp_update_plugins'          => function () {
		++$GLOBALS['fc_wp']['updates'];
	},
	'admin_url'                  => function ( $p = '' ) {
		return 'https://example.com/wp-admin/' . $p;
	},
	'wp_nonce_url'               => function ( $u, $a ) {
		return $u . '&_wpnonce=abc';
	},
);
foreach ( $fc_stubs as $fc_name => $fc_fn ) {
	if ( ! function_exists( $fc_name ) ) {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged
		eval( 'function ' . $fc_name . '() { return call_user_func_array( $GLOBALS["fc_stubs"]["' . $fc_name . '"], func_get_args() ); }' );
	}
}
$GLOBALS['fc_stubs'] = $fc_stubs;
