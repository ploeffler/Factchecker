<?php
// WordPress HTTP stand-ins for the AI connection tests. Set $GLOBALS['fc_ai_http'] to
// callable( string $url, array $args ): array{0:int,1:mixed} (status, decoded body).
$GLOBALS['fc_ai_http']  = null;
$GLOBALS['fc_ai_calls'] = array();
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/\\' );
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $x ) {
		return $x instanceof \WP_Error;
	}
}
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['fc_ai_calls'][] = array( 'url' => $url, 'args' => $args );
		$pre = apply_filters( 'pre_http_request', false, $args, $url );
		if ( false !== $pre ) {
			return $pre;
		}
		$reply = ( $GLOBALS['fc_ai_http'] )( $url, $args );
		return array( 'code' => $reply[0], 'body' => is_string( $reply[1] ) ? $reply[1] : json_encode( $reply[1] ), 'headers' => $reply[2] ?? array() );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $r ) {
		return $r['response']['code'] ?? $r['code'] ?? 0;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) {
		return $r['body'] ?? '';
	}
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $n = 12, $special = true ) {
		static $i = 0;
		return substr( str_pad( 'm' . ++$i, $n, 'x' ), 0, $n );
	}
}
