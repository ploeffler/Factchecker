#!/usr/bin/env bash
# Richtet eine Entwicklungs-Sandbox (zum Beispiel OpenHands Cloud) für FactChecker ein
# und prüft, ob Tests und Coding Standards laufen. Ohne Argument: einrichten und prüfen.
#
#   bin/setup-sandbox.sh            installiert fehlende Werkzeuge, dann Prüflauf
#   bin/setup-sandbox.sh --check    nur Prüflauf (installiert nichts)
#   bin/setup-sandbox.sh --all-php  zusätzlich PHP 8.1, 8.2 und 8.3 (Debian/Ubuntu, Paketquelle ondrej/php)
#
# Wiederholbar (idempotent). Speichert und verlangt keine Geheimnisse.
# Am Ende steht „SANDBOX BEREIT“ nur, wenn alles grün war; sonst Exit-Code 1.
set -u

MODE=setup
ALL_PHP=0
for a in "$@"; do
  case "$a" in
    --check) MODE=check ;;
    --all-php) ALL_PHP=1 ;;
    -h|--help) sed -n '2,11p' "$0"; exit 0 ;;
    *) echo "Unbekanntes Argument: $a" >&2; exit 2 ;;
  esac
done

cd "$(dirname "$0")/.." || exit 2
ROOT=$(pwd)
FAILED=()
SUDO=""
[ "$(id -u)" -ne 0 ] && command -v sudo >/dev/null 2>&1 && SUDO="sudo"

say()  { printf '\n== %s\n' "$*"; }
ok()   { printf '  ok:   %s\n' "$*"; }
fail() { printf '  FEHLT/ROT: %s\n' "$*"; FAILED+=("$*"); }
have() { command -v "$1" >/dev/null 2>&1; }
apt_install() { $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "$@" >/dev/null; }

install_tools() {
  have apt-get || { echo "  Kein apt-get: Werkzeuge bitte von Hand einrichten (php, composer, git, gh, gettext, wp)."; return; }
  say "Pakete installieren"
  $SUDO apt-get update -qq >/dev/null 2>&1 || echo "  Warnung: apt-get update schlug fehl"
  apt_install ca-certificates curl git unzip gettext zip || echo "  Warnung: Basispakete"
  if [ "$ALL_PHP" -eq 1 ]; then
    apt_install software-properties-common lsb-release gnupg || true
    $SUDO add-apt-repository -y ppa:ondrej/php >/dev/null 2>&1 || echo "  Warnung: ondrej/php nicht erreichbar"
    $SUDO apt-get update -qq >/dev/null 2>&1
    for v in 8.1 8.2 8.3; do
      apt_install "php$v-cli" "php$v-mbstring" "php$v-xml" "php$v-curl" "php$v-zip" "php$v-gd" "php$v-intl" "php$v-sqlite3" \
        || echo "  Warnung: PHP $v nicht installierbar"
    done
  elif ! have php; then
    apt_install php-cli php-mbstring php-xml php-curl php-zip php-gd php-intl php-sqlite3 || echo "  Warnung: PHP"
  fi
  if ! have composer; then
    apt_install composer 2>/dev/null || {
      curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php &&
        $SUDO php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer >/dev/null
    } || echo "  Warnung: Composer"
  fi
  if ! have wp; then
    curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /tmp/wp-cli.phar \
      && chmod +x /tmp/wp-cli.phar && $SUDO mv /tmp/wp-cli.phar /usr/local/bin/wp || echo "  Warnung: WP-CLI"
  fi
  if ! have gh; then
    apt_install gh 2>/dev/null || echo "  Hinweis: gh nicht installiert (GitHub-Zugang kommt in OpenHands über die Plattform)"
  fi
}

run_composer() { # Composer als root nur mit ausdrücklicher Erlaubnis
  COMPOSER_ALLOW_SUPERUSER=1 composer "$@"
}

[ "$MODE" = setup ] && install_tools

say "Werkzeuge"
for t in git php composer wp msgfmt; do
  if have "$t"; then ok "$t: $("$t" --version 2>/dev/null | head -1)"; else fail "Werkzeug $t fehlt"; fi
done
have gh && ok "gh vorhanden" || echo "  Hinweis: gh fehlt (nicht zwingend)"
have node && ok "node: $(node --version) (nur nötig, falls JS-Tests dazukommen)"

say "PHP-Versionen"
if have php; then
  v=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
  if php -r 'exit(version_compare(PHP_VERSION,"8.1.0",">=")?0:1);'; then ok "Standard-PHP $v (mindestens 8.1)"; else fail "PHP $v ist älter als 8.1"; fi
  for ext in mbstring xml curl zip gd intl json; do
    php -m | grep -qi "^$ext$" && ok "Erweiterung $ext" || fail "PHP-Erweiterung $ext fehlt"
  done
  for v in 8.1 8.2 8.3; do have "php$v" && ok "php$v vorhanden" || echo "  Hinweis: php$v nicht installiert (bei Bedarf --all-php)"; done
fi

if [ "$MODE" = setup ] && have composer; then
  say "Composer-Abhängigkeiten (mit dev)"
  run_composer install --no-interaction --prefer-dist --no-progress || fail "composer install"
fi

say "Prüflauf"
if [ -x vendor/bin/phpunit ]; then
  find plugin -name '*.php' -print0 | xargs -0 -n1 php -l >/tmp/fc-lint.log 2>&1 \
    && ok "PHP-Syntax" || { fail "PHP-Syntax (siehe /tmp/fc-lint.log)"; grep -v '^No syntax errors' /tmp/fc-lint.log | head -5; }
  vendor/bin/phpunit --no-progress >/tmp/fc-phpunit.log 2>&1 \
    && ok "phpunit grün" || { fail "phpunit rot"; tail -15 /tmp/fc-phpunit.log; }
else
  fail "vendor/bin/phpunit fehlt (erst ohne --check einrichten)"
fi
if [ -x vendor/bin/phpcs ]; then
  vendor/bin/phpcs >/tmp/fc-phpcs.log 2>&1 \
    && ok "phpcs (WordPress-Standards) grün" || { fail "phpcs rot"; tail -15 /tmp/fc-phpcs.log; }
else
  fail "vendor/bin/phpcs fehlt"
fi
if have wp; then
  tmp=$(mktemp -d)
  wp i18n make-pot plugin/cross-source-fact-check "$tmp/test.pot" --domain=cross-source-fact-check --allow-root >/tmp/fc-pot.log 2>&1 \
    && ok "wp i18n make-pot (Trockenlauf)" || { fail "wp i18n make-pot"; tail -5 /tmp/fc-pot.log; }
  rm -rf "$tmp"
fi

echo
if [ "${#FAILED[@]}" -eq 0 ]; then
  echo "SANDBOX BEREIT"
  exit 0
fi
echo "SANDBOX NICHT BEREIT. Offen:"
printf ' - %s\n' "${FAILED[@]}"
exit 1
