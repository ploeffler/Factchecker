# Testset Faktenprüfung (Issue #288)

Vorbereitetes Testset aus 50 Beiträgen der Live-Seite https://factchecker.e-proficiency.eu/.

## Dateien

- `beitraege.json`: die 50 ausgewählten Beiträge (ID, Datum, Titel, Link, Ressort, Status der Seite).
- `ergebnis.json`: je Beitrag die Aussagen mit Einstufung, Quellen und Begründung, plus Gesamtstatus.
- `protokoll.md`: Datum, Anzahl Aufrufe, Modell, Kosten und Fehler.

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
