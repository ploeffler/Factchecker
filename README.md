# Factchecker

WordPress-Plugin, das Nachrichten aus beliebig vielen RSS-Feeds und Quellseiten sammelt, zu Ereignissen gruppiert und jedes Ereignis quellenübergreifend mit KI prüft. Optional als fertiges Docker-Image mit vorinstalliertem WordPress.

> Status: Konzeptphase. Die Ereignis-Gruppierung wird aus [PersonalNewsHost](https://github.com/ploeffler/PersonalNewsHost) nach PHP portiert.

Die Bewertung ist eine automatische Konsistenz- und Belegprüfung über die gesammelten Quellen, keine unabhängige Wahrheitsfeststellung.

Lizenz: GPL-3.0-or-later

## Schnellstart mit Docker

```bash
cp .env.example .env   # Passwörter und KI-Schlüssel eintragen
docker compose up -d   # WordPress auf http://localhost:8080, Plugin aktiv
docker compose --profile local-ai up -d   # optional mit lokalem Sprachmodell (Ollama)
```

Der Dienst `cron` stößt alle `FACTCHECKER_INTERVAL_MINUTES` Minuten einen Lauf an.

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
