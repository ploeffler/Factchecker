<?php
/**
 * KI-Vorschläge für die Aussage-Labels des Testsets (#244, Paket 244-A, Release 1.18).
 *
 * Die KI schlägt je Aussage einen Status der Quellenlage vor und dazu einen
 * Gesamtstatus je Beitrag. Peter bestätigt die Vorschläge; erst danach kommen
 * sie ins Testset. Das Skript schreibt deshalb nie in `ergebnis.json` oder
 * `beitraege.json`: Die Vorschläge landen in einer eigenen Datei (`--out`) und
 * im Pull Request.
 *
 * Grundlage sind die gespeicherten Belege des Testsets (Quellen je Aussage und
 * der Vermerk zum bisherigen Textabgleich), keine erneute Quellenlektüre. Die
 * Vorschläge prüfen damit, ob der bisherige Status zur Beleglage passt, und
 * kennzeichnen Aussagen, die nicht prüfbar sind.
 *
 * Zwei Betriebsarten:
 * - Trockenlauf (Vorgabe): rechnet Aufrufe und Kostenschätzung, ohne Netzwerk, 0 EUR.
 * - `--live`: ruft die Anthropic-Messages-API auf. Der Schlüssel kommt aus
 *   `FC_244A_KEY` oder `FACTCHECKER_KEY`, wird nie ausgegeben und nie gespeichert.
 *
 * Grenzen: 50 Beiträge, 3,00 EUR über alle Läufe zusammen (harte Grenze aus der
 * Freigabe von Peter vom 2026-12-23), 0,20 EUR je Beitrag. Die Grenzen stehen
 * fest im Skript und lassen sich per Umgebung nur verschärfen. Ist die
 * Gesamtgrenze erreicht, bricht der Lauf sofort mit Exit-Code 3 ab. Der
 * Verbrauch steht in `.kosten_244a.json` (nicht versioniert) und übersteht
 * damit auch einen Abbruch mitten im Lauf.
 *
 *   php tests/faktencheck/propose_labels.php [--live] [--limit=N] [--out=datei] [--verbose]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_244A_RULES                 = '1.18.0';
const FC_244A_MAX_POSTS             = 50;
const FC_244A_MAX_TOTAL_EUR         = 3.00;
const FC_244A_MAX_COST_PER_POST_EUR = 0.20;
const FC_244A_MAX_TOKENS            = 1200;
const FC_244A_MODEL_DEFAULT         = 'claude-haiku-5-5';
const FC_244A_ENDPOINT              = 'https://api.anthropic.com/v1/messages';
const FC_244A_VERSION               = '2026-10-21';
const FC_244A_EUR_PER_USD           = 0.92;
const FC_244A_STATUSES              = array( 'gedeckt', 'teilweise', 'widersprochen', 'widersprüchlich', 'nicht belegbar' );
const FC_244A_OVERALL               = array( 'gedeckt', 'teilweise', 'widersprochen', 'nicht belegbar' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Ersatz für den WordPress-Filter, damit die Preistabelle des Plugins gilt.
	 *
	 * @param string $hook  Filtername.
	 * @param mixed  $value Wert.
	 * @return mixed
	 */
	function apply_filters( $hook, $value ) {
		return $value;
	}
}
require_once __DIR__ . '/../../plugin/cross-source-fact-check/src/Connections/Pricing.php';

/**
 * Bricht mit Meldung und Exit-Code 1 ab (fehlerhafte Daten oder Aufruf).
 *
 * @param string $message Meldung.
 */
