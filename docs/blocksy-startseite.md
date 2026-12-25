# Blocksy-Hooks für die FactChecker-Startseite (P19-16, #416 Teil B)

Geprüft am 23.12.2026 am Quelltext des kostenlosen Blocksy-Themes, Version
**2.1.66** (WordPress.org, GPL). Das Theme ist nicht Teil des Repos; die
folgenden Angaben beziehen sich auf diese Version.

## Verwendeter Hook

`blocksy:posts-listing:canvas:custom-output`

- Angewendet in `template-parts/archive.php` (Zeile 21, seit Blocksy 1.8.29):
  `apply_filters( 'blocksy:posts-listing:canvas:custom-output', null )`.
- Ein nicht-leerer Rückgabewert beendet das gesamte Archive-Template sofort,
  einschließlich Hero-Bereich, Container, Sidebar und Paginierung. Der Wert
  wird direkt ausgegeben.
- `index.php` ruft `get_template_part( 'archive' )` auf. Damit erreicht die
  Blog-Übersicht und die Startseite mit den neuesten Beiträgen diesen Hook.
- Das Plugin hängt sich mit `is_front_page()` ein, damit Kategorien, Schlagwörter,
  Suche und Autorenseiten unverändert von Blocksy gerendert werden.
- Ist der Startseiten-Zähler größer als 1 (`/page/2/`), ist `is_front_page()`
  falsch. Diese Seiten bleiben bei der Blocksy-Paginierung.

## Was der Hook nicht abdeckt

- **Statische Startseite:** Blocksy hat kein `front-page.php`. Eine statische
  Startseite läuft über `page.php` → `template-parts/single.php`. Dort gilt
  `blocksy:single:canvas:custom-output` (Zeile 24 bis 27, seit 2.1.47). Dieses
  Paket deckt nur die Startseite mit den neuesten Beiträgen ab; die Einzelseite
  ist P19-17 und steht in `docs/blocksy-einzelseite.md`.
- **Nur der Container:** `blocksy:posts-listing:container:custom-output`
  (`inc/components/archive/helpers.php`, seit 2.1.47) ersetzt nur die
  Beitragsliste innerhalb des Containers. Hero und Sidebar bleiben. Für eine
  eigene Startseite ist der Canvas-Hook passender.
- **Nur die Karten:** `blocksy:posts-listing:cards:custom-output`
  (`inc/components/archive/archive-card.php`) ersetzt einzelne Karten, nicht
  das Listing.

## Customizer

- Blocksy registriert im Customizer das Panel „Blog Posts“ mit Priorität 2
  (`inc/options/customizer.php`, Container `blog_posts`). Das Plugin legt
  einen eigenen Bereich „Factchecker“ mit derselben Priorität 2 daneben an.
  Darin liegt der Abschnitt „Start Page“; der Abschnitt „Single Post“ aus
  `docs/blocksy-einzelseite.md` steht im selben Bereich.
- Blocksy bietet den Filter `blocksy:options:blog`
  (`inc/options/posts/blog.php`, seit 2.1.47). Das Plugin nutzt ihn bewusst
  nicht: Die dortigen Steuerelemente (`ct-image-picker`, `ct-radio`) gehören
  zu Blocksy und sind nicht als öffentliche API dokumentiert. Stattdessen
  verwendet das Plugin die WordPress-Customizer-API und ein eigenes
  Kachel-Steuerelement (`Factchecker\Frontend\TileRadio`).
- Gespeichert wird in Theme-Modifikationen, nicht in einer Plugin-Option:
  - `factchecker_home_layout`: `blog` (Blocksy-Listing, Standard) oder `feed`.
  - `factchecker_home_auto`: `1` (Standard) oder `0`. Bei `0` gibt das Plugin
    nichts automatisch aus; Shortcode oder Block werden selbst platziert.

## Ergebnis der Prüfung

- Der Hook-Name aus dem Plan stimmt mit Blocksy 2.1.66 überein.
- Das kostenlose Theme genügt; der Blocksy Companion wird für diesen Hook
  nicht gebraucht.
- Der Hook feuert nur bei Beitrags-Übersichten. Die Bedingung `is_front_page()`
  ist deshalb zusätzlich nötig und ausreichend.
- Fremde Ausgaben haben Vorrang: Liefert ein anderer Filter bereits einen
  nicht-leeren Wert (z. B. ein Content Block im Canvas-Modus), bleibt dieser
  Wert stehen.
