#!/usr/bin/env bash
#
# cloudflare-nftables.sh — restrict the Wyrm-ng web port (the panel/API that is
# served THROUGH Cloudflare) to Cloudflare's published IP ranges, so the origin
# can only be reached via Cloudflare and not by hitting the server IP directly.
#
# WHY THIS IS NOT A PLAIN input-HOOK RULESET
# This host runs the stack in Docker. Docker publishes a port with DNAT, so an
# inbound packet to a published port is *routed to the container* and traverses
# the netfilter `forward` hook, NOT `input`. A classic Cloudflare nftables guide
# filters on `input`, which on a Docker host silently does nothing to a
# published port. This script therefore polices the `forward` hook, scoped to
# the public (WAN) interface, and drops only NEW inbound connections to the web
# port(s) that are not from Cloudflare.
#
# DELIBERATELY LEFT ALONE (so nothing breaks):
#   - SSH            -> you can never be locked out by this script
#   - gateway ports  -> 7443 (ESP32 tunnel), 8443 (HTTP proxy), 1080 (SOCKS),
#                       8090 (fetch API): reached directly, not via Cloudflare
#   - container egress and inter-container traffic
#
# USAGE (run as root on the VPS):
#   bash deploy/cloudflare-nftables.sh apply     # fetch ranges + apply (default)
#   bash deploy/cloudflare-nftables.sh status    # show the live table + sets
#   bash deploy/cloudflare-nftables.sh remove    # undo everything this adds
#   bash deploy/cloudflare-nftables.sh install   # apply + boot unit + daily refresh timer
#
# OVERRIDE DEFAULTS via env:
#   WEB_PORTS="80 443"   SSH_PORTS="22022 22"   WAN_IF=eth0
#
# TIP: keep a second SSH session open the first time. SSH is never filtered
# here, so a mistake at worst breaks port 80 — then just run `remove`.
#
set -euo pipefail

WEB_PORTS="${WEB_PORTS:-80}"        # port(s) served THROUGH Cloudflare (origin side)
SSH_PORTS="${SSH_PORTS:-22022 22}"  # informational: never filtered by this script
TABLE="cfguard"
V4_URL="https://www.cloudflare.com/ips-v4"
V6_URL="https://www.cloudflare.com/ips-v6"
STATE_DIR="/etc/wyrm-ng"
RULES_FILE="$STATE_DIR/cfguard.nft"

need_root() { [ "$(id -u)" -eq 0 ] || { echo "Run as root (sudo)." >&2; exit 1; }; }

need_nft() {
  command -v nft >/dev/null 2>&1 || {
    echo "nft (nftables) not found. Install it with:  apt-get update && apt-get install -y nftables" >&2
    exit 1
  }
}

detect_wan() {
  if [ -n "${WAN_IF:-}" ]; then echo "$WAN_IF"; return; fi
  ip -4 route get 1.1.1.1 2>/dev/null \
    | awk '{for(i=1;i<=NF;i++) if($i=="dev"){print $(i+1); exit}}'
}

fetch_ranges() {
  # $1 = v4 output file, $2 = v6 output file. Aborts if a list is empty/wrong,
  # so a failed fetch never leaves a half-applied or everything-dropped state.
  command -v curl >/dev/null 2>&1 || { echo "curl not found" >&2; exit 1; }
  curl -fsS --max-time 20 "$V4_URL" -o "$1"
  curl -fsS --max-time 20 "$V6_URL" -o "$2"
  grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+/[0-9]+' "$1" \
    || { echo "Cloudflare v4 list looks wrong; aborting without changing rules." >&2; exit 1; }
  grep -Eq '^[0-9a-fA-F:]+/[0-9]+' "$2" \
    || { echo "Cloudflare v6 list looks wrong; aborting without changing rules." >&2; exit 1; }
}