function fc_244a_fail( string $message ): void {
	fwrite( STDERR, 'Fehler: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Stoppt einen Lauf an der Kostengrenze (Exit-Code 3).
 *
 * @param string $message Meldung.
 */
function fc_244a_stop( string $message ): void {
	fwrite( STDERR, 'Gestoppt: ' . $message . "\n" );
	exit( 3 );
}

/**
 * Euro-Betrag mit deutschem Komma.
 *
 * @param float $amount Betrag.
 * @param int   $digits Nachkommastellen.
 */
function fc_244a_euro( float $amount, int $digits = 2 ): string {
	return number_format( $amount, $digits, ',', '.' ) . ' EUR';
}

/**
 * Anteil als Prozenttext mit deutschem Komma.
 *
 * @param int $part  Anteil.
 * @param int $whole Grundmenge.
 */
function fc_244a_rate( int $part, int $whole ): string {
	if ( 0 === $whole ) {
		return 'n/a';
	}
	return number_format( 100 * $part / $whole, 1, ',', '.' ) . ' %';
}

/**
 * Lädt eine Liste aus einer JSON-Datei.
 *
 * @param string $path Pfad.
 * @param string $key  Schlüssel der Liste.
 * @return array<int,array<string,mixed>>
 */
function fc_244a_load( string $path, string $key ): array {
	if ( ! is_readable( $path ) ) {
		fc_244a_fail( 'Datei fehlt oder ist nicht lesbar: ' . $path );
	}
	try {
		$data = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_244a_fail( 'Kein gültiges JSON in ' . $path . ': ' . $e->getMessage() );
	}
	if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
		fc_244a_fail( 'Schlüssel „' . $key . '“ fehlt in ' . $path . '.' );
	}
	return $data[ $key ];
}

/**
 * Zahl aus der Umgebung, die eine feste Grenze nur verschärfen darf.
 *
 * @param string $env   Name der Umgebungsvariable.
 * @param float  $fixed Feste Grenze.
 */
function fc_244a_limit( string $env, float $fixed ): float {
	$raw = getenv( $env );
	if ( false === $raw || '' === trim( $raw ) ) {
		return $fixed;
	}
	$value = (float) str_replace( ',', '.', trim( $raw ) );
	if ( $value <= 0 || $value > $fixed ) {
		fc_244a_fail( $env . ' darf die feste Grenze nur verschärfen (höchstens ' . fc_244a_euro( $fixed ) . ').' );
	}
	return $value;
}

/**
 * Preis eines Aufrufs in EUR nach der Preistabelle des Plugins.
 *
 * @param string $model  Modell.
 * @param int    $input  Eingabe-Token.
 * @param int    $output Ausgabe-Token.
 */
function fc_244a_cost( string $model, int $input, int $output ): float {
	$usd = Factchecker\Connections\Pricing::cost( $model, $input, $output );
	if ( null === $usd ) {
		fc_244a_fail( 'Für das Modell „' . $model . '“ fehlt ein Preis; ohne Preis keine Kostenbremse.' );
	}
	return $usd * FC_244A_EUR_PER_USD;
}

/**
 * Pfad der Kostenliste.
 */
function fc_244a_ledger_path(): string {
	return __DIR__ . '/.kosten_244a.json';
}

/**
 * Liest die Läufe der Kostenliste.
 *
 * @return array<int,array<string,mixed>>
 */
function fc_244a_ledger(): array {
	$path = fc_244a_ledger_path();
	if ( ! is_readable( $path ) ) {
		return array();
	}
	$data = json_decode( (string) file_get_contents( $path ), true );
	return is_array( $data ) && isset( $data['laeufe'] ) && is_array( $data['laeufe'] ) ? $data['laeufe'] : array();
}

/**
 * Summe der bisher ausgegebenen Beträge.
 *
 * @param array<int,array<string,mixed>> $runs Läufe.
 */
function fc_244a_spent( array $runs ): float {
	$sum = 0.0;
	foreach ( $runs as $run ) {
		$sum += (float) ( $run['kosten_eur'] ?? 0.0 );
	}
	return $sum;
}

/**
 * Schreibt die Kostenliste neu.
 *
 * @param array<int,array<string,mixed>> $runs Läufe.
 */
function fc_244a_ledger_write( array $runs ): void {
	file_put_contents(
		fc_244a_ledger_path(),
		json_encode( array( 'laeufe' => $runs ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n"
	);
}

/**
 * Schlüssel aus der Umgebung. Wird nie ausgegeben und nie gespeichert.
 */
function fc_244a_key(): string {
	foreach ( array( 'FC_244A_KEY', 'FACTCHECKER_KEY' ) as $name ) {
		$value = getenv( $name );
		if ( false !== $value && '' !== trim( $value ) ) {
			return trim( $value );
		}
	}
	fc_244a_fail( 'Kein Schlüssel: FC_244A_KEY (oder FACTCHECKER_KEY) setzen. Ohne --live läuft nur der Trockenlauf.' );
	return '';
}

/**
 * Systemauftrag an das Modell.
 */
function fc_244a_system(): string {
	return implode(
		"\n",
		array(
			'Du prüfst Aussagen aus Nachrichtenbeiträgen und vergibst je Aussage den Status der Quellenlage. Es ist kein Wahrheitsurteil.',
			'Regeln, verbindlich:',
			'- gedeckt: mindestens zwei unabhängige Quellen stützen die Aussage, oder eine gesicherte beziehungsweise amtliche Quelle (Anker) stützt sie und keine Quelle widerspricht.',
			'- teilweise: nur eine Quelle stützt, nur ein Teil der Aussage ist belegt, oder nur Anreißer beziehungsweise Metadaten liegen vor.',
			'- widersprochen: mindestens eine unabhängige Quelle widerspricht und keine Ankerquelle stützt.',
			'- nicht belegbar: keine passende Quelle, die Quellen sagen nichts zur Aussage, die Aussage ist zu unbestimmt, oder sie ist eine Meinung, Wertung oder Prognose und damit keine prüfbare Aussage.',
			'- Gleichlautende Agenturmeldungen zählen als eine Quelle.',
			'- Entscheide ausschließlich aus den mitgegebenen Belegen: Quellen je Aussage und Vermerk zum bisherigen Abgleich. Reicht die Beleglage für eine sichere Entscheidung nicht, wähle den vorsichtigeren Status.',
			'- Der Vermerk nennt die Zahl der geprüften Quellen und welche Quelle übereinstimmt. Mehr als eine übereinstimmende Quelle heißt zwei unabhängige Quellen, sofern keine Agenturvorlage genannt ist.',
			'- Aussagen über Personen brauchen die Zuschreibung („laut …“). Fehlt sie, nenne das in der Begründung.',
			'- Begründung je Aussage: ein Satz, höchstens 25 Wörter, deutsch, ohne Wertung.',
			'- vorschlag_gesamt nach der Regel aus Rating::event(): die schwächste prüfbare Aussage entscheidet. Also widersprochen, wenn eine Aussage widersprochen oder widersprüchlich ist; sonst teilweise, wenn eine Aussage teilweise ist; sonst gedeckt, wenn eine Aussage gedeckt ist; sonst nicht belegbar.',
			'- begruendung_gesamt: ein Satz, höchstens 30 Wörter, deutsch.',
			'Antworte nur im vorgegebenen JSON-Schema und gib zu jeder Aussage den mitgegebenen index zurück.',
		)
	);
}

/**
 * Nutzerauftrag mit Beitrag und Aussagen.
 *
 * @param array<string,mixed> $post      Testset-Eintrag.
 * @param array<string,mixed> $beitrag   Beitrag aus `beitraege.json`.
 */
function fc_244a_user( array $post, array $beitrag ): string {
	$claims = array();
	foreach ( (array) $post['aussagen'] as $index => $claim ) {
		$claims[] = array(
			'index'   => $index,
			'aussage' => (string) $claim['aussage'],
			'bisher'  => (string) $claim['status'],
			'quellen' => array_values( (array) ( $claim['quellen'] ?? array() ) ),
			'vermerk' => (string) ( $claim['begruendung'] ?? '' ),
		);
	}
	$payload = array(
		'beitrag'   => array(
			'id'     => (int) $post['id'],
			'titel'  => (string) ( $beitrag['titel'] ?? '' ),
			'ressort' => (string) ( $beitrag['ressort'] ?? '' ),
		),
		'aussagen'  => $claims,
		'aufgabe'   => 'Schlage je Aussage einen Status vor. Prüfe dabei, ob der bisherige Status zur genannten Beleglage passt.',
	);
	return (string) json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
}

/**
 * JSON-Schema der Antwort.
 *
 * @return array<string,mixed>
 */
function fc_244a_schema(): array {
	return array(
		'type'                 => 'object',
		'properties'           => array(
			'vorschlag_gesamt'  => array(
				'type' => 'string',
				'enum' => FC_244A_OVERALL,
			),
			'begruendung_gesamt' => array( 'type' => 'string' ),
			'aussagen'          => array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'properties'           => array(
						'index'       => array( 'type' => 'integer' ),
						'status'      => array(
							'type' => 'string',
							'enum' => FC_244A_STATUSES,
						),
						'begruendung' => array( 'type' => 'string' ),
					),
					'required'             => array( 'index', 'status', 'begruendung' ),
					'additionalProperties' => false,
				),
			),
		),
		'required'             => array( 'vorschlag_gesamt', 'begruendung_gesamt', 'aussagen' ),
		'additionalProperties' => false,
	);
}

/**
 * Ein Aufruf der Messages-API.
 *
 * @param string              $key    Schlüssel.
 * @param string              $model  Modell.
 * @param string              $system Systemauftrag.
 * @param string              $user   Nutzerauftrag.
 * @param array<string,mixed> $schema Ausgabeschema.
 * @return array{answer:array<string,mixed>,input:int,output:int}
 */
function fc_244a_call( string $key, string $model, string $system, string $user, array $schema ): array {
	$body = array(
		'model'         => $model,
		'max_tokens'    => FC_244A_MAX_TOKENS,
		'system'        => $system,
		'messages'      => array(
			array(
				'role'    => 'user',
				'content' => $user,
			),
		),
		'output_config' => array(
			'effort' => 'low',
			'format' => array(
				'type'   => 'json_schema',
				'schema' => $schema,
			),
		),
		'fallbacks'     => 'default',
	);

	$ch = curl_init( FC_244A_ENDPOINT );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_POST           => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 120,
			CURLOPT_HTTPHEADER     => array(
				'content-type: application/json',
				'x-api-key: ' . $key,
				'anthropic-version: ' . FC_244A_VERSION,
				'anthropic-beta: server-side-fallback-2026-07-01',
			),
			CURLOPT_POSTFIELDS     => (string) json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
		)
	);
	$raw    = curl_exec( $ch );
	$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$error  = curl_error( $ch );
	curl_close( $ch );

	if ( false === $raw ) {
		fc_244a_fail( 'Netzwerkfehler: ' . $error );
	}
	$data = json_decode( (string) $raw, true );
	if ( 200 !== $status || ! is_array( $data ) ) {
		$detail = is_array( $data ) ? (string) ( $data['error']['message'] ?? '' ) : substr( (string) $raw, 0, 300 );
		fc_244a_fail( 'API-Fehler ' . $status . ': ' . $detail );
	}

	$stop = (string) ( $data['stop_reason'] ?? '' );
	if ( 'max_tokens' === $stop ) {
		fc_244a_fail( 'Antwort abgeschnitten (max_tokens). FC_244A_MAX_TOKENS erhöhen.' );
	}
	if ( 'refusal' === $stop ) {
		fc_244a_fail( 'Modell hat die Antwort verweigert (' . (string) ( $data['stop_details']['category'] ?? '' ) . ').' );
	}

	$text = '';
	foreach ( (array) ( $data['content'] ?? array() ) as $block ) {
		if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) ) {
			$text .= (string) $block['text'];
		}
	}
	try {
		$answer = json_decode( $text, true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_244a_fail( 'Antwort ist kein gültiges JSON: ' . $e->getMessage() );
	}
	if ( ! is_array( $answer ) ) {
		fc_244a_fail( 'Antwort ist kein JSON-Objekt.' );
	}

	$usage = (array) ( $data['usage'] ?? array() );
	return array(
		'answer' => $answer,
		'input'  => (int) ( $usage['input_tokens'] ?? 0 ),
		'output' => (int) ( $usage['output_tokens'] ?? 0 ),
	);
}

