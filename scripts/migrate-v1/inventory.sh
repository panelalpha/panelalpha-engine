#!/usr/bin/env bash
# Read-only snapshot of what an engine holds, for comparing a host before and after an upgrade.
# Works on Engine 1.0 and 2.x: container names are looked up, not assumed.
#
#   API_TOKEN=<admin token> bash inventory.sh <out dir> [--columns-from <earlier out dir>] [--no-files]
#
# --columns-from reads each core table with the column list an earlier snapshot recorded, so a newer
# schema's added columns do not show up as differences.
set -uo pipefail

OUT=${1:?usage: inventory.sh <out dir> [--columns-from <dir>] [--no-files]}
shift
COLUMNS_FROM=""
FILES=1
while [ $# -gt 0 ]; do
    case "$1" in
    --columns-from) COLUMNS_FROM=$2; shift 2 ;;
    --no-files) FILES=0; shift ;;
    *) echo "unknown option $1" >&2; exit 2 ;;
    esac
done

ENGINE=/opt/panelalpha/shared-hosting
mkdir -p "$OUT"/{core,sites-db,files,http,api,accounts}
exec 3>"$OUT/inventory.log"

container() { docker ps --format '{{.Names}}' | grep -xE "$1" | head -n1; }
CORE=$(container 'shared-hosting-core-1')
CORE_DB=$(container 'shared-hosting-(database-core|core-db)-1')
SITES_DB=$(container 'shared-hosting-(database-users|sites-db)-1')
CORE_PASS=$(docker exec "$CORE" printenv DB_PASSWORD 2>/dev/null || true)
[ -n "$CORE_PASS" ] || CORE_PASS=$(grep '^CORE_MYSQL_PASSWORD=' "$ENGINE/.env" | cut -d= -f2-)
SITES_PASS=$(grep '^USERS_MYSQL_ROOT_PASSWORD=' "$ENGINE/.env" | cut -d= -f2-)
printf 'core=%s core_db=%s sites_db=%s\n' "$CORE" "$CORE_DB" "$SITES_DB" >&3

sites_sql() { docker exec -e MYSQL_PWD="$SITES_PASS" "$SITES_DB" mariadb -uroot -B "$@"; }
# Core's own data: MySQL on Engine 1.0, SQLite on 2.x. Both print raw tab-separated rows with a header line.
CORE_SQLITE=/var/www/html/storage/database/core.sqlite
if [ -n "$CORE_DB" ]; then
    core_q() { docker exec -e MYSQL_PWD="$CORE_PASS" "$CORE_DB" mariadb -ucore core -B -r -e "$1"; }
    core_tables() { core_q "SELECT table_name FROM information_schema.tables WHERE table_schema='core' ORDER BY 1" | tail -n +2; }
    core_columns() { core_q "SELECT column_name FROM information_schema.columns WHERE table_schema='core' AND table_name='$1' ORDER BY ordinal_position" | tail -n +2; }
else
    core_q() { docker exec "$CORE" sqlite3 -readonly -header -separator "$(printf '\t')" -nullvalue NULL "$CORE_SQLITE" "$1"; }
    core_tables() { core_q "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY 1" | tail -n +2; }
    core_columns() { core_q "SELECT name FROM pragma_table_info('$1') ORDER BY cid" | tail -n +2; }
fi
# Replaces the named columns' values with their sha256, the same way for either database.
hash_columns() { # <column>...
    python3 -I -c '
import hashlib, sys
secret = set(sys.argv[1:]); idx = None
for line in sys.stdin:
    cells = line.rstrip("\n").split("\t")
    if idx is None:
        idx = [i for i, c in enumerate(cells) if c in secret]
    else:
        for i in idx:
            if i < len(cells) and cells[i] != "NULL":
                cells[i] = hashlib.sha256(cells[i].encode()).hexdigest()
    print("\t".join(cells))
' "$@"
}

# --- engine identity
{
    echo "version: $(docker exec "$CORE" php artisan system:version 2>/dev/null | tr -d '\r')"
    echo "commit: $(cat "$ENGINE/version" 2>/dev/null)"
    echo "core data: ${CORE_DB:-sqlite}"
    docker ps --format '{{.Names}}\t{{.Image}}\t{{.Status}}' | sort
} >"$OUT/engine.txt"

