# Protokoll Testset-Vorbereitung (Issue #288)

- Datum: 2026-12-22
- Beiträge: 50 (Auswahl gleichmäßig über die Ressorts, neueste zuerst)
- Aussagen: 276
- KI-Aufrufe über die API: 0 (kein Anbieter-Schlüssel nötig)
- Modell: Claude (Sitzung claude-haiku-5-5), Prüfung und Entwürfe in dieser Sitzung
- Kosten: 0 € (keine API-Abrechnung)
- Prüfmethode: Die Aussagen wurden unabhängig gegen die Quellen geprüft. Dafür wurden die Artikel der Quellen-URLs abgerufen und per Textabgleich (Kernbegriffe und Zahlen) gegen jede Aussage verglichen. Die Live-Einstufungen wurden nicht übernommen. Die Einstufung ist ein automatischer Abgleich und keine manuelle Lektüre jeder Aussage.
- Quellen-URLs: 198 abgerufen, davon 191 mit Inhalt; Verweise ohne Inhalt: 24 nicht abrufbaren Quellen-Verweisen
- Ergebnis je Aussage: gedeckt 114, teilweise 104, widersprochen 0, nicht belegbar 58
- Fehler: keine API-Fehler. Einzelne Quellen waren nicht abrufbar (zum Beispiel 403).
- Alle Einträge: `bestaetigt: false`

- Bestätigung: Peter hat alle 50 Einträge bestätigt (2026-12-22). Beitrag 984 wurde von KI „nicht belegbar“ auf „gedeckt“ korrigiert.
- Gesamteinstufung: Peter hat 926 und 735 von „nicht belegbar“ auf „teilweise“ gesetzt (2026-12-22).

## Stufe 5 (1.18, #253)

- Datum: 2026-12-23
- Regelversion: 1.18.0
- Testset: unverändert 50 Beiträge, 276 Aussagen; SHA-256 wie in `ERGEBNISSE.md`.
- Lauf: `php tests/faktencheck/measure_stage5.php --verbose`, offline, keine Portal- oder Netzwerkzugriffe.
- KI-Aufrufe: 0
- Kosten: 0,00 EUR
- Ergebnis: Die Aussagegrenze von 6 entfernt in der Projektion 9 Aussagen ohne Beleg; die Fehlerquote bleibt bei 1 von 5 gedeckten Beiträgen und 6 von 114 gedeckten Aussagen.
- Stichprobe der Zweitprüfung: 25 % (26 von 114 gedeckten Aussagen), darunter 1 der 6 bekannten Fehler.
- Kosten der Stufe 4 gelten weiter: 1,48 EUR je Lauf, 0,059 EUR je Beitrag im Schnitt, höchstens 0,199 EUR; Deckel 0,50 EUR je Beitrag.
- Testset-Erweiterung: nicht in diesem Lauf, Freigabe von Peter steht aus.

## KI-Vorschläge 244-A (1.18, #244)

- Datum: 2026-12-23. Freigabe von Peter, 13:52: harte Grenze 3,00 EUR für KI-Läufe, bei Erreichen sofort stoppen.
- Testset unverändert: `beitraege.json` SHA-256 `ce5b165a45bca442c9322149aa04884570230523b6ed55e4363b10bd74c724ae`, `ergebnis.json` SHA-256 `e56326f79b44b00c14057a8543992dd0ec3acf9cd2416ea4adac8e4308a547e1` (wie in `KALIBRIERUNG.md`). Es wurde nichts in das Testset geschrieben.
- Lauf 1, Trockenlauf (`php tests/faktencheck/propose_labels.php`): 50 Beiträge, 276 Aussagen, 0 KI-Aufrufe, Kosten 0,00 EUR. Schätzung für einen Live-Lauf derselben 50 Beiträge: 0,034 EUR (Preistabelle des Plugins, `claude-haiku-5-5`, Kurs 0,92 EUR/USD, 1200 Ausgabe-Token je Aufruf).
- Lauf 2, Live-Versuch (`--live --limit=1`): 0 Aufrufe, Kosten 0,00 EUR. Die API antwortete mit Fehler 400: Der Schlüssel der Sandbox ist an keinen Workspace gebunden (`anthropic-workspace-id` fehlt). Offener Punkt: workspace-gebundener Schlüssel für einen Live-Lauf.
- Lauf 3, Sitzungsmodell (Claude, Sitzung `claude-haiku-5-5`), 50 Beiträge und 276 Aussagen: 0 API-Aufrufe, Kosten 0,00 EUR.
- Gesamt: 0,00 EUR von 3,00 EUR. Die Grenze wurde nicht erreicht und nicht überschritten.
- Ergebnis: 276 von 276 Aussage-Labels bestätigt (0 Abweichungen). Gesamtstatus 48 von 50 bestätigt; Vorschlag „gedeckt“ statt „teilweise“ für 926 und 735. 12 Hinweise auf Aussagen, die beim Bestätigen Aufmerksamkeit brauchen.
- Bestätigung: offen. Die Tabelle steht im Pull Request zu #244, die Vorschläge in `vorschlaege_244a.json` (nicht versioniert).