/**
 * Gesamtstatus nach Rating::event(): die schwächste prüfbare Aussage entscheidet.
 *
 * @param array<int,array<string,mixed>> $claims Vorschläge je Aussage.
 */
function fc_244a_overall( array $claims ): string {
	$count = array();
	foreach ( $claims as $claim ) {
		$count[ (string) $claim['vorschlag'] ] = ( $count[ (string) $claim['vorschlag'] ] ?? 0 ) + 1;
	}
	if ( ( $count['widersprochen'] ?? 0 ) > 0 || ( $count['widersprüchlich'] ?? 0 ) > 0 ) {
		return 'widersprochen';
	}
	if ( ( $count['teilweise'] ?? 0 ) > 0 ) {
		return 'teilweise';
	}
	if ( ( $count['gedeckt'] ?? 0 ) > 0 ) {
		return 'gedeckt';
	}
	return 'nicht belegbar';
}

$options = array(
	'live'    => false,
	'limit'   => FC_244A_MAX_POSTS,
	'out'     => __DIR__ . '/vorschlaege_244a.json',
	'verbose' => false,
);
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( '--live' === $arg ) {
		$options['live'] = true;
	} elseif ( '--verbose' === $arg ) {
		$options['verbose'] = true;
	} elseif ( str_starts_with( $arg, '--limit=' ) ) {
		$options['limit'] = (int) substr( $arg, 8 );
	} elseif ( str_starts_with( $arg, '--out=' ) ) {
		$options['out'] = (string) substr( $arg, 6 );
	} else {
		fc_244a_fail( 'Unbekannter Parameter „' . $arg . '“. Erlaubt: --live, --limit=N, --out=datei, --verbose.' );
	}
}

