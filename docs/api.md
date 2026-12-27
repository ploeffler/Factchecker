# Schnittstelle für Fremd-Plugins (API 1.0.0, ab Factchecker 2.1.0)

Ein Plugin, das Factchecker voraussetzt, nutzt die Klasse `Factchecker\Api`, die REST-Routen unter `factchecker/v1` und die Aktionen auf dieser Seite. Alle anderen Klassen, Tabellen und Optionen sind intern und können sich jederzeit ändern.

## Zusagen

- Die Version steht in `FACTCHECKER_API_VERSION` (semantische Versionierung).
- Innerhalb einer Hauptversion kommen nur neue Methoden, Argumente und Felder dazu. Entfernen oder Umdeuten geht nur mit neuer Hauptversion.
- Unbekannte Felder soll ein Aufrufer ignorieren.
- Fehlermeldungen (`WP_Error`) sind Englisch; die Codes `factchecker_*` sind stabil.

## Start

```php
add_action( 'factchecker_loaded', function ( string $api_version ): void {
	if ( version_compare( $api_version, '1.0', '>=' ) && version_compare( $api_version, '2.0', '<' ) ) {
		// Integration starten.
	}
} );
```

Die Aktion feuert während `plugins_loaded` (Priorität 10). Der Hook muss also beim Laden der Plugin-Datei angemeldet werden.

## Rechte (REST)

Lesen braucht `edit_posts`, alles andere `manage_options`; änderbar über den Filter `factchecker_api_capability` (`$capability`, `$action` = `read` oder `manage`). Die PHP-Methoden prüfen keine Rechte, das ist Sache des Aufrufers. Für Zugriffe von außen eignen sich WordPress-Anwendungspasswörter.

## Ereignisse lesen

| PHP | REST |
|---|---|
| `Api::events( array $args )` | `GET /events` |
| `Api::event( int $id )` | `GET /events/{id}` |

Sichtbar sind nur Ereignisse, deren Beitrag veröffentlicht und nicht passwortgeschützt ist. Sortiert nach letzter Meldung, neueste zuerst.

| Argument | Bedeutung |
|---|---|
| `since`, `until` | Zeitraum der Meldungen (Unix-Zeit oder Datum, ohne Zone = UTC) |
| `changed_since` | seit diesem Zeitpunkt geändert (Ereignis, Prüfung, Eilmeldung, Beitrag, redaktionelle Rückmeldung). Zurückgezogene Beiträge werden nicht gemeldet, sie fehlen einfach. |
| `section` | Ressort, oberste Ebene oder ganzer Pfad |
| `language` | `de` oder `de_DE` |
| `rating`, `status` | wie in den Feldern unten |
| `breaking` | `true`: war Eilmeldung |
| `page`, `per_page` | Seiten, höchstens 100 je Seite |

Antwort: `{items, total, page, per_page, pages}`. Ein Eintrag:

- `id`, `title` (Beitragstitel), `headline` (lange Schlagzeile), `source_headline`, `summary`, `status`, `rating`
- `first_at`, `last_at`, `checked_at`, `updated_at` (Unix-Zeit), `breaking`, `breaking_at`, `breaking_active`
- `post_id`, `post`: `url`, `language`, `section`, `section_path`, `modified_at`
- `claims`: `text`, `kind`, `rating`, `flags`, `editorial_verdict` (`richtig`, `falsch`, `nicht_pruefbar` oder leer; ausgeblendete Aussagen fehlen), `evidence` mit `article_id`, `publisher`, `url`, `stance`, `quote` (wörtlicher Beleg)
- `sources`: `article_id`, `publisher`, `title`, `url`, `published_at`, `tier` (Textstufe `full`, `teaser`, `meta`), `secured`, `country`, `genre`

Volltexte der Quellen gibt die Schnittstelle nicht heraus.

## Aktionen

| Aktion | Argumente | Wann |
|---|---|---|
| `factchecker_loaded` | `$api_version` | Factchecker ist bereit |
| `factchecker_event_published` | `$event_id, $post_id` | der Beitrag eines Ereignisses wird öffentlich (auch nach Freigabe oder geplanter Veröffentlichung; erneut nach Zurückziehen und Wiederveröffentlichen) |
| `factchecker_event_updated` | `$event_id, $post_id` | der Lauf hat einen öffentlichen Beitrag aktualisiert |
| `factchecker_event_checked` | `$event_id, $result` | nach jeder Prüfung, auch wenn zurückgehalten oder fehlgeschlagen. `$result` enthält mindestens `status` und `rating`. |
| `factchecker_breaking` | `$event_id, $reason` | ein Ereignis wurde Eilmeldung (`marked`, `severe`, `office`, `regional`) |
| `factchecker_job_completed` | `$job_id, $job` | die Ergebnisdatei liegt in der Mediathek |
| `factchecker_job_failed` | `$job_id, $job` | Auftrag fehlgeschlagen oder abgebrochen |

## KI-Aufrufe

`Api::ai( array $request )`, REST `POST /ai`.

