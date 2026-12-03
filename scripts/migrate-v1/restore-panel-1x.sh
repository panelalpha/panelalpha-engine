#!/usr/bin/env bash
# PanelAlpha panel 1.x: put back an old panel that export-panel-1x.sh --set-aside moved away.
#
#   bash restore-panel-1x.sh [<export dir>]      default /opt/panelalpha/panel-export
#
# An Engine installed on this host since is stopped first, because both need ports 80 and 443: its
# containers and its accounts' containers go, its tree, data and images stay, and
# `cd /opt/panelalpha/shared-hosting && docker compose up -d` starts it again. The firewall goes back to
# what it was (the old panel ran without ufw), and the old panel starts on its own volumes.
set -euo pipefail

IN=${1:-/opt/panelalpha/panel-export}
APP=/opt/panelalpha/app
ASIDE=$APP-1x
ENGINE=/opt/panelalpha/shared-hosting

say() { printf '>>> %s\n' "$*"; }
die() { printf '[ERROR] %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "run as root"
[ -f "$ASIDE/docker-compose.yml" ] || die "no old panel set aside in $ASIDE"
# Docker recreates a missing bind-mount source as an empty directory when an old container starts again.
if [ -d "$APP" ] && [ -z "$(find "$APP" -type f -print -quit)" ]; then
    rm -rf "$APP"
fi
[ ! -e "$APP" ] || die "$APP exists; move it away first"

if [ -f "$ENGINE/docker-compose.yml" ]; then
    say "Stopping the Engine on this host and its accounts"
    for dir in "$ENGINE"/users/*/; do
        [ -d "$dir" ] && docker rm -f "$(basename "$dir")" >/dev/null 2>&1 || true
    done
    (cd "$ENGINE" && COMPOSE_PROFILES='*' docker compose down --remove-orphans >/dev/null 2>&1) || true
    for unit in panelalpha-tenant-guard panelalpha-home-mounts panelalpha-quota; do
        systemctl disable --now "$unit.service" >/dev/null 2>&1 || true
    done
fi

if grep -q 'inactive\|absent' "$IN/ufw-before.txt" 2>/dev/null && command -v ufw >/dev/null; then
    say "Firewall: ufw off, as it was"
    ufw --force disable >/dev/null
fi
if [ "$(cat "$IN/fail2ban-before.txt" 2>/dev/null)" != active ]; then
    systemctl disable --now fail2ban >/dev/null 2>&1 || true
fi

say "Starting the old panel"
mv "$ASIDE" "$APP"
[ ! -f "$IN/panelalpha-letsencrypt" ] || mv "$IN/panelalpha-letsencrypt" /etc/cron.d/
(cd "$APP" && docker compose up -d >/dev/null 2>&1)
for _ in $(seq 1 30); do
    code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 5 https://127.0.0.1/ || true)
    [ "$code" = 200 ] && break
    sleep 2
done
say "The old panel answers HTTP ${code:-000}"
