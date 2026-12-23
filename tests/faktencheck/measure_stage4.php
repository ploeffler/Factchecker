<?php
/**
 * Messung der Belegsuche (Stufe 4) auf dem Testset (#331, P16-2, Release 1.17.1).
 *
 * Misst die drei Werte aus #252/#331:
 * - wie oft die Suche einen Beleg findet,
 * - wie oft der gefundene Beleg falsch ist,
 * - wie hoch die Kosten je Beitrag sind.
 *
 * Bedarf: alle Aussagen des Testsets ohne belegte Quelle (leeres `quellen`), also
 * genau die Aussagen, für die Stufe 4 die externe Suche startet. Je Aussage ist
 * eine Suche und bis zu FC_S4_MAX_RESULTS Textabrufe erlaubt.
 *
 * Zwei Betriebsarten:
 * - Modelllauf (Vorgabe): rechnet nur Bedarf und Kosten, kein Netzwerk, 0 EUR.
 * - `--live`: führt die Suche aus. Yep sucht (wenn FC_YEP_KEY gesetzt ist),
 *   Tavily liefert den Text. Ohne Yep-Schlüssel sucht Tavily als Ersatz mit,
 *   der Lauf nennt das im Protokoll.
 *
 * Ein Fund zählt nur, wenn der Text des Treffers vorliegt, lang genug ist
 * (400 Zeichen) und die Aussage im Text wiederzufinden ist: mindestens 90 % der
 * Kernbegriffe, sonst mindestens 60 % der Kernbegriffe und 60 % der
 * Nachbarpaare, dazu alle Zahlen der Aussage. Seiten der Suchdienste selbst
 * zählen nicht. Stehen die Zahlen anders im Text, ist der Beleg falsch. Texte in
 * anderer Sprache prüft der Wortabgleich nicht; sie zählen als „sprache“ und
 * drücken die Quote (Untergrenze).
 *
 * Grenzen je Lauf: 50 Beiträge, 10,00 EUR, 0,50 EUR je Beitrag. Die Grenzen
 * stehen fest im Skript und lassen sich per Umgebung nur verschärfen.
 *
 *   php tests/faktencheck/measure_stage4.php [--live] [--verbose]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

const FC_S4_RULES                 = '1.17.1';
const FC_S4_MAX_POSTS             = 50;
const FC_S4_MAX_COST_EUR          = 10.00;
const FC_S4_MAX_COST_PER_POST_EUR = 0.50;
const FC_S4_MAX_RESULTS           = 3;
const FC_S4_MIN_CHARS             = 400;
const FC_S4_MAX_CHARS             = 24000;
const FC_S4_PRICE_USD             = 0.008;
const FC_S4_EUR_PER_USD           = 0.92;
const FC_S4_SEARCH_URL            = 'https://api.tavily.com/search';
const FC_S4_EXTRACT_URL           = 'https://api.tavily.com/extract';
const FC_S4_YEP_URL               = 'https://platform.yep.com/api/search';
const FC_S4_VERDICTS              = array( 'beleg', 'falscher_beleg', 'ohne_bezug', 'sprache', 'kurz', 'kein_text' );
/** Seiten der Suchdienste selbst sind kein Beleg. */
const FC_S4_SERVICE_HOSTS         = array( 'tavily.com', 'api.tavily.com', 'yep.com', 'platform.yep.com' );

/**
 * Bricht mit Meldung und Exit-Code 1 ab (fehlerhafte Daten oder Aufruf).
 */
function fc_s4_fail( string $message ): void {
	fwrite( STDERR, 'Fehler: ' . $message . "\n" );
	exit( 1 );
}

/**
 * Bricht einen Lauf ab, der eine Grenze verletzen würde (Exit-Code 3).
 */
function fc_s4_stop( string $message ): void {
	fwrite( STDERR, 'Gestoppt: ' . $message . "\n" );
	exit( 3 );
}

/**
 * Lädt eine Liste aus einer JSON-Datei.
 *
 * @return array<int,array<string,mixed>>
 */
function fc_s4_load( string $path, string $key ): array {
	if ( ! is_readable( $path ) ) {
		fc_s4_fail( 'Datei fehlt oder ist nicht lesbar: ' . $path );
	}
	try {
		$data = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	} catch ( JsonException $e ) {
		fc_s4_fail( 'Kein gültiges JSON in ' . $path . ': ' . $e->getMessage() );
	}
	if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
		fc_s4_fail( 'Schlüssel „' . $key . '“ fehlt in ' . $path . '.' );
	}
	return $data[ $key ];
}

/**
 * Anteil als Prozenttext mit deutschem Komma.
 */
function fc_s4_rate( int $part, int $whole ): string {
	if ( 0 === $whole ) {
		return 'n/a';
	}
	return number_format( 100 * $part / $whole, 1, ',', '.' ) . ' %';
}

