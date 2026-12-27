# Cross-Source Fact Check

Kurz „Factchecker“. Plugin-Slug `cross-source-fact-check`.

WordPress-Plugin, das Nachrichten aus beliebig vielen RSS-Feeds und Quellseiten sammelt, zu Ereignissen gruppiert und jedes Ereignis quellenübergreifend mit KI prüft. Optional als fertiges Docker-Image mit vorinstalliertem WordPress.

> Status: in Entwicklung bis 1.0. Sammeln, Gruppieren, Prüfen, Veröffentlichen und Eilmeldungen funktionieren.

Die Bewertung ist eine automatische Konsistenz- und Belegprüfung über die gesammelten Quellen, keine unabhängige Wahrheitsfeststellung.

Lizenz: GPL-3.0-or-later

## Schnellstart mit Docker

```bash
cp .env.example .env   # Passwörter und KI-Schlüssel eintragen
docker compose up -d   # WordPress auf https://localhost, Plugin aktiv, Ollama mit kleinem Modell
```

Der Stack enthält Ollama und lädt beim ersten Start ein kleines Sprachmodell (`OLLAMA_MODEL`, Standard `qwen3.5:4b`, etwa 3,5 GB). Die KI-Prüfung läuft damit lokal ohne API-Kosten. Wer lieber die Claude-API oder einen anderen Anbieter nutzt, ändert `FACTCHECKER_AI_PROVIDER` in `.env`.

Der Dienst `cron` stößt alle `FACTCHECKER_INTERVAL_MINUTES` Minuten einen Lauf an und führt jede Minute die fälligen WordPress-Cronjobs aus (WP-Cron per Seitenaufruf ist im Stack abgeschaltet).

### HTTPS mit Caddy

Vor WordPress steht Caddy und ist der einzige Dienst mit offenen Ports (`HTTP_PORT`, `HTTPS_PORT`, Standard 80 und 443). Aufrufe über HTTP werden auf HTTPS umgeleitet. Es gibt drei Betriebsarten, eingestellt in `.env`:

1. **Lokal (Standard):** `FACTCHECKER_DOMAIN` bleibt leer. Caddy stellt mit seiner eigenen Zertifizierungsstelle ein Zertifikat für `localhost` aus (weitere Namen in `FACTCHECKER_LOCAL_NAMES`, z. B. `localhost, factchecker.lan`). Damit der Browser nicht warnt, das Wurzelzertifikat exportieren und als vertrauenswürdig eintragen:
   ```bash
   docker compose cp caddy:/data/caddy/pki/authorities/local/root.crt ./caddy-root.crt
   ```
   Linux: `sudo cp caddy-root.crt /usr/local/share/ca-certificates/ && sudo update-ca-certificates`; Firefox: Einstellungen › Zertifikate › Importieren; macOS: Schlüsselbundverwaltung, „Immer vertrauen“; Windows: `certutil -addstore -f ROOT caddy-root.crt`.
2. **Eigene Domain, öffentlich erreichbar:** `FACTCHECKER_DOMAIN=news.example.org`, `FACTCHECKER_ACME_EMAIL` und `WP_URL=https://news.example.org` setzen. Let's Encrypt prüft über Port 80 und 443 (HTTP-Challenge), die Ports müssen also aus dem Internet erreichbar sein.
3. **Eigene Domain ohne öffentliche Erreichbarkeit:** zusätzlich `FACTCHECKER_ACME_DNS` setzen (DNS-Challenge). Unterstützt werden `cloudflare`, `hetzner` und `desec` mit `FACTCHECKER_ACME_DNS_TOKEN` sowie `inwx` mit `FACTCHECKER_ACME_DNS_USER`, `FACTCHECKER_ACME_DNS_PASSWORD` und optional `FACTCHECKER_ACME_DNS_SECRET` (Zwei-Faktor-Geheimnis). Das Caddy-Image `ghcr.io/ploeffler/factchecker-caddy` enthält diese Module.

