#!/usr/bin/env bash
# Engine 1.0 -> 2.x: put Engine 1.0 back as export-v1.sh found it.
#
#   bash rollback-v1.sh [<export dir>]     default /opt/panelalpha/migration/v1
#
# Safe from any point after the export began, which is how the installer uses it when a migration fails:
# Engine 1.0 never moved, moved with 2.x half installed, or moved with 2.x running. Engine 2.x's tree is
# kept at /opt/panelalpha/shared-hosting-v2-<time> for diagnosis; its volumes go, they only hold what
# the import put there. CSF comes back the way Engine 1.0's installer sets it up. Site files in /home are
# shared by both and stay as they are.
set -euo pipefail

IN=${1:-/opt/panelalpha/migration/v1}
ENGINE=/opt/panelalpha/shared-hosting
HERE=$(cd "$(dirname "$0")" && pwd)
ASIDE=/opt/panelalpha/shared-hosting-v1
VOLUMES="core-storage database-core-data database-users-data"

say() { printf '>>> %s\n' "$*"; }
die() { printf '[ERROR] %s\n' "$*" >&2; exit 1; }
# shellcheck source=exim-bridge.sh
. "$HERE/exim-bridge.sh"

engine_version() { # <engine dir>
    sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$1/core/config/system.php" 2>/dev/null | head -n1
}

[ "$(id -u)" = 0 ] || die "run as root"
[ -f "$IN/accounts.txt" ] || die "no export in $IN"
ACCOUNTS=$(cat "$IN/accounts.txt")

case "$(engine_version "$ENGINE")" in
1.*)
    [ ! -d "$ASIDE" ] || die "both $ENGINE and $ASIDE hold Engine 1.0; resolve by hand"
    say "Engine 1.0 was never set aside: putting back any volume the export moved"
    for v in $VOLUMES; do
        if ! docker volume inspect "shared-hosting_$v" >/dev/null 2>&1 && docker volume inspect "v1backup_$v" >/dev/null 2>&1; then
            docker volume create "shared-hosting_$v" >/dev/null
            docker run --rm -v "v1backup_$v:/from:ro" -v "shared-hosting_$v:/to" alpine sh -c 'cp -a /from/. /to/'
        fi
    done
    MOVED=0
    ;;
*)
    [ -d "$ASIDE" ] || die "no Engine 1.0 at $ASIDE"
    for v in $VOLUMES; do docker volume inspect "v1backup_$v" >/dev/null || die "volume v1backup_$v is missing"; done
    MOVED=1
    ;;
esac

if [ "$MOVED" = 1 ]; then
    if [ -d "$ENGINE" ]; then
        say "Stopping Engine 2.x and its accounts"
        # Every account 2.x runs, not only 1.0's: a project made on 2.x after the move (a Docker project, the panel)
        # would otherwise stay as a stopped container that Docker starts again at its next restart, and its bind
        # mounts would recreate users/<name> as empty directories in whichever engine tree is in place then.
        for u in $ACCOUNTS $(cd "$ENGINE/users" 2>/dev/null && ls -d -- */ 2>/dev/null | tr -d /); do
            docker rm -f "$u" >/dev/null 2>&1 || true
        done
        if [ -f "$ENGINE/docker-compose.yml" ]; then
            (cd "$ENGINE" && COMPOSE_PROFILES='*' docker compose down --remove-orphans) || true
        fi
        # 2.x boot units run scripts from its own tree. /home stays mounted nosuid,nodev until the next
        # boot, which Engine 1.0 does not mind.
        for unit in panelalpha-tenant-guard panelalpha-home-mounts panelalpha-quota; do
            systemctl disable "$unit.service" >/dev/null 2>&1 || true
        done
        systemctl stop panelalpha-tenant-guard.service >/dev/null 2>&1 || true
        kept="/opt/panelalpha/shared-hosting-v2-$(date +%Y%m%d%H%M%S)"
        mv "$ENGINE" "$kept"
        say "Engine 2.x tree kept at $kept"
    fi

    say "Restoring Engine 1.0's volumes"
    for v in $VOLUMES; do
        docker volume rm "shared-hosting_$v" >/dev/null 2>&1 || true
        docker volume create "shared-hosting_$v" >/dev/null
        docker run --rm -v "v1backup_$v:/from:ro" -v "shared-hosting_$v:/to" alpine sh -c 'cp -a /from/. /to/'
    done

    say "Restoring the engine tree and host configuration"
    mv "$ASIDE" "$ENGINE"
    [ -f "$IN/panelalpha-letsencrypt" ] && cp -p "$IN/panelalpha-letsencrypt" /etc/cron.d/
    tar xzpf "$IN/host-config.tgz" -C / --numeric-owner etc/monit/conf.d/panelalpha.conf 2>/dev/null || true
    systemctl reload monit >/dev/null 2>&1 || true

    say "Firewall: ufw and fail2ban off, CSF back"
    if command -v ufw >/dev/null; then ufw --force disable >/dev/null || true; fi
    systemctl disable --now fail2ban >/dev/null 2>&1 || true
    if [ ! -x /usr/sbin/csf ]; then
        bash "$ENGINE/scripts/csf.sh" --install >"$IN/csf-reinstall.log" 2>&1 || say "CSF install reported errors; see $IN/csf-reinstall.log"
    fi
    tar xzpf "$IN/host-config.tgz" -C / --numeric-owner etc/csf
    # In this order: a CSF restart flushes every chain, Docker's NAT and forwarding included, and only a
    # Docker restart writes those back. The other way round, containers lose all outbound traffic
    # while sites on the host network still answer.
    csf -ra >/dev/null 2>&1 || true
    systemctl restart docker
fi

remove_exim_redirect
point_exim_at_bridge "$ENGINE"
say "Starting Engine 1.0"
(cd "$ENGINE" && docker compose up -d)
for u in $ACCOUNTS; do
    docker compose -f "$ENGINE/users/$u/docker-compose.yml" up -d >/dev/null || say "WARNING: could not start $u"
done
timeout 30 docker run --rm alpine nslookup github.com >/dev/null 2>&1 ||
    say "WARNING: containers cannot resolve names; check 'iptables -t nat -S | grep MASQUERADE'"
exim_answers ||
    say "WARNING: Exim does not answer on Docker's bridge, so sites cannot send mail; see 'docker exec shared-hosting-exim-1 tail /var/log/exim4/mainlog'"
for _ in $(seq 1 30); do
    docker exec shared-hosting-core-1 php artisan system:version >/dev/null 2>&1 && break
    sleep 2
done
say "Engine $(docker exec shared-hosting-core-1 php artisan system:version 2>/dev/null | tr -d '\r') is back"