/**
 * Euro-Betrag mit deutschem Komma.
 */
function fc_s4_euro( float $amount ): string {
	return number_format( $amount, 2, ',', '.' ) . ' EUR';
}

/**
 * Euro-Betrag mit drei Nachkommastellen (Kosten je Beitrag und Aussage).
 */
function fc_s4_euro3( float $amount ): string {
return number_format( $amount, 3, ',', '.' ) . ' EUR';
}

/**
 * Kurs aus der Kurstabelle des Plugins (Currency, Stand 2026-12-20).
 */
function fc_s4_eur( float $usd ): float {
	return $usd * FC_S4_EUR_PER_USD;
}

/**
 * Vereinheitlicht Text für den Zitat- und Zahlenabgleich.
 */
function fc_s4_norm( string $text ): string {
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$text = str_replace( array( "\u{00AD}", "\u{00A0}" ), array( '', ' ' ), $text );
	$text = str_replace(
		array( "\u{201E}", "\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}", "\u{2013}", "\u{2014}" ),
		array( '"', '"', '"', "'", "'", '-', '-' ),
		$text
	);
	$text = (string) preg_replace( '/\[\.\.\.\]|\[…\]/u', ' ', $text );
	$text = str_replace( array( 'ä', 'ö', 'ü', 'ß', 'Ä', 'Ö', 'Ü' ), array( 'a', 'o', 'u', 'ss', 'A', 'O', 'U' ), $text );
	return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * Zahlen einer Aussage als vergleichbare Zeichenketten: "1.700" und "1700" sind gleich.
 *
 * @return string[]
 */
function fc_s4_numbers( string $text ): array {
	$text = fc_s4_norm( $text );
	if ( ! preg_match_all( '/\d+(?:[.,]\d+)*/u', $text, $matches ) ) {
		return array();
	}
	$out = array();
	foreach ( $matches[0] as $raw ) {
		$clean = (string) preg_replace( '/\.(?=\d{3}\b)/', '', $raw );
		$clean = rtrim( str_replace( ',', '.', $clean ), '.' );
		$clean = (string) preg_replace( '/\.0+$/', '', $clean );
		if ( '' !== $clean ) {
			$out[ $clean ] = true;
		}
	}
	return array_keys( $out );
}

/**
 * Füllwörter, die nicht als Kernbegriff zählen.
 *
 * @return array<string,bool>
 */
function fc_s4_stopwords(): array {
	static $stop = array(
		'aber'       => true,
		'alle'       => true,
		'allem'      => true,
		'allen'      => true,
		'aller'      => true,
		'alles'      => true,
		'auch'       => true,
		'bereits'    => true,
		'beim'       => true,
		'bevor'      => true,
		'dabei'      => true,
		'damals'     => true,
		'damit'      => true,
		'dann'       => true,
		'dass'       => true,
		'davon'      => true,
		'dafür'      => true,
		'diese'      => true,
		'diesem'     => true,
		'diesen'     => true,
		'dieser'     => true,
		'dieses'     => true,
		'doch'       => true,
		'durch'      => true,
		'einem'      => true,
		'einen'      => true,
		'einer'      => true,
		'eines'      => true,
		'einige'     => true,
		'einigen'    => true,
		'etwa'       => true,
		'für'        => true,
		'gegen'      => true,
		'haben'      => true,
		'hatte'      => true,
		'hatten'     => true,
		'hätte'      => true,
		'heute'      => true,
		'ihre'       => true,
		'ihren'      => true,
		'ihrer'      => true,
		'ihres'      => true,
		'immer'      => true,
		'kann'       => true,
		'könne'      => true,
		'können'     => true,
		'könnte'     => true,
		'laut'       => true,
		'mehr'       => true,
		'müsse'      => true,
		'müssen'     => true,
		'nach'       => true,
		'nicht'      => true,
		'noch'       => true,
		'oder'       => true,
		'ohne'       => true,
		'schon'      => true,
		'seien'      => true,
		'sein'       => true,
		'seine'      => true,
		'seinen'     => true,
		'seiner'     => true,
		'seit'       => true,
		'sollen'     => true,
		'sollte'     => true,
		'sowie'      => true,
		'sondern'    => true,
		'über'       => true,
		'unter'      => true,
		'während'    => true,
		'welche'     => true,
		'werden'     => true,
		'werde'      => true,
		'wird'       => true,
		'worden'     => true,
		'wurde'      => true,
		'wurden'     => true,
		'würde'      => true,
		'würden'     => true,
		'zunächst'   => true,
		'zwischen'   => true,
		'about'      => true,
		'after'      => true,
		'their'      => true,
		'there'      => true,
		'which'      => true,
	);
	return $stop;
}

/**
 * Kernbegriffe einer Aussage in der Reihenfolge des Textes (Wörter ab fünf
 * Zeichen ohne Füllwörter).
 *
 * @return string[]
 */
function fc_s4_words( string $text ): array {
	$text = mb_strtolower( fc_s4_norm( $text ) );
	preg_match_all( '/[a-zäöüß]{5,}/u', $text, $matches );
	$stop = fc_s4_stopwords();
	$out  = array();
	foreach ( $matches[0] as $word ) {
		if ( ! isset( $stop[ $word ] ) ) {
			$out[] = $word;
		}
	}
	return $out;
}

/**
 * Kernbegriffe einer Aussage ohne Doppel.
 *
 * @return string[]
 */
function fc_s4_terms( string $text ): array {
	return array_values( array_unique( array_map( 'fc_s4_stem', fc_s4_words( $text ) ) ) );
}

/**
 * Grobe Wortform: deutsche Endungen abschneiden, damit „verzeichneten“ und
 * „verzeichnete“ als dasselbe Wort zählen.
 */
function fc_s4_stem( string $word ): string {
	if ( mb_strlen( $word ) <= 5 ) {
		return $word;
	}
	foreach ( array( 'innen', 'ungen', 'ung', 'lich', 'isch', 'keit', 'heit', 'en', 'er', 'es', 'em', 'e', 'n', 's' ) as $suffix ) {
		if ( str_ends_with( $word, $suffix ) && mb_strlen( $word ) - strlen( $suffix ) >= 5 ) {
			$word = substr( $word, 0, mb_strlen( $word ) - strlen( $suffix ) );
			break;
		}
	}
	return mb_strlen( $word ) > 8 ? substr( $word, 0, 8 ) : $word;
}

/**
 * Nachbarpaare der Kernbegriffe einer Aussage.
 *
 * @return array<int,array{0:string,1:string}>
 */
function fc_s4_pairs( string $text ): array {
	$words = fc_s4_words( $text );
	$words = array_map( 'fc_s4_stem', $words );
	$out   = array();
	for ( $i = 0; $i + 1 < count( $words ); $i++ ) {
		$out[] = array( $words[ $i ], $words[ $i + 1 ] );
	}
	return $out;
}

/**
 * Anteil der Nachbarpaare, die im Text nah beieinander stehen (bis 80 Zeichen
 * Abstand). Ein Paar wie „Mutter und Jungtier“ belegt allein noch keinen Bezug.
 */
function fc_s4_pair_rate( array $pairs, string $hay ): float {
	if ( array() === $pairs ) {
		return 1.0;
	}
	$found = 0;
	foreach ( $pairs as $pair ) {
		$pattern = '/' . preg_quote( $pair[0], '/' ) . '[^.!?]{0,80}' . preg_quote( $pair[1], '/' ) . '/u';
		$found  += preg_match( $pattern, $hay ) ? 1 : 0;
	}
	return $found / count( $pairs );
}

/**
 * Grobe Sprachprüfung: genug deutsche Funktionswörter im Text?
 */
function fc_s4_german( string $text ): bool {
	$text  = mb_strtolower( fc_s4_norm( mb_substr( $text, 0, 6000 ) ) );
	$words = preg_split( '/\s+/u', $text ) ?: array();
	$count = count( $words );
	if ( $count < 50 ) {
		return true;
	}
	$hits = preg_match_all(
		'/(?<![\p{L}])(der|die|das|und|nicht|mit|sich|ist|sind|wurde|wurden|auch|eine|einer|für|auf|von|des|dem|den|werden|hat|haben)(?![\p{L}])/u',
		$text
	);
	return $hits / $count >= 0.05;
}

/**
 * Bewertet einen Treffer gegen die Aussage.
 *
 * Maßstab ist die Aussage selbst, nicht der Treffertext: der Treffertext der
 * Suche ist oft eine Zusammenfassung und steht nicht wörtlich im Artikel. Ein
 * Beleg liegt vor, wenn mindestens 90 % der Kernbegriffe im Text stehen, sonst
 * wenn mindestens 60 % der Kernbegriffe und mindestens 60 % der Nachbarpaare
 * nah beieinander stehen. Passen die Zahlen der Aussage nicht zum Text, ist der
 * Beleg falsch. Texte in anderer Sprache lassen sich mit diesem Wortabgleich
 * nicht prüfen und zählen als „sprache“.
 */
function fc_s4_verdict( string $claim, string $text ): string {
	$text = trim( $text );
	if ( mb_strlen( $text ) < FC_S4_MIN_CHARS ) {
		return 'kurz';
	}
	$text = mb_substr( $text, 0, FC_S4_MAX_CHARS );
	if ( ! fc_s4_german( $text ) ) {
		return 'sprache';
	}

	$terms = fc_s4_terms( $claim );
	if ( array() === $terms ) {
		return 'beleg';
	}
	$hay   = mb_strtolower( fc_s4_norm( $text ) );
	$found = 0;
	foreach ( $terms as $term ) {
		$found += false !== mb_strpos( $hay, $term ) ? 1 : 0;
	}
	$ratio = $found / count( $terms );
	$pairs = fc_s4_pair_rate( fc_s4_pairs( $claim ), $hay );
	if ( $ratio < 0.9 && ( $ratio < 0.6 || $pairs < 0.6 ) ) {
		return 'ohne_bezug';
	}

	$numbers_claim = fc_s4_numbers( $claim );
	$numbers_text  = fc_s4_numbers( $text );
	if ( array() !== $numbers_claim && array() !== array_diff( $numbers_claim, $numbers_text ) ) {
		return 'falscher_beleg';
	}
	return 'beleg';
}

/**
 * HTTP-Aufruf über curl oder, wenn curl fehlt, über den HTTP-Wrapper.
 *
 * @param array<string,mixed> $body Nutzlast als JSON.
 * @return array<string,mixed>|null Antwort oder null bei Fehler.
 */
function fc_s4_http( string $method, string $url, string $key, array $body ): ?array {
	$headers = array( 'Content-Type: application/json', 'Accept: application/json' );
	if ( '' !== $key ) {
		$headers[] = 'Authorization: Bearer ' . $key;
	}
	$payload = (string) json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$raw     = null;

	if ( function_exists( 'curl_init' ) ) {
		$curl = curl_init( $url );
		curl_setopt_array(
			$curl,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_POSTFIELDS     => $payload,
				CURLOPT_CONNECTTIMEOUT => 15,
				CURLOPT_TIMEOUT        => 40,
				CURLOPT_USERAGENT      => 'factchecker-measure-stage4/1.0',
			)
		);
		$answer = curl_exec( $curl );
		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		curl_close( $curl );
		$raw    = ( is_string( $answer ) && $status >= 200 && $status < 300 ) ? $answer : null;
	} else {
		$context = stream_context_create(
			array(
				'http' => array(
					'method'        => $method,
					'header'        => implode( "\r\n", $headers ),
					'content'       => $payload,
					'timeout'       => 40,
					'ignore_errors' => true,
					'user_agent'    => 'factchecker-measure-stage4/1.0',
				),
			)
		);
		$answer = @file_get_contents( $url, false, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$status = 0;
		if ( isset( $http_response_header ) && is_array( $http_response_header ) ) {
			foreach ( $http_response_header as $line ) {
				if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $line, $match ) ) {
					$status = (int) $match[1];
				}
			}
		}
		$raw = ( is_string( $answer ) && $status >= 200 && $status < 300 ) ? $answer : null;
	}

	if ( null === $raw ) {
		return null;
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : null;
}