| Feld | |
|---|---|
| `caller` | Pflicht, Kennung des aufrufenden Plugins (Slug) |
| `prompt` | Pflicht |
| `system` | Anweisungen |
| `schema` | JSON-Schema der Antwort. Für OpenAI-artige Dienste streng: `additionalProperties: false`, alle Eigenschaften in `required`. Ohne Angabe: `{"text": string}`. |
| `tier` | `routine`, `check` (Standard) oder `hard`: wählt das Modell der Verbindung |

Antwort: `{data, connection, provider, usage: {calls, usd, tokens}}`. Gefragt wird zuerst die aktive Verbindung, dann die anderen KI-Verbindungen mit dem Zweck „Prüfung“ in ihrer Reihenfolge. Es gelten deren Grenzen; ein kostenpflichtiger Dienst läuft nur mit Grenze. Schlüssel verlassen Factchecker nie. Die Antwort ist ungeprüfte Modellausgabe.

Verbrauch je Aufrufer: `Api::usage( $days )`, `GET /usage?days=30` und unter „Kosten“.

Ist OpenHands die Verbindung, läuft der Auftrag in der Anker-Unterhaltung: Er kann Minuten dauern, und solange eine Antwort aussteht, wird dort keine zweite Aufgabe angenommen.

## Aufträge mit Dateiergebnis (OpenHands)

Voraussetzung: eine aktive, initialisierte OpenHands-Verbindung.

| PHP | REST |
|---|---|
| `Api::job_create( array $request )` | `POST /jobs` |
| `Api::job( string $id )` | `GET /jobs/{id}` |
| `Api::job_cancel( string $id )` | `DELETE /jobs/{id}` |
| `Api::sandbox_check( string $command )` | nur PHP |

```php
$job = \Factchecker\Api::job_create( array(
	'caller'   => 'autonewshost',
	'task'     => 'Sprich den Text in in/meldungen.txt mit Piper und speichere ihn als MP3.',
	'inputs'   => array( array( 'name' => 'meldungen.txt', 'text' => $text ) ),
	'settings' => array( 'voice' => 'de_DE-thorsten-medium' ),
	'output'   => array( 'filename' => 'sendung.mp3', 'max_bytes' => 50 * MB_IN_BYTES ),
	'setup'    => array(
		'check'   => 'command -v ffmpeg && command -v piper',
		'install' => 'bash setup/install.sh',
		'files'   => array( array( 'name' => 'install.sh', 'path' => __DIR__ . '/sandbox/install.sh' ) ),
	),
	'timeout'  => 1800,
) );
```

- Dateien (`inputs`, `setup.files`): je `name` und eines von `text`, `base64`, `url` (holt die Sandbox) oder `path` (nur PHP). `text`/`base64` zusammen höchstens 8 MB.
- `output.filename`: Endung `mp3`, `wav`, `ogg`, `m4a`, `mp4`, `webm`, `png`, `jpg`, `webp`, `txt`, `vtt`, `json` oder `zip`. `max_bytes` Standard 200 MB, höchstens 1 GB.
- `output.delivery`: `auto` (Standard), `upload` oder `pickup`. `auto` nimmt den Upload nur bei einer öffentlich erreichbaren HTTPS-Adresse.
- `timeout`: 60 bis 7200 Sekunden ab Start.

**Zustände:** `queued` (wartet, Grund in `note`, höchstens 6 Stunden), `running`, `done`, `failed`, `cancelled`. Antwort: `id, caller, status, created, started, finished, deadline, delivery, filename, progress {percent, message}, note, error, result {attachment_id, url, mime, bytes}`.

**Weiterkommen:** Ein Auftrag bewegt sich per WP-Cron und bei jeder Abfrage (`Api::job()`). Wo WP-Cron selten läuft, soll der Aufrufer selbst abfragen, etwa jede Minute. Der erste Schritt kann Minuten dauern, weil die Sandbox geweckt wird.

**Ablauf:** Jeder Auftrag bekommt eine eigene Unterhaltung in der Sandbox der Anker-Unterhaltung, verbraucht also keinen weiteren Sandbox-Start. Es gelten die Grenze von 5 laufenden Sitzungen, die Grenzen der Verbindung (jeder Auftrag zählt als ein Aufruf), das Guthaben und die Leerlaufzeit.

**Ergebnis:** Entweder lädt die Sandbox die Datei einmalig hoch (`POST /jobs/{id}/result`, Kopfzeile `X-Factchecker-Token`; das Token gilt nur für diesen Auftrag, bis zu seiner Zeitgrenze, und nur einmal), oder Factchecker holt sie aus der Sandbox ab. Abgeholt wird auch, wenn der Upload scheitert. Die Datei landet in der Mediathek mit `_fc_job_id` und `_fc_job_caller`.

**Sicherheit:** Aufträge enthalten keine Schlüssel der Verbindungen. Der Sitzungsschlüssel der Sandbox bleibt in WordPress. Ergebnisse, Meldungen und Fortschritt sind ungeprüfte Daten: vor dem Veröffentlichen prüfen, beim Ausgeben maskieren. Geprüft werden nur Größe und Dateityp. Die Sandbox gehört zum OpenHands-Konto und kann dort hinterlegte Geheimnisse und Dienste sehen; der Auftrag untersagt ihre Nutzung, technisch erzwingen kann Factchecker das nicht. Gespeichert werden Aufgabe und Eingaben nur bis zum Start.
