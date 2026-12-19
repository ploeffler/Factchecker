# Factchecker

WordPress-Plugin, das Nachrichten aus beliebig vielen RSS-Feeds und Quellseiten sammelt, zu Ereignissen gruppiert und jedes Ereignis quellenübergreifend mit KI prüft. Optional als fertiges Docker-Image mit vorinstalliertem WordPress.

> Status: in Entwicklung. Sammeln, Gruppieren und Prüfen funktionieren; Veröffentlichung als Beiträge folgt.

Die Bewertung ist eine automatische Konsistenz- und Belegprüfung über die gesammelten Quellen, keine unabhängige Wahrheitsfeststellung.

Lizenz: GPL-3.0-or-later

## Schnellstart mit Docker

```bash
cp .env.example .env   # Passwörter und KI-Schlüssel eintragen
docker compose up -d   # WordPress auf http://localhost:8080, Plugin aktiv, Ollama mit kleinem Modell
```

Der Stack enthält Ollama und lädt beim ersten Start ein kleines Sprachmodell (`OLLAMA_MODEL`, Standard `qwen3.5:4b`, etwa 3,5 GB). Die KI-Prüfung läuft damit lokal ohne API-Kosten. Wer lieber die Claude-API oder einen anderen Anbieter nutzt, ändert `FACTCHECKER_AI_PROVIDER` in `.env`.

Der Dienst `cron` stößt alle `FACTCHECKER_INTERVAL_MINUTES` Minuten einen Lauf an.

## Quellen und Gruppierung

- **Quellen** (Menü Factchecker › Quellen): beliebig viele Feeds, je mit Abrufintervall, optionalem Laden des Artikeltexts und überprüfbaren Angaben (Eigentümer, Finanzierung, Gattung, Land, Presserat) statt einer Links/Rechts-Einordnung.
- **Import** (Factchecker › Quellen importieren): OPML-Datei aus einem Feedreader oder eine Liste von Adressen. Bei normalen Webseiten wird der angekündigte Feed (`<link rel="alternate">`) gesucht.
- **Abruf**: fällige Feeds in Stapeln, Duplikate über eine normalisierte URL (ohne `utm_*`, `ref`, `fbclid`), geänderte Überschriften werden nachgeführt. Artikeltexte nur von öffentlichen Seiten derselben Website; Consent-, Login- und Paywall-Seiten werden erkannt und übersprungen.
- **Gruppierung** (Factchecker › Ereignisse): regelbasierter Abgleich der Überschriften aus [PersonalNewsHost](https://github.com/ploeffler/PersonalNewsHost), nach PHP portiert. Grenzfälle (zwei gemeinsame Wortstämme, höchstens 6 Stunden auseinander, verschiedene Medien) entscheidet das eingestellte Sprachmodell, in beiden Reihenfolgen gefragt; nur ein übereinstimmendes „ja“ zählt. Verschiedene Orte halten Meldungen immer getrennt.

## Prüfung

- **Vorprüfung ohne KI:** abweichende Zahlen von Verletzten oder Toten, Sätze, die sich nur durch eine Verneinung oder ein „möglicherweise“ unterscheiden, und nahezu gleichlautende Texte (übernommene Agenturmeldungen zählen als eine Quelle).
- **KI-Abgleich:** Das Sprachmodell nennt 3 bis 8 Kernaussagen und für jede Quelle, ob sie die Aussage stützt, ihr widerspricht oder sie nicht erwähnt, jeweils mit wörtlichem Zitat. Jedes Zitat wird gegen den gespeicherten Text geprüft. Stimmt eines nicht, gibt es einen Korrekturlauf; danach wird das Ereignis zurückgestellt.
- **Bewertung je Aussage und Ereignis:** Mehrfach belegt, Amtlich bestätigt, Einzelquelle, Widersprüchlich, Nicht prüfbar.
- **Gesicherte Quellen:** Administratoren können Quellen wie Polizei oder Behörden mit Begründung als „gesichert“ einstufen (mit Änderungsprotokoll). Was eine gesicherte Quelle bestätigt, gilt als belegt; Widerspruch anderer Medien wird markiert. Ereignisse mit gesicherter Quelle werden auch mit nur einem Medium geprüft.
- **Kostenbremse:** geprüft wird ab 2 Medien (einstellbar), erneut nur bei neuen Meldungen, mit Grenzen je Lauf und je 24 Stunden.

## Veröffentlichung

Aus Ereignissen werden WordPress-Beiträge: Titel ist die Schlagzeile, der Text enthält Zusammenfassung, Bewertung, die geprüften Aussagen mit wörtlichen Belegen, die Abdeckung (Medien, unabhängige Texte, gesicherte Quellen, Eigentümer, Länder) und die Quellenliste. Ein Beitrag entsteht ab der eingestellten Zahl an Medien (Standard 2), amtlich bestätigte Ereignisse immer.

- **Modus:** erst nach der KI-Prüfung (Standard), sofort mit nachgetragener Prüfung, oder als Entwurf für die Redaktion.
- **Kategorien:** Alle Ressorts liegen unter einer Mutterkategorie (Standard „Nachrichten“). Die KI ordnet jedes Ereignis einem der eingestellten Ressorts zu und vergibt bis zu 8 Schlagwörter. Bewertung und Länder werden als eigene Taxonomien (`bewertung`, `land`) gesetzt.
- **Aktualisieren:** Kommen neue Meldungen dazu, wird der Beitrag neu geschrieben. Wurde er von Hand bearbeitet, bleibt er unangetastet. Ist der Beitrag älter als 24 Stunden, entsteht stattdessen ein Folgebeitrag mit Link „Fortsetzung von“.

## Auslöser für Läufe

- Externer Cron: `GET /wp-json/factchecker/v1/run?key=…` oder `wp factchecker run`
- Seitenaufrufe im Frontend oder Backend starten einen fälligen Lauf im Hintergrund (abschaltbar)
- Schaltfläche im Backend

## Updates

Das Plugin prüft die neueste Release dieses Repos und bietet sie im WordPress-Update-Dialog an, auch als automatisches Update. Eine Release entsteht durch einen Tag `vX.Y.Z`; der Workflow baut `factchecker.zip` und das Docker-Image `ghcr.io/ploeffler/factchecker`.

## Entwicklung

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpcs
```
