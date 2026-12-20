<?php
/**
 * Prüfstand für #68 (kein Teil der CI, kein Plugin-Code): trägt der MCP-Connector der Anbieter
 * zusammen mit einer Ausgabe nach JSON-Schema?
 *
 *   ANTHROPIC_API_KEY=... APIFY_TOKEN=... php tests/live/mcp-pruefstand.php anthropic
 *   OPENAI_API_KEY=...    APIFY_TOKEN=... php tests/live/mcp-pruefstand.php openai
 *
 * Optional: ANTHROPIC_MODEL, OPENAI_MODEL, ANTHROPIC_WORKSPACE_ID. Schlüssel kommen nur aus der Umgebung und
 * werden nie ausgegeben oder gespeichert. Es wird nur das kostenlose, lesende Werkzeug "search-actors" des
 * Apify-MCP-Servers erlaubt (kein Actor-Lauf, keine Apify-Kosten); die Antwort ist auf wenige Tokens begrenzt.
 *
 * Nicht automatisiert (von Hand, Beschreibung im Issue #68, Schritt 1):
 *   - Managed Agents: eigener Workspace und eigener Console-Schlüssel nur für Agenten (Entscheidung 7),
 *     Vault mit static_bearer für https://mcp.apify.com, Kosten je Sitzung ablesen.
 *   - OpenHands: ob sich MCP je Konversation per API einrichten lässt (laut Doku nicht).
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

function post_json( string $url, array $headers, array $body ): array {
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
	foreach ( array( 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'APIFY_TOKEN' ) as $name ) {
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
	$base    = array(
		'model'       => getenv( 'ANTHROPIC_MODEL' ) ?: 'claude-sonnet-5-5',
		'max_tokens'  => 1024,
		'messages'    => array( array( 'role' => 'user', 'content' => $prompt ) ),
		'mcp_servers' => array( $server ),
		'tools'       => array( array( 'type' => 'mcp_toolset', 'mcp_server_name' => 'apify', 'default_config' => array( 'enabled' => false ), 'configs' => array( 'search-actors' => array( 'enabled' => true ) ) ) ),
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
	$body    = array(
		'model'  => getenv( 'OPENAI_MODEL' ) ?: 'gpt-4.1-mini',
		'input'  => $prompt,
		'tools'  => array( array( 'type' => 'mcp', 'server_label' => 'apify', 'server_url' => 'https://mcp.apify.com', 'authorization' => need( 'APIFY_TOKEN' ), 'allowed_tools' => array( 'search-actors' ), 'require_approval' => 'never' ) ),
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
} else {
	fwrite( STDERR, "Aufruf: php tests/live/mcp-pruefstand.php anthropic|openai\n" );
	exit( 2 );
}
echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), "\n";
