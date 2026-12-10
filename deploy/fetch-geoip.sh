#!/usr/bin/env bash
# Download the MaxMind GeoLite2 City + ASN databases into deploy/geoip/, so the
# backend can geolocate device and destination IPs fully offline (no API rate
# limits) for the map and the live threat map.
#
# Needs a free MaxMind account and a license key:
#   1. Sign up: https://www.maxmind.com/en/geolite2/signup
#   2. Account -> "Manage License Keys" -> generate a key
#
# Usage (on the server, from the repo root):
#   MAXMIND_LICENSE_KEY=xxxxxxxx bash deploy/fetch-geoip.sh
#
# Then set in deploy/.env and recreate the backend:
#   RG_GEOIP_CITY_DB=/geoip/GeoLite2-City.mmdb
#   RG_GEOIP_ASN_DB=/geoip/GeoLite2-ASN.mmdb
#   docker compose -f deploy/docker-compose.yml --env-file deploy/.env up -d
#
# Re-run it periodically (e.g. weekly via cron) to keep the databases fresh.
set -euo pipefail

KEY="${MAXMIND_LICENSE_KEY:-}"
if [ -z "$KEY" ]; then
    echo "Set MAXMIND_LICENSE_KEY first (free: https://www.maxmind.com/en/geolite2/signup)." >&2
    exit 1
fi

DIR="$(cd "$(dirname "$0")" && pwd)/geoip"
mkdir -p "$DIR"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

for ed in GeoLite2-City GeoLite2-ASN; do
    echo ">> Downloading $ed ..."
    url="https://download.maxmind.com/app/geoip_download?edition_id=${ed}&license_key=${KEY}&suffix=tar.gz"
    curl -fsSL "$url" -o "$tmp/$ed.tar.gz"
    tar -xzf "$tmp/$ed.tar.gz" -C "$tmp"
    found="$(find "$tmp" -name "${ed}.mmdb" | head -1)"
    if [ -z "$found" ]; then
        echo "   could not find ${ed}.mmdb in the archive" >&2
        exit 1
    fi
    cp "$found" "$DIR/${ed}.mmdb"
done

echo
echo "Saved:"
ls -la "$DIR"/*.mmdb
echo
echo "Next: set these in deploy/.env, then 'up -d' the backend:"
echo "  RG_GEOIP_CITY_DB=/geoip/GeoLite2-City.mmdb"
echo "  RG_GEOIP_ASN_DB=/geoip/GeoLite2-ASN.mmdb"
