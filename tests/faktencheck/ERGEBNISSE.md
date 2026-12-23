# Ergebnisse der Messungen Stufe 3 und 4

Release 1.16, Issue #332 (Welle B5). Stand: 2026-12-23. Regelversion der Läufe: 1.17.1.

Dieser Bericht fasst P16-1 (#330, Stufe 3) und P16-2 (#331, Stufe 4) zusammen: Zahlen, Fehlerfälle und Vorschläge zum Nachschärfen der Regeln für Stufe 5 (#253). Er ändert keine Regel und keinen Produktionscode. Es gibt keine neuen Messläufe; alle Zahlen stammen aus den im Issue protokollierten Läufen und lassen sich mit den dort genannten Skripten auf denselben Dateien nachrechnen.

Die Umsetzung der Vorschläge für Stufe 5 steht in `KALIBRIERUNG.md`. Dieses Dokument bleibt der Stand der Stufen 3 und 4.

## Kurzfassung

- **Stufe 3:** 50 Beiträge und 276 Aussagen. 218 von 276 Aussagen (79,0 %) haben eine belegte Quelle, 58 (21,0 %) sind nicht belegbar. Die Fehlerquote „gedeckt bei falschem Inhalt“ liegt bei 1 von 5 gedeckten Beiträgen (20,0 %) und 6 von 114 gedeckten Aussagen (5,3 %).
- **Stufe 4:** Die Belegsuche fand für 12 von 58 Aussagen (20,7 %) einen Beleg, ohne Zahlenkonflikt (0 von 12). Sie kostete 0,059 EUR je Beitrag im Schnitt und 1,48 EUR für den ganzen Lauf.
- Beide Läufe blieben unter ihren Grenzen: 0,00 EUR und 1,48 EUR von 10,00 EUR je Lauf, 50 von 50 Beiträgen.
- Die größten Lücken sind fehlende Aussage-Labels, der noch offene Yep-Lauf mit Sprachsteuerung und die 58 nicht belegbaren Aussagen.

## Datengrundlage

| Datei | Inhalt | SHA-256 |
| --- | --- | --- |
| `tests/faktencheck/beitraege.json` | 50 Beiträge des Testsets aus #288 | `ce5b165a45bca442c9322149aa04884570230523b6ed55e4363b10bd74c724ae` |
| `tests/faktencheck/ergebnis.json` | 276 Aussagen mit Einstufung und Quellen | `e56326f79b44b00c14057a8543992dd0ec3acf9cd2416ea4adac8e4308a547e1` |

Beide Läufe nutzen dasselbe Testset. Alle 50 Beiträge sind von Peter bestätigt (`protokoll.md`).

- **Stufe 3** wertet die bestätigten Testset-Ergebnisse offline aus (`measure_stage3.php`, 0 KI-Aufrufe).
- **Stufe 4** hat die Belegsuche ausgeführt (`measure_stage4.php --live`). In der Sandbox lag kein Yep-Schlüssel; Tavily hat Suche und Text übernommen. Das Ergebnis nennt diese Ersetzung offen.

## Grenzen der Läufe

| Grenze | Stufe 3 erlaubt / genutzt | Stufe 4 erlaubt / genutzt |
| --- | --- | --- |
| Beiträge je Lauf | 50 / 50 | 50 / 50 |
| Aussagen je Lauf | – (276 im Testset) | 58 Bedarf / 58 |
| KI-Aufrufe | 0 / 0 | – |
| Aufrufe je Aussage | – | 4 / im Schnitt 3,5 (201 Aufrufe) |
| Kosten je Lauf | 10,00 EUR / 0,00 EUR | 10,00 EUR / 1,48 EUR (1,6080 USD) |
| Kosten je Beitrag | – | 0,50 EUR / höchster 0,199 EUR, im Schnitt 0,059 EUR |

Die Grenzen stehen als Konstanten in den Skripten und lassen sich per Umgebung nur verschärfen. Geprüft ist der Abbruch mit Exit-Code 3: bei Stufe 3 mit `FC_STAGE3_MAX_AI_CALLS=1`, `FC_STAGE3_MAX_COST_EUR=12` und einem Testset mit 51 Beiträgen, bei Stufe 4 mit `FC_S4_MAX_COST_EUR`.

## Stufe 3: Prüfung auf dem Testset (P16-1, #330)

Lauf vom 2026-12-22T23:06:51Z, `php tests/faktencheck/measure_stage3.php`, Regelversion 1.17.1, offline auf dem Testset, kein Portal-Zugriff. Modell: keins. Fehler: keine.

| Ebene | gedeckt | teilweise | widersprochen | widersprüchlich | nicht belegbar |
| --- | --- | --- | --- | --- | --- |
| Beiträge (50) | 5 | 42 | 0 | 0 | 3 |
| Aussagen (276) | 114 | 104 | 0 | 0 | 58 |

### Die vier Werte

| Wert | Ergebnis | Bezug |
| --- | --- | --- |
| 1. Korrekt extrahierte Aussagen | 276 von 276 = 100,0 % | 50 von 50 Beiträgen von Peter bestätigt |
| 2. Geprüfte Zitate | 218 von 276 = 79,0 % | 58 Aussagen ohne belegte Quelle |
| 3. Fehlerquote „gedeckt bei falschem Inhalt“ | 1 von 5 = 20,0 % der gedeckten Beiträge (2,0 % aller Beiträge); 6 von 114 = 5,3 % der gedeckten Aussagen | Referenz: Seiteneinstufung `Contradictory` |
| 4. Anteil „nicht belegbar“ | 58 von 276 = 21,0 % der Aussagen; 3 von 50 = 6,0 % der Beiträge | Gegenpol zu Wert 2 |

### Einordnung

- Wert 1 misst die Bestätigung des Beitrags, nicht die Aussage-genaue Extraktion. Peter hat die Beiträge bestätigt, keine einzelne Aussage. Eine Quote je Aussage braucht Aussage-Labels.
- Wert 2 und Wert 4 beschreiben dieselbe Lücke von zwei Seiten: 58 Aussagen (21,0 %) haben keine Quelle, deren Text die Aussage trägt. Genau diese 58 Aussagen sind der Bedarf der Belegsuche in Stufe 4.
- Wert 3 stützt sich auf die Seiteneinstufung. Ein gedeckter Beitrag mit Widerspruch auf der Seite ist der Fehlerfall 924. Die 6 Aussagen stammen aus den Beiträgen 924 und 926 (siehe Fehlerfälle).
- Die Einstufung ist ein Textabgleich der Quellen, keine unabhängige Wahrheitsfeststellung.

### Grenzen

- **Kein neuer Prüflauf.** Der Lauf liest die bestätigten Ergebnisse aus #288. Die Zahlen beschreiben das Testset, nicht einen frischen Durchlauf der aktuellen Pipeline.
- Die Seiteneinstufung ist die einzige Gegenprobe; Aussage-Labels von Peter fehlen.
- 0 KI-Aufrufe: Grundlage ist der gespeicherte Textabgleich, kein Modelllauf.

## Stufe 4: Belegsuche (P16-2, #331)

Lauf vom 2026-12-23T00:43:26Z, `php tests/faktencheck/measure_stage4.php --live`, Regelversion 1.17.1. Suche: Tavily als Ersatz für Yep (kein Yep-Schlüssel in der Sandbox), Text ebenfalls über Tavily.

### Die drei Werte

| Wert | Ergebnis |
| --- | --- |
| 1. Beleg gefunden | 12 von 58 Aussagen = 20,7 %. In 9 der 25 Beiträge fand sich mindestens ein Beleg. Nur die 32 Aussagen mit prüfbarem deutschsprachigem Text gerechnet: 12 von 32 = 37,5 % |
| 2. Falscher Beleg (Zahlenkonflikt) | 0 von 12. Die Sichtprüfung der 12 Funde ergab einen Fehltreffer und einen unklaren Fall, Fehlerquote der Stichprobe rund 8 % |
| 3. Kosten je Beitrag | im Schnitt 0,059 EUR, höchster 0,199 EUR; je Aussage 0,02551 EUR; ganzer Lauf 1,48 EUR |

Eine von 58 Suchanfragen schlug fehl (Beitrag 735), die übrigen 57 liefen durch. Kein Beitrag wurde vom Preisdeckel gestoppt, die Kostenobergrenze wurde nie erreicht.

### Trefferbild

143 geprüfte Treffer: 21 Beleg, 39 ohne Bezug, 77 fremdsprachig, 12 von `robots.txt` gesperrt, 9 Seiten des Suchdienstes, 4 ohne Text, 2 zu kurz.

Die Gegenprobe der Aussagen stimmt: 58 Aussagen = 12 mit Beleg + 45 ohne Beleg + 1 fehlgeschlagene Suche. Von den 45 Aussagen ohne Beleg hatten 25 nur fremdsprachige oder gesperrte Treffer; für sie war die Suche nicht falsch, nur nicht prüfbar.

Die Aufschlüsselung der Treffer ist dagegen in sich nicht konsistent: die genannten Kategorien ergeben 164, nicht 143. Der Punkt steht als offener Punkt 7 im Abschnitt zu Stufe 5.

## Fehlerfälle

| Fall | Beobachtung | Wirkung |
| --- | --- | --- |
| Beitrag 924, SpaceX/Starship | Beitrag als `gedeckt` eingestuft, steht auf der Seite aber als `Contradictory`; 3 gedeckte Aussagen | Wert 3 in Stufe 3 (Beiträge und Aussagen) |
| Beitrag 926, Rigaer Straße 94 | 3 gedeckte Aussagen in einem Beitrag, der auf der Seite als `Contradictory` steht | Wert 3 in Stufe 3 (Aussagen) |
| Beitrag 1060, Iran/Schließung | Treffer einer verdi.de-Seite über befristete Arbeitsverträge für die Aussage „Die Schließung erfolgt laut Zeit.de zum dritten Mal …“ | Fehltreffer in Wert 2 |
| Beitrag 735, Frankie Valli | Eine Suche schlug fehl (Aussage „The Four Seasons …“); 5 von 7 Aussagen blieben ohne Beleg | Aussage bleibt ungeprüft statt geprüft |
| Beiträge 1010, 1066, 980 | 7 von 7, 6 von 6 und 5 von 5 Aussagen ohne Beleg | tragen in Stufe 4 keinen Beleg bei |

Die Zeilen zu 1010, 1066 und 980 stammen aus der Reproduktion des Laufs mit `measure_stage3.php --verbose`; die übrigen Fälle stehen im Ergebnis-Kommentar zu #330 beziehungsweise #331.

## Grenzen der Stufe-4-Messung

- **Keine Sprachsteuerung.** Yep sucht mit der Sprache aus den Quelleneinstellungen, der Tavily-Ersatz kann das nicht. 77 der 143 Treffer waren fremdsprachig und für den Wortabgleich unbrauchbar. Die Quote 20,7 % ist deshalb eine Untergrenze.
- **Wortabgleich statt Zitat.** Ein Treffer zählt als Beleg, wenn mindestens 90 % der Kernbegriffe der Aussage im Text stehen, sonst mindestens 60 % der Kernbegriffe und 60 % der Nachbarpaare, dazu alle Zahlen der Aussage. Geprüft wird die Aussage gegen den Artikeltext, nicht das Zitat.
- **Zahlwörter zählen nicht.** Der Zahlenvergleich liest Ziffern; „zwei“ gegen „drei“ fällt nicht auf. Die Quote „falscher Beleg“ ist damit eine Untergrenze.
- **Textgrenze 24000 Zeichen**, wie in `ExternalSearch::MAX_CHARS`. Bei langen Seiten kann der passende Absatz fehlen.
- **`robots.txt` gilt.** 12 Treffer großer deutscher Häuser waren gesperrt; das Plugin würde dort ebenfalls nicht lesen.
- **Kontingent.** Das Tavily-Kontingent der Sandbox ist erschöpft. Ein weiterer Lauf braucht ein höheres Tavily-Limit oder den Yep-Schlüssel (`FC_YEP_KEY`).

## Vorschläge zum Nachschärfen (Stufe 5, #253)

Keine Regeländerung in diesem Paket. Die Vorschläge sind Prüfaufträge für #253, jeweils mit dem Messwert, der sie auslöst.

1. **Aussage-Labels einführen.** Wert 1 steht bei 276 von 276 = 100,0 %, ist aber nur auf Beitragsebene bestätigt. Prüfkriterium: eine Aussage-genaue Quote aus Peters Labels; erst damit lässt sich „korrekt extrahiert“ von „Beitrag bestätigt“ trennen.
2. **Zweitprüfung kalibrieren.** 1 von 5 gedeckten Beiträgen (924) und 6 von 114 gedeckten Aussagen (924, 926) stehen auf der Seite als widersprüchlich. `ClaimStatus::SAMPLE = 10` prüft derzeit 10 % der gedeckten Aussagen nach. Vorschlag: Trefferquote der Zweitprüfung messen und die Quote anheben, solange solche Fälle durchrutschen.
3. **„Nicht belegbar“ nach Ursache trennen.** 58 von 276 = 21,0 % der Aussagen bleiben ohne Beleg; in Stufe 4 hatten 25 der 45 Aussagen ohne Beleg nur fremdsprachige oder gesperrte Treffer. Vorschlag: eigene Zähler für keine Quelle, kein wörtliches Zitat (`Checker::quote_found`, mindestens 8 Zeichen), fremdsprachig und `robots.txt`. Erst diese Trennung zeigt, ob die Regel oder die Datenlage die Lücke verursacht.
4. **Belegsuche mit Yep wiederholen.** 20,7 % Treffer ohne Sprachsteuerung gegen 37,5 %, wenn deutscher Text vorlag; 77 von 143 Treffern waren fremdsprachig. Prüfkriterium: dieselbe Auswertung mit `FC_YEP_KEY`, bevor die Belegsuche als Standard eingeschaltet wird.
5. **Zahlenvergleich auf Zahlwörter ausweiten.** 0 von 12 falschen Belegen, aber der Vergleich liest nur Ziffern. Vorschlag: Zahlwörter normalisieren und die Quote erneut messen; `Conflicts::numeric` liest ebenfalls Ziffern.
6. **Kostenmodell bestätigen.** Geplant waren 1,71 EUR je Lauf (58 Aussagen × 4 Aufrufe × 0,00736 EUR) und höchstens 0,21 EUR je Beitrag; gemessen sind 1,48 EUR je Lauf und höchstens 0,199 EUR je Beitrag. Vorschlag: Deckel 0,50 EUR je Beitrag beibehalten, die Plansumme auf die gemessene Obergrenze plus Reserve setzen und Preis sowie Kursdatum im Protokoll führen.
7. **Trefferbild einheitlich zählen.** 143 Treffer, aber die Kategorien summieren sich auf 164. Vorschlag: je Treffer genau eine Kategorie vergeben und die Summe im Protokoll gegen die Aufrufe prüfen (58 Suchen + 143 Textabrufe = 201).
8. **Suchfehler getrennt ausweisen.** 1 von 58 Suchen schlug fehl (735), die Kosten fielen trotzdem an. Vorschlag: „nicht geprüft“ von „nicht belegbar“ trennen und einen Wiederholungsversuch innerhalb des Deckels prüfen.
9. **Aussagenzahl gegen die Beleglage prüfen.** 1010 mit 7 von 7, 1066 mit 6 von 6 und 980 mit 5 von 5 Aussagen ohne Beleg; `Checker` fordert 3 bis 8 Aussagen und speichert höchstens 8. Vorschlag: die Zahl der Aussagen je Ereignis an die Beleglage koppeln oder Aussagen mit Eigenbeleg Vorrang geben, dann erneut messen.

## Offene Punkte

- Yep-Schlüssel von Peter für einen Lauf der eigentlichen Stufe-4-Suche (Vorschlag 4).
- Tavily-Kontingent der Sandbox ist erschöpft; ohne höheres Limit oder Yep-Schlüssel ist kein weiterer Lauf möglich.
- Aussage-Labels von Peter fehlen (Vorschlag 1).
- Trefferzählung 143 gegen 164 in sich prüfen (Vorschlag 7).
- Stufe 5 (#253) startet nach diesem Bericht; die Vorschläge sind dort zu bewerten, nicht hier umzusetzen.

## Herkunft der Zahlen

| Zahlen | Quelle |
| --- | --- |
| Limits, Status, Werte 1 bis 4 der Stufe 3 | [Ergebnis-Kommentar zu #330](https://github.com/ploeffler/Factchecker/issues/330#issuecomment-7971211814), Lauf 2026-12-22T23:06:51Z |
| Limits, Kosten, Werte 1 bis 3, Trefferbild, Fehlerfälle der Stufe 4 | [Ergebnis-Kommentar zu #331](https://github.com/ploeffler/Factchecker/issues/331#issuecomment-7974170741), Lauf 2026-12-23T00:43:26Z |
| Reproduktion der Stufe 3 einschließlich der Aussagen je Beitrag | `php tests/faktencheck/measure_stage3.php --verbose`, ausgeführt am 2026-12-23 auf denselben Dateien mit denselben SHA-256 |
| Planwerte der Stufe 4 (1,71 EUR je Lauf, 0,21 EUR je Beitrag) | `php tests/faktencheck/measure_stage4.php` im Modelllauf ohne Netzwerk, ausgeführt am 2026-12-23 |

Vergleich zur Messung aus 1.14 (#289): dort lag die Fehlerquote bei 1 von 4 = 25,0 % der gedeckten Beiträge und 6 von 114 = 5,3 % der Aussagen, bei 4 gedeckten Beiträgen. In Stufe 3 sind es 5 gedeckte Beiträge, der Fehlerfall bleibt 924. Die Fehlerquote der Aussagen ist mit 6 von 114 = 5,3 % unverändert.
