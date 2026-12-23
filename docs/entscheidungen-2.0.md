# Entscheidungen für 2.0 (Stand 23.12.2026)

Dieses Dokument hält die Entscheidungen fest, die in Release 1.19 für 2.0 getroffen wurden (Paket P19-13 aus [#424](https://github.com/ploeffler/Factchecker/issues/424)). Es beschreibt keinen 2.0-Code. In diesem Paket entstehen nur dieses Dokument und die CAP-Testfixtures unter `tests/fixtures/cap/`.

Grundlage sind die Issues [#84](https://github.com/ploeffler/Factchecker/issues/84) (Lizenz und Pro), [#150](https://github.com/ploeffler/Factchecker/issues/150) (Quellen je Ressort), [#175](https://github.com/ploeffler/Factchecker/issues/175) (Quellformate jenseits RSS) und [#178](https://github.com/ploeffler/Factchecker/issues/178) (CAP-Adapter).

## 1. Lizenz und Pro-Version (#84, D1)

Entschieden:

- **Pro ab 2.0.** 1.19 und alle früheren Releases bleiben ohne Pro-Code. Für 2.0 werden in 1.19 nur Entscheidungen und Testfixtures festgehalten.
- **Fremdanbieter statt eigenem Lizenzdienst.** Der Vertrieb läuft über einen Fremdanbieter (Empfehlung Freemius), nicht über einen eigenen Lizenzserver. Für die Lizenzprüfung wird kein Zugriffstoken im Plugin, im Repo oder in Logs gespeichert.
- **Free bleibt voll funktionsfähig.** Pro liefert ausschließlich zusätzliche Funktionen. Im Free-Code gibt es keine gesperrten Funktionen und keine künstlichen Grenzen (wordpress.org-Richtlinie Nr. 5, Trialware).
- **Free bekommt nur Filter-Hooks** als Erweiterungspunkte, damit Pro später andocken kann, ohne den Free-Code umzubauen.
- **Kein Pro-Code im öffentlichen Repo.** Pro-Code liegt in einem privaten Repo. Der Release baut aus derselben Codebasis einen Free-Build ohne Pro-Dateien und einen Premium-Build mit Pro-Code.
- **Docker-Vollredaktion enthält Pro** und wird deshalb nur privat verteilt.
- **Schlüssel** liegen nur verschlüsselt in der Datenbank. Sie erscheinen nie in Code, Repo, Logs, Fehlermeldungen oder Exporten. Eine Lizenzprüfung nach außen sendet erst nach Eingabe eines Schlüssels (Einwilligung, wordpress.org-Richtlinie Nr. 7).

Offen vor dem Bau von Pro (nicht Teil von 1.19):

- Verbindliche Anbieterwahl und Vertrag: Wer ist Verkäufer, wer führt die Umsatzsteuer ab?
- Preismodell und Aktivierungslimit je Schlüssel.
- Verhalten nach Ablauf: Pro-Funktionen ruhig abschalten oder weiterlaufen lassen und nur Updates stoppen?
- Wortlaut der Opt-in-Abfrage sowie der Hinweis in `readme.txt` und in der Datenschutzerklärung.

Diese Punkte stehen in [#84](https://github.com/ploeffler/Factchecker/issues/84). Der Pro-Hinweis im Plugin ([#375](https://github.com/ploeffler/Factchecker/issues/375), P19-12) wartet auf die Entscheidung D1.

## 2. Quellen je Ressort (#150)

Entschieden (Peter, 20.12.2026):

- **Mehrfach-Zuordnung nur in Pro.** Eine Quelle gehört in Free weiterhin zu genau einem festen Ressort. Mehrere Ressorts je Quelle, Rollen und Sperrlisten gibt es nur in Pro.
- **Sperre ist hart, Gewichte sind weich.** „Quelle nie in Ressort X“ verhindert, dass Artikel dort als Beleg zählen. Gewichte beeinflussen Hinweise, Reihenfolge und Mischung, aber nicht die Gesamtbewertung.
- **Neue Quellen von Ressortleitern bleiben inaktiv**, bis ein Administrator sie freigibt.
- **Startseiten-Limits je Ressort** gehören nach Pro (Release 2.0). Free bleibt bei globalen Werten und der Überschreibung je Quelle ([#143](https://github.com/ploeffler/Factchecker/issues/143)).

Reihenfolge in 2.0:

1. Quellenset je Ressort, Aktivieren/Sperren und Gewichte.
2. Limits je Ressort und Ressortleiter-Verwaltung mit Freigabe neuer Quellen.
3. Ressort-Auswertung mit Lückenwarnung und Wochenmail (hängt an [#116](https://github.com/ploeffler/Factchecker/issues/116)).

Offen vor dem Bau:

- Die im Konzept genannten Free-Hooks (`factchecker_section_hints`, `factchecker_source_counts_in_section`, `factchecker_source_weight`, `factchecker_section_limit`, `factchecker_manage_source`) sind noch nicht vollständig vorhanden. Stand 1.18 gibt es nur `factchecker_section_limit`. Die übrigen Hooks gehören in den Free-Code, bevor Pro sie nutzt; in 1.19 werden sie nicht gebaut.
- Mindestzahl Medien je Ressort: Die Beleg-Zählung (`publisher_count`) läuft heute global in der Datenbank-Abfrage. Vor dem Bau ist zu klären, ob die Ressortentscheidung vor oder nach dem Zählen greift.

## 3. CAP-Alarme (#175, #178)

Entschieden (Peter, 21.12.2026):

- **Umfang 2.0:** CAP plus feste JSON-Vorlagen für NINA/MoWaS und DWD. Einen freien JSON-Mapping-Editor gibt es später.
- **Darstellung:** Ticker plus kurzlebiger Beitrag, der nach `expires` ausgeblendet wird.
- **Eilmeldung ab `Severe` und `Extreme`**, je Quelle einstellbar. `Minor` und `Moderate` lösen keine Eilmeldung aus.
- **CAP ist frei**, die JSON-Vorlagen gehören zu Pro.
- **Regionsfilter erst später.** In 2.0 wird nur nach Land und Quelle gefiltert.

Vorgaben aus [#178](https://github.com/ploeffler/Factchecker/issues/178) für den späteren Bau:

- Neuer Quellentyp `cap` mit Adapter-Register (`Fetch\Adapters`) für CAP-XML und Atom-Feeds mit CAP-Links.
- Normalisierung auf die vorhandene Artikelzeile. `uid` aus CAP-`identifier` plus `sent`; `Update` ersetzt die Meldung, `Cancel` beendet sie.
- Schweregrad ab `Severe`/`Extreme` wird Eilmeldung, Ablauf über `expires`.
- Abrufintervall 5 Minuten, Limits nach [#143](https://github.com/ploeffler/Factchecker/issues/143).
- Export/Import ([#59](https://github.com/ploeffler/Factchecker/issues/59)) kennt den neuen Typ; Texte auf Englisch mit `__()`.
- Abnahme des Adapters: Tests mit echten CAP-Beispielen, ohne Live-Aufrufe. Die synthetischen Fixtures aus P19-13 ersetzen diese Abnahme nicht; echte Mitschnitte kommen beim Bau des Adapters dazu.

## 4. Testfixtures für CAP

Die Fixtures liegen unter `tests/fixtures/cap/`. Sie sind statische, synthetische CAP-1.2-Beispiele im Aufbau von Meteoalarm, AEMET und Alertswiss. Es sind keine Mitschnitte echter Warnungen und keine Live-Abrufe. Die Manifestdatei `manifest.json` hält je Fixture die CAP-Felder und die erwartete Wirkung fest (uid aus `identifier` plus `sent`, Eilmeldung ab `Severe`/`Extreme`, Referenzkette bei `Update`/`Cancel`), damit der Adapter aus #178 später ohne Netzaufruf dagegen getestet werden kann. Echte Mitschnitte lassen sich beim Bau des Adapters ergänzen, ohne die Struktur des Manifests zu ändern.

Abgedeckt sind:

- Einzelmeldung mit mehreren Sprachen (`info` je Sprache).
- Schweregrade `Extreme`, `Severe`, `Moderate`.
- `Update` und `Cancel` mit `references` auf dieselbe Meldung.
- Atom-Feed mit CAP-Link und Eintrag ohne CAP-Link.
- Gebiet als Text, Polygon und Geocode.

Der Test `tests/unit/CapFixturesTest.php` prüft die Fixtures gegen das Manifest. Er liest nur lokale Dateien und macht keine HTTP-, KI- oder Live-Aufrufe. Schlüssel, Token und Zugangsdaten kommen in den Fixtures nicht vor.