/**
 * Trefferliste einer Suche im Format url und title.
 *
 * @param array<string,mixed> $data Antwort der Suche.
 * @return array<int,array<string,string>>
 */
function fc_s4_hits( array $data ): array {
	$list = array();
	foreach ( array( 'results', 'data', 'items', 'web' ) as $key ) {
		if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
			$list = isset( $data[ $key ]['results'] ) && is_array( $data[ $key ]['results'] ) ? $data[ $key ]['results'] : $data[ $key ];
			break;
		}
	}
	$out = array();
	foreach ( $list as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$url   = (string) ( $row['url'] ?? $row['link'] ?? '' );
		$title = trim( (string) ( $row['title'] ?? '' ) );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			continue;
		}
		$out[] = array(
			'url'   => $url,
			'title' => mb_substr( $title, 0, 300 ),
		);
		if ( count( $out ) >= FC_S4_MAX_RESULTS ) {
			break;
		}
	}
	return $out;
}

/**
 * Prüft robots.txt für einen Treffer; ohne Antwort gilt „erlaubt“.
 */
function fc_s4_robots( string $url ): bool {
	static $cache = array();
	$parts = parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return false;
	}
	$base = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	if ( ! isset( $cache[ $base ] ) ) {
		$rules = array();
		$txt   = @file_get_contents( $base . '/robots.txt', false, stream_context_create( array( 'http' => array( 'timeout' => 15 ) ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_string( $txt ) ) {
			$star = false;
			foreach ( preg_split( '/\r\n|\n|\r/', strtolower( $txt ) ) ?: array() as $line ) {
				$line = trim( (string) preg_replace( '/#.*$/', '', $line ) );
				if ( preg_match( '/^user-agent:\s*(.*)$/', $line, $match ) ) {
					$star = in_array( trim( $match[1] ), array( '*', 'factchecker', 'factchecker-measure-stage4' ), true );
					continue;
				}
				if ( $star && preg_match( '/^disallow:\s*(\S*)$/', $line, $match ) && '' !== $match[1] ) {
					$rules[] = $match[1];
				}
			}
		}
		$cache[ $base ] = $rules;
	}
	$path = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	foreach ( $cache[ $base ] as $rule ) {
		if ( '/' === $rule || str_starts_with( $path, $rule ) ) {
			return false;
		}
	}
	return true;
}

$verbose = in_array( '--verbose', $argv, true );
$live    = in_array( '--live', $argv, true );
$search  = 'tavily';
foreach ( $argv as $arg ) {
	if ( str_starts_with( $arg, '--search=' ) ) {
		$search = strtolower( substr( $arg, 9 ) );
	}
	if ( str_starts_with( $arg, '--max=' ) ) {
		$max_claims = max( 1, (int) substr( $arg, 6 ) );
	}
}

if ( in_array( '--help', $argv, true ) || in_array( '-h', $argv, true ) ) {
	echo "Messung der Belegsuche Stufe 4 auf dem Testset (#331).\n";
	echo 'Grenzen: ' . FC_S4_MAX_POSTS . ' Beiträge, ' . fc_s4_euro( FC_S4_MAX_COST_EUR ) . ' je Lauf, ' . fc_s4_euro( FC_S4_MAX_COST_PER_POST_EUR ) . " je Beitrag.\n";
	echo "Aufruf: php tests/faktencheck/measure_stage4.php [--live [--search=tavily|yep]] [--max=N] [--verbose]\n";
	echo "Vorgabe ist der Modelllauf ohne Netzwerk. --live braucht einen Schlüssel:\n";
	echo "  Suche: FC_YEP_KEY (Yep) oder Tavily als Ersatz; Text: FC_TAVILY_KEY oder TAVILY_KEY.\n";
	exit( 0 );
}

// Umgebung darf die Grenzen nur verschärfen, nie erhöhen.
$env_cost = getenv( 'FC_S4_MAX_COST_EUR' );
if ( false !== $env_cost && '' !== $env_cost && (float) str_replace( ',', '.', $env_cost ) > FC_S4_MAX_COST_EUR ) {
	fc_s4_stop( 'die Kostenobergrenze von ' . fc_s4_euro( FC_S4_MAX_COST_EUR ) . ' lässt sich nicht erhöhen.' );
}
$max_eur = ( false !== $env_cost && '' !== $env_cost ) ? (float) str_replace( ',', '.', $env_cost ) : FC_S4_MAX_COST_EUR;
$env_post = getenv( 'FC_S4_MAX_COST_PER_POST_EUR' );
if ( false !== $env_post && '' !== $env_post && (float) str_replace( ',', '.', $env_post ) > FC_S4_MAX_COST_PER_POST_EUR ) {
	fc_s4_stop( 'der Preisdeckel je Beitrag lässt sich nicht erhöhen.' );
}
$max_post_eur = ( false !== $env_post && '' !== $env_post ) ? (float) str_replace( ',', '.', $env_post ) : FC_S4_MAX_COST_PER_POST_EUR;

$dir         = __DIR__;
$posts_path  = $dir . '/beitraege.json';
$scores_path = $dir . '/ergebnis.json';

$posts   = fc_s4_load( $posts_path, 'beitraege' );
$results = fc_s4_load( $scores_path, 'ergebnisse' );

if ( count( $posts ) > FC_S4_MAX_POSTS ) {
	fc_s4_stop( 'das Testset hat ' . count( $posts ) . ' Beiträge, erlaubt sind ' . FC_S4_MAX_POSTS . ' je Lauf.' );
}

$posts_by_id = array();
foreach ( $posts as $post ) {
	if ( ! isset( $post['id'] ) ) {
		fc_s4_fail( 'Beitrag ohne id in ' . $posts_path . '.' );
	}
	$id = (int) $post['id'];
	if ( isset( $posts_by_id[ $id ] ) ) {
		fc_s4_fail( 'Doppelte Beitrags-ID ' . $id . ' in ' . $posts_path . '.' );
	}
	$posts_by_id[ $id ] = $post;
}

$requests = array();
$claims   = 0;
foreach ( $results as $result ) {
	$id = (int) ( $result['id'] ?? 0 );
	if ( ! isset( $posts_by_id[ $id ] ) ) {
		fc_s4_fail( 'Ergebnis ohne passenden Beitrag: ' . $id . '.' );
	}
	$claims_of_post = $result['aussagen'] ?? null;
	if ( ! is_array( $claims_of_post ) ) {
		fc_s4_fail( 'Aussagen fehlen bei Beitrag ' . $id . '.' );
	}
	foreach ( $claims_of_post as $claim ) {
		++$claims;
		$text = trim( (string) ( $claim['aussage'] ?? '' ) );
		if ( '' === $text ) {
			fc_s4_fail( 'Aussage ohne Text in Beitrag ' . $id . '.' );
		}
		$quellen = $claim['quellen'] ?? array();
		if ( is_array( $quellen ) && array() === $quellen ) {
			$requests[] = array(
				'post'  => $id,
				'claim' => $text,
			);
		}
	}
}

if ( isset( $max_claims ) && count( $requests ) > $max_claims ) {
	$requests = array_slice( $requests, 0, $max_claims );
}

$per_post_claims = array();
foreach ( $requests as $request ) {
	$per_post_claims[ $request['post'] ] = ( $per_post_claims[ $request['post'] ] ?? 0 ) + 1;
}
$per_post_model_eur = array();
foreach ( $per_post_claims as $id => $count ) {
	$per_post_model_eur[ $id ] = fc_s4_eur( ( 1 + FC_S4_MAX_RESULTS ) * FC_S4_PRICE_USD * $count );
}

$model_eur = fc_s4_eur( count( $requests ) * ( 1 + FC_S4_MAX_RESULTS ) * FC_S4_PRICE_USD );
if ( $model_eur > $max_eur ) {
	fc_s4_stop( 'geplant sind ' . fc_s4_euro( $model_eur ) . ', erlaubt sind ' . fc_s4_euro( $max_eur ) . '.' );
}
foreach ( $per_post_model_eur as $id => $eur ) {
	if ( $eur > $max_post_eur ) {
		fc_s4_stop( 'Beitrag ' . $id . ' würde ' . fc_s4_euro( $eur ) . ' kosten, erlaubt sind ' . fc_s4_euro( $max_post_eur ) . ' je Beitrag.' );
	}
}

$tavily_key = (string) ( getenv( 'FC_TAVILY_KEY' ) ?: getenv( 'TAVILY_KEY' ) );
$yep_key    = (string) getenv( 'FC_YEP_KEY' );

echo "Messung Stufe 4 (Belegsuche) Testset (#331, P16-2)\n";
echo 'Datum: ' . gmdate( 'Y-m-d\TH:i:s\Z' ) . "\n";
echo 'Betrieb: ' . ( $live ? 'Live-Lauf mit Netzwerk' : 'Modelllauf ohne Netzwerk' ) . "\n";
echo 'Suche: ' . ( 'yep' === $search ? 'Yep' : 'Tavily als Ersatz für Yep' ) . ( $live && '' === $tavily_key && '' === $yep_key ? ' (kein Schlüssel)' : '' ) . "\n";
echo 'Daten: tests/faktencheck/beitraege.json (sha256 ' . hash_file( 'sha256', $posts_path ) . ")\n";
echo '       tests/faktencheck/ergebnis.json (sha256 ' . hash_file( 'sha256', $scores_path ) . ")\n";
echo 'Regelversion: ' . FC_S4_RULES . "\n";
echo 'Grenzen: ' . FC_S4_MAX_POSTS . ' Beiträge, ' . fc_s4_euro( $max_eur ) . ' je Lauf, ' . fc_s4_euro( $max_post_eur ) . " je Beitrag\n";
echo 'Preis: ' . number_format( FC_S4_PRICE_USD, 3, ',', '.' ) . ' USD je Aufruf, Kurs ' . number_format( FC_S4_EUR_PER_USD, 2, ',', '.' ) . ' EUR/USD (Stand 2026-12-20) = ' . number_format( fc_s4_eur( FC_S4_PRICE_USD ), 5, ',', '.' ) . " EUR\n";
echo 'Aufrufe je Aussage: höchstens ' . ( 1 + FC_S4_MAX_RESULTS ) . ' (eine Suche, ' . FC_S4_MAX_RESULTS . " Textabrufe)\n\n";

echo 'Beiträge: ' . count( $posts_by_id ) . ' von ' . FC_S4_MAX_POSTS . ' erlaubt, Aussagen: ' . $claims . "\n";
echo 'Bedarf der Belegsuche: ' . count( $requests ) . ' Aussagen ohne belegte Quelle in ' . count( $per_post_claims ) . ' Beiträgen' . ( isset( $max_claims ) ? ' (Stichprobe ' . $max_claims . ')' : '' ) . "\n";
echo 'Modellkosten: ' . fc_s4_euro( $model_eur ) . ' von ' . fc_s4_euro( $max_eur ) . ' erlaubt, höchster Beitrag ' . fc_s4_euro( $per_post_model_eur ? max( $per_post_model_eur ) : 0.0 ) . ' von ' . fc_s4_euro( $max_post_eur ) . "\n";

if ( ! $live ) {
	echo "\nModelllauf: keine Suchanfrage gesendet, keine Kosten.\n";
	echo 'Je Aussage: ' . number_format( ( 1 + FC_S4_MAX_RESULTS ) * FC_S4_PRICE_USD, 3, ',', '.' ) . ' USD = ' . number_format( fc_s4_eur( ( 1 + FC_S4_MAX_RESULTS ) * FC_S4_PRICE_USD ), 5, ',', '.' ) . " EUR (eine Suche, drei Textabrufe)\n";
	if ( $verbose ) {
		echo "\nBeiträge mit Bedarf:\n";
		foreach ( $per_post_model_eur as $id => $eur ) {
			echo '- ' . $id . ': ' . $per_post_claims[ $id ] . ' Aussagen, ' . fc_s4_euro( $eur ) . ' Modellkosten, ' . ( $posts_by_id[ $id ]['status_seite'] ?? '' ) . "\n";
		}
	}
	exit( 0 );
}

if ( 'yep' === $search && '' === $yep_key ) {
	fc_s4_fail( 'die Suche über Yep braucht FC_YEP_KEY.' );
}
if ( '' === $tavily_key && '' === $yep_key ) {
	fc_s4_fail( 'der Live-Lauf braucht FC_TAVILY_KEY oder TAVILY_KEY, für die Suche zusätzlich FC_YEP_KEY.' );
}

$calls      = 0;
$cost_usd   = 0.0;
$cost_eur   = 0.0;
$cost_post  = array();
$errors     = 0;
$searches   = 0;
$verdicte   = array_fill_keys( FC_S4_VERDICTS, 0 );
$claims_out = array();

$spend = static function ( int $post ) use ( &$calls, &$cost_usd, &$cost_eur, &$cost_post ): void {
	++$calls;
	$cost_usd          += FC_S4_PRICE_USD;
	$cost_eur          += fc_s4_eur( FC_S4_PRICE_USD );
	$cost_post[ $post ] = ( $cost_post[ $post ] ?? 0.0 ) + fc_s4_eur( FC_S4_PRICE_USD );
};

foreach ( $requests as $request ) {
	$post = (int) $request['post'];
	$text = $request['claim'];

	$plan = 1 + FC_S4_MAX_RESULTS;
	if ( $cost_eur + fc_s4_eur( $plan * FC_S4_PRICE_USD ) > $max_eur ) {
		fc_s4_stop( 'die Kostenobergrenze von ' . fc_s4_euro( $max_eur ) . ' wäre überschritten.' );
	}
	if ( ( $cost_post[ $post ] ?? 0.0 ) + fc_s4_eur( $plan * FC_S4_PRICE_USD ) > $max_post_eur ) {
		$claims_out[] = array(
			'post'   => $post,
			'claim'  => $text,
			'status' => 'limit',
			'hits'   => 0,
			'steps'  => array(),
		);
		continue;
	}

	if ( 'yep' === $search || '' !== $yep_key ) {
		$spend( $post );
		$answer = fc_s4_http(
			'POST',
			FC_S4_YEP_URL,
			'' !== $yep_key ? $yep_key : $tavily_key,
			array(
				'query'                => mb_substr( $text, 0, 300 ),
				'start_published_date' => gmdate( 'Y-m-d', time() - 3 * 86400 ),
			)
		);
	} else {
		$spend( $post );
		$answer = fc_s4_http(
			'POST',
			FC_S4_SEARCH_URL,
			$tavily_key,
			array(
				'query'          => mb_substr( $text, 0, 300 ),
				'topic'          => 'news',
				'search_depth'   => 'basic',
				'max_results'    => FC_S4_MAX_RESULTS,
				'include_answer' => false,
			)
		);
	}

	if ( null === $answer ) {
		++$errors;
		$claims_out[] = array(
			'post'   => $post,
			'claim'  => $text,
			'status' => 'fehler',
			'hits'   => 0,
			'steps'  => array(),
		);
		continue;
	}

	++$searches;
	$hits  = fc_s4_hits( $answer );
	$steps = array();
	$found = 0;
	$wrong = 0;
	foreach ( $hits as $hit ) {
		if ( in_array( strtolower( (string) parse_url( $hit['url'], PHP_URL_HOST ) ), FC_S4_SERVICE_HOSTS, true ) ) {
			$steps[] = array( 'url' => $hit['url'], 'status' => 'dienst' );
			continue;
		}
		if ( ! fc_s4_robots( $hit['url'] ) ) {
			$steps[] = array( 'url' => $hit['url'], 'status' => 'robots' );
			continue;
		}
		if ( $cost_post[ $post ] > $max_post_eur ) {
			$steps[] = array( 'url' => $hit['url'], 'status' => 'limit' );
			break;
		}

		$spend( $post );
		$extract = fc_s4_http( 'POST', FC_S4_EXTRACT_URL, $tavily_key, array( 'urls' => array( $hit['url'] ) ) );
		$body    = is_array( $extract ) ? trim( (string) ( $extract['results'][0]['raw_content'] ?? '' ) ) : '';
		if ( '' === $body ) {
			$steps[] = array( 'url' => $hit['url'], 'status' => 'kein_text' );
			++$verdicte['kein_text'];
			continue;
		}

		$verdict = fc_s4_verdict( $text, $body );
		++$verdicte[ $verdict ];
		$steps[] = array( 'url' => $hit['url'], 'status' => $verdict );
		if ( 'beleg' === $verdict ) {
			++$found;
		}
		if ( 'falscher_beleg' === $verdict ) {
			++$wrong;
		}
	}

	$status = 'ohne_beleg';
	if ( $found > 0 ) {
		$status = 'beleg';
	} elseif ( $wrong > 0 ) {
		$status = 'falscher_beleg';
	}
	$claims_out[] = array(
		'post'   => $post,
		'claim'  => $text,
		'status' => $status,
		'hits'   => count( $hits ),
		'steps'  => $steps,
	);
}

$claim_counts = array(
	'beleg'          => 0,
	'falscher_beleg' => 0,
	'ohne_beleg'     => 0,
	'limit'          => 0,
	'fehler'         => 0,
);
$with_evidence = array();
$foreign_only  = 0;
foreach ( $claims_out as $row ) {
	$claim_counts[ $row['status'] ] = ( $claim_counts[ $row['status'] ] ?? 0 ) + 1;
	if ( 'beleg' === $row['status'] || 'falscher_beleg' === $row['status'] ) {
		$with_evidence[ $row['post'] ] = true;
	}
	if ( 'ohne_beleg' === $row['status'] ) {
		foreach ( $row['steps'] as $step ) {
			if ( 'sprache' === $step['status'] ) {
				++$foreign_only;
				break;
			}
		}
	}
}

$post_costs = array();
foreach ( $cost_post as $id => $eur ) {
	$post_costs[ $id ] = $eur;
}
sort( $post_costs );

echo "\n";
echo 'Beiträge: ' . count( $posts_by_id ) . ' von ' . FC_S4_MAX_POSTS . ' erlaubt, Aussagen: ' . $claims . ', Bedarf: ' . count( $requests ) . ' in ' . count( $per_post_claims ) . " Beiträgen\n";
echo 'Aufrufe: ' . $calls . ', Suchanfragen: ' . $searches . ', Fehler: ' . $errors . "\n";
echo 'Kosten: ' . fc_s4_euro( $cost_eur ) . ' von ' . fc_s4_euro( $max_eur ) . ' erlaubt (' . number_format( $cost_usd, 4, ',', '.' ) . " USD)\n\n";

echo '1. Beleg gefunden: ' . $claim_counts['beleg'] . ' von ' . count( $requests ) . ' = ' . fc_s4_rate( $claim_counts['beleg'], count( $requests ) ) . "\n";
echo '   Beiträge mit mindestens einem Beleg: ' . count( $with_evidence ) . ' von ' . count( $per_post_claims ) . "\n";
echo '2. Falscher Beleg (Zahlenkonflikt): ' . $claim_counts['falscher_beleg'] . ' von ' . ( $claim_counts['beleg'] + $claim_counts['falscher_beleg'] ) . ' = ' . fc_s4_rate( $claim_counts['falscher_beleg'], $claim_counts['beleg'] + $claim_counts['falscher_beleg'] ) . ' der gefundenen Belege' . "\n";
echo '   Treffer gesamt: ' . array_sum( $verdicte ) . ' (beleg ' . $verdicte['beleg'] . ' · falscher_beleg ' . $verdicte['falscher_beleg'] . ' · ohne_bezug ' . $verdicte['ohne_bezug'] . ' · sprache ' . $verdicte['sprache'] . ' · kurz ' . $verdicte['kurz'] . ' · kein_text ' . $verdicte['kein_text'] . ")\n";
echo '3. Kosten je Beitrag: ' . fc_s4_euro3( $cost_eur / max( 1, count( $cost_post ) ) ) . ' im Schnitt, höchster ' . fc_s4_euro3( $post_costs ? max( $post_costs ) : 0.0 ) . ' von ' . fc_s4_euro( $max_post_eur ) . "\n";
echo '   Kosten je Aussage: ' . number_format( $cost_eur / max( 1, count( $claims_out ) ), 5, ',', '.' ) . " EUR\n";
echo '   Ohne Beleg: ' . $claim_counts['ohne_beleg'] . ' (davon nur fremdsprachige Treffer: ' . $foreign_only . '), gestoppt vom Limit: ' . $claim_counts['limit'] . ', Fehler: ' . $claim_counts['fehler'] . "\n";

if ( $verbose ) {
	echo "\nErgebnis je Aussage:\n";
	foreach ( $claims_out as $row ) {
		echo '- ' . $row['post'] . ': ' . $row['status'] . ' (' . $row['hits'] . ' Treffer) ' . $row['claim'] . "\n";
		foreach ( $row['steps'] as $step ) {
			echo '    ' . $step['status'] . ' ' . $step['url'] . "\n";
		}
	}
	echo "\nKosten je Beitrag:\n";
	foreach ( $cost_post as $id => $eur ) {
		echo '- ' . $id . ': ' . $per_post_claims[ $id ] . ' Aussagen, ' . fc_s4_euro3( $eur ) . "\n";
	}
}