$max_posts   = fc_244a_limit( 'FC_244A_MAX_POSTS', (float) FC_244A_MAX_POSTS );
$max_total   = fc_244a_limit( 'FC_244A_MAX_TOTAL_EUR', FC_244A_MAX_TOTAL_EUR );
$max_post    = fc_244a_limit( 'FC_244A_MAX_COST_PER_POST_EUR', FC_244A_MAX_COST_PER_POST_EUR );
$limit_posts = min( $options['limit'] > 0 ? $options['limit'] : (int) $max_posts, (int) $max_posts );
$model       = trim( (string) ( getenv( 'FC_244A_MODEL' ) ?: FC_244A_MODEL_DEFAULT ) );

$posts    = fc_244a_load( __DIR__ . '/ergebnis.json', 'ergebnisse' );
$beitraege = array();
foreach ( fc_244a_load( __DIR__ . '/beitraege.json', 'beitraege' ) as $beitrag ) {
	$beitraege[ (int) $beitrag['id'] ] = $beitrag;
}
if ( count( $posts ) > FC_244A_MAX_POSTS ) {
	fc_244a_stop( 'Das Testset hat mehr als ' . FC_244A_MAX_POSTS . ' Beiträge.' );
}

$runs      = fc_244a_ledger();
$spent     = fc_244a_spent( $runs );
$remaining = $max_total - $spent;

