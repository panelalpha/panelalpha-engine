#!/usr/bin/env bash
# Engine 1.0 -> 2.x, step 1 of 3: freeze Engine 1.0, export its data, and set it aside untouched.
#
#   bash export-v1.sh [<out dir>]        default /opt/panelalpha/migration/v1
#
# Sites are down from the freeze until import-v2.sh has rebuilt them on 2.x.
# Nothing here is deleted: the engine tree moves to /opt/panelalpha/shared-hosting-v1, and its
# Docker volumes are copied to v1backup_* before the originals are removed (2.x creates its own
# under the same names). rollback-v1.sh puts everything back.
set -euo pipefail

OUT=${1:-/opt/panelalpha/migration/v1}
ENGINE=/opt/panelalpha/shared-hosting
HERE=$(cd "$(dirname "$0")" && pwd)
ASIDE=/opt/panelalpha/shared-hosting-v1
VOLUMES="core-storage database-core-data database-users-data"
SYSTEM_USERS="'root','mariadb.sys','healthcheck','mysql',''"

say() { printf '>>> %s\n' "$*"; }
die() { printf '[ERROR] %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "run as root"
[ -f "$ENGINE/docker-compose.yml" ] || die "no engine at $ENGINE"
[ ! -e "$ASIDE" ] || die "$ASIDE already exists: an earlier export was not rolled back"
version=$(sed -nE "s/.*'version'[[:space:]]*=>[[:space:]]*'([^']+)'.*/\1/p" "$ENGINE/core/config/system.php" | head -n1)
case "$version" in 1.*) ;; *) die "this host runs engine '$version', not 1.x" ;; esac
mkdir -p "$OUT"
chmod 700 "$OUT"

CORE_PASS=$(grep '^CORE_MYSQL_PASSWORD=' "$ENGINE/.env" | cut -d= -f2-)
SITES_PASS=$(grep '^USERS_MYSQL_ROOT_PASSWORD=' "$ENGINE/.env" | cut -d= -f2-)
CORE_DB=shared-hosting-database-core-1
SITES_DB=shared-hosting-database-users-1
core_sql() { docker exec -e MYSQL_PWD="$CORE_PASS" "$CORE_DB" mariadb -ucore core -N -B -r "$@"; }
sites_sql() { docker exec -e MYSQL_PWD="$SITES_PASS" "$SITES_DB" mariadb -uroot -N -B -r "$@"; }
# shellcheck source=table-checksums.sh
. "$HERE/table-checksums.sh"
# shellcheck source=exim-bridge.sh
. "$HERE/exim-bridge.sh"

core_sql -e 'SELECT 1' >/dev/null || die "cannot reach the core database"
sites_sql -e 'SELECT 1' >/dev/null || die "cannot reach the tenant database server"

ACCOUNTS=$(core_sql -e 'SELECT username FROM users ORDER BY id')
echo "$version" >"$OUT/engine-version"
# The webserver the sites run behind, for import-v2.sh to put back; a LiteSpeed licence goes with it.
webserver=$(basename "$(readlink -f "$ENGINE/docker-compose.yml-webserver")" | sed 's/^docker-compose\.yml-//')
case "$webserver" in apache | nginx | nginx-proxy | litespeed | openlitespeed) ;; *) webserver=nginx-proxy ;; esac
echo "$webserver" >"$OUT/webserver"
[ -f "$ENGINE/webserver-config/litespeed/serial.no" ] && cp -p "$ENGINE/webserver-config/litespeed/serial.no" "$OUT/litespeed-serial.no"
echo "$ACCOUNTS" >"$OUT/accounts.txt"
docker ps -a --format '{{.Names}}\t{{.Image}}\t{{.Status}}' | sort >"$OUT/containers.txt"
say "Engine $version behind $webserver, accounts: $(echo $ACCOUNTS)"

say "Freezing: stopping the API, scheduler, file access and every account (databases keep running)"
for c in core cron webserver pure-ftpd sftp phpmyadmin-users lighthouse exim nginx metrics; do
    docker stop "shared-hosting-$c-1" >/dev/null 2>&1 || true
done
for u in $ACCOUNTS; do
    docker compose -f "$ENGINE/users/$u/docker-compose.yml" stop >/dev/null 2>&1 || docker stop "$u" >/dev/null 2>&1 || true
done

