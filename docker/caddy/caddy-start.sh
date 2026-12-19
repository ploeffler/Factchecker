#!/bin/sh
# Builds the TLS settings for the Caddyfile from the environment and starts Caddy.
set -eu

domain="${FACTCHECKER_DOMAIN:-}"
email="${FACTCHECKER_ACME_EMAIL:-}"
dns="${FACTCHECKER_ACME_DNS:-}"
global=""
tls=""

if [ -z "$domain" ]; then
	# Local mode: own certificate authority. Export its root certificate with
	#   docker compose cp caddy:/data/caddy/pki/authorities/local/root.crt .
	site="${FACTCHECKER_LOCAL_NAMES:-localhost}"
	tls="tls internal"
else
	site="$domain"
	[ -n "$email" ] && global="email $email"
	case "$dns" in
		"") ;; # HTTP challenge: ports 80 and 443 must be reachable from the internet.
		cloudflare | hetzner | desec)
			: "${FACTCHECKER_ACME_DNS_TOKEN:?FACTCHECKER_ACME_DNS_TOKEN fehlt}"
			tls="tls {
		dns $dns {env.FACTCHECKER_ACME_DNS_TOKEN}
		propagation_delay 30s
	}" ;;
		inwx)
			: "${FACTCHECKER_ACME_DNS_USER:?FACTCHECKER_ACME_DNS_USER fehlt}"
			: "${FACTCHECKER_ACME_DNS_PASSWORD:?FACTCHECKER_ACME_DNS_PASSWORD fehlt}"
			secret=""
			[ -n "${FACTCHECKER_ACME_DNS_SECRET:-}" ] && secret="shared_secret {env.FACTCHECKER_ACME_DNS_SECRET}"
			tls="tls {
		dns inwx {
			username {env.FACTCHECKER_ACME_DNS_USER}
			password {env.FACTCHECKER_ACME_DNS_PASSWORD}
			$secret
		}
		propagation_delay 30s
	}" ;;
		*)
			echo "FACTCHECKER_ACME_DNS=$dns wird nicht unterstützt (cloudflare, hetzner, desec, inwx)" >&2
			exit 1 ;;
	esac
fi

export FACTCHECKER_SITE="$site" FACTCHECKER_CADDY_TLS="$tls" FACTCHECKER_CADDY_GLOBAL="$global"
exec caddy run --config /etc/caddy/Caddyfile --adapter caddyfile