$system = fc_244a_system();
$schema = fc_244a_schema();

echo 'Testset-Vorschläge (#244, Paket 244-A), Regelversion ' . FC_244A_RULES . "\n";
echo 'Modell: ' . $model . ', Betrieb: ' . ( $options['live'] ? 'live' : 'Trockenlauf ohne Netzwerk' ) . "\n";
echo 'Beiträge: ' . $limit_posts . ' von ' . (int) $max_posts . ' erlaubt, im Testset ' . count( $posts ) . "\n";
echo 'Kosten bisher: ' . fc_244a_euro( $spent ) . ' von ' . fc_244a_euro( $max_total ) . ' (Rest ' . fc_244a_euro( max( 0.0, $remaining ) ) . ")\n\n";

if ( $remaining <= 0.0 ) {
	fc_244a_stop( 'Die Gesamtgrenze von ' . fc_244a_euro( $max_total ) . ' ist erreicht; es gibt keine Vorschläge in diesem Lauf.' );
}

$key      = $options['live'] ? fc_244a_key() : '';
$run_cost = 0.0;
$estimate_sum = 0.0;
$run_in   = 0;
$run_out  = 0;
$calls    = 0;
$errors   = 0;
$proposals = array();
$claim_counts = array(
	'gedeckt'        => 0,
	'teilweise'      => 0,
	'widersprochen'  => 0,
	'widersprüchlich' => 0,
	'nicht belegbar' => 0,
);
$claim_diff = 0;
$post_diff  = 0;
$post_costs = array();

