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
