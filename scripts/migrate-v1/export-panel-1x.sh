#!/usr/bin/env bash
# PanelAlpha panel 1.x -> the new panel: export the old panel's data, read by the new panel's `php artisan panel:import-1x`.
#
#   bash export-panel-1x.sh [--keep-running | --set-aside] [<out dir>]      default /opt/panelalpha/panel-export
#
# Runs as root on the host of the old panel: the multi-server panel in /opt/panelalpha/app with its own database
# (database-api) or the one on another server that DB_HOST in .env-api names, or the single-server panel in
# /opt/panelalpha/app-lite, whose database lives in Engine 1.0's database-core on the same host. Writes every table of its
# MySQL database as JSON Lines (tables/<table>.jsonl, one row per line), plus manifest.json (versions, row counts, the old APP_KEY that
# the import needs to re-encrypt 2FA secrets and the other encrypted columns), and packs it all into
# <out dir>.tar.gz. Read it as a secret: it holds password hashes, API tokens and that key.
#
# The old panel's containers are stopped and removed first, apart from its database, so nothing changes while
# it is read and it does not keep managing the servers once the new panel takes over; its volumes stay.
# --keep-running leaves it up (a trial export).
# To go back to it: cd /opt/panelalpha/app && docker compose up -d
#
# --set-aside also stops its database and moves /opt/panelalpha/app to /opt/panelalpha/app-1x with its
# certificate cron, so this host can take an Engine (the installer refuses a host that holds the old panel).
# Its volumes stay. restore-panel-1x.sh puts it back.
set -euo pipefail

APP=${PANELALPHA_APP_DIR:-}
if [ -z "$APP" ]; then
    APP=/opt/panelalpha/app
    [ -f "$APP/.env-api" ] || [ ! -f /opt/panelalpha/app-lite/.env ] || APP=/opt/panelalpha/app-lite
fi
KEEP_RUNNING=0
SET_ASIDE=0
OUT=/opt/panelalpha/panel-export
for arg in "$@"; do
    case "$arg" in
    --keep-running) KEEP_RUNNING=1 ;;
    --set-aside) SET_ASIDE=1 ;;
    -*) echo "unknown option $arg" >&2; exit 2 ;;
    *) OUT=$arg ;;
    esac
done

