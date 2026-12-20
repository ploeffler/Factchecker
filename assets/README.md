# WordPress.org-Assets

Dateien für den Plugin-Eintrag auf WordPress.org. Sie gehören in den `assets/`-Ordner des SVN-Repos, nicht in das Plugin-ZIP.

| Datei | Zweck |
|---|---|
| `icon.svg`, `icon-128x128.png`, `icon-256x256.png` | Plugin-Icon |
| `banner-772x250.png`, `banner-1544x500.png` | Banner (normal und Retina) |
| `source/banner.svg` | Quelle der Banner, Schrift Inter (muss beim Rendern installiert sein) |
| `source/logo-mark.svg` | Bildmarke ohne Hintergrund, für helle oder eigene Flächen |

Farben: Aubergine `#2D1E3E`, Gold `#E9B949`, Lavendel `#A895C4`, Text `#F5EFE6`.

Screenshots kommen später als `screenshot-1.png`, `screenshot-2.png` usw. dazu, passend zu den Beschriftungen im Abschnitt `== Screenshots ==` der `readme.txt`.

Im Plugin selbst liegt nur `plugin/cross-source-fact-check/assets/logo-mark.svg` (Kopf der Admin-Seiten). Das Menü-Icon ist ein einfarbiges SVG in `src/Admin/Branding.php`. Die Release-Pipeline bricht ab, wenn Icon-, Banner- oder Screenshot-Dateien im ZIP landen.
