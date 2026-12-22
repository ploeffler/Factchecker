<?php
/**
 * Messung der Stufe 3 auf dem Testset (#330, Welle A5, Release 1.17.1).
 *
 * Liest die von Peter bestätigten Testset-Ergebnisse aus #288 und rechnet:
 * - Anteil korrekt extrahierter Aussagen: Aussagen in bestätigten Beiträgen.
 * - Anteil geprüfter Zitate: Aussagen mit mindestens einer belegten Quelle.
 * - Fehlerquote „gedeckt bei falschem Inhalt“: gedeckte Beiträge und Aussagen,
 *   deren Beitrag auf der Seite als „Contradictory“ steht.
 * - Anteil „nicht belegbar“: Beiträge und Aussagen ohne Beleg.
 *
 * Grenzen je Lauf: 50 Beiträge, 10 EUR (Währung EUR), 0 KI-Aufrufe. Die
 * Sandbox hat keinen Anbieter-Schlüssel, das Skript enthält keinen
 * Netzwerkcode und greift nicht auf das Portal zu. Kosten: 0,00 EUR.
 *
 *   php tests/faktencheck/measure_stage3.php [--verbose]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_STAGE3_MAX_POSTS    = 50;
const FC_STAGE3_MAX_COST_EUR = 10.00;
const FC_STAGE3_MAX_AI_CALLS = 0;
const FC_STAGE3_RULES        = '1.17.1';
const FC_STAGE3_STATUSES     = array( 'gedeckt', 'teilweise', 'widersprochen', 'widersprüchlich', 'nicht belegbar' );

/**
 * Bricht eine Messung ab, die eine Grenze verletzen würde (Exit-Code 3).
 */
function fc_stage3_stop( string $message ): void {
	fwrite( STDERR, 'Gestoppt: ' . $message . "\n" );
	exit( 3 );
}

/**
 * Bricht mit Meldung und Exit-Code 1 ab (fehlerhafte Daten).
 */
