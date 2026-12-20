# FC Dev Access – Test-Zugang für Live-Tests (nur Testwerkzeug)

Mini-Plugin für **Test-Installationen** (z. B. `https://factchecker.e-proficiency.eu/`). Es ist **kein Teil von FactChecker** und steckt nicht im Release-ZIP (die Release-Workflows packen nur `plugin/cross-source-fact-check`).

## Wozu?

Auf dem Test-WordPress entfernt Apache den `Authorization`-Header. Anwendungspasswörter (Basic Auth) führen deshalb zu `401`. Dieses Plugin liest stattdessen den eigenen Header `X-FC-Token`, vergleicht ihn mit einem Hash aus der `wp-config.php` und meldet bei Treffer einen **festen Testbenutzer** an. Es funktioniert für die REST-API und damit auch für den offiziellen WordPress-MCP-Adapter.

## Sicherheitsmodell

- Ohne die Konstante `FC_DEV_ACCESS_TOKEN_HASH` registriert das Plugin keine Hooks und greift nirgends ein.
- Der Hash steht in `wp-config.php`, nicht in der Datenbank. Das Token selbst wird nirgends gespeichert.
- Vergleich mit `hash_equals` (SHA-256 des Tokens).
- Nur über HTTPS (oder, mit `FC_DEV_ACCESS_TRUST_PROXY_HTTPS`, hinter eigenem Proxy mit `X-Forwarded-Proto: https`). Über HTTP wird der Header ignoriert.
- Nur für REST-Anfragen (`/wp-json/…` oder `?rest_route=`), nicht für Admin, AJAX oder Frontend.
- Drosselung: nach 5 Fehlversuchen je IP (Standard) antwortet REST mit `429`, 15 Minuten lang, auch bei richtigem Token. Gespeichert wird nur ein gehashter IP-Schlüssel als Transient.
- Benutzer mit `manage_options` (Administratoren) werden abgelehnt, solange `FC_DEV_ACCESS_ALLOW_ADMIN` nicht gesetzt ist.
- Per `define( 'FC_DEV_ACCESS_DISABLED', true );` sofort abschaltbar.
- Ein gesendetes, aber falsches Token ergibt `401` bzw. `429`, nicht stilles Anonymsein.

## Einrichtung

### 1. Token und Hash erzeugen (auf deinem Rechner)

```bash
TOKEN=$(openssl rand -hex 32)           # 64 Zeichen, nur du kennst es
printf '%s' "$TOKEN" | sha256sum | cut -d' ' -f1   # das ist der Hash
echo "$TOKEN"                            # für die Tests, sicher aufbewahren
```

Das Token gehört in einen Passwortmanager bzw. ein Secret, den Hash in die `wp-config.php`. Das Token nie ins Repo, in Issues oder Logs schreiben.

### 2. Testbenutzer mit minimalen Rechten anlegen

Im WordPress-Backend unter *Benutzer → Neu hinzufügen*: Login z. B. `fc-test`, Rolle so klein wie möglich. Für die Live-Tests von FactChecker genügt eine Rolle, die nur die benötigten Rechte hat (z. B. eine eigene Rolle oder „Redakteur“, falls die Tests Beiträge anlegen müssen). **Kein Administrator**, außer du setzt bewusst `FC_DEV_ACCESS_ALLOW_ADMIN`.

### 3. wp-config.php ergänzen

Vor der Zeile `/* That's all, stop editing! */`:

```php
define( 'FC_DEV_ACCESS_TOKEN_HASH', 'HIER_DEN_SHA256_HASH_EINTRAGEN' );
define( 'FC_DEV_ACCESS_USER', 'fc-test' );           // Login oder numerische ID
// Optional:
// define( 'FC_DEV_ACCESS_DISABLED', true );          // Notbremse
// define( 'FC_DEV_ACCESS_MAX_FAILS', 5 );            // Fehlversuche je IP
// define( 'FC_DEV_ACCESS_LOCK_SECONDS', 900 );       // Sperrdauer
// define( 'FC_DEV_ACCESS_TRUST_PROXY_HTTPS', true ); // nur hinter eigenem Proxy
// define( 'FC_DEV_ACCESS_ALLOW_ADMIN', true );       // nicht empfohlen
```

### 4. Plugin installieren

`fc-dev-access.zip` unter *Plugins → Installieren → Plugin hochladen* hochladen und aktivieren (oder den Ordner `fc-dev-access` nach `wp-content/plugins/` kopieren).

### 5. Prüfen

```bash
curl -s -H "X-FC-Token: $TOKEN" https://factchecker.e-proficiency.eu/wp-json/wp/v2/users/me
```

Erwartet: JSON des Testbenutzers. Ohne oder mit falschem Token: `401` (mit falschem Token `rest_forbidden` bzw. `fc_dev_access_invalid`).

Für den MCP-Adapter denselben Header als zusätzlichen HTTP-Header des Clients setzen (`X-FC-Token: <Token>`); der Adapter nutzt die normale WordPress-Authentifizierung, die dieses Plugin ergänzt.

## Nach den Tests

Plugin deaktivieren und löschen, die Konstanten aus der `wp-config.php` entfernen, Testbenutzer löschen. Bei Verdacht auf Missbrauch Hash ändern oder `FC_DEV_ACCESS_DISABLED` setzen.

## Entwicklung

```bash
composer install        # im Repo-Root
vendor/bin/phpunit -c dev-access/phpunit.xml.dist
dev-access/build.sh     # erzeugt dev-access/build/fc-dev-access.zip
```

Die Tests prüfen die Kernlogik ohne WordPress (Token, HTTPS, REST-Erkennung, Drosselung, Benutzerregeln, inerter Zustand ohne Konstanten).
