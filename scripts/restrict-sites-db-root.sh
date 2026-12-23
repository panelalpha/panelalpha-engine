#!/bin/bash
#
# The sites database's root may sign in from core's network only, not from
# anywhere. The MariaDB image creates `root'@'%'`, and sites-db sits on
# pash-tenants, where every account container reaches it on 3306. Core is the
# only remote user of that account, and it reaches sites-db on
# pash-default-network (`project:network:move --all` runs before this on every
# update).
#
#   bash scripts/restrict-sites-db-root.sh /opt/panelalpha/shared-hosting/docker-compose.yml
#
# `RENAME USER` moves root's password and every grant it holds as they are, so
# core goes on with the password it has; a later run renames the account again
# if the network got another subnet, and drops a `root'@'%'` the image created
# anew beside it. Inside sites-db `root'@'localhost'` stays, for the broker's
# dumps and imports. Idempotent; run by the installer on every install and update.

set -uo pipefail

COMPOSE_FILE="${1:?usage: restrict-sites-db-root.sh <engine compose file>}"
NETWORK="${SITES_DB_ADMIN_NETWORK:-pash-default-network}"

log() { echo "restrict-sites-db-root: $*" >&2; }

# Runs SQL from stdin in sites-db as root@localhost, with the password the container was started with; it never
# reaches an argument list.
sql() {
    docker compose -f "$COMPOSE_FILE" exec -T sites-db \
        sh -c 'MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:-}}" exec mariadb -uroot -N -B'
}

# 172.18.0.0/16 -> 172.18.0.0/255.255.0.0, the netmask form a MariaDB host takes; nothing for an IPv6 subnet.
mariadb_host() {
    local cidr="$1" ip bits a b c d mask net
    [[ "$cidr" =~ ^([0-9]+)\.([0-9]+)\.([0-9]+)\.([0-9]+)/([0-9]+)$ ]] || return 1
    a=${BASH_REMATCH[1]} b=${BASH_REMATCH[2]} c=${BASH_REMATCH[3]} d=${BASH_REMATCH[4]} bits=${BASH_REMATCH[5]}
    ((bits >= 8 && bits <= 32)) || return 1
    mask=$(((0xFFFFFFFF << (32 - bits)) & 0xFFFFFFFF))
    ip=$(((a << 24) | (b << 16) | (c << 8) | d))
    net=$((ip & mask))
    printf '%d.%d.%d.%d/%d.%d.%d.%d\n' \
        $((net >> 24 & 255)) $((net >> 16 & 255)) $((net >> 8 & 255)) $((net & 255)) \
        $((mask >> 24 & 255)) $((mask >> 16 & 255)) $((mask >> 8 & 255)) $((mask & 255))
}

if ! docker compose -f "$COMPOSE_FILE" ps --status running --services 2>/dev/null | grep -qx sites-db; then
    log "sites-db is not running; its root account is left as it is"
    exit 0
fi

if ! bash "$(dirname "${BASH_SOURCE[0]}")/sites-db-ready.sh" "$COMPOSE_FILE" "${SITES_DB_WAIT:-120}"; then
    log "root may still sign in to the sites database from anywhere"
    exit 1
fi

want=""
for subnet in $(docker network inspect "$NETWORK" --format '{{range .IPAM.Config}}{{.Subnet}} {{end}}' 2>/dev/null); do
    want=$(mariadb_host "$subnet") && break
    want=""
done
if [ -z "$want" ]; then
    log "no IPv4 subnet on ${NETWORK}; root may still sign in to the sites database from anywhere"
    exit 1
fi

if ! hosts=$(echo "SELECT host FROM mysql.user WHERE user = 'root';" | sql); then
    log "could not read the sites database's accounts; root may still sign in from anywhere"
    exit 1
fi

# Only the hosts this script owns: anywhere, and a network in netmask form it named before.
remote=()
while IFS= read -r host; do
    host=${host%$'\r'}
    if [ "$host" = '%' ] || [[ "$host" =~ ^[0-9.]+/[0-9.]+$ ]]; then
        remote+=("$host")
    fi
done <<<"$hosts"

statements=""
keep=""
for host in "${remote[@]}"; do
    [ "$host" = "$want" ] && keep="$want"
done
if [ -z "$keep" ]; then
    # '%' first: it is what core signs in with on a host from before this.
    for host in '%' "${remote[@]}"; do
        if printf '%s\n' "${remote[@]}" | grep -qxF -- "$host"; then
            statements+="RENAME USER 'root'@'${host}' TO 'root'@'${want}';"$'\n'
            keep="$host"
            break
        fi
    done
fi
if [ -z "$keep" ]; then
    log "root has no account core can sign in with from ${NETWORK} (${want}); left as it is"
    exit 1
fi
for host in "${remote[@]}"; do
    [ "$host" = "$keep" ] || [ "$host" = "$want" ] || statements+="DROP USER IF EXISTS 'root'@'${host}';"$'\n'
done

[ -n "$statements" ] || exit 0
if ! printf '%s' "$statements" | sql; then
    log "could not restrict root to ${want}; root may still sign in to the sites database from anywhere"
    exit 1
fi
log "root signs in to the sites database from ${NETWORK} (${want}) only"