Zertifikate liegen im Volume `caddy_data` und überstehen Neustarts. WordPress erkennt HTTPS über den Header `X-Forwarded-Proto`; `WP_HOME` und `WP_SITEURL` kommen aus `WP_URL`.

### Portainer

Für Portainer gibt es [`docker/portainer/docker-compose.yml`](docker/portainer/docker-compose.yml). Sie braucht keinen Build und keine Dateien, alle Images kommen fertig aus der Registry. In Portainer unter Stacks › Add stack › Web editor den Inhalt einfügen und unter „Environment variables“ mindestens `WP_ADMIN_PASSWORD` und `DB_PASSWORD` eintragen. Alle anderen Variablen aus `.env.example` sind optional und haben dieselben Standardwerte. `FACTCHECKER_TAG` wählt die Image-Version: `latest` (Standard, letzte Release mit zweistelliger Version) oder eine feste Version wie `v1.8`. Docker-Images gibt es nur für Releases mit zweistelliger Version (x.y, zum Beispiel 1.8 oder 2.0), nicht für Patch-Releases (x.y.z) und nicht für jeden Stand von `main`.

## Quellen und Gruppierung

- **Quellen** (Menü Factchecker › Quellen): beliebig viele Feeds, je mit Abrufintervall, optionalem Laden des Artikeltexts und überprüfbaren Angaben (Eigentümer, Finanzierung, Gattung, Land, Presserat) statt einer Links/Rechts-Einordnung.
- **Import** (Factchecker › Quellen importieren): OPML-Datei aus einem Feedreader oder eine Liste von Adressen. Bei normalen Webseiten wird der angekündigte Feed (`<link rel="alternate">`) gesucht.
- **Quellen ohne Feed:** Findet der Import keinen Feed, probiert er bekannte Feed-Pfade (`/feed`, `/rss`, `/atom.xml`, `/index.xml` …) und danach Sitemaps (Eintrag in `robots.txt`, `news-sitemap.xml`, `sitemap.xml`). Für alles andere gibt es unter Import / export den Abschnitt „Quelle ohne Feed“ mit **Vorschau**, welche Artikel geholt würden: Typ *Sitemap* (News-Sitemaps liefern Titel und Datum) oder *Links einer Webseite* mit Auswahlregeln je Quelle (`pattern:`, `exclude:`, `selector:`, `min_title:`; Navigation, Kopf, Fuß und Seitenleisten werden ausgeschlossen). Artikelseiten werden nur übernommen, wenn sie sich als Artikel ausweisen (`og:type=article` oder JSON-LD `NewsArticle`); Datum und Text kommen aus der Seite. Jeder Abruf prüft `robots.txt`, beachtet Crawl-Delay, bleibt auf der Website und läuft höchstens stündlich; Paywalls, Consent- und TDM-Regeln wie oben. Mit JavaScript aufgebaute Seiten werden nicht unterstützt und das wird gemeldet. Optional und nur mit eigenem Schlüssel (Einstellungen › Filter, mit Tageslimit, ohne Schlüssel aus): **Yep** für die Nachrichtensuche (Quellentyp *Nachrichtensuche*) und **Tavily** für Artikeltext und Link-Findung, wenn der eigene Abruf scheitert. Schlüssel liegen nur in der Datenbank deiner Installation.
- **Abruf**: fällige Feeds in Stapeln, Duplikate über eine normalisierte URL (ohne `utm_*`, `ref`, `fbclid`), geänderte Überschriften werden nachgeführt. Artikeltexte nur von öffentlichen Seiten derselben Website; Consent-, Login- und Paywall-Seiten werden erkannt und übersprungen.
- **Paywall-Quellen:** Jeder Artikel hat eine Stufe: Volltext, nur Anreißer oder nur Metadaten. Die Stufe steht in der Quellenverwaltung (Zähler der letzten Artikel), im Prüfauftrag an die KI und im Beitrag („Grundlage der Prüfung“). Bei erkannter Paywall dienen Open Graph, schema.org und Meta-Beschreibung als Anreißer. Vor dem Seitenabruf wird `robots.txt` geprüft; gesperrte Seiten und Seiten mit TDM-Vorbehalt (`tdm-reservation`, § 44b UrhG) werden nicht genutzt. **Paywalls werden nicht umgangen:** kein Googlebot-Auftreten, keine Referer-Tricks, kein Abruf über Archivdienste. Lizenzierter Volltext über eine eigene Schnittstelle ist nicht Teil dieser Version.
- **Gruppierung** (Factchecker › Ereignisse): regelbasierter Abgleich der Überschriften aus [PersonalNewsHost](https://github.com/ploeffler/PersonalNewsHost), nach PHP portiert. Grenzfälle (zwei gemeinsame Wortstämme, höchstens 6 Stunden auseinander, verschiedene Medien) entscheidet das eingestellte Sprachmodell, in beiden Reihenfolgen gefragt; nur ein übereinstimmendes „ja“ zählt. Verschiedene Orte halten Meldungen immer getrennt.

## Prüfung

- **Vorprüfung ohne KI:** abweichende Zahlen von Verletzten oder Toten, Sätze, die sich nur durch eine Verneinung oder ein „möglicherweise“ unterscheiden, und nahezu gleichlautende Texte (übernommene Agenturmeldungen zählen als eine Quelle).
- **KI-Abgleich:** Das Sprachmodell nennt 3 bis 8 Kernaussagen und für jede Quelle, ob sie die Aussage stützt, ihr widerspricht oder sie nicht erwähnt, jeweils mit wörtlichem Zitat. Jedes Zitat wird gegen den gespeicherten Text geprüft. Stimmt eines nicht, gibt es einen Korrekturlauf; danach wird das Ereignis zurückgestellt.
- **Bewertung je Aussage und Ereignis:** Mehrfach belegt, Amtlich bestätigt, Einzelquelle, Widersprüchlich, Nicht prüfbar.
- **Gesicherte Quellen:** Administratoren können Quellen wie Polizei oder Behörden mit Begründung als „gesichert“ einstufen (mit Änderungsprotokoll). Was eine gesicherte Quelle bestätigt, gilt als belegt; Widerspruch anderer Medien wird markiert. Ereignisse mit gesicherter Quelle werden auch mit nur einem Medium geprüft.
- **Kostenbremse:** geprüft wird ab 2 Medien (einstellbar), erneut nur bei neuen Meldungen, mit Grenzen je Lauf und je 24 Stunden.

- **Strengere Bewertung (1.8):** „Bestätigt von mehreren Medien“ gilt erst bei mindestens zwei unabhängigen Medien mit Volltext. Teaser und reine Metadaten zählen nicht als Bestätigung und werden im Beitrag gekennzeichnet („Nur Teaser ausgewertet“). Berichte mit gemeinsamer Vorlage (ähnlicher Anfang, gleiche Zahlen und Namen, Agenturkennung) zählen als eine Quelle; ein Prüfmodus in den Einstellungen zeigt die Ähnlichkeitswerte je Medienpaar, die Schwellen sind einstellbar. Die Agenturliste und die Entsprechungstabelle der Ressorts sind Startwerte.
- **Quellenbewertung messen (1.17.1):** `wp factchecker sources-quality tests/faktencheck/ergebnis.json` rechnet je Quelle eine Trefferquote gegen die bestätigten Hand-Labels des Testsets, getrennt nach gedeckt, teilweise und nicht belegbar, und speichert das Ergebnis für den Reiter „Source reliability (test set)“ auf der Statistik-Seite. Die Zuverlässigkeit (normal oder secured) kommt aus den Quellen der Seite; mit `--reliability=datei.json` lässt sie sich von außen vorgeben. Eine Trefferquote erscheint erst ab 20 bestätigten Aussagen je Quelle (`--min`). Der Lauf kostet 0 € und braucht keinen Anbieter-Schlüssel; die Obergrenze liegt bei 10 € je Lauf. Für einen Lauf per Cron: `php tests/faktencheck/measure.php` (50 Beiträge, 0 KI-Aufrufe).

## Verbindungen

Alle Dienste, mit denen das Plugin spricht, stehen unter Factchecker › Connections (früher „AI provider“, die alte Adresse leitet um): KI-Anbieter als Reiter (Ollama, Anthropic, OpenAI, OpenAI-kompatibel, OpenHands), Bilddienste (fal.ai, OpenAI Images) sowie Such- und Abrufdienste (Yep, Tavily, Apify). Je Verbindung gibt es eine kostenlose Statusprüfung (Erreichbarkeit, Schlüssel, Konto, Antwortzeit, Verbrauch in Prozent, unlimitiert, kostenlos oder „nicht abfragbar“ mit eigenem Zähler), den letzten Fehler im Klartext, eine Reihenfolge (Hauptanbieter, dann Rückfälle) und ein Limit.

- **Ohne Limit läuft kein kostenpflichtiger Dienst.** Das Limit ist eine Anzahl pro Tag, ein Betrag pro Tag oder beides. Beträge werden in der Währung des Seitenstandorts angezeigt, andere Währungen sind wählbar; der Kurs ist einstellbar und es gibt keinen Live-Abruf, die Beträge sind Näherungen. Anbieter rechnen in US-Dollar ab.
- **Update von 1.6:** Deine bisherigen Einstellungen werden einmalig übernommen und bleiben in der Datenbank stehen. Die bisher aktive bezahlte KI-Verbindung bekommt ein Übernahmelimit von 200 Aufrufen pro Tag (markiert „bitte prüfen“; ändern oder per Filter `factchecker_adopted_call_limit` setzen). Yep, Tavily und KI-Bilder behalten ihre bisherigen Tageslimits (50, 50, 5).
- **Apify** (optional, aus): Artikeltext über den Actor Website Content Crawler, wenn der eigene Abruf scheitert; API-Token (Bearer), Kostendeckel je Lauf, `robots.txt` wird vorher geprüft. OAuth gibt es im Plugin nicht (ein Konzept für 1.8 ist offen).
- **Werkzeuge (MCP)** für Anthropic und OpenHands (optional, aus): Server-Adresse, Bearer-Token, Erlaubnisliste, Tageslimit. Funde aus Werkzeugen sind nur Hinweise; Belege gelten nur aus Texten, die das Plugin selbst gespeichert hat. Der Live-Test mit allen Anbietern steht noch aus (`tests/live/mcp-pruefstand.php`, braucht eigene Schlüssel).
- **Reiter (1.8):** Die Seite hat Reiter für die Übersicht, je einen KI-Anbieter, Bilder, Nachrichtensuche, Seitentext und Währung. Der Anthropic-Check erkennt den Schlüsseltyp (Admin-Schlüssel werden abgewiesen), zeigt Modelle, Ablaufdaten und lesend den Zugriff auf Managed Agents; der Anbieter-Check zeigt die verknüpften Connectors (MCP). OpenHands wartet geduldiger: Startzeit und Leerlaufzeit sind einstellbar, die Antwort wird überwacht statt abgebrochen.
- **Anzeige-Instanz (1.8, erster Schritt):** Ein Verbindungstyp „Anzeige“ überträgt Beiträge, Ressorts, Bilder und Löschungen per REST (Anwendungspasswort, nur HTTPS) mit Warteschlange und Wiederholung auf ein anderes WordPress. Standardmäßig aus; Pull, Abgleich und Aufräumpläne gibt es seit 1.9; die Übersetzungs-Verknüpfung (#77) folgt in 1.10.
- **Titel und Darstellung (1.8.2):** Titel werden nicht mehr mit „…“ gekürzt: die KI liefert einen Kurztitel und einen ausführlichen Satz, der Auszug und Lead des Beitrags ist (Einstellung „Title length“, Standard 90). Die Darstellungsform der Beiträge ist wählbar (heutige Mischung, A, B, C, mit Vorschau). Fünf Bausteine für die Seitenspalte der Einzelansicht (Bewertung, Quellen, Basis, Prüfstand, Themen) gibt es als Widget, Block und Shortcode. „Check key and rights“ gilt jetzt auch für OpenAI und OpenHands.

## Veröffentlichung

Aus Ereignissen werden WordPress-Beiträge: Titel ist die Schlagzeile, der Text enthält Zusammenfassung, Bewertung, die geprüften Aussagen mit wörtlichen Belegen, die Abdeckung (Medien, unabhängige Texte, gesicherte Quellen, Eigentümer, Länder) und die Quellenliste. Ein Beitrag entsteht ab der eingestellten Zahl an Medien (Standard 2), amtlich bestätigte Ereignisse immer.

- **Modus:** erst nach der KI-Prüfung (Standard), sofort mit nachgetragener Prüfung, oder als Entwurf für die Redaktion.
- **Kategorien:** Alle Ressorts liegen unter einer Mutterkategorie (Standard „Nachrichten“). Die KI ordnet jedes Ereignis einem der eingestellten Ressorts zu und vergibt bis zu 8 Schlagwörter. Bewertung und Länder werden als eigene Taxonomien (`bewertung`, `land`) gesetzt.
- **Aktualisieren:** Kommen neue Meldungen dazu, wird der Beitrag neu geschrieben. Wurde er von Hand bearbeitet, bleibt er unangetastet. Ist der Beitrag älter als 24 Stunden, entsteht stattdessen ein Folgebeitrag mit Link „Fortsetzung von“.
- **Beitragslänge:** Unter Einstellungen › Beiträge wählst du eine Stufe: kurz (nur Zusammenfassung, Standard), mittel (Zusammenfassung plus Text von etwa 180 Wörtern) oder ausführlich (etwa 450 Wörter). Die Stufe gilt global und lässt sich je Sprache überschreiben (`en=long`). Die Wortzahl ist nur eine Vorgabe an die KI. Die KI liefert Zusammenfassung (Beitragsauszug) und Fließtext in einem Auftrag; der Text darf nur Aussagen aus den Quellen enthalten und nennt sie mit [Q1], [Q2] …. Verweise auf nicht vorhandene Quellen werden entfernt. Die Zusammenfassung steht zusätzlich im Meta-Feld `_fc_summary`.
- **Beitragsbilder:** Standard ist das Bild einer Quelle (Feed-Vorschaubild oder `og:image`, nur https, bevorzugt gesicherte Quellen) mit Bildnachweis unter dem Bild; je Quelle abschaltbar, weil das Urheberrecht beim Inhaber bleibt. Hat keine Quelle ein Bild, erzeugt das Plugin als Rückfall ein möglichst realitätsnahes KI-Bild über eine Bildverbindung (fal.ai mit FLUX schnell oder OpenAI `gpt-image-1`, ein Hauptanbieter plus Rückfall, Limit pro Tag unter Verbindungen; ohne Bildverbindung mit Schlüssel und Limit entfällt der Rückfall und ein eingestelltes Standardbild greift). KI-Bilder sind im Alternativtext, in der Bildunterschrift und in den Metadaten (`_fc_image = ai`) als KI-generiert gekennzeichnet; der Prompt verbietet erkennbare reale Personen und das Nachstellen realer Ereignisse. Ein von Hand gesetztes Beitragsbild wird nie ersetzt, erzeugte Bilder werden mit dem Beitrag gelöscht. Das Bild erscheint auch im ClaimReview-Markup.

## Anzeige für Besucher

- **Beitrag als Prüfprotokoll:** Übersicht (Gesamtbewertung, Aussagen je Bewertung, Medien und unabhängige Texte, gesicherte Quellen und Länder), Hinweis auf uneinheitliche Angaben, Belegmatrix (Aussage mal Quelle: ✓ stützt, ✕ widerspricht, – erwähnt es nicht; gesicherte Quellen zuerst, ab der siebten Quelle zusammengefasst), aufklappbare Zitate je Aussage, Abdeckungsbalken nach Gattung und Land und eine Tabelle „Wer berichtet“ mit Eigentümer, Finanzierung, Gattung, Land und erstem Bericht.
- **Neu in 1.11:** Reset für Testsysteme, KI-Zuordnung bestehender Beiträge zu Schwerpunkten, Menü „Laufende Schwerpunkte“, Reparatur fehlender Beitragsbilder, mitgelieferte Quellenlisten (Behörden, Agenturen, Alarm-Feeds), Rumänisch und Bulgarisch, Übersetzungs-Verknüpfung der Anzeige-Instanz. **Nicht live getestet.**
- **Neu in 1.10:** Connectoren (MCP) für alle KI-Anbieter (Apify, Tavily, Yep, fal.ai; Gesamtlimit, Werkzeug-Schleife für Ollama und OpenAI-kompatibel, Beschaffung über Connectoren, direkte Verbindungen als „Ersatz“), OAuth-Anmeldung, Auswertungen W3, W4, W7, Fix doppelter Beiträge samt Aufräumaufgabe, Niederländisch und Portugiesisch. **Noch nicht live getestet; die Anzeige-Instanz ist ungeprüft (Test später im Docker-Container).**
- **Neu in 1.9:** Ticker, Top-Schlagwörter (`[factchecker_keywords]`), Begrenzung auf der Startseite und Quellen-Archiv (`per_source`, `per_ressort`, `mix`), Freigabe je Ressort, Schwerpunktthemen (`[factchecker_focus]`, `[factchecker_focus_running]`), Verwandte Berichte (`[factchecker_related]`), Quellenstatistik, Seite „So funktioniert es“ (`[factchecker_how]`), OpenAI-MCP mit Kostenlimit. Die Rechte-Tabelle liegt im Tab „Rechte & Seiten“. **Noch nicht live getestet**; A/B-Modellvergleich steht aus.
- **Ereignisliste:** Block „Geprüfte Ereignisse“, Widget und Shortcode `[factchecker_events count="10" filters="1"]` mit Bewertung, belegten Aussagen, Medien und Zeit. Besucher filtern nach Ressort, Bewertung und Land; feste Filter gehen mit `ressort`, `rating` und `country` (Slugs). In schmalen Spalten wird aus der Tabelle eine kompakte Liste.
- **Gestaltung:** Schrift und Textfarbe kommen vom Theme, alle Farben sind CSS-Variablen (`--fc-supports`, `--fc-contradicts`, `--fc-multiple` …), die ein Theme überschreiben kann. Dunkelmodus über `prefers-color-scheme` und die Klasse `is-dark-theme`. Bewertungen tragen immer Symbol und Text, nicht nur Farbe.

## Eilmeldungen

Nach dem Gruppieren prüft das Plugin, ob ein Ereignis eine Eilmeldung ist (Regeln aus PersonalNewsHost):

- **Kennzeichnung:** „Eilmeldung“, „Breaking“, „Eil“ oder „+++“ in einer Überschrift, oder die Meldung kommt aus einer Quelle, die als Eil-Feed markiert ist. Eine Quelle genügt.
- **Schwere:** Tote, Anschlag, Explosion, Erdbeben, Evakuierung u. Ä. (nicht bei Tieren), ab 2 Medien innerhalb von 3 Stunden.
- **Spitzenamt:** Rücktritt, Festnahme oder Tod in einem hohen Amt, ab 2 Medien.
- **Regionalbezug:** Ein dringendes Ereignis (Unwetter, Stromausfall, Großeinsatz …) in der eingestellten Region, ab 2 Medien. Die Region ist eine Begriffsliste in den Einstellungen (Standard Österreich).

Bremsen: neueste Meldung höchstens 60 Minuten alt, höchstens 6 Eilmeldungen am Tag, mindestens 15 Minuten Abstand, keine zweite zum selben Ereignis oder mit sehr ähnlicher Überschrift innerhalb von 24 Stunden. Alles ist einstellbar.

Eine Eilmeldung erscheint sofort als Beitrag mit dem Hinweis „Prüfung läuft“ und der Kategorie „Eilmeldung“, die KI-Prüfung wird vorgezogen. Das Banner erscheint oben auf jeder Seite (abschaltbar) oder per Block „Eilmeldungen“ bzw. Shortcode `[factchecker_breaking]`. Nach 24 Stunden endet die Kennzeichnung, der Beitrag bleibt. Für Telegram, Facebook und Co. nutzt du die Kategorie „Eilmeldung“ mit den üblichen WordPress-Mitteln (Social-Plugins, Kategorie-Feed, Newsletter). Andere Plugins können sich außerdem an die Aktion `factchecker_breaking` hängen.

## Auslöser für Läufe

- Externer Cron: `GET /wp-json/factchecker/v1/run?key=…` oder `wp factchecker run`
- Seitenaufrufe im Frontend oder Backend starten einen fälligen Lauf im Hintergrund (abschaltbar)
- Schaltfläche im Backend

## Updates

Das Plugin prüft die neueste Release dieses Repos und bietet sie im WordPress-Update-Dialog an, auch als automatisches Update. Eine Release entsteht automatisch, sobald auf `main` eine neue Versionsnummer liegt (Version im Plugin-Kopf, in `FACTCHECKER_VERSION` und als `Stable tag` in `readme.txt` gleich, Tag `vX.Y.Z` noch nicht vorhanden). Der Workflow legt dann Tag und Release selbst an. Ein gepushter Tag oder ein Start per Hand (Actions › Release › Run workflow) geht auch. Der Workflow baut:

- `cross-source-fact-check.zip` mit dem GitHub-Updater (für GitHub und Docker),
- `cross-source-fact-check-wporg.zip` ohne Updater, zum Einreichen im WordPress.org-Plugin-Verzeichnis (dort kommen Updates von WordPress.org),
- die Docker-Images `ghcr.io/ploeffler/factchecker` und `ghcr.io/ploeffler/factchecker-caddy`, nur bei Releases x.y und x.y.0 (zum Beispiel 1.10 oder 1.10.0); Patch-Releases (x.y.z mit z größer 0) bekommen keine neuen Images.

## Sprachen

Die Oberfläche ist auf Englisch geschrieben; die Übersetzungen (Deutsch, Französisch, Ungarisch, Polnisch, Slowakisch, Kroatisch, Tschechisch, Spanisch, Italienisch, Niederländisch, Portugiesisch, Rumänisch, Bulgarisch, Dänisch, Schwedisch, Irisch, Maltesisch, Slowenisch, Griechisch, Finnisch, Estnisch, Litauisch, Lettisch) liegen in `plugin/cross-source-fact-check/languages`. **Französisch, Ungarisch, Polnisch, Slowakisch, Kroatisch, Tschechisch, Spanisch, Italienisch, Niederländisch, Portugiesisch, Rumänisch, Bulgarisch, Dänisch, Schwedisch, Irisch, Maltesisch, Slowenisch, Griechisch, Finnisch, Estnisch, Litauisch und Lettisch sind maschinell übersetzt und nicht von Muttersprachlern geprüft**; Korrekturen sind willkommen (Issue oder Pull Request mit geänderter `.po`-Datei). Nach Textänderungen `composer i18n` ausführen (braucht WP-CLI; baut `.pot`, aktualisiert alle `.po`, erzeugt `.mo` und die JSON-Dateien für Blöcke) und neue Einträge in allen `.po`-Dateien übersetzen; ein Test prüft je Sprache, dass jede Zeichenkette übersetzt ist, die Platzhalter und die Zahl der Pluralformen stimmen. WordPress lädt immer nur die Dateien der aktiven Sprache.

### Mehrsprachige Quellen und Zielsprache

- **Sprache je Quelle:** Jede Quelle hat eine Sprache (Feld „Language“, Standard `de`). Gruppierung und Vorprüfung nutzen dafür ein Sprachprofil (`src/Lang/Profile.php`) mit Stoppwörtern, Zahlwörtern, Endungen, Verneinungen, Unsicherheitswörtern, Monatsnamen, Abkürzungen und den Wörtern rund um Verletzten- und Totenzahlen. Vorhanden sind Deutsch, Englisch und Französisch; bei jeder anderen Sprache läuft die Prüfung mit einem neutralen Profil (ohne Stoppwörter und Stämme), nichts bricht ab. Weitere Sprachen sind ein Eintrag im Profil.
- **Zielsprache der Beiträge:** Unter Einstellungen › Beiträge legst du die Sprache der erzeugten Beiträge fest, unabhängig von der Sprache der Quellen. Standard ist die Sprache der WordPress-Installation. Zusammenfassung, Aussagen, Fließtext und Ressortnamen schreibt die KI in der Zielsprache; wörtliche Belege bleiben im Original, weil sie gegen den gespeicherten Quelltext geprüft werden (das funktioniert auch mit anderen Schriftsystemen und Anführungszeichen). Feste Bezeichnungen im Beitrag (Bewertungen, Überschriften) sind für Deutsch, Englisch, Französisch, Ungarisch, Polnisch und Slowakisch übersetzt (über dieselben Übersetzungsdateien, außer Deutsch maschinell), in anderen Zielsprachen erscheinen sie auf Englisch.
- **Aufträge an die KI** sind englisch formuliert und bekommen die Zielsprache als Parameter. Die Antwortfelder heißen englisch (`claims`, `evidence`, `supports`, `contradicts`, `not_mentioned`); gespeichert werden weiter die bisherigen Werte.
- **Sprachübergreifende Gruppierung:** Meldungen in verschiedenen Sprachen über dasselbe Ereignis werden zusammengeführt. Kandidaten findet das Plugin über gemeinsame Namen und Zahlen (zwei gemeinsame Namen, oder ein Name und eine Zahl, jeweils nicht nur Jahreszahlen) innerhalb von 6 Stunden und bei verschiedenen Medien; entschieden wird ausschließlich durch die KI (`PairJudge`, beide Richtungen, nur ein übereinstimmendes „ja“ zählt, Überschriften unverändert mit Sprachangabe im Auftrag). Ohne KI-Entscheidung für Grenzfälle bleiben Sprachen getrennt; abschaltbar unter Einstellungen › Gruppierung & Prüfung. Jedes Paar kostet zwei KI-Aufrufe und zählt gegen das Limit „höchstens so viele KI-Grenzfälle pro Lauf“. Zitate bleiben im Original, die Prüfung stützt sich auf die Quellsprache. **Grenze:** Meldungen ohne gemeinsame Namen oder Zahlen (reine Sachbegriffe) werden nicht als Kandidaten erkannt.
- **Grenzen:** Die Gruppierung innerhalb einer Sprache nutzt Wortstämme dieser Sprache. Die Eilmeldungs-Erkennung nutzt deutsche und englische Schlüsselwörter.

## Entwicklung

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpcs
```

Die Filter-Hooks für Erweiterungen stehen in [docs/hooks.md](docs/hooks.md).

Die stabile Schnittstelle für Fremd-Plugins (Ereignisse lesen, KI-Aufrufe, Dateiaufträge) steht in [docs/api.md](docs/api.md).