foreach ( array_slice( $posts, 0, $limit_posts ) as $post ) {
	$id      = (int) $post['id'];
	$beitrag = $beitraege[ $id ] ?? array();
	$user    = fc_244a_user( $post, $beitrag );
	$chars   = mb_strlen( $system ) + mb_strlen( $user );
	$estimate = fc_244a_cost( $model, (int) ceil( $chars / 3 ), FC_244A_MAX_TOKENS );

	if ( $estimate > $remaining - $run_cost ) {
		fc_244a_stop(
			'Beitrag ' . $id . ' würde ' . fc_244a_euro( $estimate, 3 ) . ' kosten, übrig sind ' .
			fc_244a_euro( $remaining - $run_cost, 3 ) . '. Gesamtgrenze ' . fc_244a_euro( $max_total ) . ' wird nicht überschritten.'
		);
	}
	if ( ( $post_costs[ $id ] ?? 0.0 ) + $estimate > $max_post ) {
		$proposals[] = array(
			'id'                 => $id,
			'titel'              => (string) ( $beitrag['titel'] ?? '' ),
			'bisher_gesamt'      => (string) $post['status_gesamt'],
			'vorschlag_gesamt'   => 'gestoppt',
			'begruendung_gesamt' => 'Preisdeckel je Beitrag erreicht.',
			'aussagen'           => array(),
		);
		fwrite( STDERR, 'Beitrag ' . $id . ': Preisdeckel je Beitrag erreicht, übersprungen.' . "\n" );
		continue;
	}

	if ( ! $options['live'] ) {
		$estimate_sum += $estimate;
		echo '- ' . $id . ': ' . count( (array) $post['aussagen'] ) . ' Aussagen, geschätzt ' . fc_244a_euro( $estimate, 4 ) . ' (Trockenlauf)' . "\n";
		continue;
	}

	$result    = fc_244a_call( $key, $model, $system, $user, $schema );
	$call_cost = fc_244a_cost( $model, $result['input'], $result['output'] );
	++$calls;
	$run_in     += $result['input'];
	$run_out    += $result['output'];
	$run_cost   += $call_cost;
	$post_costs[ $id ] = ( $post_costs[ $id ] ?? 0.0 ) + $call_cost;
	$remaining  -= $call_cost;

	$runs[] = array(
		'zeit'       => gmdate( 'c' ),
		'modell'     => $model,
		'beitrag'    => $id,
		'tokens_in'  => $result['input'],
		'tokens_out' => $result['output'],
		'kosten_eur' => round( $call_cost, 6 ),
	);
	fc_244a_ledger_write( $runs );

	$by_index = array();
	foreach ( (array) ( $result['answer']['aussagen'] ?? array() ) as $entry ) {
		if ( is_array( $entry ) && isset( $entry['index'], $entry['status'] ) ) {
			$by_index[ (int) $entry['index'] ] = $entry;
		}
	}

	$claims  = array();
	$missing = 0;
	foreach ( (array) $post['aussagen'] as $index => $claim ) {
		$entry = $by_index[ $index ] ?? null;
		if ( null === $entry || ! in_array( (string) $entry['status'], FC_244A_STATUSES, true ) ) {
			++$missing;
			continue;
		}
		$proposal = (string) $entry['status'];
		$claims[] = array(
			'aussage'     => (string) $claim['aussage'],
			'bisher'      => (string) $claim['status'],
			'vorschlag'   => $proposal,
			'einwand'     => $proposal !== (string) $claim['status'],
			'begruendung' => (string) ( $entry['begruendung'] ?? '' ),
			'quellen'     => array_values( (array) ( $claim['quellen'] ?? array() ) ),
		);
		++$claim_counts[ $proposal ];
		if ( $proposal !== (string) $claim['status'] ) {
			++$claim_diff;
		}
	}

	if ( $missing > 0 ) {
		++$errors;
		fwrite( STDERR, 'Beitrag ' . $id . ': ' . $missing . ' von ' . count( (array) $post['aussagen'] ) . " Aussagen fehlen im Vorschlag.\n" );
	}

	$overall = fc_244a_overall( $claims );
	$model_overall = (string) ( $result['answer']['vorschlag_gesamt'] ?? '' );
	if ( $overall !== (string) $post['status_gesamt'] ) {
		++$post_diff;
	}
	$proposals[] = array(
		'id'                 => $id,
		'titel'              => (string) ( $beitrag['titel'] ?? '' ),
		'ressort'            => (string) ( $beitrag['ressort'] ?? '' ),
		'bisher_gesamt'      => (string) $post['status_gesamt'],
		'vorschlag_gesamt'   => $overall,
		'vorschlag_modell'   => $model_overall,
		'begruendung_gesamt' => (string) ( $result['answer']['begruendung_gesamt'] ?? '' ),
		'kosten_eur'         => round( $post_costs[ $id ] ?? 0.0, 6 ),
		'aussagen'           => $claims,
	);

	if ( $options['verbose'] ) {
		echo '- ' . $id . ': ' . $post['status_gesamt'] . ' → ' . $overall . ' (' . count( $claims ) . ' Aussagen, ' . fc_244a_euro( $post_costs[ $id ] ?? 0.0, 4 ) . ")\n";
	}

	if ( $remaining <= 0.0 ) {
		fc_244a_stop( 'Die Gesamtgrenze von ' . fc_244a_euro( $max_total ) . ' ist erreicht, nachdem Beitrag ' . $id . ' bezahlt ist.' );
	}

	usleep( 200000 );
}

