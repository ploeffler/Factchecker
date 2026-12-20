<?php
// WordPress admin stand-ins for ConnectionsPageTest. Every definition is guarded.
if ( ! defined( 'FACTCHECKER_FILE' ) ) {
	define( 'FACTCHECKER_FILE', '/wp/plugins/cross-source-fact-check/cross-source-fact-check.php' );
}
if ( ! defined( 'FACTCHECKER_VERSION' ) ) {
	define( 'FACTCHECKER_VERSION', '1.6.0' );
}
$GLOBALS['fc_admin_stubs'] = array(
	'current_user_can'  => static fn( $c ) => $GLOBALS['fc_wp']['can'] ?? true,
	'get_transient'     => static fn( $k ) => false,
	'delete_transient'  => static fn( $k ) => true,
	'set_transient'     => static fn( $k, $v, $t = 0 ) => true,
	'plugins_url'       => static fn( $p = '', $f = '' ) => 'https://example.com/wp-content/plugins/cross-source-fact-check/' . $p,
	'admin_url'         => static fn( $p = '' ) => 'https://example.com/wp-admin/' . $p,
	'wp_nonce_field'    => static function ( $a = '' ) {
		echo '<input type="hidden" name="_wpnonce" value="nonce">';
	},
	'submit_button'     => static function ( $text = '', $type = 'primary', $name = 'submit' ) {
		echo '<button type="submit" class="button ' . htmlspecialchars( (string) $type ) . '">' . htmlspecialchars( (string) $text ) . '</button>';
	},
	'selected'          => static function ( $a, $b = true ) {
		echo (string) $a === (string) $b ? ' selected="selected"' : '';
	},
	'checked'           => static function ( $a, $b = true ) {
		echo (string) $a === (string) $b ? ' checked="checked"' : '';
	},
	'esc_html_e'        => static function ( $t, $d = null ) {
		echo htmlspecialchars( (string) $t, ENT_QUOTES );
	},
	'esc_attr_e'        => static function ( $t, $d = null ) {
		echo htmlspecialchars( (string) $t, ENT_QUOTES );
	},
	'sanitize_text_field' => static fn( $t ) => trim( strip_tags( (string) $t ) ),
	'esc_url_raw'       => static fn( $u ) => filter_var( trim( (string) $u ), FILTER_VALIDATE_URL ) ? trim( (string) $u ) : '',
	'wp_unslash'        => static fn( $v ) => $v,
	'sanitize_key'      => static fn( $k ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ),
);
foreach ( $GLOBALS['fc_admin_stubs'] as $fc_name => $fc_fn ) {
	if ( ! function_exists( $fc_name ) ) {
		eval( 'function ' . $fc_name . '( ...$a ) { return ( $GLOBALS["fc_admin_stubs"]["' . $fc_name . '"] )( ...$a ); }' );
	}
}
