#!/bin/bash
#
# Waits until the sites database has finished its first start and its root signs in with the engine's password.
#
#   bash scripts/sites-db-ready.sh /opt/panelalpha/shared-hosting/docker-compose.yml [seconds to wait, 120]
#
# On its first start the image runs a temporary server that sets root's password, then restarts it. The server it
# keeps runs as the container's first process. When the temporary server does not answer within 30 seconds, on a slow
# disk, the image gives up, and its next start takes the database as set up: root then has no password, for good. The
# image's own setup is run again there, which only a root without a password lets it do.

set -uo pipefail

COMPOSE_FILE="${1:?usage: sites-db-ready.sh <engine compose file> [seconds to wait]}"
LIMIT="${2:-120}"

log() { echo "sites-db-ready: $*" >&2; }
in_sites_db() { docker compose -f "$COMPOSE_FILE" exec -T sites-db "$@" </dev/null; }

started() { [ "$(in_sites_db cat /proc/1/comm 2>/dev/null | tr -d '\r')" = mariadbd ]; }
root_signs_in() {
    in_sites_db sh -c 'MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-$MYSQL_ROOT_PASSWORD}" exec mariadb -uroot -e "SELECT 1"' >/dev/null 2>&1
}
root_has_no_password() { in_sites_db mariadb -uroot --skip-password -e 'SELECT 1' >/dev/null 2>&1; }
finish_setup() {
    log "the first start of the sites database was cut short; finishing its setup"
    in_sites_db bash -c '. /usr/local/bin/docker-entrypoint.sh; docker_setup_env mariadbd; docker_setup_db' >&2
}

waited=0
while :; do
    if started; then
        root_signs_in && exit 0
        if root_has_no_password; then
            finish_setup && root_signs_in && exit 0
        fi
    fi
    if [ "$waited" -ge "$LIMIT" ]; then
        log "the sites database did not let root in within ${LIMIT}s"
        exit 1
    fi
    [ "$waited" -gt 0 ] || log "waiting for the sites database to finish starting"
    sleep 2
    waited=$((waited + 2))
done
