<?php
/**
 * Prüfstand für #68, #151 und #154 (kein Teil der CI, kein Plugin-Code).
 *
 * Was er prüft:
 *   anthropic  Trägt der MCP-Connector zusammen mit output_config.format (JSON-Schema)?
 *              Zwei Varianten (ohne/mit Schema), mit --two ein zweiter Server.
 *   openai     Dasselbe über die Responses-API (MCP-Werkzeuge und text.format).
 *   compat     Werkzeug-Schleife über eine OpenAI-kompatible Schnittstelle (z. B. Ollama).
 *   mcp        Ein MCP-Server allein: initialize, tools/list, ein lesendes Werkzeug.
 *   managed    Managed Agents (#154): Konto, Guthaben, Vault (static_bearer) und auf Wunsch
 *              eine Sitzung mit Kostenmessung.
 *
 * HARTES TAGESLIMIT (Peter, #424/D4): 5,00 EUR pro Kalendertag über alle Läufe dieses Skripts.
 * Der Verbrauch steht in tests/live/.mcp-pruefstand-kosten.json; jede Anfrage reserviert vorher
 * ihren Höchstpreis, danach wird die Reservierung durch den gemessenen Wert ersetzt.
 * FC_LIVE_MAX_EUR kann das Limit nur senken, nie erhöhen.
 *
 * Freigabe: ohne FC_LIVE_OK=ja und ein positives Limit läuft nichts gegen das Netz.
 * Mit --dry werden nur die Anfragen gebaut und mit "***" statt Schlüsseln ausgegeben (kein Netz,
 * keine Kosten, keine Änderung am Kostenstand).
 *
 *   php tests/live/mcp-pruefstand.php anthropic [--two] [--dry]
 *   php tests/live/mcp-pruefstand.php openai    [--two] [--dry]
 *   php tests/live/mcp-pruefstand.php compat    [--dry]
 *   php tests/live/mcp-pruefstand.php mcp       [--dry]
 *   php tests/live/mcp-pruefstand.php managed   [--session] [--vault] [--dry]
 *
 * Umgebung (Schlüssel nur aus der Umgebung, nie im Code, nie in der Ausgabe):
 *   ANTHROPIC_API_KEY, FC_ANTHROPIC_WORKSPACE_ID (nötig bei nicht workspace-gebundenen
 *   Schlüsseln), ANTHROPIC_MODEL
 *   OPENAI_API_KEY, OPENAI_MODEL
 *   APIFY_TOKEN (nur "search-actors"), TAVILY_KEY oder TAVILY_TOKEN (nur "tavily_search")
 *   FC_MCP_URL, FC_MCP_TOKEN_ENV, FC_MCP_TOOL, FC_MCP_QUERY
 *   OPENHANDS_API_KEY, OPENHANDS_BASE_URL, FC_VAULT_SECRET_NAME, FC_SESSION_RESERVE_EUR
 *   FC_LIVE_OK, FC_LIVE_MAX_EUR
 *
 * Preise sind grobe Listenpreise in USD und werden mit 0,90 USD je EUR (bewusst vorsichtig)
 * in EUR gerechnet. Die Kosten einer Managed-Sitzung kommen aus der API (metrics.accumulated_cost
 * und die Abrechnung der Organisation).
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_LIMIT_EUR        = 5.00;
const FC_USD_JE_EUR       = 0.90;
const FC_KOSTEN_DATEI     = __DIR__ . '/.mcp-pruefstand-kosten.json';
const FC_SITZUNG_SEKUNDEN = 300;

$optionen = array(
	'dry'     => in_array( '--dry', $argv, true ),
	'two'     => in_array( '--two', $argv, true ),
	'session' => in_array( '--session', $argv, true ),
	'vault'   => in_array( '--vault', $argv, true ),
);

$modus = '';
foreach ( array_slice( $argv, 1 ) as $argument ) {
	if ( ! str_starts_with( (string) $argument, '--' ) ) {
		$modus = (string) $argument;
		break;
	}
}

$grenze = budget_grenze();
if ( ! $optionen['dry'] && ( 'ja' !== getenv( 'FC_LIVE_OK' ) || $grenze <= 0 ) ) {
	stopp( 3, 'Gestoppt: ohne FC_LIVE_OK=ja und FC_LIVE_MAX_EUR>0 (Freigabe und Limit von Peter) läuft nichts. Mit --dry nur Anfragen anzeigen.' );
}

/**
 * Ende mit Meldung (Schlüssel maskiert).
 *
 * @param int    $code Rückgabewert.
 * @param string $text Meldung.
 */
function stopp( int $code, string $text ): void {
	fwrite( STDERR, maskieren( $text ) . "\n" );
	exit( $code );
}

/**
 * Wert aus der Umgebung, leer wenn nicht gesetzt.
 *
 * @param string $name Name.
 */
function umgebung( string $name ): string {
	return trim( (string) getenv( $name ) );
}

/**
 * Pflichtwert aus der Umgebung; der Wert selbst wird nie ausgegeben.
 *
 * @param string $name Name.
 */
function schluessel( string $name ): string {
	$wert = umgebung( $name );
	if ( '' === $wert ) {
		stopp( 2, 'Fehlt in der Umgebung: ' . $name );
	}
	return $wert;
}

/**
 * Erster gesetzte Wert aus einer Liste von Umgebungsnamen.
 *
 * @param string[] $namen Namen.
 */
function erster_schluessel( array $namen ): string {
	foreach ( $namen as $name ) {
		$wert = umgebung( $name );
		if ( '' !== $wert ) {
			return $wert;
		}
	}
	return '';
}

/**
 * Ersetzt jeden Wert einer Umgebungsvariablen, deren Name nach einem Schlüssel klingt.
 *
 * @param string $text Text.
 */