# --- core database: every table but logs and metrics, secrets hashed
SKIP='^(migrations|server_metrics|failed_jobs|password_resets|mysql_sso_tokens|jobs|job_batches|cache|cache_locks|sessions)$'
core_tables >"$OUT/core/tables.txt"
core_q "SELECT migration FROM migrations ORDER BY id" | tail -n +2 >"$OUT/core/migrations.txt"
core_q "SELECT COUNT(*), MIN(created_at), MAX(created_at) FROM server_metrics" >"$OUT/core/server_metrics.txt" 2>&1
while read -r table; do
    [[ "$table" =~ $SKIP ]] && continue
    cols_file="$OUT/core/$table.columns"
    if [ -n "$COLUMNS_FROM" ]; then
        [ -f "$COLUMNS_FROM/core/$table.columns" ] || continue
        cp "$COLUMNS_FROM/core/$table.columns" "$cols_file"
    else
        core_columns "$table" >"$cols_file"
    fi
    select=$(sed 's/.*/`&`/' "$cols_file" | paste -sd,)
    order=$(grep -qx id "$cols_file" && echo "ORDER BY id" || echo "")
    core_q "SELECT $select FROM \`$table\` $order" 2>>"$OUT/core/errors.txt" |
        hash_columns password remember_token token >"$OUT/core/$table.tsv"
done <"$OUT/core/tables.txt"

# --- tenant databases: tables, exact row counts, checksums, accounts and grants
sites_sql -N -e "SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ('mysql','sys','performance_schema','information_schema') ORDER BY 1" >"$OUT/sites-db/databases.txt"
: >"$OUT/sites-db/tables.tsv"
while read -r db; do
    sites_sql -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$db' AND table_type='BASE TABLE' ORDER BY 1" |
        while read -r t; do
            rows=$(sites_sql -N -e "SELECT COUNT(*) FROM \`$db\`.\`$t\`")
            sum=$(sites_sql -N -e "CHECKSUM TABLE \`$db\`.\`$t\` EXTENDED" | awk '{print $2}')
            printf '%s\t%s\t%s\t%s\n' "$db" "$t" "$rows" "$sum"
        done >>"$OUT/sites-db/tables.tsv"
done <"$OUT/sites-db/databases.txt"
sites_sql -N -e "SELECT user, host FROM mysql.user WHERE user NOT IN ('root','mariadb.sys','healthcheck','') ORDER BY 1,2" >"$OUT/sites-db/users.txt"
while read -r u h; do
    sites_sql -N -e "SHOW GRANTS FOR '$u'@'$h'" | sed -E "s/IDENTIFIED BY PASSWORD '[^']+'/IDENTIFIED BY PASSWORD '<hash>'/"
done <"$OUT/sites-db/users.txt" >"$OUT/sites-db/grants.txt"
sites_sql -N -e "SELECT user, host, SHA2(authentication_string,256) FROM mysql.user WHERE user NOT IN ('root','mariadb.sys','healthcheck','') ORDER BY 1,2" >"$OUT/sites-db/password-hashes.txt"

# --- accounts: what core lists, what runs, what is on disk
USERS=$(awk -F'\t' 'NR==1{for(i=1;i<=NF;i++) if($i=="username") c=i; next} {print $c}' "$OUT/core/users.tsv")
for u in $USERS; do
    d="$OUT/accounts/$u"
    mkdir -p "$d"
    docker inspect "$u" </dev/null --format '{{.Config.Image}} {{.State.Status}} restarts={{.RestartCount}}' >"$d/container.txt" 2>&1
    docker exec "$u" </dev/null sh -c 'ls /usr/local/lsws 2>/dev/null | grep lsphp; php -v 2>/dev/null | head -1' >"$d/php.txt" 2>&1
    id "$u" >"$d/id.txt" 2>&1
    for f in crontabs/www-data msmtp/msmtprc; do
        [ -f "$ENGINE/users/$u/$f" ] && sha256sum "$ENGINE/users/$u/$f" | sed "s#$ENGINE/users/##"
    done >"$d/config-hashes.txt"
    crontab_file="$ENGINE/users/$u/crontabs/www-data"
    [ -f "$crontab_file" ] && cp "$crontab_file" "$d/crontab"
    find "$ENGINE/users/$u/php" -name custom.ini -exec sh -c 'for f; do echo "== $f"; cat "$f"; done' _ {} + 2>/dev/null |
        sed "s#$ENGINE/users/##" >"$d/php-custom.ini"
    if [ "$FILES" = 1 ] && [ -d "/home/$u" ]; then
        # contents only: mode, owner and mtime are reported apart because an upgrade may legitimately fix them
        (cd "/home/$u" && find . -xdev -type f -print0 | sort -z | xargs -0 -r sha256sum) >"$OUT/files/$u.sha256"
        (cd "/home/$u" && find . -xdev -printf '%y %m %u:%g %p\n' | sort -k4) >"$OUT/files/$u.modes"
        du -sb "/home/$u" | cut -f1 >"$OUT/files/$u.bytes"
    fi
