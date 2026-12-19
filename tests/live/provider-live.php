<?php
/**
 * Live test of one AI provider outside WordPress.
 *
 *   php tests/live/provider-live.php openhands   (key in env FACTCHECKER_KEY)
 *   php tests/live/provider-live.php ollama      (FACTCHECKER_BASE_URL, FACTCHECKER_MODEL)
 *
 * Minimal stand-ins for the WordPress functions the providers use; options
 * live in tests/live/.state.json so a second run reuses the OpenHands anchor.
 * Never prints the key and never stores it in .state.json.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$state_file = __DIR__ . '/.state.json';
$GLOBALS['fc_options'] = is_readable( $state_file ) ? (array) json_decode( file_get_contents( $state_file ), true ) : array();
register_shutdown_function( static function () use ( $state_file ) {
	// Keys come from the environment on every run and are never written to disk.
	$keep = array_filter( $GLOBALS['fc_options'], static fn( $name ) => ! str_contains( (string) $name, 'api_key' ), ARRAY_FILTER_USE_KEY );
	file_put_contents( $state_file, json_encode( $keep, JSON_PRETTY_PRINT ) );
} );

function get_option( $name, $default = false ) { return $GLOBALS['fc_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['fc_options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['fc_options'][ $name ] ); return true; }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
function esc_html( $s ) { return (string) $s; }
function wp_json_encode( $d ) { return json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
function wp_generate_password( $n = 12, $special = true ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function apply_filters( $hook, $value ) { return $value; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
class WP_Error { public function __construct( private string $m ) {} public function get_error_message() { return $this->m; } }
function wp_remote_request( $url, $args ) {
	$ch      = curl_init( $url );
	$headers = array();
	foreach ( $args['headers'] ?? array() as $k => $v ) { $headers[] = "$k: $v"; }
	curl_setopt_array( $ch, array(
		CURLOPT_CUSTOMREQUEST  => $args['method'] ?? 'GET',
		CURLOPT_HTTPHEADER     => $headers,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => (int) ( $args['timeout'] ?? 60 ),
	) );
	if ( isset( $args['body'] ) ) { curl_setopt( $ch, CURLOPT_POSTFIELDS, $args['body'] ); }
	$body = curl_exec( $ch );
	if ( false === $body ) { return new WP_Error( curl_error( $ch ) ); }
	$code = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	fwrite( STDERR, sprintf( "  %s %s -> %d\n", $args['method'] ?? 'GET', preg_replace( '/\?.*/', '', $url ), $code ) );
	if ( getenv( 'FACTCHECKER_DEBUG' ) ) { fwrite( STDERR, '    ' . substr( $body, 0, 1500 ) . "\n" ); }
	return array( 'code' => $code, 'body' => $body );
}

spl_autoload_register( static function ( $class ) {
	$file = dirname( __DIR__, 2 ) . '/plugin/cross-source-fact-check/src/' . str_replace( array( 'Factchecker\\', '\\' ), array( '', '/' ), $class ) . '.php';
	if ( is_readable( $file ) ) { require $file; }
} );

$provider = $argv[1] ?? 'openhands';
foreach ( array( 'api_key' => 'FACTCHECKER_KEY', 'base_url' => 'FACTCHECKER_BASE_URL', 'model' => 'FACTCHECKER_MODEL', 'llm_model' => 'FACTCHECKER_LLM_MODEL' ) as $field => $env ) {
	if ( false !== getenv( $env ) && '' !== getenv( $env ) ) {
		update_option( "factchecker_ai_{$provider}_{$field}", trim( getenv( $env ) ) );
	}
}

$ai = Factchecker\AI\Registry::make( $provider );
try {
	echo "1. Test: ", $ai->test(), "\n";
	if ( $ai instanceof Factchecker\AI\OpenHands && '' === (string) get_option( Factchecker\AI\OpenHands::OPT_CONVERSATION, '' ) ) {
		echo "2. Initialisieren …\n";
		print_r( $ai->initialize() );
		echo "   UI: ", get_option( Factchecker\AI\OpenHands::OPT_UI_URL, '' ), "\n";
	}
	echo "3. Prüfauftrag …\n";
	$schema = array(
		'type'                 => 'object',
		'properties'           => array(
			'aussagen' => array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'properties'           => array(
						'aussage'   => array( 'type' => 'string' ),
						'bewertung' => array( 'type' => 'string', 'enum' => array( 'mehrfach_belegt', 'einzelquelle', 'widerspruechlich' ) ),
					),
					'required'             => array( 'aussage', 'bewertung' ),
					'additionalProperties' => false,
				),
			),
		),
		'required'             => array( 'aussagen' ),
		'additionalProperties' => false,
	);
	$start  = microtime( true );
	$result = $ai->complete(
		'Zerlege das Ereignis in Kernaussagen und bewerte jede Aussage anhand der Quellen.',
		"Quelle A (orf.at): Bei einem Brand in Graz wurden zwei Menschen verletzt.\nQuelle B (derstandard.at): Ein Feuer in einem Grazer Wohnhaus forderte drei Verletzte.\nQuelle C (kleinezeitung.at): Die Feuerwehr Graz stand mit 40 Kräften im Einsatz.",
		$schema
	);
	printf( "   Antwort nach %.1f s:\n", microtime( true ) - $start );
	echo json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), "\n";
	echo "OK\n";
} catch ( Throwable $e ) {
	echo 'FEHLER: ', get_class( $e ), ': ', $e->getMessage(), "\n";
	exit( 1 );
}