## Echte KI-Tests im Testsystem (1.18, #203)

- Datum: 2026-12-23
- Freigabe: Peter, 23.12.2026 09:18 — echte KI-Tests im Testsystem, Tageslimit 3,00 EUR, Zugang über wp-admin.
- Stand: **kein Lauf.** Der Zugang über wp-admin fehlt in dieser Sitzung, deshalb wurde kein Lauf gestartet.
- Läufe: 0 gestartet, 0 KI-Aufrufe, 0 Beiträge geprüft.
- Kosten: **0,00 EUR von 3,00 EUR** (nichts ausgegeben, keine Abrechnung angefallen).

### Was für den Lauf fehlt

1. **wp-admin-Anmeldung:** Adresse, Benutzer mit `manage_options` und Passwort (oder Anwendungspasswort) des Testsystems. `https://factchecker.e-proficiency.eu/wp-admin/` antwortet ohne Anmeldung mit 302 auf `wp-login.php`.
2. **Tageslimit setzen und prüfen:** Die Grenze von 3,00 EUR steht in „Factchecker › Verbindungen“ unter „Gesamtlimit aller Konnektoren“ (Option `factchecker_connector_total_limit`). Ohne wp-admin lässt sie sich weder setzen noch ablesen. Ein Lauf ohne gesetzte und geprüfte Grenze wäre ein Verstoß gegen die Freigabe; deshalb wurde keiner gestartet.
3. **Kosten und Läufe ablesen:** Der Tagesverbrauch („Heute: … Prüfungen, …“) steht nur dort im wp-admin. Ein eigenes Lauf-Protokoll gibt es auf `main` noch nicht (Reiter „Läufe“ kommt mit #406/#407); Läufe lassen sich höchstens über erzeugte Beiträge und Verbrauchszahlen schätzen.
4. **Alternative zur Anmeldung:** Der geheime Lauf-Schlüssel (`factchecker_cron_key`, `GET|POST /wp-json/factchecker/v1/run?key=…`) startet einen Lauf ohne Anmeldung; er lag in dieser Sitzung nicht vor. Er ersetzt Punkt 2 und 3 nicht: Setzen und Ablesen des Limits bleiben wp-admin.

### Warum kein Ersatzweg genutzt wurde

- In der Sitzung läuft kein eigenes WordPress: kein Docker, die beiden bereitgestellten Arbeits-Hosts antworten mit 502.
- Für das Testsystem lag weder ein Anwendungspasswort (Benutzer `fc-test` aus dem ersten Lauf) noch der Lauf-Schlüssel vor; im Verlauf der Sitzung war keiner von beiden hinterlegt.
- Ein Lauf in einem anderen System oder mit einem fremden Schlüssel hätte das Tageslimit von 3,00 EUR nicht durchgesetzt.

### Beobachtung ohne Zugang (öffentlich, 0 KI-Aufrufe, 0,00 EUR)

- Das Testsystem ist erreichbar und läuft mit Plugin-Version 1.17.1 (`readme.txt`, Stable tag).
- Die 500 neuesten veröffentlichten Beiträge (`wp/v2/posts`) liegen zwischen 2026-12-22 19:24 und 2026-12-23 10:19 (Europe/Vienna). 498 verschiedene Titel, also 2 doppelte Kopien; das beantwortet die Doppelbeiträge aus dem ersten Lauf für diesen Ausschnitt, ist aber keine Messung der Prüfqualität.
- Kosten lassen sich so nicht ermitteln; sie stehen nur im wp-admin.

### Zugriffe dieser Sitzung auf das Testsystem

- Ein GET auf die Startseite (Erreichbarkeitsprüfung). Der Besucher-Trigger (`factchecker_trigger_on_visit`) kann dabei einen Lauf des Testsystems angestoßen haben, wenn einer fällig war. Das wäre der Lauf des Testsystems unter seinem eigenen Limit, kein Lauf aus dieser Sitzung; zurechenbare Kosten entstehen daraus nicht.
- GET `wp-login.php` (200), GET `wp-admin/` (302 auf die Anmeldung), GET `wp-json/…` und `wp-content/plugins/…/readme.txt` (nur lesend, ohne Anmeldung).
- Keine Anmeldung, kein Lauf gestartet, kein Schlüssel verwendet, ausgegeben oder gespeichert.

### Nächster Schritt

Mit wp-admin-Zugang: Gesamtlimit 3,00 EUR prüfen, einen Lauf über „Jetzt abrufen (läuft im Hintergrund)“ starten, danach den Verbrauch in „Verbindungen“ ablesen und hier mit Kosten je Lauf ergänzen. Bei Erreichen der 3,00 EUR kein weiterer Lauf.
