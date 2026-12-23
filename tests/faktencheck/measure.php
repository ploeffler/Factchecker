<?php
/**
 * Messung der Quellenbewertung auf dem Testset (#369, Welle C, Release 1.17.1).
 *
 * Liest die von Peter bestätigten Testset-Ergebnisse aus #288 und rechnet:
 * - Je Quelle eine Trefferquote gegen die bestätigten Hand-Labels, getrennt
 *   nach gedeckt, teilweise und nicht belegbar.
 * - Zusätzlich die alte Gegenprobe: Einstufung je Beitrag gegen die
 *   Seiteneinstufung aus `beitraege.json`.
 * - Fehlerquote „gedeckt bei falschem Inhalt“: gedeckte Beiträge und Aussagen,
 *   deren Beitrag auf der Seite als „Contradictory“ steht.
 *
 * Referenz sind die bestätigten Hand-Labels (`bestaetigt: true`, alle 50
 * Beiträge). Die Seiteneinstufung ist nur noch eine Gegenprobe.
 *
 * Grenzen je Lauf: 50 Beiträge, 10 EUR (Währung EUR), 0 KI-Aufrufe. Die
 * Sandbox hat keinen Anbieter-Schlüssel, das Skript enthält keinen
 * Netzwerkcode. Kosten: 0,00 EUR.
 *
 *   php tests/faktencheck/measure.php [--verbose] [--min=20] [--reliability=datei.json]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_MEASURE_MAX_POSTS     = 50;
const FC_MEASURE_MAX_COST_EUR  = 10.00;
const FC_MEASURE_MAX_AI_CALLS  = 0;
const FC_MEASURE_RULES         = '1.17.1';
const FC_MEASURE_STATUSES      = array( 'gedeckt', 'teilweise', 'widersprochen', 'widersprüchlich', 'nicht belegbar' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once __DIR__ . '/../../plugin/cross-source-fact-check/src/Stats/SourceQuality.php';

/**
 * Seiteneinstufung als Gegenprobe: erwartete Statuswerte je Beitrag.
 *
 * Nicht mehr die Referenz; die Referenz sind die bestätigten Hand-Labels.
 * Die Seite kann Widerspruch und Widersprüchlichkeit nicht trennen, darum
 * gelten beide als Treffer. Unbekannte Einstufungen zählen nicht mit.
 *
 * @return array<string,string[]|null>
 */
function fc_measure_reference(): array {
	return array(
		'multiple'                     => array( 'gedeckt' ),
		'Confirmed by several outlets' => array( 'gedeckt' ),
		'official'                     => array( 'gedeckt' ),
		'Officially confirmed'         => array( 'gedeckt' ),
		'Amtlich bestätigt'            => array( 'gedeckt' ),
		'single'                       => array( 'teilweise' ),
		'Single source'                => array( 'teilweise' ),
		'contradictory'                => array( 'widersprochen', 'widersprüchlich' ),
		'Contradictory'                => array( 'widersprochen', 'widersprüchlich' ),
		'unverifiable'                 => array( 'nicht belegbar' ),
		'Not verifiable'               => array( 'nicht belegbar' ),
		'held'                         => null,
		'Held'                         => null,
	);
}

/**
 * Bricht mit Meldung und Exit-Code 1 ab.
 */
