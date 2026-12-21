<?php
/**
 * Prüfstand für #68 und #151 (kein Teil der CI, kein Plugin-Code): trägt der MCP-Connector der Anbieter
 * zusammen mit einer Ausgabe nach JSON-Schema, auch mit zwei Servern, und läuft die Werkzeug-Schleife
 * über eine OpenAI-kompatible Schnittstelle (Ollama)?
 *
 * SICHERHEIT: Ohne beide Freigaben läuft nichts gegen das Netz. Peter muss Limit und Okay setzen:
 *   FC_LIVE_OK=ja            (ausdrückliches Okay von Peter)
 *   FC_LIVE_MAX_USD=0.50     (höchste erlaubte Ausgabe dieses Laufs, nur zur Kontrolle: Anthropic/OpenAI werden
 *                             mit max_tokens begrenzt, Apify/Tavily nur mit lesenden Werkzeugen)
 * Mit --dry werden nur die Anfragen gebaut und mit "***" statt Schlüsseln ausgegeben (kein Netz, keine Kosten).
 *
 *   php tests/live/mcp-pruefstand.php anthropic [--two] [--dry]
 *   php tests/live/mcp-pruefstand.php openai    [--two] [--dry]
 *   php tests/live/mcp-pruefstand.php compat    [--dry]   (OpenAI-kompatibel, z. B. Ollama: COMPAT_BASE_URL, COMPAT_MODEL)
 *
 * Umgebung: ANTHROPIC_API_KEY, OPENAI_API_KEY, APIFY_TOKEN (Server 1, nur "search-actors"), optional für --two
 * TAVILY_TOKEN (Server 2, https://mcp.tavily.com/mcp, nur "tavily-search"), ANTHROPIC_MODEL, OPENAI_MODEL.
 * Schlüssel kommen nur aus der Umgebung und werden nie ausgegeben oder gespeichert.
 *
 * Nicht automatisiert (von Hand, Beschreibung im Issue #68, Schritt 1):
 *   - Managed Agents (#154, nicht in 1.10).
 *   - OpenHands: ob sich MCP je Konversation per API einrichten lässt (laut Doku nicht).
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$dry = in_array( '--dry', $argv, true );
$two = in_array( '--two', $argv, true );
if ( ! $dry && ( 'ja' !== getenv( 'FC_LIVE_OK' ) || (float) getenv( 'FC_LIVE_MAX_USD' ) <= 0 ) ) {
	fwrite( STDERR, "Gestoppt: ohne FC_LIVE_OK=ja und FC_LIVE_MAX_USD>0 (Freigabe und Limit von Peter) läuft nichts. Mit --dry nur Anfragen anzeigen.\n" );
	exit( 3 );
}

function post_json( string $url, array $headers, array $body ): array {
	global $dry;
	if ( $dry ) {
		echo mask( $url . ' ' . json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), "\n";
		return array( 0, array() );
	}
	$ch = curl_init( $url );
	$h  = array( 'Content-Type: application/json' );
	foreach ( $headers as $k => $v ) {
		$h[] = "$k: $v";
	}
	curl_setopt_array( $ch, array(
		CURLOPT_POST           => true,
		CURLOPT_POSTFIELDS     => json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		CURLOPT_HTTPHEADER     => $h,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 180,
	) );
	$raw  = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	return array( $code, false === $raw ? array( 'curl_error' => curl_error( $ch ) ) : (array) json_decode( $raw, true ) );
}

function mask( string $text ): string {
	foreach ( array( 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'APIFY_TOKEN', 'TAVILY_TOKEN', 'COMPAT_API_KEY' ) as $name ) {
		$v = (string) getenv( $name );
		if ( '' !== $v ) {
			$text = str_replace( $v, '***', $text );
		}
	}
	return $text;
}

function need( string $name ): string {
	$v = (string) getenv( $name );
	if ( '' === $v ) {
		fwrite( STDERR, "Fehlt in der Umgebung: $name\n" );
		exit( 2 );
	}
	return $v;
}

$schema = array(
	'type'                 => 'object',
	'properties'           => array(
		'actor_count' => array( 'type' => 'integer' ),
		'first_actor' => array( 'type' => 'string' ),
	),
	'required'             => array( 'actor_count', 'first_actor' ),
	'additionalProperties' => false,
);
$prompt = 'Use the search-actors tool once to search the Apify Store for "website content crawler". Then answer only with the JSON object: actor_count = number of actors found, first_actor = name of the first one.';
$mode   = $argv[1] ?? '';
$report = array( 'mode' => $mode );

if ( 'anthropic' === $mode ) {
	$headers = array(
		'x-api-key'         => need( 'ANTHROPIC_API_KEY' ),
		'anthropic-version' => '2023-06-01',
		'anthropic-beta'    => 'mcp-client-2026-11-21',
	);
	$server  = array(
		'type'                => 'url',
		'url'                 => 'https://mcp.apify.com',
		'name'                => 'apify',
		'authorization_token' => need( 'APIFY_TOKEN' ),
	);
	$servers = array( $server );
	$toolset = array( array( 'type' => 'mcp_toolset', 'mcp_server_name' => 'apify', 'default_config' => array( 'enabled' => false ), 'configs' => array( 'search-actors' => array( 'enabled' => true ) ) ) );
	if ( $two ) {
		$servers[] = array( 'type' => 'url', 'url' => 'https://mcp.tavily.com/mcp', 'name' => 'tavily', 'authorization_token' => need( 'TAVILY_TOKEN' ) );
		$toolset[] = array( 'type' => 'mcp_toolset', 'mcp_server_name' => 'tavily', 'default_config' => array( 'enabled' => false ), 'configs' => array( 'tavily-search' => array( 'enabled' => true ) ) );
	}
	$base    = array(
		'model'       => getenv( 'ANTHROPIC_MODEL' ) ?: 'claude-sonnet-5-5',
		'max_tokens'  => 1024,
		'messages'    => array( array( 'role' => 'user', 'content' => $prompt ) ),
		'mcp_servers' => $servers,
		'tools'       => $toolset,
	);
	foreach ( array(
		'ohne_schema' => $base,
		'mit_schema'  => $base + array( 'output_config' => array( 'format' => array( 'type' => 'json_schema', 'schema' => $schema ) ) ),
	) as $name => $body ) {
		list( $code, $data ) = post_json( 'https://api.anthropic.com/v1/messages', $headers, $body );
		$types               = array_map( static fn( $b ) => $b['type'] ?? '?', (array) ( $data['content'] ?? array() ) );
		$text                = '';
		foreach ( (array) ( $data['content'] ?? array() ) as $b ) {
			if ( 'text' === ( $b['type'] ?? '' ) ) {
				$text = (string) $b['text'];
			}
		}
		$report[ $name ] = array(
			'http'         => $code,
			'fehler'       => mask( (string) ( $data['error']['message'] ?? '' ) ),
			'fehlertyp'    => $data['error']['type'] ?? '',
			'blocktypen'   => $types,
			'json_gueltig' => is_array( json_decode( $text, true ) ),
			'schema_ok'    => is_array( $j = json_decode( $text, true ) ) && isset( $j['actor_count'], $j['first_actor'] ),
			'tokens'       => $data['usage'] ?? null,
			'stop_reason'  => $data['stop_reason'] ?? null,
		);
	}
} elseif ( 'openai' === $mode ) {
	$headers = array( 'Authorization' => 'Bearer ' . need( 'OPENAI_API_KEY' ) );
	$tools   = array( array( 'type' => 'mcp', 'server_label' => 'apify', 'server_url' => 'https://mcp.apify.com', 'authorization' => need( 'APIFY_TOKEN' ), 'allowed_tools' => array( 'search-actors' ), 'require_approval' => 'never' ) );
	if ( $two ) {
		$tools[] = array( 'type' => 'mcp', 'server_label' => 'tavily', 'server_url' => 'https://mcp.tavily.com/mcp', 'authorization' => need( 'TAVILY_TOKEN' ), 'allowed_tools' => array( 'tavily-search' ), 'require_approval' => 'never' );
	}
	$body    = array(
		'model'  => getenv( 'OPENAI_MODEL' ) ?: 'gpt-4.1-mini',
		'input'  => $prompt,
		'tools'  => $tools,
		'text'   => array( 'format' => array( 'type' => 'json_schema', 'name' => 'result', 'schema' => $schema, 'strict' => true ) ),
		'max_output_tokens' => 1024,
	);
	list( $code, $data ) = post_json( 'https://api.openai.com/v1/responses', $headers, $body );
	$types               = array_map( static fn( $o ) => $o['type'] ?? '?', (array) ( $data['output'] ?? array() ) );
	$report['responses'] = array(
		'http'       => $code,
		'fehler'     => mask( (string) ( $data['error']['message'] ?? '' ) ),
		'ausgabearten' => $types,
		'tokens'     => $data['usage'] ?? null,
	);
} elseif ( 'compat' === $mode ) {
	// Werkzeug-Schleife wie in 1.10 (B2): die Funktion "search-actors" kommt als function-Werkzeug, der Prüfstand ruft den
	// MCP-Server von Hand (tools/call) und gibt das Ergebnis zurück; höchstens 3 Runden.
	$base    = rtrim( (string) getenv( 'COMPAT_BASE_URL' ), '/' ) ?: 'http://127.0.0.1:11434/v1';
	$headers = getenv( 'COMPAT_API_KEY' ) ? array( 'Authorization' => 'Bearer ' . getenv( 'COMPAT_API_KEY' ) ) : array();
	$apify   = need( 'APIFY_TOKEN' );
	$msgs    = array( array( 'role' => 'user', 'content' => $prompt ) );
	$fn      = array( 'type' => 'function', 'function' => array( 'name' => 'search-actors', 'description' => 'Search the Apify Store', 'parameters' => array( 'type' => 'object', 'properties' => array( 'search' => array( 'type' => 'string' ) ), 'required' => array( 'search' ) ) ) );
	$rounds  = array();
	for ( $i = 0; $i < 3; $i++ ) {
		list( $code, $data ) = post_json( $base . '/chat/completions', $headers, array( 'model' => getenv( 'COMPAT_MODEL' ) ?: 'llama3.1', 'messages' => $msgs, 'tools' => array( $fn ), 'max_tokens' => 512 ) );
		$m     = $data['choices'][0]['message'] ?? array();
		$calls = (array) ( $m['tool_calls'] ?? array() );
		$rounds[] = array( 'http' => $code, 'werkzeugaufrufe' => count( $calls ), 'text_laenge' => strlen( (string) ( $m['content'] ?? '' ) ) );
		if ( $dry || ! $calls ) {
			break;
		}
		$msgs[] = $m;
		foreach ( $calls as $call ) {
			$args = (array) json_decode( (string) ( $call['function']['arguments'] ?? '{}' ), true );
			list( , $res ) = post_json( 'https://mcp.apify.com', array( 'Authorization' => 'Bearer ' . $apify, 'Accept' => 'application/json, text/event-stream' ), array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => array( 'name' => 'search-actors', 'arguments' => $args ) ) );
			$msgs[] = array( 'role' => 'tool', 'tool_call_id' => $call['id'] ?? '', 'content' => mask( substr( json_encode( $res ), 0, 4000 ) ) );
		}
	}
	$report['runden'] = $rounds;
} else {
	fwrite( STDERR, "Aufruf: php tests/live/mcp-pruefstand.php anthropic|openai|compat [--two] [--dry]\n" );
	exit( 2 );
}
echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), "\n";
