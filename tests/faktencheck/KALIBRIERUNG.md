# Kalibrierung Stufe 5

Release 1.18, Issue #253. Stand: 2026-12-23. Regelversion: 1.18.0.

Dieser Bericht hält fest, welche Regeln und Schwellen die Stufe 5 auf Grund welcher Messwerte ändert. Grundlage sind die bestätigten Ergebnisse der Stufe 3 aus #288 und die Messung der Stufe 4 aus #331, zusammengefasst in `ERGEBNISSE.md`. Es gibt keinen neuen Prüflauf und keine Änderung am Testset.

## Kurzfassung

- **Aussageanzahl:** Die Grenze sinkt von 8 auf 6 Aussagen je Ereignis. In der Projektion entfallen dadurch 9 der 276 Aussagen, alle ohne Beleg. Die Fehlerquote bleibt unverändert.
- **Zweitprüfung:** Die Stichprobe steigt von 10 % auf 25 % der gedeckten Aussagen. Sie umfasst in der Projektion 26 statt 11 Aussagen und erreicht 1 der 6 bekannten Fehler.
- **Beleg-Schwellen und Ähnlichkeitswerte:** unverändert. Für beide fehlt eine belastbare Messung; ein geratener Wert wäre keine Kalibrierung.
- **Kosten:** Die Messung der Stufe 4 gilt weiter: 1,48 EUR je Lauf, 0,059 EUR je Beitrag im Schnitt, höchstens 0,199 EUR. Der Deckel bleibt bei 0,50 EUR je Beitrag.
- **Abnahme:** Keine Verschlechterung gegenüber Stufe 3. Die Fehlerquote bleibt bei 1 von 5 gedeckten Beiträgen und 6 von 114 gedeckten Aussagen.

## Datengrundlage

| Datei | Inhalt | SHA-256 |
| --- | --- | --- |
| `tests/faktencheck/beitraege.json` | 50 Beiträge des Testsets aus #288 | `ce5b165a45bca442c9322149aa04884570230523b6ed55e4363b10bd74c724ae` |
| `tests/faktencheck/ergebnis.json` | 276 Aussagen mit Einstufung und Quellen | `e56326f79b44b00c14057a8543992dd0ec3acf9cd2416ea4adac8e4308a547e1` |

Das Testset ist unverändert. Eine Erweiterung ist nur mit Freigabe von Peter erlaubt; die Frage steht im Pull Request und ist hier bewusst offen.

## Messwerte je Stufe

| Wert | Stufe 3 | Stufe 4 | Stufe 5 (Projektion) |
| --- | --- | --- | --- |
| Beiträge | 50 | 50 | 50 |
| Aussagen | 276 | 58 Bedarf | 267 nach der Aussagegrenze |
| Aussagen mit Beleg | 218 (79,0 %) | 12 von 58 gefunden (20,7 %) | 213 |
| Nicht belegbar | 58 (21,0 %) | – | 54 |
| Gedeckte Beiträge | 5 | – | 5 |
| Fehlerquote der Beiträge | 1 von 5 (20,0 %) | – | 1 von 5 (20,0 %) |
| Gedeckte Aussagen | 114 | – | 114 |
| Fehlerquote der Aussagen | 6 von 114 (5,3 %) | 0 von 12 falsche Belege, 1 unklarer Fall | 6 von 114 (5,3 %) |
| Kosten je Lauf | 0,00 EUR | 1,48 EUR | 1,48 EUR (keine neue Messung) |

Die Stufe-5-Spalte ist eine Projektion der neuen Regeln auf die bestätigten Stufe-3-Ergebnisse, kein neuer Prüflauf. Sie zeigt, welche Aussagen die Aussagegrenze entfernt; die Einstufung selbst ändert sie nicht.

## Entschieden

### 1. Aussageanzahl: 8 → 6

**Messwert:** 276 Aussagen in 50 Beiträgen, im Schnitt 5,5. Acht Beiträge haben 7 Aussagen, einer hat 8. Drei Beiträge mit besonders vielen Aussagen hatten keinen einzigen Beleg: 1010 mit 7 von 7, 1066 mit 6 von 6 und 980 mit 5 von 5.

**Änderung:** Der Prompt verlangt drei bis sechs Aussagen statt drei bis acht. `Checker::verify()` speichert höchstens sechs. Liefert das Modell mehr, behält `Calibration::trim_claims()` zuerst die Aussagen mit einem wörtlichen Beleg und dann die ursprüngliche Reihenfolge.

**Wirkung in der Projektion:** 9 der 276 Aussagen entfallen, davon keine gedeckte. Die Zahl der gedeckten Aussagen bleibt bei 114, die Fehlerquote bei 6 von 114.

### 2. Zweitprüfung: 10 % → 25 %

**Messwert:** 6 von 114 gedeckten Aussagen (5,3 %) stehen in Beiträgen, die die Seite als `Contradictory` führt. Bei 10 % Stichprobe fielen 11 der 114 gedeckten Aussagen in die Zweitprüfung; in der Projektion mit 25 % sind es 26, darunter 1 der 6 bekannten Fehler.