function fc_measure_fail( string $message ): void {
	fwrite( STDERR, 'Fehler: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Lädt eine Liste aus einer JSON-Datei.
 *
 * @return array<int,array<string,mixed>>
 */
function fc_measure_load( string $path, string $key ): array {
	if ( ! is_readable( $path ) ) {
		fc_measure_fail( 'Datei fehlt oder ist nicht lesbar: ' . $path );
	}
	try {
		$data = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_measure_fail( 'Kein gültiges JSON in ' . $path . ': ' . $e->getMessage() );
	}
	if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
		fc_measure_fail( 'Schlüssel „' . $key . '“ fehlt in ' . $path . '.' );
	}
	return $data[ $key ];
}

/**
 * Anteil als Prozenttext mit deutschem Komma.
 */
function fc_measure_rate( int $part, int $whole ): string {
	if ( 0 === $whole ) {
		return 'n/a';
	}
	return number_format( 100 * $part / $whole, 1, ',', '.' ) . ' %';
}

/**
 * Liest einen Wert der Form --name=wert aus den Argumenten.
 */
function fc_measure_option( array $argv, string $name ): ?string {
	foreach ( $argv as $arg ) {
		if ( str_starts_with( $arg, '--' . $name . '=' ) ) {
			return substr( $arg, strlen( $name ) + 3 );
		}
	}
	return null;
}

/**
 * Zuverlässigkeit je Quelle (normal oder secured) aus einer JSON-Datei.
 *
 * @return array<string,string>
 */
function fc_measure_reliability( ?string $path ): array {
	if ( null === $path ) {
		return array();
	}
	if ( ! is_readable( $path ) ) {
		fc_measure_fail( 'Zuverlässigkeitsdatei fehlt oder ist nicht lesbar: ' . $path );
	}
	try {
		$data = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_measure_fail( 'Kein gültiges JSON in ' . $path . ': ' . $e->getMessage() );
	}
	if ( ! is_array( $data ) ) {
		fc_measure_fail( 'Erwartet wird ein Objekt Quelle => normal|secured in ' . $path . '.' );
	}
	$map = array();
	foreach ( $data as $source => $reliability ) {
		$name = \Factchecker\Stats\SourceQuality::source_name( (string) $source );
		if ( '' !== $name ) {
			$map[ $name ] = 'secured' === (string) $reliability ? 'secured' : 'normal';
		}
	}
	return $map;
}

$verbose = in_array( '--verbose', $argv, true );
if ( in_array( '--help', $argv, true ) || in_array( '-h', $argv, true ) ) {
	echo "Messung der Quellenbewertung auf dem Testset (#369).\n";
	echo "Aufruf: php tests/faktencheck/measure.php [--verbose] [--min=20] [--reliability=datei.json]\n";
	exit( 0 );
}

$limit = getenv( 'FC_MEASURE_MAX_AI_CALLS' );
if ( false !== $limit && '' !== $limit && (int) $limit > FC_MEASURE_MAX_AI_CALLS ) {
	fwrite( STDERR, "Gestoppt: dieses Skript erlaubt 0 KI-Aufrufe (Sandbox ohne Anbieter-Schlüssel).\n" );
	exit( 3 );
}
$cost_limit = getenv( 'FC_MEASURE_MAX_COST_EUR' );
if ( false !== $cost_limit && '' !== $cost_limit && (float) $cost_limit > FC_MEASURE_MAX_COST_EUR ) {
	fwrite( STDERR, 'Gestoppt: dieses Skript erlaubt höchstens ' . number_format( FC_MEASURE_MAX_COST_EUR, 2, ',', '.' ) . " EUR je Lauf.\n" );
	exit( 3 );
}
$min = (int) ( fc_measure_option( $argv, 'min' ) ?? (string) \Factchecker\Stats\SourceQuality::MIN );
if ( $min < 1 ) {
	fc_measure_fail( '--min muss mindestens 1 sein.' );
}
$reliability = fc_measure_reliability( fc_measure_option( $argv, 'reliability' ) );

$dir        = __DIR__;
$posts_path = $dir . '/beitraege.json';
$scores_path = $dir . '/ergebnis.json';

$posts   = fc_measure_load( $posts_path, 'beitraege' );
$results = fc_measure_load( $scores_path, 'ergebnisse' );

if ( count( $posts ) > FC_MEASURE_MAX_POSTS ) {
	fwrite( STDERR, 'Gestoppt: dieses Skript erlaubt höchstens ' . FC_MEASURE_MAX_POSTS . " Beiträge je Lauf.\n" );
	exit( 3 );
}

$reference = fc_measure_reference();
$posts_by_id = array();
foreach ( $posts as $post ) {
	if ( ! isset( $post['id'], $post['status_seite'] ) ) {
		fc_measure_fail( 'Beitrag ohne id oder status_seite in ' . $posts_path . '.' );
	}
	$id = (int) $post['id'];
	if ( isset( $posts_by_id[ $id ] ) ) {
		fc_measure_fail( 'Doppelte Beitrags-ID ' . $id . ' in ' . $posts_path . '.' );
	}
	$posts_by_id[ $id ] = $post;
}

$statuses       = array_fill_keys( FC_MEASURE_STATUSES, 0 );
$post_statuses  = $statuses;
$claim_statuses = $statuses;
$seen           = array();
$confirmed      = 0;
$claims         = 0;
$hits           = 0;
$rated          = 0;
$no_reference   = 0;
$misses         = array();
$covered_posts  = 0;
$wrong_posts    = array();
$covered_claims = 0;
$wrong_claims   = 0;

foreach ( $results as $result ) {
	$id = (int) ( $result['id'] ?? 0 );
	if ( ! isset( $posts_by_id[ $id ] ) ) {
		fc_measure_fail( 'Ergebnis ohne passenden Beitrag: ' . $id . '.' );
	}
	if ( isset( $seen[ $id ] ) ) {
		fc_measure_fail( 'Doppeltes Ergebnis für Beitrag ' . $id . '.' );
	}
	$seen[ $id ] = true;

	$status = (string) ( $result['status_gesamt'] ?? '' );
	if ( ! isset( $post_statuses[ $status ] ) ) {
		fc_measure_fail( 'Unbekannter Status „' . $status . '“ bei Beitrag ' . $id . '.' );
	}
	++$post_statuses[ $status ];

	$page      = (string) $posts_by_id[ $id ]['status_seite'];
	$expected  = $reference[ $page ] ?? null;
	$is_wrong  = 'Contradictory' === $page;
	$is_covered = 'gedeckt' === $status;

	if ( $is_covered ) {
		++$covered_posts;
		if ( $is_wrong ) {
			$wrong_posts[] = $id;
		}
	}
	if ( null === $expected ) {
		++$no_reference;
	} else {
		++$rated;
		if ( in_array( $status, $expected, true ) ) {
			++$hits;
		} else {
			$misses[] = array( $id, $status, implode( '|', $expected ), $page );
		}
	}

	$claims_of_post = $result['aussagen'] ?? null;
	if ( ! is_array( $claims_of_post ) ) {
		fc_measure_fail( 'Aussagen fehlen bei Beitrag ' . $id . '.' );
	}
	foreach ( $claims_of_post as $claim ) {
		$claim_status = (string) ( $claim['status'] ?? '' );
		if ( ! isset( $claim_statuses[ $claim_status ] ) ) {
			fc_measure_fail( 'Unbekannter Status „' . $claim_status . '“ in Beitrag ' . $id . '.' );
		}
		++$claim_statuses[ $claim_status ];
		++$claims;
		if ( 'gedeckt' === $claim_status ) {
			++$covered_claims;
			if ( $is_wrong ) {
				++$wrong_claims;
			}
		}
	}

	if ( true === ( $result['bestaetigt'] ?? false ) ) {
		++$confirmed;
	}
}

$missing = array_diff( array_keys( $posts_by_id ), array_keys( $seen ) );
if ( $missing ) {
	fc_measure_fail( 'Ergebnis fehlt für Beitrag ' . implode( ', ', $missing ) . '.' );
}

$label = static function ( array $counts ): string {
	$parts = array();
	foreach ( $counts as $status => $count ) {
		$parts[] = $status . ' ' . $count;
	}
	return implode( ' · ', $parts );
};

echo "Messung Quellenbewertung Testset (#369, Welle C)\n";
echo "Datum: " . gmdate( 'Y-m-d\TH:i:s\Z' ) . "\n";
echo 'Daten: tests/faktencheck/beitraege.json (sha256 ' . hash_file( 'sha256', $posts_path ) . ")\n";
echo '       tests/faktencheck/ergebnis.json (sha256 ' . hash_file( 'sha256', $scores_path ) . ")\n";
echo 'Regelversion: ' . FC_MEASURE_RULES . "\n";
echo 'KI-Aufrufe: 0 von ' . FC_MEASURE_MAX_AI_CALLS . " erlaubt (Sandbox ohne Anbieter-Schlüssel)\n";
echo 'Grenzen: ' . FC_MEASURE_MAX_POSTS . ' Beiträge, ' . number_format( FC_MEASURE_MAX_COST_EUR, 2, ',', '.' ) . " EUR je Lauf\n";
echo "Modell: keins (vorhandene Testset-Ergebnisse)\n";
echo "Kosten: 0,00 €\n";
echo "Fehler: keine\n\n";

echo 'Beiträge: ' . count( $posts_by_id ) . ', Aussagen: ' . $claims . ', bestätigt: ' . $confirmed . ' von ' . count( $posts_by_id ) . "\n";
echo 'Status Beiträge: ' . $label( $post_statuses ) . "\n";
echo 'Status Aussagen: ' . $label( $claim_statuses ) . "\n\n";

try {
	$quality = \Factchecker\Stats\SourceQuality::from_results( $results, $reliability, $min );
} catch ( InvalidArgumentException $e ) {
	fc_measure_fail( 'Bestätigtes Label außerhalb von gedeckt, teilweise und nicht belegbar: ' . $e->getMessage() );
}

echo "Quellenbewertung gegen bestätigte Hand-Labels (#369)\n";
echo 'Referenz: bestätigte Hand-Labels, ' . $quality['confirmed'] . ' Beiträge bestätigt, ' . $quality['skipped'] . " ohne Bestätigung übersprungen\n";
echo 'Mindestzahl je Quelle: ' . $min . " bestätigte Aussagen; darunter keine Trefferquote (n/a)\n";
if ( ! $reliability ) {
	echo "Zuverlässigkeit: alle normal (keine Datei mit --reliability angegeben)\n";
}
echo "\n";
echo "Quelle                       Zuverlässigkeit  Aussagen  gedeckt  teilweise  nicht belegbar  Trefferquote\n";
foreach ( $quality['rows'] as $row ) {
	printf(
		"%-28s %-14s %8d %8d %10d %15d  %s\n",
		$row['source'],
		$row['reliability'],
		$row['claims'],
		$row['gedeckt'],
		$row['teilweise'],
		$row['nicht belegbar'],
		null === $row['hit_rate'] ? 'n/a' : number_format( $row['hit_rate'] * 100, 1, ',', '.' ) . ' %'
	);
}
echo "\nNach Zuverlässigkeit:\n";
foreach ( \Factchecker\Stats\SourceQuality::by_reliability( $quality['rows'], $min ) as $sum ) {
	echo '- ' . $sum['reliability'] . ': ' . $sum['sources'] . ' Quellen, ' . $sum['claims'] . ' Aussagen, ' . $sum['gedeckt'] . ' gedeckt, ' . $sum['teilweise'] . ' teilweise, ' . $sum['nicht belegbar'] . ' nicht belegbar, Trefferquote ' . ( null === $sum['hit_rate'] ? 'n/a' : number_format( $sum['hit_rate'] * 100, 1, ',', '.' ) . ' %' ) . "\n";
}
echo "\nHinweis: Aussagen mit Label „nicht belegbar“ nennen keine Quelle. Die Spalte füllt sich nur, wenn eine Korrektur die Quelle behält.\n\n";

echo "Gegenprobe: Einstufung je Beitrag gegen die Seiteneinstufung\n";
echo 'Trefferquote (Beitrag gegen Seiteneinstufung): ' . $hits . ' von ' . $rated . ' = ' . fc_measure_rate( $hits, $rated );
if ( $no_reference > 0 ) {
	echo ' (' . $no_reference . ' ohne Referenz)';
}
echo "\n";
echo 'Fehlerquote „gedeckt bei falschem Inhalt“ (Beiträge): ' . count( $wrong_posts ) . ' von ' . $covered_posts . ' = ' . fc_measure_rate( count( $wrong_posts ), $covered_posts );
echo ' (' . fc_measure_rate( count( $wrong_posts ), count( $posts_by_id ) ) . ' aller Beiträge)';
echo "\n";
echo 'Fehlerquote „gedeckt bei falschem Inhalt“ (Aussagen): ' . $wrong_claims . ' von ' . $covered_claims . ' = ' . fc_measure_rate( $wrong_claims, $covered_claims ) . "\n\n";

echo 'Referenz der Quellenbewertung sind die bestätigten Hand-Labels (' . $confirmed . ' von ' . count( $posts_by_id ) . " bestätigt). Die Seiteneinstufung ist nur eine Gegenprobe.\n";

if ( $verbose ) {
	echo "\nAbweichungen:\n";
	foreach ( $misses as $miss ) {
		echo '- ' . $miss[0] . ': ' . $miss[1] . ' statt ' . $miss[2] . ' (' . $miss[3] . ")\n";
	}
	echo "\nGedeckt bei „Contradictory“:\n";
	foreach ( $wrong_posts as $id ) {
		echo '- ' . $id . ': ' . $posts_by_id[ $id ]['titel'] . "\n";
	}
}
