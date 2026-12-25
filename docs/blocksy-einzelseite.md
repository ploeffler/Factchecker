# Blocksy-Hooks für FactChecker-Beiträge (P19-17, #416 Teil C)

Geprüft am 23.12.2026 am Quelltext des kostenlosen Blocksy-Themes, Version
**2.1.66** (WordPress.org, GPL). Das Theme ist nicht Teil des Repos; die
folgenden Angaben beziehen sich auf diese Version. Der Plan in #424 (Zeile
P19-17) nannte die Hook-Namen noch nicht. Diese Prüfung bestätigt sie.

## Gefundene Hooks für Einzelbeiträge

### 1. Canvas (verwendet)

`blocksy:single:canvas:custom-output`

- Angewendet in `template-parts/single.php`, Zeile 24 bis 27 (seit Blocksy
  2.1.47): `apply_filters( 'blocksy:single:canvas:custom-output', '' )`.
- Ein nicht-leerer Rückgabewert beendet das gesamte Einzel-Template sofort,
  einschließlich Hero-Bereich, Container, Sidebar, Kommentare und Paginierung.
  Der Wert wird direkt ausgegeben.
- `single.php` ruft `get_template_part( 'template-parts/single' )` auf. Damit
  erreicht jeder Einzelbeitrag diesen Hook.
- **Achtung:** `page.php` ruft `get_template_part( 'single' )` auf und landet
  ebenfalls in `template-parts/single.php`. Der Hook feuert also auch für
  statische Seiten. Das Plugin hängt sich deshalb nur mit
  `is_singular( 'post' )` ein; Seiten, Anhänge und eigene Inhaltstypen bleiben
  unverändert von Blocksy gerendert.
- Das kostenlose Theme genügt. Der Blocksy Companion wird für diesen Hook
  nicht gebraucht.

### 2. Nur der Inhalt (nicht verwendet)

`blocksy:single:content:custom-output`

- Angewendet in `inc/components/single/content-helpers.php`, Zeile 267 (seit
  2.1.47): `apply_filters( 'blocksy:single:content:custom-output', '' )`.
- Ersetzt nur den Beitragstext innerhalb von `.entry-content`, also den Platz
  von `the_content()`. Hero, Titel, Share-Box, Schlagwörter, Sidebar und
  Kommentare bleiben stehen.
- Für eine eigene Layout-Auswahl „FactChecker Beitrag“ ist das zu wenig: Das
  Ergebnis wäre Blocksys Einzelansicht mit anderem Text. Der Canvas-Hook oben
  liefert dagegen ein eigenständiges Layout.
- Der Hook ist im Plugin als `BlocksyPost::CONTENT_FILTER` festgehalten, damit
  die Prüfung nachvollziehbar bleibt. Er wird nicht eingehängt.

## Was der Hook nicht abdeckt

- **Seiten und eigene Inhaltstypen:** Sie laufen durch dasselbe Template,
  gehören aber nicht zur Auswahl „FactChecker Beitrag“. Die Bedingung
  `is_singular( 'post' )` hält sie heraus.
- **Anhänge:** `is_singular( 'post' )` schließt sie aus.
- **Archiv, Suche, Startseite:** Diese Ansichten nutzen
  `template-parts/archive.php`; dafür gilt P19-16
  (`docs/blocksy-startseite.md`).

## Customizer

- Blocksy führt „Single Post“ als Kind-Container des Panels „Blog Posts“
  (`inc/options/customizer.php`, `single_blog_posts`, Priorität 2, Typ
  `child`). Das Plugin legt den Abschnitt „Single Post“ in den gemeinsamen
  Bereich „Factchecker“ (Priorität 2), zusammen mit „Start Page“ aus
  `docs/blocksy-startseite.md`.
- Wie bei P19-16 nutzt das Plugin die WordPress-Customizer-API und das eigene
  Kachel-Steuerelement `Factchecker\Frontend\TileRadio`; Blocksys interne
  Steuerelemente (`ct-image-picker`, `ct-radio`) sind keine öffentliche API.
- Gespeichert wird in Theme-Modifikationen, nicht in einer Plugin-Option:
  - `factchecker_post_layout`: `theme` (Blocksy-Einzelansicht, Standard) oder
    `factchecker`.
- Eine Einstellung „automatisch ausgeben“ gibt es hier nicht. Anders als auf
  der Startseite lässt sich das Einzel-Layout nicht per Shortcode selbst
  platzieren; die Auswahl gilt immer.

## Pro-Content-Blöcke

- Das Blocksy-Feature „Content Blocks“ ist im kostenlosen Theme enthalten
  (`readme.txt`, Abschnitt „Content Blocks System“) und registriert den
  Inhaltstyp `ct_content_block` in `inc/integrations/custom-post-types.php`.
- Der kostenlose Blocksy Companion **2.1.66** wertet die Content-Blöcke aus
  (`framework/features/conditions-manager.php`,
  `blocksy_companion_get_content_blocks()`). Eine Pro-Bedingung für die
  Canvas-Hooks steht dort nicht; die Hooks selbst werden vom Theme ohne
  Pro-Prüfung angewendet.
- Beide Hooks oben liegen im kostenlosen Theme-Quelltext und werden
  unbedingt angewendet. Für die Ausgabe des FactChecker-Layouts ist kein
  Pro-Baustein nötig.
- Ein Pro-Content-Block wäre nur nötig, wenn Teile des Layouts als Blöcke im
  Blocksy-Editor zusammengesteckt werden sollten. Das ist hier nicht der Fall:
  Das Layout ist Plugin-Ausgabe, keine Blocksy-Konfiguration. Es wird nichts
  gebaut, das Pro voraussetzt.

## Ergebnis der Prüfung

- Die Hook-Namen für Einzelbeiträge sind bestätigt:
  `blocksy:single:canvas:custom-output` und
  `blocksy:single:content:custom-output`, beide seit Blocksy 2.1.47.
- Das kostenlose Theme genügt; der Companion wird nicht gebraucht.
- Fremde Ausgaben haben Vorrang: Liefert ein anderer Filter bereits einen
  nicht-leeren Wert (z. B. ein Content Block im Canvas-Modus), bleibt dieser
  Wert stehen.
