#!/usr/bin/env bash
# Compares two inventory.sh snapshots and prints, per area, SAME or the differences.
#
#   bash compare.sh <before dir> <after dir>
#
# Body hashes of dynamic pages (WordPress nonces, cache-busters) differ between any two requests, so
# sites are compared on status, redirect and title; the hash is shown only as information.
set -uo pipefail
shopt -s nullglob
A=${1:?before dir}
B=${2:?after dir}
fail=0

section() { # <title> <file in both>
    local title=$1 f=$2
    if [ ! -f "$A/$f" ] || [ ! -f "$B/$f" ]; then
        printf '%-34s MISSING (%s)\n' "$title" "$f"
        fail=1
        return
    fi
    if cmp -s "$A/$f" "$B/$f"; then
        printf '%-34s SAME (%s lines)\n' "$title" "$(wc -l <"$A/$f")"
    else
        printf '%-34s DIFFERENT\n' "$title"
        diff "$A/$f" "$B/$f" | sed 's/^/    /' | head -40
        fail=1
    fi
}

echo "== core records (v1 columns, secrets hashed)"
for f in "$A"/core/*.tsv; do
    t=$(basename "$f" .tsv)
    section "  $t" "core/$t.tsv"
done

echo "== tenant databases"
section "  databases" sites-db/databases.txt
section "  tables, rows, checksums" sites-db/tables.tsv
section "  database users" sites-db/users.txt
section "  grants" sites-db/grants.txt
section "  password hashes" sites-db/password-hashes.txt

echo "== site files (content)"
for f in "$A"/files/*.sha256; do
    u=$(basename "$f" .sha256)
    section "  $u" "files/$u.sha256"
done
echo "== site files (mode and owner; an upgrade may tighten these)"
for f in "$A"/files/*.modes; do
    u=$(basename "$f" .modes)
    if cmp -s "$f" "$B/files/$u.modes"; then
        printf '%-34s SAME\n' "  $u"
    else
        printf '%-34s %s entries changed\n' "  $u" "$(diff "$f" "$B/files/$u.modes" | grep -c '^>')"
        diff "$f" "$B/files/$u.modes" | grep '^[<>]' | head -10 | sed 's/^/    /'
    fi
done

# The jobs alone: 2.x stores each one base64-encoded behind its cron-run wrapper and adds MAILTO="".
cron_jobs() { # <crontab file>
    [ -f "$1" ] || return 0
    grep -vE '^(MAILTO=|#|$)' "$1" | while read -r m h dom mon dow rest; do
        case "$rest" in
        '/bin/sh /entrypoint-init.d/cron-run '*) rest=$(printf '%s' "${rest##* }" | base64 -d) ;;
        esac
        printf '%s %s %s %s %s %s\n' "$m" "$h" "$dom" "$mon" "$dow" "$rest"
    done | sort
}

echo "== accounts"
for d in "$A"/accounts/*/; do
    u=$(basename "$d")
    cron_jobs "$A/accounts/$u/crontab" >"$A/accounts/$u/.jobs"
    cron_jobs "$B/accounts/$u/crontab" >"$B/accounts/$u/.jobs" 2>/dev/null
    section "  $u cron jobs" "accounts/$u/.jobs"
    rm -f "$A/accounts/$u/.jobs" "$B/accounts/$u/.jobs"
    section "  $u PHP custom settings" "accounts/$u/php-custom.ini"
    section "  $u linux user" "accounts/$u/id.txt"
done

echo "== sites as a visitor sees them (status, redirect, title)"
# Titles trimmed: the webserver's own redirect page pads its title differently.
cut -f1-4,7 "$A/http/sites.tsv" | tr -d '\r' | sed -E 's/\t +/\t/g; s/ +$//' >"$A/http/.cmp"
cut -f1-4,7 "$B/http/sites.tsv" | tr -d '\r' | sed -E 's/\t +/\t/g; s/ +$//' >"$B/http/.cmp"
section "  responses" http/.cmp
section "  certificates" http/certs.tsv
rm -f "$A/http/.cmp" "$B/http/.cmp"

echo
[ "$fail" = 0 ] && echo "RESULT: no differences" || echo "RESULT: differences above"
exit "$fail"
