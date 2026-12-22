<?php
/**
 * Messung der Fehlerquote auf dem Testset (#289, P14-8, Release 1.14).
 *
 * Liest die vorhandenen Testset-Ergebnisse aus #302 und rechnet:
 * - Trefferquote: Übereinstimmung der Einstufung je Beitrag mit der
 *   Seiteneinstufung aus `beitraege.json`.
 * - Fehlerquote „gedeckt bei falschem Inhalt“: gedeckte Beiträge und Aussagen,
 *   deren Beitrag auf der Seite als „Contradictory“ steht.
 *
 * Referenz ist die Seiteneinstufung, weil noch keine bestätigten Hand-Labels
 * vorliegen (`bestaetigt: false`). Das Ergebnis ist eine vorläufige Messung.
 *
 * KI-Aufrufe: 0, fest im Skript. Die Sandbox hat keinen Anbieter-Schlüssel,
 * das Skript enthält keinen Netzwerkcode. Kosten: 0 €.
 *
 *   php tests/faktencheck/measure.php [--verbose]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_MEASURE_MAX_AI_CALLS = 0;
const FC_MEASURE_RULES         = '1.14';
const FC_MEASURE_STATUSES      = array( 'gedeckt', 'teilweise', 'widersprochen', 'widersprüchlich', 'nicht belegbar' );

/**
 * Seiteneinstufung als Referenz: erwartete Statuswerte je Beitrag.
 *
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

$verbose = in_array( '--verbose', $argv, true );
if ( in_array( '--help', $argv, true ) || in_array( '-h', $argv, true ) ) {
	echo "Messung der Fehlerquote auf dem Testset (#289).\n";
	echo "Aufruf: php tests/faktencheck/measure.php [--verbose]\n";
	exit( 0 );
}

$limit = getenv( 'FC_MEASURE_MAX_AI_CALLS' );
if ( false !== $limit && '' !== $limit && (int) $limit > FC_MEASURE_MAX_AI_CALLS ) {
	fwrite( STDERR, "Gestoppt: dieses Skript erlaubt 0 KI-Aufrufe (Sandbox ohne Anbieter-Schlüssel).\n" );
	exit( 3 );
}

$dir        = __DIR__;
$posts_path = $dir . '/beitraege.json';
$scores_path = $dir . '/ergebnis.json';

$posts   = fc_measure_load( $posts_path, 'beitraege' );
$results = fc_measure_load( $scores_path, 'ergebnisse' );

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

echo "Messung Fehlerquote Testset (#289, P14-8)\n";
echo "Datum: " . gmdate( 'Y-m-d\TH:i:s\Z' ) . "\n";
echo 'Daten: tests/faktencheck/beitraege.json (sha256 ' . hash_file( 'sha256', $posts_path ) . ")\n";
echo '       tests/faktencheck/ergebnis.json (sha256 ' . hash_file( 'sha256', $scores_path ) . ")\n";
echo 'Regelversion: ' . FC_MEASURE_RULES . "\n";
echo 'KI-Aufrufe: 0 von ' . FC_MEASURE_MAX_AI_CALLS . " erlaubt (Sandbox ohne Anbieter-Schlüssel)\n";
echo "Modell: keins (vorhandene Testset-Ergebnisse)\n";
echo "Kosten: 0,00 €\n";
echo "Fehler: keine\n\n";

echo 'Beiträge: ' . count( $posts_by_id ) . ', Aussagen: ' . $claims . ', bestätigt: ' . $confirmed . ' von ' . count( $posts_by_id ) . "\n";
echo 'Status Beiträge: ' . $label( $post_statuses ) . "\n";
echo 'Status Aussagen: ' . $label( $claim_statuses ) . "\n\n";

echo 'Trefferquote (Beitrag gegen Seiteneinstufung): ' . $hits . ' von ' . $rated . ' = ' . fc_measure_rate( $hits, $rated );
if ( $no_reference > 0 ) {
	echo ' (' . $no_reference . ' ohne Referenz)';
}
echo "\n";
echo 'Fehlerquote „gedeckt bei falschem Inhalt“ (Beiträge): ' . count( $wrong_posts ) . ' von ' . $covered_posts . ' = ' . fc_measure_rate( count( $wrong_posts ), $covered_posts );
echo ' (' . fc_measure_rate( count( $wrong_posts ), count( $posts_by_id ) ) . ' aller Beiträge)';
echo "\n";
echo 'Fehlerquote „gedeckt bei falschem Inhalt“ (Aussagen): ' . $wrong_claims . ' von ' . $covered_claims . ' = ' . fc_measure_rate( $wrong_claims, $covered_claims ) . "\n\n";

echo "Referenz ist die Seiteneinstufung; bestätigte Hand-Labels fehlen noch (0 von " . count( $posts_by_id ) . ").\n";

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