say "Exporting core records"
mkdir -p "$OUT/core"
for table in $(core_sql -e "SELECT table_name FROM information_schema.tables WHERE table_schema='core' AND table_name NOT IN ('migrations','server_metrics','failed_jobs','password_resets','mysql_sso_tokens') ORDER BY 1"); do
    pairs=$(core_sql -e "SELECT GROUP_CONCAT(CONCAT('''', column_name, ''', \`', column_name, '\`') ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema='core' AND table_name='$table'")
    core_sql -e "SET SESSION group_concat_max_len = 1073741824; SELECT COALESCE(JSON_ARRAYAGG(JSON_OBJECT($pairs) ORDER BY id), '[]') FROM \`$table\`" >"$OUT/core/$table.json"
    printf '    %-24s %s rows\n' "$table" "$(core_sql -e "SELECT COUNT(*) FROM \`$table\`")"
done
docker exec -e MYSQL_PWD="$CORE_PASS" "$CORE_DB" mariadb-dump -ucore --single-transaction --no-tablespaces core | gzip >"$OUT/core-full.sql.gz"

say "Exporting tenant databases"
DBS=$(sites_sql -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ('mysql','sys','performance_schema','information_schema') ORDER BY 1")
printf '%s' "${DBS:+$DBS$'\n'}" >"$OUT/sites-databases.txt"
table_checksums "$OUT/sites-databases.txt" >"$OUT/sites-checksums.tsv"
# A view over a table that is gone answers nothing and stops mariadb-dump: left out, its definition kept in the export.
rm -f "$OUT/broken-views.sql"
skip_views=()
while IFS=$'\t' read -r db view; do
    [ -n "$view" ] || continue
    sites_sql -e "SHOW FIELDS FROM $(quoted_name "$db").$(quoted_name "$view")" </dev/null >/dev/null 2>&1 && continue
    say "    left out the view $db.$view: it does not work on Engine 1.0 either (definition in $OUT/broken-views.sql)"
    sites_sql -e "SHOW CREATE VIEW $(quoted_name "$db").$(quoted_name "$view")" </dev/null 2>/dev/null | cut -f2 >>"$OUT/broken-views.sql" || true
    skip_views+=("--ignore-table=$db.$view")
done < <(sites_sql -e "SELECT table_schema, table_name FROM information_schema.views WHERE table_schema NOT IN ('mysql','sys','performance_schema','information_schema')")
if [ -n "$DBS" ]; then
    # shellcheck disable=SC2086 # one argument per database
    docker exec -e MYSQL_PWD="$SITES_PASS" "$SITES_DB" mariadb-dump -uroot --single-transaction --routines --triggers --events \
        "${skip_views[@]}" --add-drop-database --databases $DBS
fi | gzip >"$OUT/sites-databases.sql.gz"
say "Exporting tenant database users and grants (passwords as hashes)"
sites_sql -e "SELECT CONCAT(QUOTE(user), '@', QUOTE(host)) FROM mysql.user WHERE user NOT IN ($SYSTEM_USERS) ORDER BY user, host" |
    while read -r account; do
        printf '%s;\n' "$(sites_sql -e "SHOW CREATE USER $account")"
        sites_sql -e "SHOW GRANTS FOR $account" | sed 's/$/;/'
    done >"$OUT/sites-users.sql"
echo "FLUSH PRIVILEGES;" >>"$OUT/sites-users.sql"
chmod 600 "$OUT/sites-users.sql"
printf '    %s databases, %s database users\n' "$(wc -l <"$OUT/sites-databases.txt")" "$(grep -c '^CREATE USER' "$OUT/sites-users.sql" || true)"

say "Saving account configuration (certificates, crontabs, PHP settings), FTP/SFTP logins and host configuration"
(cd "$ENGINE" && tar czpf "$OUT/account-config.tgz" --numeric-owner \
    $(for u in $ACCOUNTS; do for p in ssl-certs crontabs php; do [ -e "users/$u/$p" ] && echo "users/$u/$p"; done; done) \
    $( [ -d config/modsecurity ] && echo config/modsecurity))
# FTP and SFTP logins live in the engine tree, not in core: pure-ftpd's passwd file (its .pdb is rebuilt from it at
# start) and the SFTP container's logins.conf, with the SSH host keys clients already trust.
(cd "$ENGINE" && tar czpf "$OUT/logins.tgz" --numeric-owner --ignore-failed-read \
    pureftpd/pureftpd.passwd config/sftp/logins.conf \
    config/sftp/ssh_host_ed25519_key config/sftp/ssh_host_ed25519_key.pub \
    config/sftp/ssh_host_rsa_key config/sftp/ssh_host_rsa_key.pub 2>/dev/null) || true
chmod 600 "$OUT/logins.tgz" 2>/dev/null || true
tar czpf "$OUT/host-config.tgz" --numeric-owner -C / --ignore-failed-read \
    etc/csf etc/letsencrypt var/lib/letsencrypt etc/cron.d/panelalpha-letsencrypt etc/monit/conf.d/panelalpha.conf \
    etc/passwd etc/group etc/shadow etc/gshadow 2>/dev/null || true
crontab -l >"$OUT/root.crontab" 2>/dev/null || true

say "Stopping Engine 1.0"
for u in $ACCOUNTS; do
    docker compose -f "$ENGINE/users/$u/docker-compose.yml" down >/dev/null 2>&1 || docker rm -f "$u" >/dev/null 2>&1 || true
done
(cd "$ENGINE" && docker compose down --remove-orphans)
remove_exim_redirect

say "Copying its volumes to v1backup_* and removing the originals"
# Every entry's type, size and content: block counts differ between a volume and its copy.
volume_digest() { docker run --rm -v "$1:/v:ro" alpine sh -c 'cd /v && find . | sort | while IFS= read -r p; do if [ -f "$p" ] && [ ! -L "$p" ]; then printf "%s %s\n" "$p" "$(md5sum <"$p" | cut -c1-32)"; else printf "%s %s\n" "$p" "$(stat -c %F "$p")"; fi; done | md5sum | cut -c1-32'; }
for v in $VOLUMES; do
    src="shared-hosting_$v" dst="v1backup_$v"
    docker volume inspect "$src" >/dev/null 2>&1 || continue
    docker volume create "$dst" >/dev/null
    docker run --rm -v "$src:/from:ro" -v "$dst:/to" alpine sh -c 'find /to -mindepth 1 -delete; cp -a /from/. /to/'
    a=$(volume_digest "$src")
    b=$(volume_digest "$dst")
    [ "$a" = "$b" ] || die "copy of $src differs from the original; original kept"
    docker volume rm "$src" >/dev/null
    printf '    %-34s -> %s (digest %s)\n' "$src" "$dst" "$a"
done

say "Setting the engine tree aside"
mv "$ENGINE" "$ASIDE"
mv /etc/cron.d/panelalpha-letsencrypt "$OUT/" 2>/dev/null || true

say "Done. Engine 1.0 is stopped and kept at $ASIDE; the export is in $OUT."
say "Next: install Engine 2.x, then run import-v2.sh $OUT"
