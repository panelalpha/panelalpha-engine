#!/usr/bin/env bash
# Engine 1.0 -> 2.x, step 3 of 3: load what export-v1.sh saved into a freshly installed Engine 2.x.
#
#   bash import-v2.sh [<export dir>]     default /opt/panelalpha/migration/v1
#
# Order matters: tenant databases and their users first (the sites connect to them on start), then
# core's records, then each account's certificates, crontab and PHP settings, and only then the
# rebuild that writes the 2.x account stacks and vhosts and starts every account.
set -euo pipefail

IN=${1:-/opt/panelalpha/migration/v1}
ENGINE=/opt/panelalpha/shared-hosting
HERE=$(cd "$(dirname "$0")" && pwd)

say() { printf '>>> %s\n' "$*"; }
die() { printf '[ERROR] %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "run as root"
[ -f "$IN/sites-databases.sql.gz" ] && [ -d "$IN/core" ] || die "no export in $IN (run export-v1.sh first)"
version=$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$ENGINE/core/config/system.php" | head -n1)
case "$version" in 2.*) ;; *) die "this host runs engine '$version', not 2.x: install Engine 2.x first" ;; esac

container() { docker ps --format '{{.Names}}' | grep -xE "$1" | head -n1; }
CORE=$(container 'shared-hosting-core-1')
SITES_DB=$(container 'shared-hosting-(sites-db|database-users)-1')
[ -n "$CORE" ] && [ -n "$SITES_DB" ] || die "core or sites-db is not running"
SITES_PASS=$(grep '^USERS_MYSQL_ROOT_PASSWORD=' "$ENGINE/.env" | cut -d= -f2-)
sites_sql() { docker exec -i -e MYSQL_PWD="$SITES_PASS" "$SITES_DB" mariadb -uroot -N -B -r "$@"; }
# shellcheck source=table-checksums.sh
. "$HERE/table-checksums.sh"

artisan() { docker exec "$CORE" php /var/www/html/artisan "$@"; }
ACCOUNTS=$(cat "$IN/accounts.txt")
say "Engine $version; importing accounts: $(echo $ACCOUNTS)"

say "Tenant databases"
bash "$ENGINE/scripts/sites-db-ready.sh" "$ENGINE/docker-compose.yml" 600 || die "the sites database is not ready (above)"
existing=$(sites_sql -N -e "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name IN (''$(sed "s/.*/,'&'/" "$IN/sites-databases.txt" | tr -d '\n'))")
total=$(wc -l <"$IN/sites-databases.txt")
if [ "$existing" = "$total" ] && [ "${REUSE_IMPORTED_DATABASES:-0}" = 1 ]; then
    say "    all $total databases are already here (REUSE_IMPORTED_DATABASES=1): not imported again"
else
    [ "$existing" = 0 ] || die "sites-db already holds $existing of the $total databases to import"
    gunzip -c "$IN/sites-databases.sql.gz" | sites_sql
    sites_sql <"$IN/sites-users.sql"
fi
table_checksums "$IN/sites-databases.txt" >"$IN/sites-checksums.imported.tsv"
if ! cmp -s "$IN/sites-checksums.tsv" "$IN/sites-checksums.imported.tsv"; then
    diff "$IN/sites-checksums.tsv" "$IN/sites-checksums.imported.tsv" | head -20 >&2
    die "the imported tenant databases differ from Engine 1.0's (above); no site was started"
fi
say "    every table matches Engine 1.0's row count and checksum ($(wc -l <"$IN/sites-checksums.tsv") tables)"
printf '    %s databases, %s users\n' "$(wc -l <"$IN/sites-databases.txt")" "$(grep -c '^CREATE USER' "$IN/sites-users.sql" || true)"

say "Core records"
docker exec "$CORE" rm -rf /tmp/v1core
docker cp "$IN/core" "$CORE:/tmp/v1core"
docker cp "$HERE/import-core.php" "$CORE:/tmp/import-core.php"
docker exec "$CORE" php /tmp/import-core.php /tmp/v1core
docker exec "$CORE" rm -rf /tmp/v1core /tmp/import-core.php
artisan domains:list | tail -n 2 | sed 's/^/    /'

say "Account certificates, crontabs and PHP settings; custom ModSecurity rules"
gzip -t "$IN/account-config.tgz"
for kept in 'users/*/ssl-certs' 'users/*/crontabs/www-data' 'users/*/php/*/custom.ini'; do
    # tar fails on a pattern nothing matches, such as the crontabs of a host without a cron job.
    if tar tzf "$IN/account-config.tgz" --wildcards "$kept" >/dev/null 2>&1; then
        tar xzpf "$IN/account-config.tgz" -C "$ENGINE" --numeric-owner --wildcards "$kept"
    fi
done
tar xzpf "$IN/account-config.tgz" -C "$ENGINE" --numeric-owner \
    config/modsecurity/rulesets/custom/rules/custom.conf 2>/dev/null || true

say "Rebuilding every account on 2.x (account stacks, vhosts, containers)"
# project:rebuild first asks compose whether the account runs, and the root broker refuses a compose file
# that does not exist, so the rebuild would stop before writing one. It overwrites this placeholder.
for u in $ACCOUNTS; do
    f="$ENGINE/users/$u/docker-compose.yml"
    [ -e "$f" ] && continue
    mkdir -p "$ENGINE/users/$u"
    printf 'services: {}\n' >"$f"
    chown www-data:www-data "$f"
