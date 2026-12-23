<?php
/**
 * Messung der Stufe 5 auf dem bestehenden Testset (#253, Release 1.18).
 *
 * Das Testset bleibt unverändert: eine Erweiterung braucht die Freigabe von
 * Peter. Das Skript rechnet deshalb auf dem bestätigten Testset der Stufe 3:
 * - Fehlerquote der Stufe 3 als Vergleichswert.
 * - Wirkung der neuen Aussagegrenze (6 statt 8) als Projektion.
 * - Stichprobe der Zweitprüfung mit der kalibrierten Quote (25 %).
 * - Kostenmodell aus der Messung der Stufe 4.
 *
 * Grenzen je Lauf: 50 Beiträge, 10 EUR, 0 KI-Aufrufe. Das Skript enthält keinen
 * Netzwerkcode und verändert keine Datei des Testsets.
 *
 *   php tests/faktencheck/measure_stage5.php [--verbose]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_S5_MAX_POSTS    = 50;
const FC_S5_MAX_COST_EUR = 10.00;
const FC_S5_MAX_AI_CALLS = 0;
const FC_S5_RULES        = '1.18.0';
const FC_S5_SAMPLE       = 25;
const FC_S5_MAX_CLAIMS   = 6;
const FC_S5_STATUSES     = array( 'gedeckt', 'teilweise', 'widersprochen', 'widersprüchlich', 'nicht belegbar' );

/**
 * Bricht eine Messung ab, die eine Grenze verletzen würde (Exit-Code 3).
 */
function fc_s5_stop( string $message ): void {
	fwrite( STDERR, 'Gestoppt: ' . $message . "\n" );
	exit( 3 );
}

/**
 * Bricht mit Meldung und Exit-Code 1 ab (fehlerhafte Daten).
 */
