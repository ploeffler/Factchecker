# Testset Faktenprüfung (Issue #288)

Vorbereitetes Testset aus 50 Beiträgen der Live-Seite https://factchecker.e-proficiency.eu/.

## Dateien

- `beitraege.json`: die 50 ausgewählten Beiträge (ID, Datum, Titel, Link, Ressort, Status der Seite).
- `ergebnis.json`: je Beitrag die Aussagen mit Einstufung, Quellen und Begründung, plus Gesamtstatus.
- `protokoll.md`: Datum, Anzahl Aufrufe, Modell, Kosten und Fehler.
- `ERGEBNISSE.md`: Auswertung der Stufen 3 und 4 (Release 1.16).
- `KALIBRIERUNG.md`: Messwerte und Regeländerungen der Stufe 5 (Release 1.18).
- `measure_stage5.php`: Projektion der Stufe-5-Regeln auf das bestätigte Testset, ohne Netzwerk und ohne KI-Aufrufe.

## Format je Eintrag in `ergebnis.json`

- `id`: Beitrags-ID.
- `status_gesamt`: `gedeckt`, `teilweise`, `widersprochen` oder `nicht belegbar`.
- `begruendung_gesamt`: Zusammenfassung des Beitrags.
- `aussagen[]`: je Aussage `aussage`, `status`, `begruendung` und `quellen` (Medien).
- `bestaetigt`: `false` bis Peter den Eintrag prüft. Peter setzt `true` oder korrigiert ihn.

## Einstufung

- `gedeckt`: Die Aussage ist amtlich bestätigt oder von mehreren Medien belegt.
- `teilweise`: Die Aussage stützt sich nur auf eine Quelle.
- `widersprochen`: Die Quellen widersprechen sich.
- `nicht belegbar`: Keine Quelle gefunden.

Die Einstufung entsteht aus einem automatischen Textabgleich der Quellen-Artikel mit jeder Aussage (Kernbegriffe und Zahlen). Die bestehende Live-Einstufung wird nicht übernommen. Die Zuordnung steht oben. Die Ergebnisse sind Entwürfe und keine unabhängige Wahrheitsfeststellung.

## Quellenbewertung (#369)

`measure.php` wertet die bestätigten Hand-Labels aus und rechnet je Quelle eine Trefferquote, getrennt nach `gedeckt`, `teilweise` und `nicht belegbar`. Eine Quelle zählt je Aussage einmal, auch wenn sie mehrfach genannt ist. Eine Trefferquote erscheint erst ab 20 bestätigten Aussagen je Quelle (`--min=…`); darunter steht `n/a`.

```bash
php tests/faktencheck/measure.php [--verbose] [--min=20] [--reliability=zuverlaessigkeit.json]
```

- `--reliability=datei.json`: Zuordnung `Quelle => normal|secured`, zum Beispiel `{"orf.at": "secured"}`. Ohne Datei gilt für alle Quellen `normal`. Im Plugin liest der Befehl `wp factchecker sources-quality <datei>` die Zuverlässigkeit aus den Quellen der Seite.
- Grenzen je Lauf: 50 Beiträge, 10,00 EUR, 0 KI-Aufrufe. Überschreitungen brechen mit Exit-Code 3 ab.
- `nicht belegbar` bleibt in der Regel 0, weil Aussagen ohne Beleg keine Quelle nennen. Die Spalte füllt sich nur, wenn eine Korrektur die Quelle behält.

Die Trefferquote ist keine reine Quellenmessung: Eine Aussage wird `gedeckt`, wenn mehrere unabhängige Quellen sie tragen, und `teilweise`, wenn nur eine Quelle sie stützt. Eine Quelle, die oft allein zitiert wird, landet dadurch häufiger bei `teilweise`.

## Stufe 5 (#253)

`measure_stage5.php` rechnet die Regeln der Stufe 5 auf das unveränderte, bestätigte Testset und vergleicht die Fehlerquote mit Stufe 3. Es gibt keine Netzwerkaufrufe und keine KI-Aufrufe.

```bash
php tests/faktencheck/measure_stage5.php [--verbose]
```

- Grenzen je Lauf: 50 Beiträge, 10,00 EUR, 0 KI-Aufrufe. Überschreitungen brechen mit Exit-Code 3 ab; eine verschlechterte Fehlerquote bricht mit Exit-Code 1 ab.
- Ergebnis und Begründung der Regeländerungen: `KALIBRIERUNG.md`.
- Das Testset bleibt unverändert. Eine Erweiterung braucht die Freigabe von Peter.