**Änderung:** `ClaimStatus::SAMPLE` folgt `Calibration::SECOND_PASS_SAMPLE = 25`. Die Auswahl bleibt deterministisch, damit ein wiederholter Lauf dieselben Aussagen prüft.

**Grenze:** Die Quote ist gesetzt, ein Lauf der Zweitprüfung mit Anbieter-Schlüssel steht aus. Die Projektion zeigt die Reichweite der Stichprobe, nicht ihre Trefferquote.

### 3. Beleg-Schwellen: unverändert

**Messwert:** Stufe 4 fand für 12 von 58 Aussagen einen Beleg. Die Sichtprüfung ergab einen Fehltreffer und einen unklaren Fall, also rund 8 % der Stichprobe. Die Suche lief mit Tavily statt Yep; 77 von 143 Treffern waren fremdsprachig.

**Entscheidung:** Keine Änderung. Ohne Lauf mit Yep und ohne belastbare Stichprobe wäre jede Verschiebung der Schwelle geraten. Der offene Punkt bleibt: erst die Suche mit `FC_YEP_KEY` wiederholen, dann die Schwelle kalibrieren.

### 4. Ähnlichkeitswerte: unverändert

**Messwert:** Das Testset enthält keine Artikeltexte, nur Aussagen, Quellen und Einstufungen. Damit lassen sich weder `Independence` noch `Conflicts::wording()` gegen das Testset messen.

**Entscheidung:** Keine Änderung an Shingle-, Lead-, Fakten- und Agentur-Schwellen sowie an der 0,88-Grenze der Formulierung. Diese Werte brauchen eine eigene Messung mit gespeicherten Quelltexten.

### 5. Kostenmessung

**Messwert:** Stufe 4 kostete 1,48 EUR für 50 Beiträge (1,6080 USD), im Schnitt 0,059 EUR je Beitrag, höchstens 0,199 EUR, 0,02551 EUR je Aussage. Geplant waren 1,71 EUR je Lauf und höchstens 0,21 EUR je Beitrag.

**Aktualisierung:** Der gemessene Wert gilt. Der Deckel bleibt bei 0,50 EUR je Beitrag, die Plansumme wird auf 1,48 EUR plus Reserve gesetzt. Die höhere Stichprobe der Zweitprüfung kostet zusätzliche Modellaufrufe; in der Sandbox ohne Anbieter-Schlüssel ist dieser Anteil nicht messbar und bleibt im Bericht offen.

## Redaktionsfeedback und Ausblenden

Die Stufe 5 speichert je Aussage ein Feedback der Redaktion: `richtig`, `falsch` oder `nicht_pruefbar`, mit optionaler Notiz. Schlüssel ist Ereignis plus normalisierter Aussagetext, nicht die Aussage-Zeile: Eine neue Prüfung ersetzt die Zeilen, das Feedback bleibt.

- **Auswahl der Beiträge:** Ereignisse mit falschem oder nicht prüfbarem Feedback rücken in der Prüfauswahl nach vorn, Ereignisse mit richtigem Feedback nach hinten. Ausgeblendete Aussagen zählen dabei nicht.
- **Ausblenden:** Eine Aussage lässt sich nur mit Begründung ausblenden. Die Begründung steht im Änderungsprotokoll; die Aussage bleibt in der Datenbank und lässt sich wieder einblenden.
- **Anzeige:** Ausgeblendete Aussagen fehlen in Beitrag, Liste, Sidebar und ClaimReview. Das Backend zeigt sie weiter, damit die Redaktion sie prüfen und wieder einblenden kann.

## Abnahme

| Kriterium | Ergebnis |
| --- | --- |
| Kalibrierungsbericht mit Messwerten je Stufe | dieser Bericht, Werte aus Stufe 3, 4 und der Stufe-5-Projektion |
| Keine Verschlechterung der Fehlerquote gegenüber Stufe 3 | erfüllt: 1 von 5 Beiträgen (20,0 %) und 6 von 114 Aussagen (5,3 %) unverändert |
| Testset unverändert | erfüllt: beide Dateien mit den SHA-256 aus `ERGEBNISSE.md` |

## Reproduktion

```bash
php tests/faktencheck/measure_stage3.php --verbose   # Vergleichswert der Stufe 3
php tests/faktencheck/measure_stage5.php --verbose   # Projektion und Abnahme
```

Beide Skripte arbeiten offline mit 0 KI-Aufrufen. `measure_stage5.php` bricht mit Exit-Code 3 ab, wenn eine Grenze überschritten würde, und mit Exit-Code 1, wenn sich die Fehlerquote verschlechtert.

## Offene Punkte

- **Testset-Erweiterung:** braucht die Freigabe von Peter; die Frage steht im Pull Request. Ohne Erweiterung bleiben die Aussagen-Labels auf Beitragsebene bestätigt.
- **Yep-Schlüssel:** für einen Lauf der eigentlichen Stufe-4-Suche und danach für die Beleg-Schwellen.
- **Tavily-Kontingent:** in der Sandbox erschöpft; ohne höheres Limit oder Yep ist kein weiterer Live-Lauf möglich.
- **Zweitprüfung:** Quote ist gesetzt, ein gemessener Lauf steht aus.
- **Ähnlichkeitswerte:** brauchen ein Testset mit gespeicherten Quelltexten.
