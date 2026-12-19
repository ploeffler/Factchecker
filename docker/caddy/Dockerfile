# Caddy with DNS modules for Let's Encrypt via DNS challenge
# (servers that are not reachable from the internet).
FROM caddy:2-builder AS builder
RUN xcaddy build \
    --with github.com/caddy-dns/cloudflare \
    --with github.com/caddy-dns/hetzner \
    --with github.com/caddy-dns/desec \
    --with github.com/caddy-dns/inwx

FROM caddy:2-alpine
COPY --from=builder /usr/bin/caddy /usr/bin/caddy
COPY docker/caddy/Caddyfile /etc/caddy/Caddyfile
COPY docker/caddy/caddy-start.sh /usr/local/bin/caddy-start.sh
RUN chmod +x /usr/local/bin/caddy-start.sh
CMD ["caddy-start.sh"]