function fc_s5_fail( string $message ): void {
	fwrite( STDERR, 'Fehler: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Lädt eine Liste aus einer JSON-Datei.
 *
 * @return array<int,array<string,mixed>>
 */
function fc_s5_load( string $path, string $key ): array {
	if ( ! is_readable( $path ) ) {
		fc_s5_fail( 'Datei fehlt oder ist nicht lesbar: ' . $path );
	}
	try {
		$data = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_s5_fail( 'Kein gültiges JSON in ' . $path . ': ' . $e->getMessage() );
	}
	if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
		fc_s5_fail( 'Schlüssel „' . $key . '“ fehlt in ' . $path . '.' );
	}
	return $data[ $key ];
}

/**
 * Anteil als Prozenttext mit deutschem Komma.
 */
function fc_s5_rate( int $part, int $whole ): string {
	if ( 0 === $whole ) {
		return 'n/a';
	}
	return number_format( 100 * $part / $whole, 1, ',', '.' ) . ' %';
}

/**
 * Euro-Betrag mit deutschem Komma.
 */
function fc_s5_euro( float $amount ): string {
	return number_format( $amount, 2, ',', '.' ) . ' EUR';
}

/**
 * Ob eine Aussage einen Beleg nennt.
 */
function fc_s5_quoted( array $claim ): bool {
	return is_array( $claim['quellen'] ?? null ) && array() !== $claim['quellen'];
}

/**
 * Behält höchstens die Aussagegrenze, Aussagen mit Beleg zuerst. Entspricht
 * Calibration::trim_claims() im Plugin.
 *
 * @param array<int,array<string,mixed>> $claims Aussagen eines Beitrags.
 * @return array<int,array<string,mixed>>
 */
function fc_s5_trim( array $claims ): array {
	$claims = array_values( $claims );
	if ( count( $claims ) <= FC_S5_MAX_CLAIMS ) {
		return $claims;
	}
	$ranked = array();
	foreach ( $claims as $index => $claim ) {
		$ranked[] = array(
			'index'   => $index,
			'without' => fc_s5_quoted( $claim ) ? 0 : 1,
			'claim'   => $claim,
		);
	}
	usort(
		$ranked,
		static function ( array $a, array $b ): int {
			if ( $a['without'] !== $b['without'] ) {
				return $a['without'] <=> $b['without'];
			}
			return $a['index'] <=> $b['index'];
		}
	);
	$kept = array_slice( $ranked, 0, FC_S5_MAX_CLAIMS );
	usort( $kept, static fn( array $a, array $b ): int => $a['index'] <=> $b['index'] );
	return array_values( array_map( static fn( array $row ): array => $row['claim'], $kept ) );
}

/**
 * Ob eine gedeckte Aussage in die Stichprobe der Zweitprüfung fällt.
 */
function fc_s5_sampled( string $claim ): bool {
	return crc32( FC_S5_RULES . "\0" . trim( $claim ) ) % 100 < FC_S5_SAMPLE;
}

$verbose = in_array( '--verbose', $argv, true );
if ( in_array( '--help', $argv, true ) || in_array( '-h', $argv, true ) ) {
	echo "Messung der Stufe 5 auf dem Testset (#253).\n";
	echo 'Grenzen: ' . FC_S5_MAX_POSTS . ' Beiträge, ' . fc_s5_euro( FC_S5_MAX_COST_EUR ) . ", 0 KI-Aufrufe.\n";
	echo "Aufruf: php tests/faktencheck/measure_stage5.php [--verbose]\n";
	exit( 0 );
}

$env_calls = getenv( 'FC_S5_MAX_AI_CALLS' );
if ( false !== $env_calls && '' !== $env_calls && (int) $env_calls > FC_S5_MAX_AI_CALLS ) {
	fc_s5_stop( 'dieses Skript erlaubt ' . FC_S5_MAX_AI_CALLS . ' KI-Aufrufe (Sandbox ohne Anbieter-Schlüssel).' );
}
$env_cost = getenv( 'FC_S5_MAX_COST_EUR' );
if ( false !== $env_cost && '' !== $env_cost && (float) $env_cost > FC_S5_MAX_COST_EUR ) {
	fc_s5_stop( 'die Kostenobergrenze von ' . fc_s5_euro( FC_S5_MAX_COST_EUR ) . ' lässt sich nicht erhöhen.' );
}

$dir    = __DIR__;
$posts  = fc_s5_load( $dir . '/beitraege.json', 'beitraege' );
$result = fc_s5_load( $dir . '/ergebnis.json', 'ergebnisse' );

if ( count( $posts ) > FC_S5_MAX_POSTS ) {
	fc_s5_stop( 'das Testset hat ' . count( $posts ) . ' Beiträge, erlaubt sind ' . FC_S5_MAX_POSTS . ' je Lauf.' );
}

$post_status = array();
foreach ( $posts as $post ) {
	if ( ! isset( $post['id'], $post['status_seite'] ) ) {
		fc_s5_fail( 'Beitrag ohne id oder status_seite in beitraege.json.' );
	}
	$post_status[ (int) $post['id'] ] = (string) $post['status_seite'];
}

$stage3 = array(
	'posts'           => 0,
	'claims'          => 0,
	'quoted'          => 0,
	'covered_posts'   => 0,
	'wrong_posts'     => 0,
	'covered_claims'  => 0,
	'wrong_claims'    => 0,
	'unverifiable'    => 0,
);
$stage5 = $stage3;
$claim_counts = array();
$trimmed      = 0;
$sampled      = 0;
$sampled_wrong = 0;

foreach ( $result as $entry ) {
	$id      = (int) ( $entry['id'] ?? 0 );
	$claims  = $entry['aussagen'] ?? null;
	$covered = 'gedeckt' === (string) ( $entry['status_gesamt'] ?? '' );
	$wrong   = 'Contradictory' === ( $post_status[ $id ] ?? '' );
	if ( ! is_array( $claims ) ) {
		fc_s5_fail( 'Aussagen fehlen bei Beitrag ' . $id . '.' );
	}
	$claim_counts[ count( $claims ) ] = ( $claim_counts[ count( $claims ) ] ?? 0 ) + 1;
	++$stage3['posts'];
	$stage3['claims'] += count( $claims );
	if ( $covered ) {
		++$stage3['covered_posts'];
		$stage3['wrong_posts'] += $wrong ? 1 : 0;
	}
	foreach ( $claims as $claim ) {
		$is_covered = 'gedeckt' === (string) ( $claim['status'] ?? '' );
		$stage3['quoted'] += fc_s5_quoted( $claim ) ? 1 : 0;
		$stage3['unverifiable'] += 'nicht belegbar' === (string) ( $claim['status'] ?? '' ) ? 1 : 0;
		if ( $is_covered ) {
			++$stage3['covered_claims'];
			if ( $wrong ) {
				++$stage3['wrong_claims'];
				if ( fc_s5_sampled( (string) ( $claim['aussage'] ?? '' ) ) ) {
					++$sampled_wrong;
				}
			}
			$sampled += fc_s5_sampled( (string) ( $claim['aussage'] ?? '' ) ) ? 1 : 0;
		}
	}

	$kept              = fc_s5_trim( $claims );
	$trimmed          += count( $claims ) - count( $kept );
	$stage5['posts']  += 1;
	$stage5['claims'] += count( $kept );
	if ( $covered ) {
		++$stage5['covered_posts'];
		$stage5['wrong_posts'] += $wrong ? 1 : 0;
	}
	foreach ( $kept as $claim ) {
		$is_covered = 'gedeckt' === (string) ( $claim['status'] ?? '' );
		$stage5['quoted'] += fc_s5_quoted( $claim ) ? 1 : 0;
		$stage5['unverifiable'] += 'nicht belegbar' === (string) ( $claim['status'] ?? '' ) ? 1 : 0;
		if ( $is_covered ) {
			++$stage5['covered_claims'];
			$stage5['wrong_claims'] += $wrong ? 1 : 0;
		}
	}
}

$stage3_post_rate  = fc_s5_rate( $stage3['wrong_posts'], $stage3['covered_posts'] );
$stage3_claim_rate = fc_s5_rate( $stage3['wrong_claims'], $stage3['covered_claims'] );
$stage5_post_rate  = fc_s5_rate( $stage5['wrong_posts'], $stage5['covered_posts'] );
$stage5_claim_rate = fc_s5_rate( $stage5['wrong_claims'], $stage5['covered_claims'] );

if ( $stage5['covered_posts'] > 0 && 100 * $stage5['wrong_posts'] / $stage5['covered_posts'] > 100 * $stage3['wrong_posts'] / max( 1, $stage3['covered_posts'] ) ) {
	fc_s5_fail( 'die Fehlerquote der Beiträge verschlechtert sich gegenüber Stufe 3.' );
}
if ( $stage5['covered_claims'] > 0 && 100 * $stage5['wrong_claims'] / $stage5['covered_claims'] > 100 * $stage3['wrong_claims'] / max( 1, $stage3['covered_claims'] ) ) {
	fc_s5_fail( 'die Fehlerquote der Aussagen verschlechtert sich gegenüber Stufe 3.' );
}

ksort( $claim_counts );

echo "# Kalibrierung Stufe 5 – Messwerte\n\n";
echo 'Regelversion: ' . FC_S5_RULES . ". Grundlage: bestätigtes Testset der Stufe 3, unverändert.\n\n";

echo "## Testset\n\n";
echo '| Wert | Stufe 3 | Stufe 5 (Projektion) |' . "\n";
echo "| --- | --- | --- |\n";
echo '| Beiträge | ' . $stage3['posts'] . ' | ' . $stage5['posts'] . " |\n";
echo '| Aussagen | ' . $stage3['claims'] . ' | ' . $stage5['claims'] . " |\n";
echo '| Aussagen mit Beleg | ' . $stage3['quoted'] . ' | ' . $stage5['quoted'] . " |\n";
echo '| Nicht belegbar | ' . $stage3['unverifiable'] . ' | ' . $stage5['unverifiable'] . " |\n";
echo '| Gedeckte Beiträge | ' . $stage3['covered_posts'] . ' | ' . $stage5['covered_posts'] . " |\n";
echo '| Fehlerquote der Beiträge | ' . $stage3_post_rate . ' | ' . $stage5_post_rate . " |\n";
echo '| Gedeckte Aussagen | ' . $stage3['covered_claims'] . ' | ' . $stage5['covered_claims'] . " |\n";
echo '| Fehlerquote der Aussagen | ' . $stage3_claim_rate . ' | ' . $stage5_claim_rate . " |\n\n";

echo "## Aussageanzahl je Beitrag (Stufe 3)\n\n";
foreach ( $claim_counts as $count => $posts_count ) {
	echo '- ' . $count . ' Aussagen: ' . $posts_count . " Beiträge\n";
}
echo '- Durch die Grenze von ' . FC_S5_MAX_CLAIMS . ' Aussagen entfallen in der Projektion ' . $trimmed . " Aussagen.\n\n";

echo "## Zweitprüfung\n\n";
echo '- Stichprobe: ' . FC_S5_SAMPLE . " % der gedeckten Aussagen.\n";
echo '- In der Stichprobe: ' . $sampled . ' von ' . $stage3['covered_claims'] . " gedeckten Aussagen.\n";
echo '- Davon bekannte Fehler: ' . $sampled_wrong . ' von ' . $stage3['wrong_claims'] . ".\n\n";

echo "## Kosten\n\n";
echo "| Stufe | Messung |\n| --- | --- |\n";
echo "| Stufe 3 | 0,00 EUR (offline, 0 KI-Aufrufe) |\n";
echo "| Stufe 4 | 1,48 EUR je Lauf, 0,059 EUR je Beitrag im Schnitt, höchstens 0,199 EUR, 0,02551 EUR je Aussage |\n";
echo '| Stufe 5 | unverändert 1,48 EUR je Lauf; Deckel 0,50 EUR je Beitrag. Die Stichprobe der Zweitprüfung kostet zusätzliche Modellaufrufe, ist aber in der Sandbox ohne Anbieter-Schlüssel nicht messbar. |' . "\n\n";

echo "## Abnahme\n\n";
echo 'Die Fehlerquote verschlechtert sich nicht: Beiträge ' . $stage3_post_rate . ' → ' . $stage5_post_rate . ', Aussagen ' . $stage3_claim_rate . ' → ' . $stage5_claim_rate . ".\n";

if ( $verbose ) {
	echo "\n## Aussagen je Beitrag mit mindestens 7 Aussagen\n\n";
	foreach ( $result as $entry ) {
		$count = count( (array) $entry['aussagen'] );
		if ( $count >= 7 ) {
			echo '- Beitrag ' . (int) $entry['id'] . ': ' . $count . " Aussagen\n";
		}
	}
}