function maskieren( string $text ): string {
	foreach ( (array) getenv() as $name => $wert ) {
		$wert = (string) $wert;
		if ( strlen( $wert ) >= 8 && preg_match( '/(KEY|TOKEN|SECRET|PASSWORD)$/i', (string) $name ) ) {
			$text = str_replace( $wert, '***', $text );
		}
	}
	return $text;
}

/**
 * Ersetzt vertrauliche Felder durch "***", damit --dry keine Schlüssel zeigt.
 *
 * @param mixed  $wert      Wert.
 * @param string $feld      Feldname.
 * @return mixed
 */
function entschaerfen( $wert, string $feld = '' ) {
	if ( is_array( $wert ) ) {
		$sauber = array();
		foreach ( $wert as $name => $inhalt ) {
			$sauber[ $name ] = entschaerfen( $inhalt, (string) $name );
		}
		return $sauber;
	}
	if ( '' !== $feld && preg_match( '/^(authorization|authorization_token|proxy_authorization|x-api-key|api_key|apikey|token|access_token|refresh_token|mcp_token|bearer|value|secret|password)$/i', $feld ) ) {
		return '***';
	}
	return $wert;
}

/**
 * Fehlertext einer API-Antwort, maskiert.
 *
 * @param array<string,mixed> $daten Antwort.
 */
