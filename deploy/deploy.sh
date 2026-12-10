#!/usr/bin/env bash
#
# Wyrm-ng one-shot deploy — run this ON THE VPS, from the unpacked project.
#
#   bash deploy/deploy.sh
#
# It installs Docker if needed, generates the gateway's self-signed tunnel
# certificate (the dev firmware skips verification), then builds and starts
# PostgreSQL + Redis + backend + scheduler + gateway + nginx with deploy/.env.
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COMPOSE="$SCRIPT_DIR/docker-compose.yml"
ENVFILE="$SCRIPT_DIR/.env"

[ -f "$ENVFILE" ] || { echo "ERROR: $ENVFILE not found. Did you upload deploy/.env?"; exit 1; }

# --- 1. Docker ---------------------------------------------------------------
if ! command -v docker >/dev/null 2>&1; then
    echo ">> Installing Docker..."
    curl -fsSL https://get.docker.com | sh
    systemctl enable --now docker
fi
if ! docker compose version >/dev/null 2>&1; then
    echo "ERROR: 'docker compose' plugin not available. Install docker-compose-plugin and retry."
    exit 1
fi

# --- 2. Gateway tunnel TLS cert (self-signed; dev firmware does not verify) ---
CERTDIR="$SCRIPT_DIR/gateway-certs"
if [ ! -f "$CERTDIR/tunnel.crt" ] || [ ! -f "$CERTDIR/tunnel.key" ]; then
    echo ">> Generating self-signed tunnel certificate..."
    mkdir -p "$CERTDIR"
    VPS_IP="$(sed -n 's/^RG_GATEWAY_PUBLIC_HOST=//p' "$ENVFILE")"
    openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
        -keyout "$CERTDIR/tunnel.key" -out "$CERTDIR/tunnel.crt" \
        -subj "/CN=${VPS_IP:-wyrm-ng}" \
        ${VPS_IP:+-addext "subjectAltName=IP:${VPS_IP}"}
fi
# The gateway container runs as a non-root user (uid 10001), so it must be able
# to read the key. openssl creates it mode 0600 owned by root; relax it (this is
# a local self-signed dev key). Run every time so an already-present key from an
# earlier run is fixed too — otherwise the gateway crash-loops with
# "open /certs/tunnel.key: permission denied".
chmod 0644 "$CERTDIR/tunnel.crt" "$CERTDIR/tunnel.key" 2>/dev/null || true

# --- 3. Build and start ------------------------------------------------------
echo ">> Building and starting containers (first run compiles images; be patient)..."
docker compose -f "$COMPOSE" --env-file "$ENVFILE" up -d --build

# --- 4. Firewall (only if ufw is already active; never locks out SSH) --------
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
    echo ">> ufw is active; allowing required ports..."
    ufw allow 22022/tcp   # SSH — allow FIRST so we never lock ourselves out
    ufw allow 80/tcp      # admin panel (HTTP test)
    ufw allow 8090/tcp    # request-forwarding API (POST /v1/fetch)
    ufw allow 8443/tcp    # HTTP/HTTPS (CONNECT) forward proxy
    ufw allow 1080/tcp    # SOCKS5 proxy
    ufw allow 7443/tcp    # ESP32 tunnel
fi

echo
echo ">> Status:"
docker compose -f "$COMPOSE" --env-file "$ENVFILE" ps
echo
echo "=============================================================="
echo " Panel:   http://$(sed -n 's/^RG_GATEWAY_PUBLIC_HOST=//p' "$ENVFILE")/admin"
echo " Create an admin user (prints the password once):"
echo "   docker compose -f $COMPOSE --env-file $ENVFILE exec backend \\"
echo "     php artisan rg:create-user admin@example.com"
echo "=============================================================="
