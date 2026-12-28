#!/bin/bash
# Factchecker container start.
#  web  (default): official WordPress entrypoint + first-start setup in the background
#  cron          : runs "wp factchecker run" every FACTCHECKER_INTERVAL_MINUTES
set -euo pipefail

ROLE="${FACTCHECKER_ROLE:-web}"
WP_PATH=/var/www/html

wpcli() { wp --allow-root --path="$WP_PATH" "$@"; }
plugin_version() { grep -m1 -oP 'Version:\s*\K[0-9.]+' "$1/cross-source-fact-check.php" 2>/dev/null || echo 0; }

# Copy the image's plugin into wp-content when missing or older. Afterwards the
# plugin updates itself from GitHub releases.
install_plugin() {
  local target="$WP_PATH/wp-content/plugins/cross-source-fact-check"
  local have newest
  have=$(plugin_version "$target")
  newest=$(printf '%s\n%s\n' "$(plugin_version /usr/src/cross-source-fact-check)" "$have" | sort -V | tail -1)
  if [ ! -d "$target" ] || [ "$newest" != "$have" ]; then
    rm -rf "$target"
    cp -r /usr/src/cross-source-fact-check "$target"
    chown -R www-data:www-data "$target"
  fi
}

# Is the database reachable? Not "wp db check": that needs mysqlcheck/mariadb-check,
# which the image does not have. DB_HOST may be host, host:port or host:/socket.
db_ready() {
  FC_DB_HOST="$(wpcli config get DB_HOST)" FC_DB_USER="$(wpcli config get DB_USER)" \
  FC_DB_PASSWORD="$(wpcli config get DB_PASSWORD)" FC_DB_NAME="$(wpcli config get DB_NAME)" \
  php -r '
    mysqli_report(MYSQLI_REPORT_OFF);
    [$host, $extra] = explode(":", getenv("FC_DB_HOST"), 2) + [1 => ""];
    $socket = str_starts_with($extra, "/") ? $extra : null;
    $port = $socket === null && $extra !== "" ? (int) $extra : 3306;
    exit(@mysqli_connect($host, getenv("FC_DB_USER"), getenv("FC_DB_PASSWORD"), getenv("FC_DB_NAME"), $port, $socket) ? 0 : 1);
  '
}

wait_for_wordpress() {
  until [ -f "$WP_PATH/wp-config.php" ]; do sleep 2; done
  until db_ready >/dev/null 2>&1; do sleep 2; done
}

setup() {
  wait_for_wordpress
  install_plugin
  if ! wpcli core is-installed >/dev/null 2>&1; then
    wpcli core install \
      --url="${WP_URL:-https://localhost}" \
      --title="${WP_TITLE:-Factchecker}" \
      --admin_user="${WP_ADMIN_USER:-admin}" \
      --admin_password="${WP_ADMIN_PASSWORD:?WP_ADMIN_PASSWORD fehlt in .env}" \
      --admin_email="${WP_ADMIN_EMAIL:-admin@example.com}" \
      --skip-email
    wpcli language core install de_DE --activate || true
    wpcli plugin activate cross-source-fact-check
    # KI-Anbieter: factchecker_ai_provider und factchecker_ai_<anbieter>_<feld>
    provider="${FACTCHECKER_AI_PROVIDER:-ollama}"
    wpcli option update factchecker_ai_provider "$provider"
    if [ -n "${FACTCHECKER_AI_BASE_URL:-}" ]; then wpcli option update "factchecker_ai_${provider}_base_url" "$FACTCHECKER_AI_BASE_URL"; fi
    if [ -n "${FACTCHECKER_AI_MODEL:-}" ]; then wpcli option update "factchecker_ai_${provider}_model" "$FACTCHECKER_AI_MODEL"; fi
    if [ -n "${FACTCHECKER_AI_KEY:-}" ]; then wpcli option update "factchecker_ai_${provider}_api_key" "$FACTCHECKER_AI_KEY"; fi
    # The cron service starts runs, so page views do not need to.
    wpcli option update factchecker_trigger_on_visit 0
  fi
  chown -R www-data:www-data "$WP_PATH/wp-content"
}

if [ "$ROLE" = "cron" ]; then
  wait_for_wordpress
  until wpcli core is-installed >/dev/null 2>&1; do sleep 10; done
  # WP-Cron is disabled in wp-config (no loopback through the proxy needed);
  # due WordPress events run here every minute, Factchecker every N minutes.
  interval=$(( ${FACTCHECKER_INTERVAL_MINUTES:-15} * 60 ))
  last=0
  while true; do
    now=$(date +%s)
    if [ $(( now - last )) -ge "$interval" ]; then
      wpcli factchecker run || true
      last=$now
    fi
    wpcli cron event run --due-now --quiet || true
    sleep 60
  done
fi

setup &
exec docker-entrypoint.sh "$@"