if ( $options['live'] ) {
	$spent_total = fc_244a_spent( fc_244a_ledger() );
	$output      = array(
		'regelversion' => FC_244A_RULES,
		'modell'       => $model,
		'stand'        => gmdate( 'c' ),
		'hinweis'      => 'Vorschläge der KI. Nicht bestätigt, nicht Teil des Testsets. Bestätigung: Peter.',
		'lauf'         => array(
			'beitraege'  => count( $proposals ),
			'aufrufe'    => $calls,
			'tokens_in'  => $run_in,
			'tokens_out' => $run_out,
			'kosten_eur' => round( $run_cost, 6 ),
			'fehler'     => $errors,
		),
		'gesamt_eur'   => round( $spent_total, 6 ),
		'vorschlaege'  => $proposals,
	);
	file_put_contents(
		$options['out'],
		json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n"
	);

	echo "\n";
	echo 'Beiträge: ' . count( $proposals ) . ', Aussagen: ' . array_sum( $claim_counts ) . ', Aufrufe: ' . $calls . ', Fehler: ' . $errors . "\n";
	echo 'Kosten je Lauf: ' . fc_244a_euro( $run_cost, 3 ) . ' (' . $run_in . ' Token ein, ' . $run_out . " Token aus)\n";
	echo 'Kosten gesamt: ' . fc_244a_euro( $spent_total, 3 ) . ' von ' . fc_244a_euro( $max_total ) . ' erlaubt, Rest ' . fc_244a_euro( max( 0.0, $max_total - $spent_total ), 3 ) . "\n";
	echo 'Abweichungen zum bisherigen Stand: Beiträge ' . $post_diff . ' von ' . count( $proposals ) . ' (' . fc_244a_rate( $post_diff, count( $proposals ) ) . '), Aussagen ' . $claim_diff . ' von ' . array_sum( $claim_counts ) . ' (' . fc_244a_rate( $claim_diff, (int) array_sum( $claim_counts ) ) . ")\n";
	echo 'Vorschläge je Aussage: gedeckt ' . $claim_counts['gedeckt'] . ' · teilweise ' . $claim_counts['teilweise'] . ' · widersprochen ' . $claim_counts['widersprochen'] . ' · widersprüchlich ' . $claim_counts['widersprüchlich'] . ' · nicht belegbar ' . $claim_counts['nicht belegbar'] . "\n";
	echo 'Datei: ' . $options['out'] . "\n";
} else {
	echo "\nTrockenlauf: keine API-Aufrufe, Kosten 0,00 EUR. Schätzung für diesen Lauf: " . fc_244a_euro( $estimate_sum, 3 ) . ".\n";
	echo 'Kosten gesamt bisher: ' . fc_244a_euro( $spent, 3 ) . ' von ' . fc_244a_euro( $max_total ) . ". Vorschläge entstehen mit --live.\n";
}
