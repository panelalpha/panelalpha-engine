#!/usr/bin/env bash
# PanelAlpha panel 1.x: put back an old panel that export-panel-1x.sh --set-aside moved away.
#
#   bash restore-panel-1x.sh [<export dir>]      default /opt/panelalpha/panel-export
#
# The multi-server panel (/opt/panelalpha/app): an Engine installed on this host since is stopped first, because
# both need ports 80 and 443: its containers and its accounts' containers go, its tree, data and images stay, and
# /opt/panelalpha/engine-stopped-for-panel-1x tells the installer's next run to install the Engine again (which starts
# it and its host services) and to bring the panel's account container back before it deploys the panel. The firewall goes back to what it was
# (the old panel ran without ufw), and the old panel starts on its own volumes.
#
# The single-server panel (/opt/panelalpha/app-lite) keeps its database in Engine 1.0's database-core: when the Engine
# on this host is 2.x and Engine 1.0 was moved aside by --migrate-v1, rollback-v1.sh puts Engine 1.0 back first, and
# the old panel starts beside it.
set -euo pipefail

IN=${1:-/opt/panelalpha/panel-export}
APP=$(cat "$IN/app-dir" 2>/dev/null || echo /opt/panelalpha/app)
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

engine_major() { sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([0-9]+)\..*/\1/p" "$ENGINE/core/config/system.php" 2>/dev/null | head -n1; }
if [ "$APP" = /opt/panelalpha/app-lite ]; then
    if [ "$(engine_major)" != 1 ]; then
        [ -d /opt/panelalpha/shared-hosting-v1 ] || die "the single-server panel needs Engine 1.0, and there is none to put back"
        say "Putting Engine 1.0 back, which holds the single-server panel's database"
        bash "$(cd "$(dirname "$0")" && pwd)/rollback-v1.sh" || die "Engine 1.0 did not come back"
    fi
elif [ -f "$ENGINE/docker-compose.yml" ]; then
    say "Stopping the Engine on this host and its accounts"
    # For the installer's next run: the engine is to be installed again (its accounts' containers are gone), not
    # only deployed into. The installer removes it once the engine runs.
    date -u +%Y-%m-%dT%H:%M:%SZ >/opt/panelalpha/engine-stopped-for-panel-1x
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
# The multi-server panel answers on 443; the single-server one on its Admin Area port, on the host's address.
url=https://127.0.0.1/
[ "$APP" != /opt/panelalpha/app-lite ] || url="https://$(hostname -I | cut -d' ' -f1):8443/"
for _ in $(seq 1 30); do
    code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 5 "$url" || true)
    [ "$code" = 200 ] && break
    sleep 2
done
say "The old panel answers HTTP ${code:-000}"