function fehlertext( array $daten ): string {
	$fehler = $daten['error']['message'] ?? ( $daten['detail'] ?? ( $daten['message'] ?? '' ) );
	if ( is_array( $fehler ) ) {
		$fehler = (string) json_encode( $fehler, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
	return maskieren( (string) $fehler );
}

/**
 * Tagesgrenze in EUR: FC_LIVE_MAX_EUR, sonst FC_LIVE_MAX_USD umgerechnet, sonst das harte Limit.
 */
function budget_grenze(): float {
	$gewuenscht = umgebung( 'FC_LIVE_MAX_EUR' );
	if ( '' === $gewuenscht ) {
		$usd = umgebung( 'FC_LIVE_MAX_USD' );
		return '' === $usd ? FC_LIMIT_EUR : min( FC_LIMIT_EUR, (float) str_replace( ',', '.', $usd ) / FC_USD_JE_EUR );
	}
	$betrag = (float) str_replace( ',', '.', $gewuenscht );
	if ( $betrag <= 0 ) {
		stopp( 3, 'FC_LIVE_MAX_EUR muss größer als 0 sein.' );
	}
	if ( $betrag > FC_LIMIT_EUR + 0.000001 ) {
		stopp( 3, sprintf( 'FC_LIVE_MAX_EUR=%s liegt über dem harten Tageslimit von %.2f EUR (Peter, #424/D4).', $gewuenscht, FC_LIMIT_EUR ) );
	}
	return $betrag;
}

/**
 * Kostenstand des Tages.
 *
 * @return array{tag:string,ausgegeben_eur:float,posten:array<int,array<string,mixed>>}
 */
function budget(): array {
	$leer = array(
		'tag'            => gmdate( 'Y-m-d' ),
		'ausgegeben_eur' => 0.0,
		'posten'         => array(),
	);
	if ( ! is_readable( FC_KOSTEN_DATEI ) ) {
		return $leer;
	}
	$daten = json_decode( (string) file_get_contents( FC_KOSTEN_DATEI ), true );
	if ( ! is_array( $daten ) || ( $daten['tag'] ?? '' ) !== gmdate( 'Y-m-d' ) ) {
		return $leer;
	}
	$daten['ausgegeben_eur'] = (float) ( $daten['ausgegeben_eur'] ?? 0.0 );
	$daten['posten']         = is_array( $daten['posten'] ?? null ) ? $daten['posten'] : array();
	return $daten;
}

/**
 * Schreibt den Kostenstand.
 *
 * @param array<string,mixed> $daten Stand.
 */
function budget_schreiben( array $daten ): void {
	file_put_contents( FC_KOSTEN_DATEI, (string) json_encode( $daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n", LOCK_EX );
}

/**
 * Reserviert den Höchstpreis einer Anfrage. Bricht ab, wenn das Tageslimit nicht reicht.
 *
 * @param float  $schaetzung_eur Höchstpreis in EUR.
 * @param string $modus         Modus.
 * @param string $was           Kurze Beschreibung.
 * @return int|null Index des Postens (null im Trockenlauf).
 */
function budget_reservieren( float $schaetzung_eur, string $modus, string $was ): ?int {
	global $optionen;
	if ( $schaetzung_eur <= 0 ) {
		return null;
	}
	$daten = budget();
	$rest  = budget_grenze() - $daten['ausgegeben_eur'];
	if ( $schaetzung_eur > $rest + 0.000001 ) {
		stopp( 4, sprintf( 'Budget erschöpft: %.2f EUR von %.2f EUR verbraucht, %.2f EUR angefordert (%s). Heute kein Lauf mehr.', $daten['ausgegeben_eur'], budget_grenze(), $schaetzung_eur, $was ) );
	}
	if ( $optionen['dry'] ) {
		echo '[dry] reserviert ', eur( $schaetzung_eur ), ' für ', $was, "\n";
		return null;
	}
	$daten['ausgegeben_eur'] += $schaetzung_eur;
	$daten['posten'][]        = array(
		'zeit'           => gmdate( 'c' ),
		'modus'          => $modus,
		'was'            => $was,
		'schaetzung_eur' => round( $schaetzung_eur, 4 ),
		'ist_eur'        => null,
	);
	budget_schreiben( $daten );
	return count( $daten['posten'] ) - 1;
}

/**
 * Ersetzt die Reservierung durch den gemessenen Wert.
 *
 * @param int|null $index   Index aus budget_reservieren().
 * @param float    $ist_eur Gemessene Kosten in EUR.
 */
function budget_buchen( ?int $index, float $ist_eur ): void {
	if ( null === $index ) {
		return;
	}
	$daten = budget();
	if ( ! isset( $daten['posten'][ $index ] ) ) {
		return;
	}
	$schaetzung                           = (float) ( $daten['posten'][ $index ]['schaetzung_eur'] ?? 0.0 );
	$daten['posten'][ $index ]['ist_eur'] = round( $ist_eur, 4 );
	$daten['ausgegeben_eur']              = max( 0.0, $daten['ausgegeben_eur'] + $ist_eur - $schaetzung );
	budget_schreiben( $daten );
}

/**
 * EUR-Betrag für die Ausgabe.
 *
 * @param float $betrag Betrag.
 */
function eur( float $betrag ): string {
	return number_format( $betrag, 2, ',', '.' ) . ' EUR';
}

/**
 * Listenpreis in USD für eine Anfrage (grob, bewusst eher zu hoch).
 *
 * @param string $modell Modell.
 * @param int    $ein    Eingabe-Token.
 * @param int    $aus    Ausgabe-Token.
 */
function preis_usd( string $modell, int $ein, int $aus ): float {
	$saetze = array(
		'opus'         => array( 15.0, 75.0 ),
		'sonnet'       => array( 3.0, 15.0 ),
		'haiku'        => array( 1.0, 5.0 ),
		'gpt-4.1-mini' => array( 0.4, 1.6 ),
		'gpt-4.1'      => array( 2.0, 8.0 ),
		'deepseek'     => array( 0.3, 1.2 ),
	);
	$satz   = array( 15.0, 75.0 );
	$name   = strtolower( $modell );
	foreach ( $saetze as $teil => $werte ) {
		if ( str_contains( $name, $teil ) ) {
			$satz = $werte;
			break;
		}
	}
	return ( $ein * $satz[0] + $aus * $satz[1] ) / 1000000;
}

/**
 * USD in EUR mit dem vorsichtigen Satz.
 *
 * @param float $usd Betrag.
 */
function usd_in_eur( float $usd ): float {
	return $usd / FC_USD_JE_EUR;
}

/**
 * Grobe Token-Schätzung eines Textes.
 *
 * @param string $text Text.
 */
function tokens( string $text ): int {
	return (int) ceil( strlen( $text ) / 4 );
}

/**
 * Kosten einer Antwort: gemessene Token, sonst 0 bei einer abgelehnten Anfrage (nicht berechnet),
 * sonst die Reservierung.
 *
 * @param array<string,mixed> $antwort        Antwort aus anfrage().
 * @param string              $modell         Modell.
 * @param float               $schaetzung_eur Reservierung.
 */
function kosten_nach_antwort( array $antwort, string $modell, float $schaetzung_eur ): float {
	$nutzung = (array) ( $antwort['daten']['usage'] ?? array() );
	if ( isset( $nutzung['input_tokens'] ) || isset( $nutzung['output_tokens'] ) ) {
		return usd_in_eur( preis_usd( $modell, (int) ( $nutzung['input_tokens'] ?? 0 ), (int) ( $nutzung['output_tokens'] ?? 0 ) ) );
	}
	return $antwort['code'] >= 400 ? 0.0 : $schaetzung_eur;
}

/**
 * JSON aus einer Antwort, auch aus einem Ereignisstrom (text/event-stream).
 *
 * @param string $roh Antworttext.
 * @return array<mixed>|null
 */
function json_aus_antwort( string $roh ): ?array {
	$daten = json_decode( $roh, true );
	if ( is_array( $daten ) ) {
		return $daten;
	}
	foreach ( (array) preg_split( '/\R/', $roh ) as $zeile ) {
		$zeile = trim( (string) $zeile );
		if ( str_starts_with( $zeile, 'data:' ) ) {
			$teil = json_decode( trim( substr( $zeile, 5 ) ), true );
			if ( is_array( $teil ) ) {
				$daten = $teil;
			}
		}
	}
	return is_array( $daten ) ? $daten : null;
}

/**
 * Eine HTTP-Anfrage ohne Umleitung; liefert Status, Antwort und Kopfzeilen.
 *
 * @param string                   $methode Methode.
 * @param string                   $url     Adresse.
 * @param array<string,string>     $kopf    Kopfzeilen.
 * @param array<string,mixed>|null $koerper Rumpf oder null.
 * @param int                      $timeout Sekunden.
 * @return array{code:int,daten:?array<mixed>,roh:string,fehler:string,kopf:array<string,string>}
 */
function http( string $methode, string $url, array $kopf, ?array $koerper, int $timeout = 120 ): array {
	$ch     = curl_init( $url );
	$zeilen = array();
	foreach ( $kopf as $name => $wert ) {
		$zeilen[] = $name . ': ' . $wert;
	}
	$antwort_kopf = array();
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_CUSTOMREQUEST  => $methode,
			CURLOPT_HTTPHEADER     => $zeilen,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_HEADERFUNCTION => static function ( $handle, string $zeile ) use ( &$antwort_kopf ): int {
				$teile = explode( ':', $zeile, 2 );
				if ( 2 === count( $teile ) ) {
					$antwort_kopf[ strtolower( trim( $teile[0] ) ) ] = trim( $teile[1] );
				}
				return strlen( $zeile );
			},
		)
	);
	if ( null !== $koerper ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, (string) json_encode( $koerper, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
	$roh    = curl_exec( $ch );
	$code   = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$fehler = false === $roh ? curl_error( $ch ) : '';
	$daten  = is_string( $roh ) ? json_aus_antwort( $roh ) : null;
	return array(
		'code'   => $code,
		'daten'  => is_array( $daten ) ? $daten : null,
		'roh'    => is_string( $roh ) ? $roh : '',
		'fehler' => $fehler,
		'kopf'   => $antwort_kopf,
	);
}

/**
 * Anfrage mit Budget-Reservierung; im Trockenlauf nur die maskierte Ausgabe.
 *
 * @param string                   $modus         Modus.
 * @param string                   $was           Kurze Beschreibung.
 * @param string                   $methode       Methode.
 * @param string                   $url           Adresse.
 * @param array<string,string>     $kopf          Kopfzeilen.
 * @param array<string,mixed>|null $koerper       Rumpf oder null.
 * @param float                    $schaetzung_eur Höchstpreis in EUR.
 * @param int                      $timeout       Sekunden.
 * @return array{code:int,daten:?array<mixed>,roh:string,fehler:string,kopf:array<string,string>,posten:?int}
 */
function anfrage( string $modus, string $was, string $methode, string $url, array $kopf, ?array $koerper, float $schaetzung_eur, int $timeout = 120 ): array {
	global $optionen;
	if ( $optionen['dry'] ) {
		echo '[dry] ', $methode, ' ', $url, "\n";
		if ( null !== $koerper ) {
			echo '      ', maskieren( (string) json_encode( entschaerfen( $koerper ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), "\n";
		}
		return array(
			'code'   => 0,
			'daten'  => array(),
			'roh'    => '',
			'fehler' => '',
			'kopf'   => array(),
			'posten' => null,
		);
	}
	$posten            = budget_reservieren( $schaetzung_eur, $modus, $was );
	$antwort           = http( $methode, $url, $kopf, $koerper, $timeout );
	$antwort['posten'] = $posten;
	return $antwort;
}

/**
 * Lesende MCP-Server aus der Umgebung: Apify (search-actors) und/oder Tavily (tavily_search).
 *
 * @return array<int,array{url:string,name:string,tools:string[],token:string}>
 */
function mcp_server(): array {
	$liste = array();
	$apify = umgebung( 'APIFY_TOKEN' );
	if ( '' !== $apify ) {
		$liste[] = array(
			'url'   => 'https://mcp.apify.com',
			'name'  => 'apify',
			'tools' => array( 'search-actors' ),
			'token' => $apify,
		);
	}
	$tavily = erster_schluessel( array( 'TAVILY_TOKEN', 'TAVILY_KEY' ) );
	if ( '' !== $tavily ) {
		$liste[] = array(
			'url'   => 'https://mcp.tavily.com/mcp',
			'name'  => 'tavily',
			'tools' => array( 'tavily_search' ),
			'token' => $tavily,
		);
	}
	if ( ! $liste ) {
		stopp( 2, 'Für anthropic/openai fehlt ein MCP-Token in der Umgebung (APIFY_TOKEN oder TAVILY_KEY).' );
	}
	return $liste;
}

/**
 * Auftrag und Schema passend zum ersten Werkzeug des Servers.
 *
 * @param array{url:string,name:string,tools:string[],token:string} $server Server.
 * @return array{werkzeug:string,anzahl:string,erstes:string,prompt:string,schema:array<string,mixed>}
 */
function auftrag_fuer( array $server ): array {
	$werkzeug = (string) $server['tools'][0];
	$apify    = 'search-actors' === $werkzeug;
	$anzahl   = $apify ? 'actor_count' : 'results_count';
	$erstes   = $apify ? 'first_actor' : 'first_title';
	return array(
		'werkzeug' => $werkzeug,
		'anzahl'   => $anzahl,
		'erstes'   => $erstes,
		'prompt'   => 'Use the ' . $werkzeug . ' tool once to search for "website content crawler". Then answer only with the JSON object: ' . $anzahl . ' = number of results, ' . $erstes . ' = title or name of the first one.',
		'schema'   => array(
			'type'                 => 'object',
			'properties'           => array(
				$anzahl => array( 'type' => 'integer' ),
				$erstes => array( 'type' => 'string' ),
			),
			'required'             => array( $anzahl, $erstes ),
			'additionalProperties' => false,
		),
	);
}

$report = array( 'mode' => $modus );

if ( 'anthropic' === $modus ) {
	$modell      = umgebung( 'ANTHROPIC_MODEL' ) ?: 'claude-sonnet-5-5';
	$server_list = mcp_server();
	if ( ! $optionen['two'] ) {
		$server_list = array( $server_list[0] );
	} elseif ( count( $server_list ) < 2 ) {
		stopp( 2, '--two braucht APIFY_TOKEN und TAVILY_KEY.' );
	}
	$auftrag = auftrag_fuer( $server_list[0] );
	$kopf    = array(
		'x-api-key'         => schluessel( 'ANTHROPIC_API_KEY' ),
		'anthropic-version' => '2023-06-01',
		'anthropic-beta'    => 'mcp-client-2026-11-21',
	);
	if ( '' !== umgebung( 'FC_ANTHROPIC_WORKSPACE_ID' ) ) {
		$kopf['anthropic-workspace-id'] = umgebung( 'FC_ANTHROPIC_WORKSPACE_ID' );
	}
	$servers = array();
	$toolset = array();
	foreach ( $server_list as $server ) {
		$servers[] = array(
			'type'                => 'url',
			'url'                 => $server['url'],
			'name'                => $server['name'],
			'authorization_token' => $server['token'],
		);
		$toolset[] = array(
			'type'            => 'mcp_toolset',
			'mcp_server_name' => $server['name'],
			'default_config'  => array( 'enabled' => false ),
			'configs'         => array( $server['tools'][0] => array( 'enabled' => true ) ),
		);
	}
	$basis = array(
		'model'       => $modell,
		'max_tokens'  => 1024,
		'messages'    => array(
			array(
				'role'    => 'user',
				'content' => $auftrag['prompt'],
			),
		),
		'mcp_servers' => $servers,
		'tools'       => $toolset,
	);
	foreach ( array(
		'ohne_schema' => $basis,
		'mit_schema'  => $basis + array(
			'output_config' => array(
				'format' => array(
					'type'   => 'json_schema',
					'schema' => $auftrag['schema'],
				),
			),
		),
	) as $name => $rumpf ) {
		$schaetzung = usd_in_eur( preis_usd( $modell, tokens( $auftrag['prompt'] ) + 400, 1024 ) );
		$antwort    = anfrage( 'anthropic', $name, 'POST', 'https://api.anthropic.com/v1/messages', $kopf, $rumpf, $schaetzung, 180 );
		$typen      = array_map( static fn( $b ) => $b['type'] ?? '?', (array) ( $antwort['daten']['content'] ?? array() ) );
		$text       = '';
		foreach ( (array) ( $antwort['daten']['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text = (string) $block['text'];
			}
		}
		$nutzung = (array) ( $antwort['daten']['usage'] ?? array() );
		$kosten  = kosten_nach_antwort( $antwort, $modell, $schaetzung );
		budget_buchen( $antwort['posten'], $kosten );
		$report[ $name ] = array(
			'http'         => $antwort['code'],
			'fehler'       => fehlertext( (array) $antwort['daten'] ),
			'fehlertyp'    => $antwort['daten']['error']['type'] ?? '',
			'blocktypen'   => $typen,
			'json_gueltig' => is_array( json_decode( $text, true ) ),
			'schema_ok'    => is_array( $j = json_decode( $text, true ) ) && isset( $j[ $auftrag['anzahl'] ], $j[ $auftrag['erstes'] ] ),
			'tokens'       => $nutzung ? $nutzung : null,
			'stop_reason'  => $antwort['daten']['stop_reason'] ?? null,
			'kosten_eur'   => round( $kosten, 4 ),
		);
	}
} elseif ( 'openai' === $modus ) {
	$modell      = umgebung( 'OPENAI_MODEL' ) ?: 'gpt-4.1-mini';
	$server_list = mcp_server();
	if ( ! $optionen['two'] ) {
		$server_list = array( $server_list[0] );
	} elseif ( count( $server_list ) < 2 ) {
		stopp( 2, '--two braucht APIFY_TOKEN und TAVILY_KEY.' );
	}
	$auftrag = auftrag_fuer( $server_list[0] );
	$kopf    = array( 'Authorization' => 'Bearer ' . schluessel( 'OPENAI_API_KEY' ) );
	$tools   = array();
	foreach ( $server_list as $server ) {
		$tools[] = array(
			'type'             => 'mcp',
			'server_label'     => $server['name'],
			'server_url'       => $server['url'],
			'authorization'    => $server['token'],
			'allowed_tools'    => $server['tools'],
			'require_approval' => 'never',
		);
	}
	$rumpf      = array(
		'model'             => $modell,
		'input'             => $auftrag['prompt'],
		'tools'             => $tools,
		'text'              => array(
			'format' => array(
				'type'   => 'json_schema',
				'name'   => 'result',
				'schema' => $auftrag['schema'],
				'strict' => true,
			),
		),
		'max_output_tokens' => 1024,
	);
	$schaetzung = usd_in_eur( preis_usd( $modell, tokens( $auftrag['prompt'] ) + 400, 1024 ) );
	$antwort    = anfrage( 'openai', 'responses', 'POST', 'https://api.openai.com/v1/responses', $kopf, $rumpf, $schaetzung, 180 );
	$nutzung    = (array) ( $antwort['daten']['usage'] ?? array() );
	$kosten     = kosten_nach_antwort( $antwort, $modell, $schaetzung );
	budget_buchen( $antwort['posten'], $kosten );
	$report['responses'] = array(
		'http'         => $antwort['code'],
		'fehler'       => fehlertext( (array) $antwort['daten'] ),
		'ausgabearten' => array_map( static fn( $o ) => $o['type'] ?? '?', (array) ( $antwort['daten']['output'] ?? array() ) ),
		'tokens'       => $nutzung ? $nutzung : null,
		'kosten_eur'   => round( $kosten, 4 ),
	);
} elseif ( 'compat' === $modus ) {
	// Werkzeug-Schleife wie in 1.10 (B2): die Funktion "search-actors" kommt als function-Werkzeug,
	// der Prüfstand ruft den MCP-Server von Hand (tools/call) und gibt das Ergebnis zurück; höchstens 3 Runden.
	$basis  = rtrim( umgebung( 'COMPAT_BASE_URL' ) ?: 'http://127.0.0.1:11434/v1', '/' );
	$kopf   = '' !== umgebung( 'COMPAT_API_KEY' ) ? array( 'Authorization' => 'Bearer ' . umgebung( 'COMPAT_API_KEY' ) ) : array();
	$apify  = schluessel( 'APIFY_TOKEN' );
	$prompt = 'Use the search-actors tool once to search the Apify Store for "website content crawler". Then answer only with the JSON object: actor_count = number of actors found, first_actor = name of the first one.';
	$msgs   = array(
		array(
			'role'    => 'user',
			'content' => $prompt,
		),
	);
	$fn     = array(
		'type'     => 'function',
		'function' => array(
			'name'        => 'search-actors',
			'description' => 'Search the Apify Store',
			'parameters'  => array(
				'type'       => 'object',
				'properties' => array( 'search' => array( 'type' => 'string' ) ),
				'required'   => array( 'search' ),
			),
		),
	);
	$runden = array();
	for ( $i = 0; $i < 3; $i++ ) {
		$antwort   = anfrage(
			'compat',
			'chat/completions',
			'POST',
			$basis . '/chat/completions',
			$kopf,
			array(
				'model'      => umgebung( 'COMPAT_MODEL' ) ?: 'llama3.1',
				'messages'   => $msgs,
				'tools'      => array( $fn ),
				'max_tokens' => 512,
			),
			0.0,
			120
		);
		$nachricht = (array) ( $antwort['daten']['choices'][0]['message'] ?? array() );
		$aufrufe   = (array) ( $nachricht['tool_calls'] ?? array() );
		$runden[]  = array(
			'http'            => $antwort['code'],
			'werkzeugaufrufe' => count( $aufrufe ),
			'text_laenge'     => strlen( (string) ( $nachricht['content'] ?? '' ) ),
		);
		if ( $optionen['dry'] || ! $aufrufe ) {
			break;
		}
		$msgs[] = $nachricht;
		foreach ( $aufrufe as $aufruf ) {
			$argumente = (array) json_decode( (string) ( $aufruf['function']['arguments'] ?? '{}' ), true );
			$ergebnis  = anfrage(
				'compat',
				'tools/call',
				'POST',
				'https://mcp.apify.com',
				array(
					'Authorization' => 'Bearer ' . $apify,
					'Accept'        => 'application/json, text/event-stream',
				),
				array(
					'jsonrpc' => '2.0',
					'id'      => 1,
					'method'  => 'tools/call',
					'params'  => array(
						'name'      => 'search-actors',
						'arguments' => $argumente,
					),
				),
				0.0,
				120
			);
			$msgs[]    = array(
				'role'         => 'tool',
				'tool_call_id' => $aufruf['id'] ?? '',
				'content'      => maskieren( substr( (string) json_encode( $ergebnis['daten'] ), 0, 4000 ) ),
			);
		}
	}
	$report['runden'] = $runden;
} elseif ( 'mcp' === $modus ) {
	$url      = umgebung( 'FC_MCP_URL' ) ?: 'https://mcp.tavily.com/mcp';
	$token    = schluessel( umgebung( 'FC_MCP_TOKEN_ENV' ) ?: 'TAVILY_KEY' );
	$werkzeug = umgebung( 'FC_MCP_TOOL' ) ?: 'tavily_search';
	$frage    = umgebung( 'FC_MCP_QUERY' ) ?: 'Feuerwehr Graz Brand';
	if ( ! preg_match( '/^(search[-_]actors|tavily[-_]search|search)$/i', $werkzeug ) ) {
		stopp( 2, 'Nur lesende Werkzeuge erlaubt (search-actors, tavily_search, search).' );
	}
	$kopf              = array(
		'Accept'        => 'application/json, text/event-stream',
		'Content-Type'  => 'application/json',
		'Authorization' => 'Bearer ' . $token,
	);
	$mcp               = array(
		'url'      => $url,
		'werkzeug' => $werkzeug,
	);
	$antwort           = anfrage(
		'mcp',
		'initialize',
		'POST',
		$url,
		$kopf,
		array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => array(
				'protocolVersion' => '2025-06-18',
				'capabilities'    => (object) array(),
				'clientInfo'      => array(
					'name'    => 'factchecker-pruefstand',
					'version' => '1',
				),
			),
		),
		0.0,
		60
	);
	$mcp['initialize'] = array(
		'http'   => $antwort['code'],
		'fehler' => fehlertext( (array) $antwort['daten'] ) ?: maskieren( $antwort['fehler'] ),
		'server' => (string) ( $antwort['daten']['result']['serverInfo']['name'] ?? '' ),
	);
	if ( '' !== (string) ( $antwort['kopf']['mcp-session-id'] ?? '' ) ) {
		$kopf['Mcp-Session-Id'] = (string) $antwort['kopf']['mcp-session-id'];
	}
	anfrage(
		'mcp',
		'notifications/initialized',
		'POST',
		$url,
		$kopf,
		array(
			'jsonrpc' => '2.0',
			'method'  => 'notifications/initialized',
		),
		0.0,
		60
	);
	$antwort       = anfrage(
		'mcp',
		'tools/list',
		'POST',
		$url,
		$kopf,
		array(
			'jsonrpc' => '2.0',
			'id'      => 2,
			'method'  => 'tools/list',
		),
		0.0,
		60
	);
	$namen         = array_map( static fn( $t ) => (string) ( $t['name'] ?? '' ), (array) ( $antwort['daten']['result']['tools'] ?? array() ) );
	$mcp['tools']  = array(
		'http'     => $antwort['code'],
		'anzahl'   => count( $namen ),
		'namen'    => array_slice( $namen, 0, 25 ),
		'erwartet' => in_array( $werkzeug, $namen, true ),
	);
	$argumente     = str_contains( $werkzeug, 'actor' ) ? array( 'search' => $frage ) : array(
		'query'       => $frage,
		'max_results' => 2,
	);
	$antwort       = anfrage(
		'mcp',
		'tools/call',
		'POST',
		$url,
		$kopf,
		array(
			'jsonrpc' => '2.0',
			'id'      => 3,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $werkzeug,
				'arguments' => $argumente,
			),
		),
		0.0,
		120
	);
	$text          = (string) ( $antwort['daten']['result']['content'][0]['text'] ?? '' );
	$mcp['aufruf'] = array(
		'http'        => $antwort['code'],
		'is_error'    => (bool) ( $antwort['daten']['result']['isError'] ?? false ),
		'text_laenge' => strlen( $text ),
		'anfang'      => maskieren( substr( $text, 0, 200 ) ),
	);
	$report['mcp'] = $mcp;
} elseif ( 'managed' === $modus ) {
	$basis   = rtrim( umgebung( 'OPENHANDS_BASE_URL' ) ?: 'https://app.all-hands.dev', '/' );
	$kopf    = array(
		'Authorization' => 'Bearer ' . schluessel( 'OPENHANDS_API_KEY' ),
		'Content-Type'  => 'application/json',
	);
	$managed = array( 'basis' => $basis );

	$antwort          = anfrage( 'managed', 'users/me', 'GET', $basis . '/api/v1/users/me', $kopf, null, 0.0, 30 );
	$org              = (string) ( $antwort['daten']['org_id'] ?? '' );
	$managed['konto'] = array(
		'http'   => $antwort['code'],
		'org'    => $org,
		'modell' => (string) ( $antwort['daten']['llm_model'] ?? '' ),
		'fehler' => fehlertext( (array) $antwort['daten'] ),
	);

	$antwort             = anfrage( 'managed', 'Guthaben', 'GET', $basis . '/api/billing/credits', $kopf, null, 0.0, 30 );
	$guthaben            = (float) ( $antwort['daten']['credits'] ?? 0 );
	$managed['guthaben'] = array(
		'http'   => $antwort['code'],
		'usd'    => $guthaben,
		'fehler' => fehlertext( (array) $antwort['daten'] ),
	);

	$antwort              = anfrage( 'managed', 'laufende Sitzungen', 'GET', $basis . '/api/v1/app-conversations/search?limit=100&include_sub_conversations=true', $kopf, null, 0.0, 30 );
	$managed['sitzungen'] = array(
		'http'     => $antwort['code'],
		'gefunden' => count( (array) ( $antwort['daten']['items'] ?? array() ) ),
		'laufend'  => count( array_filter( (array) ( $antwort['daten']['items'] ?? array() ), static fn( $e ): bool => in_array( (string) ( $e['execution_status'] ?? '' ), array( 'running', 'waiting', 'starting' ), true ) ) ),
	);

	$mcp_url   = umgebung( 'FC_MANAGED_MCP_URL' ) ?: 'https://mcp.apify.com';
	$mcp_token = erster_schluessel( array( umgebung( 'FC_MANAGED_MCP_TOKEN_ENV' ) ?: 'APIFY_TOKEN', 'TAVILY_KEY' ) );
	$werkzeug  = umgebung( 'FC_MCP_TOOL' ) ?: ( str_contains( $mcp_url, 'tavily' ) ? 'tavily_search' : 'search-actors' );
	if ( ( $optionen['vault'] || $optionen['session'] ) && '' === $mcp_token ) {
		stopp( 2, 'Für Vault oder Sitzung fehlt ein Bearer in der Umgebung (APIFY_TOKEN oder TAVILY_KEY).' );
	}

	if ( $optionen['vault'] ) {
		$name             = umgebung( 'FC_VAULT_SECRET_NAME' ) ?: 'FC_MCP_BEARER';
		$antwort          = anfrage(
			'managed',
			'Vault-Eintrag',
			'POST',
			$basis . '/api/v1/secrets',
			$kopf,
			array(
				'name'        => $name,
				'description' => 'Factchecker-Prüfstand (#154): static_bearer für ' . $mcp_url,
				'delivery'    => 'direct',
				'value'       => $mcp_token,
			),
			0.0,
			30
		);
		$managed['vault'] = array(
			'http'   => $antwort['code'],
			'name'   => $name,
			'fehler' => fehlertext( (array) $antwort['daten'] ),
		);
	}

	$managed['sitzung'] = 'übersprungen (ohne --session nur Vorprüfung)';
	if ( $optionen['session'] ) {
		if ( $guthaben <= 0 && ! $optionen['dry'] ) {
			$managed['sitzung'] = 'blockiert: Guthaben 0,00 USD, keine Sitzung gestartet';
		} else {
			$managed['sitzung'] = managed_sitzung( $basis, $kopf, $org, $mcp_url, $mcp_token, $werkzeug, umgebung( 'FC_MCP_QUERY' ) ?: 'Feuerwehr Graz Brand', $optionen['dry'] );
		}
	}
	$report['managed'] = $managed;
} else {
	stopp( 2, 'Aufruf: php tests/live/mcp-pruefstand.php anthropic|openai|compat|mcp|managed [--two] [--session] [--vault] [--dry]' );
}

$stand            = budget();
$report['budget'] = array(
	'grenze_eur'     => budget_grenze(),
	'ausgegeben_eur' => round( $stand['ausgegeben_eur'], 4 ),
	'rest_eur'       => round( budget_grenze() - $stand['ausgegeben_eur'], 4 ),
);

echo json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ), "\n";

/**
 * Eine Managed-Sitzung mit Kostenmessung: Sandbox, Gespräch, MCP mit static_bearer, Auftrag,
 * Messung, danach Gespräch und Sandbox löschen.
 *
 * @param string               $basis     API-Basis.
 * @param array<string,string> $kopf     Kopfzeilen.
 * @param string               $org       Organisations-ID (leer, wenn unbekannt).
 * @param string               $mcp_url   MCP-Adresse.
 * @param string               $token     Bearer für den MCP-Server.
 * @param string               $werkzeug  Lesendes Werkzeug.
 * @param string               $frage     Suchbegriff.
 * @param bool                 $dry       Trockenlauf (nur Anfragen zeigen).
 * @return array<string,mixed> Ergebnis.
 */
function managed_sitzung( string $basis, array $kopf, string $org, string $mcp_url, string $token, string $werkzeug, string $frage, bool $dry ): array {
	$rest = budget_grenze() - budget()['ausgegeben_eur'];
	if ( $rest < 0.10 ) {
		stopp( 4, 'Budget erschöpft: weniger als 0,10 EUR für eine Sitzung übrig.' );
	}
	$reserve = min( 0.50, $rest, max( 0.10, (float) str_replace( ',', '.', umgebung( 'FC_SESSION_RESERVE_EUR' ) ?: '0.50' ) ) );
	$deckel  = round( $reserve * FC_USD_JE_EUR, 2 );
	$auftrag = 'Use only the tool "' . $werkzeug . '" once with the query "' . $frage . '". Then answer in one short sentence with the number of results and the first title. Do not run code, create no files.';
	$server  = array(
		'url'         => $mcp_url,
		'transport'   => 'streamable-http',
		'auth'        => array(
			'strategy' => 'bearer',
			'value'    => $token,
		),
		'description' => 'Factchecker-Prüfstand (#154)',
	);

	if ( $dry ) {
		anfrage( 'managed', 'Sandbox', 'POST', $basis . '/api/v1/sandboxes', $kopf, array(), 0.0, 60 );
		anfrage(
			'managed',
			'Gespräch',
			'POST',
			$basis . '/api/v1/app-conversations',
			$kopf,
			array(
				'sandbox_id'         => '{sandbox_id}',
				'max_budget_per_run' => $deckel,
			),
			0.0,
			60
		);
		anfrage( 'managed', 'MCP', 'POST', $basis . '/api/v1/app-conversations/{conversation_id}/mcp', $kopf, array( 'mcp_servers' => array( 'pruefstand' => $server ) ), 0.0, 60 );
		anfrage(
			'managed',
			'Auftrag',
			'POST',
			$basis . '/api/v1/app-conversations/{conversation_id}/send-message',
			$kopf,
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $auftrag,
					),
				),
				'run'     => true,
			),
			0.0,
			60
		);
		return array(
			'hinweis'        => 'Trockenlauf: Sitzung nicht gestartet',
			'reserviert_eur' => round( $reserve, 4 ),
			'deckel_usd'     => $deckel,
		);
	}

	$posten    = budget_reservieren( $reserve, 'managed', 'Sitzung' );
	$ergebnis  = array(
		'reserviert_eur' => round( $reserve, 4 ),
		'deckel_usd'     => $deckel,
	);
	$sandbox   = '';
	$gespraech = '';

	try {
		$antwort = http( 'POST', $basis . '/api/v1/sandboxes', $kopf, array(), 60 );
		$sandbox = (string) ( $antwort['daten']['id'] ?? '' );
		if ( '' === $sandbox ) {
			throw new RuntimeException( 'Sandbox ohne ID (HTTP ' . $antwort['code'] . ' ' . fehlertext( (array) $antwort['daten'] ) . ')' );
		}

		$antwort   = http(
			'POST',
			$basis . '/api/v1/app-conversations',
			$kopf,
			array(
				'sandbox_id'         => $sandbox,
				'max_budget_per_run' => $deckel,
			),
			60
		);
		$start     = (string) ( $antwort['daten']['id'] ?? '' );
		$gespraech = '' !== $start ? warte_auf_gespraech( $basis, $kopf, $start, 180 ) : '';
		if ( '' === $gespraech ) {
			throw new RuntimeException( 'Gespräch kam nicht zustande (Start-Task ' . $start . ')' );
		}

		$antwort         = http(
			'POST',
			$basis . '/api/v1/app-conversations/' . rawurlencode( $gespraech ) . '/mcp',
			$kopf,
			array( 'mcp_servers' => array( 'pruefstand' => $server ) ),
			60
		);
		$ergebnis['mcp'] = array(
			'http'   => $antwort['code'],
			'fehler' => fehlertext( (array) $antwort['daten'] ),
		);

		$antwort             = http(
			'POST',
			$basis . '/api/v1/app-conversations/' . rawurlencode( $gespraech ) . '/send-message',
			$kopf,
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $auftrag,
					),
				),
				'run'     => true,
			),
			60
		);
		$ergebnis['auftrag'] = array( 'http' => $antwort['code'] );

		$beginn = time();
		$stand  = array();
		while ( time() - $beginn < FC_SITZUNG_SEKUNDEN ) {
			sleep( 10 );
			$antwort = http( 'GET', $basis . '/api/v1/app-conversations?ids=' . rawurlencode( $gespraech ), $kopf, null, 30 );
			$stand   = (array) ( $antwort['daten'][0] ?? $antwort['daten']['items'][0] ?? array() );
			$status  = (string) ( $stand['execution_status'] ?? '' );
			if ( '' !== $status && ! in_array( $status, array( 'running', 'waiting', 'starting' ), true ) ) {
				break;
			}
		}

		$metriken               = (array) ( $stand['metrics'] ?? array() );
		$ergebnis['status']     = (string) ( $stand['execution_status'] ?? '' );
		$ergebnis['dauer_s']    = time() - $beginn;
		$ergebnis['kosten_usd'] = (float) ( $metriken['accumulated_cost'] ?? 0 );
		$ergebnis['tokens']     = $metriken['accumulated_token_usage'] ?? null;

		if ( '' !== $org ) {
			$antwort                = http( 'GET', $basis . '/api/organizations/' . rawurlencode( $org ) . '/conversations/' . rawurlencode( $gespraech ) . '/usage', $kopf, null, 30 );
			$ergebnis['abrechnung'] = array(
				'http'  => $antwort['code'],
				'daten' => $antwort['daten'],
			);
		}
	} catch ( Throwable $fehler ) {
		$ergebnis['fehler'] = maskieren( $fehler->getMessage() );
	} finally {
		if ( '' !== $gespraech ) {
			http( 'DELETE', $basis . '/api/v1/app-conversations/' . rawurlencode( $gespraech ), $kopf, null, 60 );
		}
		if ( '' !== $sandbox ) {
			http( 'DELETE', $basis . '/api/v1/sandboxes/' . rawurlencode( $sandbox ), $kopf, null, 60 );
		}
		budget_buchen( $posten, usd_in_eur( (float) ( $ergebnis['kosten_usd'] ?? 0 ) ) );
	}

	return $ergebnis;
}

/**
 * Wartet auf die Kennung des Gesprächs eines Start-Tasks.
 *
 * @param string               $basis     API-Basis.
 * @param array<string,string> $kopf     Kopfzeilen.
 * @param string               $task      Start-Task.
 * @param int                  $sekunden  Höchstens.
 */
function warte_auf_gespraech( string $basis, array $kopf, string $task, int $sekunden ): string {
	$ende = time() + $sekunden;
	while ( time() < $ende ) {
		$antwort = http( 'GET', $basis . '/api/v1/app-conversations/start-tasks?ids=' . rawurlencode( $task ), $kopf, null, 30 );
		$zeile   = (array) ( $antwort['daten'][0] ?? array() );
		$id      = (string) ( $zeile['app_conversation_id'] ?? '' );
		if ( '' !== $id ) {
			return $id;
		}
		if ( in_array( (string) ( $zeile['status'] ?? '' ), array( 'ERROR', 'FAILED', 'CANCELLED' ), true ) ) {
			return '';
		}
		sleep( 5 );
	}
	return '';
}