done

# --- every domain and alias, as a visitor sees it
# The webserver may listen on the public address alone, so ask it there.
SITE_IP=${SITE_IP:-$(awk -F'\t' '$2=="default_ipv4"{print $3}' "$OUT/core/settings.tsv")}
DOMAINS=$(awk -F'\t' 'NR==1{for(i=1;i<=NF;i++) if($i=="domain") c=i; next} {print $c}' "$OUT/core/domains.tsv")
printf 'host\tscheme\tcode\tredirect\tbytes\tbody_sha256\ttitle\n' >"$OUT/http/sites.tsv"
printf 'host\tsubject\tissuer\tnot_after\tsha256_fingerprint\n' >"$OUT/http/certs.tsv"
for dom in $DOMAINS; do
    for host in "$dom" "www.$dom"; do
        for scheme in http https; do
            port=$([ "$scheme" = https ] && echo 443 || echo 80)
            body=$(mktemp)
            meta=$(curl -sk -o "$body" --max-time 30 --resolve "$host:$port:${SITE_IP:-127.0.0.1}" \
                -w '%{http_code}\t%{redirect_url}\t%{size_download}' "$scheme://$host/")
            title=$(tr '\n' ' ' <"$body" | grep -oiE '<title[^>]*>[^<]*' | head -n1 | sed -E 's/<title[^>]*>//I')
            printf '%s\t%s\t%s\t%s\t%s\n' "$host" "$scheme" "$meta" "$(sha256sum <"$body" | cut -c1-16)" "$title" >>"$OUT/http/sites.tsv"
            rm -f "$body"
        done
        cert=$(echo | timeout 10 openssl s_client -connect "${SITE_IP:-127.0.0.1}:443" -servername "$host" 2>/dev/null |
            openssl x509 -noout -subject -issuer -enddate -fingerprint -sha256 2>/dev/null | cut -d= -f2- | paste -sd '\t')
        printf '%s\t%s\n' "$host" "${cert:-none}" >>"$OUT/http/certs.tsv"
    done
done
ls -1 /etc/letsencrypt/live 2>/dev/null >"$OUT/http/letsencrypt-live.txt"

# --- the API the panel reads, as the panel reads it
if [ -n "${API_TOKEN:-}" ]; then
    api() { # <name> <path>
        curl -sk --max-time 60 -H "Authorization: Bearer $API_TOKEN" -H 'Accept: application/json' \
            -w '\n%{http_code}\n' "https://127.0.0.1:2011/api/$2" >"$OUT/api/$1.json"
    }
    api system-info system/info
    api users users
    api users-all users/all
    api php-available-versions php/available-versions
    api modsec-mode modsec/mode
    api modsec-rulesets modsec/rulesets
    api modsec-custom-rules modsec/custom-rules
    api csf-status csf/status
    api firewall-status firewall/status
    api ip-subnets ip/subnets
    api ip-assigned ip/assigned
    for u in $USERS; do
        for p in "" domains domains/installed-ssl-certs cron-jobs mysql/databases mysql/users mysql/server-info \
            ftp-accounts sftp-accounts usage; do
            api "user-$u${p:+-${p//\//-}}" "users/$u${p:+/$p}"
        done
    done
    for dom in $DOMAINS; do
        owner=$(awk -F'\t' -v d="$dom" 'NR==1{for(i=1;i<=NF;i++){if($i=="domain")c=i; if($i=="user_id")o=i}; next} $c==d{print $o}' "$OUT/core/domains.tsv")
        u=$(awk -F'\t' -v id="$owner" 'NR>1 && $1==id {print $2}' "$OUT/core/users.tsv")
        api "domain-$dom" "users/$u/domains/$dom"
        api "domain-$dom-ssl" "users/$u/domains/$dom/installed-ssl-cert"
        api "domain-$dom-php" "domains/$dom/php-version"
    done
fi

echo "inventory written to $OUT" >&3
echo "$OUT"