function fc_stage3_fail( string $message ): void {
	fwrite( STDERR, 'Fehler: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Lädt eine Liste aus einer JSON-Datei.
 *
 * @return array<int,array<string,mixed>>
 */
function fc_stage3_load( string $path, string $key ): array {
	if ( ! is_readable( $path ) ) {
		fc_stage3_fail( 'Datei fehlt oder ist nicht lesbar: ' . $path );
	}
	try {
		$data = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_stage3_fail( 'Kein gültiges JSON in ' . $path . ': ' . $e->getMessage() );
	}
	if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
		fc_stage3_fail( 'Schlüssel „' . $key . '“ fehlt in ' . $path . '.' );
	}
	return $data[ $key ];
}

/**
 * Anteil als Prozenttext mit deutschem Komma.
 */
function fc_stage3_rate( int $part, int $whole ): string {
	if ( 0 === $whole ) {
		return 'n/a';
	}
	return number_format( 100 * $part / $whole, 1, ',', '.' ) . ' %';
}

/**
 * Euro-Betrag mit deutschem Komma.
 */
function fc_stage3_euro( float $amount ): string {
	return number_format( $amount, 2, ',', '.' ) . ' EUR';
}

$verbose = in_array( '--verbose', $argv, true );
if ( in_array( '--help', $argv, true ) || in_array( '-h', $argv, true ) ) {
	echo "Messung der Stufe 3 auf dem Testset (#330).\n";
	echo 'Grenzen: ' . FC_STAGE3_MAX_POSTS . ' Beiträge, ' . fc_stage3_euro( FC_STAGE3_MAX_COST_EUR ) . " je Lauf.\n";
	echo "Aufruf: php tests/faktencheck/measure_stage3.php [--verbose]\n";
	exit( 0 );
}

// Umgebung darf die Grenzen nur verschärfen, nie erhöhen.
$env_calls = getenv( 'FC_STAGE3_MAX_AI_CALLS' );
if ( false !== $env_calls && '' !== $env_calls && (int) $env_calls > FC_STAGE3_MAX_AI_CALLS ) {
	fc_stage3_stop( 'dieses Skript erlaubt ' . FC_STAGE3_MAX_AI_CALLS . ' KI-Aufrufe (Sandbox ohne Anbieter-Schlüssel).' );
}
$env_cost = getenv( 'FC_STAGE3_MAX_COST_EUR' );
if ( false !== $env_cost && '' !== $env_cost && (float) $env_cost > FC_STAGE3_MAX_COST_EUR ) {
	fc_stage3_stop( 'die Kostenobergrenze von ' . fc_stage3_euro( FC_STAGE3_MAX_COST_EUR ) . ' lässt sich nicht erhöhen.' );
}

$dir         = __DIR__;
$posts_path  = $dir . '/beitraege.json';
$scores_path = $dir . '/ergebnis.json';

$posts   = fc_stage3_load( $posts_path, 'beitraege' );
$results = fc_stage3_load( $scores_path, 'ergebnisse' );

if ( count( $posts ) > FC_STAGE3_MAX_POSTS ) {
	fc_stage3_stop( 'das Testset hat ' . count( $posts ) . ' Beiträge, erlaubt sind ' . FC_STAGE3_MAX_POSTS . ' je Lauf.' );
}

$posts_by_id = array();
foreach ( $posts as $post ) {
	if ( ! isset( $post['id'], $post['status_seite'] ) ) {
		fc_stage3_fail( 'Beitrag ohne id oder status_seite in ' . $posts_path . '.' );
	}
	$id = (int) $post['id'];
	if ( isset( $posts_by_id[ $id ] ) ) {
		fc_stage3_fail( 'Doppelte Beitrags-ID ' . $id . ' in ' . $posts_path . '.' );
	}
	$posts_by_id[ $id ] = $post;
}

$post_statuses       = array_fill_keys( FC_STAGE3_STATUSES, 0 );
$claim_statuses      = $post_statuses;
$seen                = array();
$posts_confirmed     = 0;
$claims_total        = 0;
$claims_confirmed    = 0;
$claims_quoted       = 0;
$claims_unquoted     = 0;
$claims_unverifiable = 0;
$posts_unverifiable  = 0;
$covered_posts       = 0;
$covered_claims      = 0;
$wrong_posts         = array();
$wrong_claims        = 0;
$claims_by_post      = array();
$unquoted_by_post    = array();

foreach ( $results as $result ) {
	$id = (int) ( $result['id'] ?? 0 );
	if ( ! isset( $posts_by_id[ $id ] ) ) {
		fc_stage3_fail( 'Ergebnis ohne passenden Beitrag: ' . $id . '.' );
	}
	if ( isset( $seen[ $id ] ) ) {
		fc_stage3_fail( 'Doppeltes Ergebnis für Beitrag ' . $id . '.' );
	}
	$seen[ $id ] = true;

	$status = (string) ( $result['status_gesamt'] ?? '' );
	if ( ! isset( $post_statuses[ $status ] ) ) {
		fc_stage3_fail( 'Unbekannter Status „' . $status . '“ bei Beitrag ' . $id . '.' );
	}
	++$post_statuses[ $status ];

	$confirmed  = true === ( $result['bestaetigt'] ?? false );
	$is_wrong   = 'Contradictory' === (string) $posts_by_id[ $id ]['status_seite'];
	$is_covered = 'gedeckt' === $status;

	if ( $confirmed ) {
		++$posts_confirmed;
	}
	if ( 'nicht belegbar' === $status ) {
		++$posts_unverifiable;
	}
	if ( $is_covered ) {
		++$covered_posts;
		if ( $is_wrong ) {
			$wrong_posts[] = $id;
		}
	}

	$claims_of_post = $result['aussagen'] ?? null;
	if ( ! is_array( $claims_of_post ) ) {
		fc_stage3_fail( 'Aussagen fehlen bei Beitrag ' . $id . '.' );
	}
	$claims_by_post[ $id ] = count( $claims_of_post );
	foreach ( $claims_of_post as $claim ) {
		if ( '' === trim( (string) ( $claim['aussage'] ?? '' ) ) ) {
			fc_stage3_fail( 'Aussage ohne Text in Beitrag ' . $id . '.' );
		}
		$claim_status = (string) ( $claim['status'] ?? '' );
		if ( ! isset( $claim_statuses[ $claim_status ] ) ) {
			fc_stage3_fail( 'Unbekannter Status „' . $claim_status . '“ in Beitrag ' . $id . '.' );
		}
		++$claim_statuses[ $claim_status ];
		++$claims_total;
		if ( $confirmed ) {
			++$claims_confirmed;
		}

		$quoted = is_array( $claim['quellen'] ?? null ) && array() !== $claim['quellen'];
		if ( $quoted ) {
			++$claims_quoted;
		} else {
			++$claims_unquoted;
			$unquoted_by_post[ $id ] = ( $unquoted_by_post[ $id ] ?? 0 ) + 1;
		}
		if ( 'nicht belegbar' === $claim_status ) {
			++$claims_unverifiable;
		}
		if ( 'gedeckt' === $claim_status ) {
			++$covered_claims;
			if ( $is_wrong ) {
				++$wrong_claims;
			}
		}
	}
}

$missing = array_diff( array_keys( $posts_by_id ), array_keys( $seen ) );
if ( $missing ) {
	fc_stage3_fail( 'Ergebnis fehlt für Beitrag ' . implode( ', ', $missing ) . '.' );
}

$ai_calls = 0;
$cost     = 0.00 * $ai_calls;
if ( $ai_calls > FC_STAGE3_MAX_AI_CALLS ) {
	fc_stage3_stop( 'geplant sind ' . $ai_calls . ' KI-Aufrufe, erlaubt sind ' . FC_STAGE3_MAX_AI_CALLS . '.' );
}
if ( $cost > FC_STAGE3_MAX_COST_EUR ) {
	fc_stage3_stop( 'geplant sind ' . fc_stage3_euro( $cost ) . ', erlaubt sind ' . fc_stage3_euro( FC_STAGE3_MAX_COST_EUR ) . '.' );
}

$label = static function ( array $counts ): string {
	$parts = array();
	foreach ( $counts as $status => $count ) {
		$parts[] = $status . ' ' . $count;
	}
	return implode( ' · ', $parts );
};

echo "Messung Stufe 3 Testset (#330, Welle A5)\n";
echo 'Datum: ' . gmdate( 'Y-m-d\TH:i:s\Z' ) . "\n";
echo "Lauf: offline auf dem Testset, kein Portal-Zugriff\n";
echo 'Daten: tests/faktencheck/beitraege.json (sha256 ' . hash_file( 'sha256', $posts_path ) . ")\n";
echo '       tests/faktencheck/ergebnis.json (sha256 ' . hash_file( 'sha256', $scores_path ) . ")\n";
echo 'Regelversion: ' . FC_STAGE3_RULES . "\n";
echo 'Grenzen: ' . FC_STAGE3_MAX_POSTS . ' Beiträge, ' . fc_stage3_euro( FC_STAGE3_MAX_COST_EUR ) . " je Lauf\n";
echo 'KI-Aufrufe: ' . $ai_calls . ' von ' . FC_STAGE3_MAX_AI_CALLS . " erlaubt (Sandbox ohne Anbieter-Schlüssel)\n";
echo "Modell: keins (bestätigte Testset-Ergebnisse)\n";
echo 'Kosten: ' . fc_stage3_euro( $cost ) . ' von ' . fc_stage3_euro( FC_STAGE3_MAX_COST_EUR ) . "\n";
echo "Fehler: keine\n\n";

echo 'Beiträge: ' . count( $posts_by_id ) . ' von ' . FC_STAGE3_MAX_POSTS . ' erlaubt, Aussagen: ' . $claims_total . ', bestätigt: ' . $posts_confirmed . ' von ' . count( $posts_by_id ) . "\n";
echo 'Status Beiträge: ' . $label( $post_statuses ) . "\n";
echo 'Status Aussagen: ' . $label( $claim_statuses ) . "\n\n";

echo '1. Korrekt extrahierte Aussagen: ' . $claims_confirmed . ' von ' . $claims_total . ' = ' . fc_stage3_rate( $claims_confirmed, $claims_total ) . "\n";
echo '   Grundlage: ' . $posts_confirmed . ' von ' . count( $posts_by_id ) . " Beiträgen von Peter bestätigt\n";
echo '2. Geprüfte Zitate: ' . $claims_quoted . ' von ' . $claims_total . ' = ' . fc_stage3_rate( $claims_quoted, $claims_total ) . "\n";
echo '   ohne belegte Quelle: ' . $claims_unquoted . "\n";
echo '3. Fehlerquote „gedeckt bei falschem Inhalt“ (Beiträge): ' . count( $wrong_posts ) . ' von ' . $covered_posts . ' = ' . fc_stage3_rate( count( $wrong_posts ), $covered_posts );
echo ' (' . fc_stage3_rate( count( $wrong_posts ), count( $posts_by_id ) ) . ' aller Beiträge)' . "\n";
echo '   Fehlerquote „gedeckt bei falschem Inhalt“ (Aussagen): ' . $wrong_claims . ' von ' . $covered_claims . ' = ' . fc_stage3_rate( $wrong_claims, $covered_claims ) . "\n";
echo '4. Anteil „nicht belegbar“ (Aussagen): ' . $claims_unverifiable . ' von ' . $claims_total . ' = ' . fc_stage3_rate( $claims_unverifiable, $claims_total ) . "\n";
echo '   Anteil „nicht belegbar“ (Beiträge): ' . $posts_unverifiable . ' von ' . count( $posts_by_id ) . ' = ' . fc_stage3_rate( $posts_unverifiable, count( $posts_by_id ) ) . "\n\n";

echo "Referenz: bestätigte Testset-Ergebnisse und Seiteneinstufung. Die Einstufung ist ein\n";
echo "Textabgleich der Quellen, keine unabhängige Wahrheitsfeststellung.\n";

if ( $verbose ) {
	echo "\nGedeckt bei „Contradictory“:\n";
	foreach ( $wrong_posts as $id ) {
		echo '- ' . $id . ': ' . $posts_by_id[ $id ]['titel'] . "\n";
	}
	echo "\nAussagen ohne belegte Quelle je Beitrag:\n";
	foreach ( $unquoted_by_post as $id => $count ) {
		echo '- ' . $id . ': ' . $count . ' von ' . $claims_by_post[ $id ] . " Aussagen\n";
	}
}