build_rules() {
  local wan="$1" v4file="$2" v6file="$3"
  local cf4 cf6 dports
  cf4="$(paste -sd, "$v4file")"
  cf6="$(paste -sd, "$v6file")"
  dports="$(echo "$WEB_PORTS" | tr -s ' ' ',' | sed 's/^,//; s/,$//')"
  cat > "$RULES_FILE" <<EOF
# Managed by deploy/cloudflare-nftables.sh — do not edit by hand.
# Only NEW inbound connections on $wan to tcp port(s) {$dports} that are not
# from Cloudflare are dropped. Everything else (SSH, gateway ports, container
# traffic) falls through to the default accept policy and Docker's own chains.
table inet $TABLE {
    set cf4 { type ipv4_addr; flags interval; elements = { $cf4 } }
    set cf6 { type ipv6_addr; flags interval; elements = { $cf6 } }

    chain forward {
        type filter hook forward priority -150; policy accept;
        iifname != "$wan" accept
        ct state established,related accept
        tcp dport { $dports } ip  saddr @cf4 accept
        tcp dport { $dports } ip6 saddr @cf6 accept
        tcp dport { $dports } drop
    }
}
EOF
}

apply() {
  need_root; need_nft
  local wan; wan="$(detect_wan)"
  [ -n "$wan" ] || { echo "Could not detect the WAN interface; set WAN_IF=... and retry." >&2; exit 1; }
  mkdir -p "$STATE_DIR"
  local tmp4 tmp6; tmp4="$(mktemp)"; tmp6="$(mktemp)"
  trap 'rm -f "$tmp4" "$tmp6"' EXIT
  echo ">> WAN interface : $wan"
  echo ">> Web port(s)   : $WEB_PORTS"
  echo ">> Fetching Cloudflare ranges..."
  fetch_ranges "$tmp4" "$tmp6"
  echo ">> Loaded $(grep -c . "$tmp4") IPv4 and $(grep -c . "$tmp6") IPv6 ranges."
  build_rules "$wan" "$tmp4" "$tmp6"
  nft delete table inet "$TABLE" 2>/dev/null || true
  nft -f "$RULES_FILE"
  echo ">> Applied. Port(s) [$WEB_PORTS] on $wan are now reachable only from Cloudflare."
  echo ">> Untouched: SSH ($SSH_PORTS) and gateway ports 7443/8443/1080/8090."
}

status() {
  need_root; need_nft
  nft list table inet "$TABLE" 2>/dev/null || echo "Table inet $TABLE is not loaded."
}

remove() {
  need_root; need_nft
  if nft delete table inet "$TABLE" 2>/dev/null; then
    echo "Removed table inet $TABLE. Direct access to the web port is open again."
  else
    echo "Nothing to remove (table inet $TABLE not present)."
  fi
}

install_units() {
  need_root
  install -m 0755 "$0" "$STATE_DIR/cloudflare-nftables.sh"
  apply
  cat > /etc/systemd/system/wyrm-cfguard.service <<EOF
[Unit]
Description=Wyrm-ng: restrict web port to Cloudflare IPs (nftables)
After=network-online.target docker.service
Wants=network-online.target

[Service]
Type=oneshot
Environment=WEB_PORTS=$WEB_PORTS
ExecStart=/usr/bin/env bash $STATE_DIR/cloudflare-nftables.sh apply
EOF
  cat > /etc/systemd/system/wyrm-cfguard.timer <<EOF
[Unit]
Description=Wyrm-ng: refresh the Cloudflare IP allowlist daily

[Timer]
OnCalendar=daily
Persistent=true
Unit=wyrm-cfguard.service

[Install]
WantedBy=timers.target
EOF
  systemctl daemon-reload
  systemctl enable --now wyrm-cfguard.timer
  systemctl enable wyrm-cfguard.service
  echo ">> Installed: boot service re-applies on reboot; timer refreshes ranges daily."
}

case "${1:-apply}" in
  apply)   apply ;;
  status)  status ;;
  remove)  remove ;;
  install) install_units ;;
  *) echo "Usage: $0 {apply|status|remove|install}" >&2; exit 1 ;;
esac