done
# Back behind the webserver Engine 1.0 used, at the edge: it keeps 80/443 and serves the PHP sites
# itself, and nginx-proxy works behind it on 127.0.0.1:8099 for Docker projects and the panel
# (edge mode, webserver.sh --proxy-server). The switch rebuilds every account itself, onto that
# webserver's PHP stack; nginx-proxy is 2.x's own, so only a rebuild is needed there.
WEBSERVER=$(cat "$IN/webserver" 2>/dev/null || echo nginx-proxy)
# One account that cannot be rebuilt does not undo the move: it is named here and at the end.
if [ "$WEBSERVER" = nginx-proxy ]; then
    artisan project:rebuild --all --allow-failures -v | tee "$IN/rebuild.log"
else
    say "Engine 1.0 served the sites with $WEBSERVER: it stays at the edge, nginx-proxy behind it for Docker projects"
    serial=()
    [ -f "$IN/litespeed-serial.no" ] && serial=("--serial-no=$(cat "$IN/litespeed-serial.no")")
    WEBSERVER_SWITCH_ALLOW_FAILURES=1 bash "$ENGINE/scripts/webserver.sh" --proxy-server "$WEBSERVER" "${serial[@]}" |
        tee "$IN/rebuild.log"
    edge=$(sed -n 's/.*com\.panelalpha\.webserver=\([a-z-]*\).*/\1/p' "$ENGINE/docker-compose.yml-webserver" | head -n1)
    internal=$(readlink "$ENGINE/docker-compose.yml-proxy-internal" 2>/dev/null || true)
    if [ "$edge" != "$WEBSERVER" ] || [[ "$internal" != *-proxy-internal-nginx-proxy ]]; then
        die "the switch to $WEBSERVER at the edge did not finish (edge: ${edge:-none}, internal proxy: ${internal:-none})"
    fi
fi
sed -n 's/.*Not rebuilt: \([A-Za-z0-9_. -]*\).*/\1/p' "$IN/rebuild.log" | tail -n1 | tr ' ' '\n' | sed '/^$/d' >"$IN/not-rebuilt.txt"
# The rebuild above writes each account's php/<version>/ from 2.x's templates, an empty custom.ini included: 1.0's
# settings go back over it, and an account that has any restarts so its PHP handler reads them.
say "PHP custom.ini settings back over the rebuilt accounts"
tar xzpf "$IN/account-config.tgz" -C "$ENGINE" --numeric-owner --wildcards 'users/*/php/*/custom.ini' 2>/dev/null || true
for u in $ACCOUNTS; do
    if [ -n "$(find "$ENGINE/users/$u/php" -name custom.ini -size +0 2>/dev/null | head -n1)" ]; then
        docker restart "$u" >/dev/null 2>&1 || say "    could not restart $u: its PHP settings apply at its next restart"
    fi
done

# FTP and SFTP logins: core's rows are imported, but the servers read their own files. pure-ftpd rebuilds its .pdb
# from the passwd file and the SFTP container syncs its users from logins.conf when they start; the SSH host keys
# stay the ones clients already trust.
if [ -f "$IN/logins.tgz" ]; then
    say "FTP and SFTP logins, and the SFTP host keys"
    tar xzpf "$IN/logins.tgz" -C "$ENGINE" --numeric-owner
    # 1.0's file can still name the logins of an account it deleted; written again from the imported rows.
    artisan system:sftp:rebuild || say "    could not rebuild the SFTP logins: run 'pae system:sftp:rebuild'"
    for svc in ftp sftp; do
        c=$(docker ps -a --format '{{.Names}}' | grep -xE "shared-hosting-($svc|pure-$svc)-1" | head -n1)
        if [ -n "$c" ]; then
            docker restart "$c" >/dev/null 2>&1 || say "    could not restart $c"
        fi
    done
fi

# What the installer runs over existing accounts on every update; there were none when it ran.
artisan projects:install-once --all || true
artisan project:network:move --all || true
artisan projects:php-config:refresh --all || true
artisan project:cpu-limit:apply --all || true
artisan projects:domain-config:refresh --all ||
    say "    could not rewrite every domain's configuration: 'pae projects:domain-config:refresh --all' retries"
artisan projects:wp-config:restrict --all ||
    say "    could not restrict every wp-config.php: 'pae projects:wp-config:restrict --all' retries"
artisan projects:config-mounts:restrict --all || true
artisan project:quota:rebuild --all || true
artisan system:modsec:rebuild || true
# In full: the SMTP relay 1.0 sent through is among the settings just imported.
artisan system:exim:rebuild || say "    could not write the mail configuration: 'pae system:exim:rebuild' retries"

say "Account containers"
for u in $ACCOUNTS; do
    printf '    %-20s %s\n' "$u" "$(docker inspect "$u" --format '{{.Config.Image}} {{.State.Status}}' 2>&1)"
done
while IFS= read -r u; do
    say "WARNING: $u could not be rebuilt and its sites may be down: 'pae project:rebuild --project=$u' retries (why: $IN/rebuild.log)"
done <"$IN/not-rebuilt.txt"
say "Done. Compare with: bash inventory.sh <dir> --columns-from <before dir>, then compare.sh <before> <after>"