say() { printf '>>> %s\n' "$*"; }
die() { printf '[ERROR] %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "run as root"
[ -f "$APP/docker-compose.yml" ] && [ -f "$APP/.env" ] || die "no PanelAlpha 1.x in $APP"
[ "$KEEP_RUNNING$SET_ASIDE" != 11 ] || die "--keep-running and --set-aside exclude each other"
# The panel's database when it is not the one of the container $DB is, as client options and for the messages.
DB_ARGS=()
DB_WHERE="its own database"
env_value() { sed -nE "s/^$2=\"?([^\"]*)\"?\$/\1/p" "$1" | tail -n1; }
if [ -f "$APP/.env-api" ]; then
    # Multi-server: its own MariaDB (database-api), credentials in .env, the Laravel key in .env-api.
    LAYOUT=multi-server
    DB_PASSWORD=$(env_value "$APP/.env" API_MYSQL_PASSWORD)
    DB_USER=panelalpha
    DB_NAME=panelalpha
    APP_KEY=$(env_value "$APP/.env-api" APP_KEY)
    [ -n "$DB_PASSWORD" ] || die "API_MYSQL_PASSWORD is not in $APP/.env"
    [ -n "$APP_KEY" ] || die "APP_KEY is not in $APP/.env-api"
    DB=$(cd "$APP" && docker compose ps -q database-api)
    [ -n "$DB" ] || die "the database-api container is not running"
    DB_HOST=$(env_value "$APP/.env-api" DB_HOST | tr -d '\r')
    case "$DB_HOST" in
    '' | database-api | database-api.palocal) ;;
    *)
        # On another server: database-api is unused then and may hold an old copy, so only its client is used. The
        # panel's containers get DB_PASSWORD from the compose file, which wins over the one in .env-api.
        DB_PORT=$(env_value "$APP/.env-api" DB_PORT | tr -d '\r')
        DB_USER=$(env_value "$APP/.env-api" DB_USERNAME | tr -d '\r')
        DB_NAME=$(env_value "$APP/.env-api" DB_DATABASE | tr -d '\r')
        [ -n "$DB_USER" ] && [ -n "$DB_NAME" ] || die "DB_DATABASE or DB_USERNAME is not in $APP/.env-api"
        api=$(cd "$APP" && docker compose ps -aq api | head -n1)
        if [ -n "$api" ]; then
            given=$(docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$api" | sed -n 's/^DB_PASSWORD=//p' | tail -n1)
            DB_PASSWORD=${given:-$DB_PASSWORD}
        fi
        # The panel does not verify the server's certificate either; without the option the client says so on every query.
        DB_ARGS=(--skip-ssl-verify-server-cert -h "$DB_HOST" -P "${DB_PORT:-3306}")
        DB_WHERE="$DB_NAME on $DB_HOST:${DB_PORT:-3306}"
        ;;
    esac
else
    # Single-server (app-lite): one .env, and the database is a schema in Engine 1.0's database-core.
    LAYOUT=single-server
    [ "$(env_value "$APP/.env" APP_SINGLE_SERVER)" = 1 ] || die "no PanelAlpha 1.x in $APP (no .env-api, APP_SINGLE_SERVER is not 1)"
    DB_PASSWORD=$(env_value "$APP/.env" DB_PASSWORD)
    DB_USER=$(env_value "$APP/.env" DB_USERNAME)
    DB_NAME=$(env_value "$APP/.env" DB_DATABASE)
    APP_KEY=$(env_value "$APP/.env" APP_KEY)
    [ -n "$DB_PASSWORD" ] && [ -n "$DB_USER" ] && [ -n "$DB_NAME" ] || die "DB_DATABASE, DB_USERNAME or DB_PASSWORD is not in $APP/.env"
    [ -n "$APP_KEY" ] || die "APP_KEY is not in $APP/.env"
    DB=$(docker ps -q --filter name='^shared-hosting-database-core-1$')
    [ -n "$DB" ] || die "Engine 1.0's database-core, which holds the single-server panel's database, is not running"
fi
[ ! -e "$OUT" ] || die "$OUT exists; move it away or name another directory"

# mariadb in newer images, mysql in Engine 1.0's MariaDB 10.7.
DBCLI=$(docker exec "$DB" sh -c 'command -v mariadb || command -v mysql' 2>/dev/null | head -n1)
[ -n "$DBCLI" ] || die "no mariadb or mysql client in the database container"
q() { docker exec -e MYSQL_PWD="$DB_PASSWORD" "$DB" "$DBCLI" "${DB_ARGS[@]}" -u"$DB_USER" "$DB_NAME" -N -r -B -e "SET SESSION group_concat_max_len = 1048576; $1"; }
# Asked before the old panel is stopped.
q "SELECT 1" >/dev/null || die "could not read the old panel's database ($DB_WHERE); nothing was changed"

if [ "$KEEP_RUNNING" = 0 ]; then
    say "Stopping the old panel (its database stays up)"
    services=$(cd "$APP" && docker compose config --services | grep -vx database-api || true)
    # Removed, not only stopped: the services run `restart: always`, which Docker starts again on its next
    # restart (a reboot, an Engine install), and the old panel would manage its servers beside the new one.
    # shellcheck disable=SC2086
    (cd "$APP" && docker compose rm -sf $services >/dev/null 2>&1)
fi

mkdir -p "$OUT/tables"
chmod 700 "$OUT"
say "Exporting the database ($DB_WHERE)"
tables=$(q "SELECT table_name FROM information_schema.tables WHERE table_schema = '$DB_NAME' AND table_type = 'BASE TABLE' ORDER BY table_name")
counts=""
for t in $tables; do
    cols=$(q "SELECT GROUP_CONCAT(CONCAT('''', column_name, ''', \`', column_name, '\`') ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = '$DB_NAME' AND table_name = '$t'")
    # One row per line: JSON_OBJECT escapes every control character, so a row never spans lines.
    q "SELECT JSON_OBJECT($cols) FROM \`$t\`" > "$OUT/tables/$t.jsonl"
    n=$(q "SELECT COUNT(*) FROM \`$t\`")
    [ "$(wc -l < "$OUT/tables/$t.jsonl")" = "$n" ] || die "$t: $n rows, but $(wc -l < "$OUT/tables/$t.jsonl") lines were written"
    counts="$counts\"$t\": $n,"
done

# A JSON string: backslashes and quotes escaped, line breaks as spaces (the revision is one hash per line).
json_str() { printf '"%s"' "$(printf '%s' "$1" | tr '\n\r\t' '   ' | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')"; }
revision=$(q "SELECT value FROM system_settings WHERE name = 'revision'" 2>/dev/null || true)
cat > "$OUT/manifest.json" <<JSON
{
  "format": 1,
  "source": "panelalpha-1.x",
  "layout": "$LAYOUT",
  "exported_at": "$(date -u +%Y-%m-%dT%H:%M:%SZ)",
  "host": $(json_str "$(hostname -f 2>/dev/null || hostname)"),
  "revision": $(json_str "$revision"),
  "app_version_file": $(json_str "$(cat "$APP/version" 2>/dev/null)"),
  "app_key": $(json_str "$APP_KEY"),
  "stopped": $([ "$KEEP_RUNNING" = 0 ] && echo true || echo false),
  "rows": {${counts%,}}
}
JSON
tar czf "$OUT.tar.gz" -C "$(dirname "$OUT")" "$(basename "$OUT")"
chmod 600 "$OUT.tar.gz"
say "It holds $(q "SELECT CONCAT((SELECT COUNT(*) FROM admins), ' admins, ', (SELECT COUNT(*) FROM users), ' users and ', (SELECT COUNT(*) FROM servers), ' servers')")"
say "Exported $(echo "$tables" | wc -w) tables to $OUT.tar.gz ($(du -h "$OUT.tar.gz" | cut -f1))"
if [ "$SET_ASIDE" = 1 ]; then
    say "Setting the old panel aside"
    echo "$APP" > "$OUT/app-dir"
    (cd "$APP" && docker compose down >/dev/null 2>&1)
    { command -v ufw >/dev/null && ufw status | head -n1 || echo "Status: absent"; } > "$OUT/ufw-before.txt"
    systemctl is-active fail2ban > "$OUT/fail2ban-before.txt" 2>/dev/null || true
    [ ! -f /etc/cron.d/panelalpha-letsencrypt ] || mv /etc/cron.d/panelalpha-letsencrypt "$OUT/"
    mv "$APP" "$APP-1x"
    say "The old panel is in $APP-1x, stopped, its volumes kept. To go back to it: bash $(cd "$(dirname "$0")" && pwd)/restore-panel-1x.sh $OUT"
elif [ "$KEEP_RUNNING" = 0 ]; then
    say "The old panel is stopped. To go back to it: cd $APP && docker compose up -d"
fi
