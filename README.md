# Factchecker

WordPress-Plugin, das Nachrichten aus beliebig vielen RSS-Feeds und Quellseiten sammelt, zu Ereignissen gruppiert und jedes Ereignis quellenübergreifend mit KI prüft. Optional als fertiges Docker-Image mit vorinstalliertem WordPress.

> Status: in Entwicklung. Sammeln und Gruppieren funktionieren; Prüfung und Veröffentlichung folgen.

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
