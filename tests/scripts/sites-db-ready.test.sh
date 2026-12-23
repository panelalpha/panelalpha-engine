#!/bin/bash
# scripts/sites-db-ready.sh against a stand-in docker: it waits for the server the sites database keeps, and finishes a
# first start the image gave up on.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
mkdir -p "$W/bin"

failures=0
expect() {
    if [ "$2" = "$3" ]; then echo "PASS: $1"; else
        echo "FAIL: $1 -- expected '$2', got '$3'"
        failures=$((failures + 1))
    fi
}

# $W/states holds one line per attempt, the last one staying: the container's first process, and what root is let in
# with: password, nothing or neither.
cat >"$W/bin/docker" <<STUB
#!/bin/bash
state=\$(sed -n "\$((\$(wc -l <"$W/slept") + 1))p;\\\$p" "$W/states" | head -n1)
[ -e "$W/finished" ] && state='mariadbd password'
case "\$*" in
*' cat /proc/1/comm') echo "\${state% *}" ;;
*docker_setup_db*) echo setup >>"$W/setup"; [ -e "$W/setup-fails" ] || touch "$W/finished" ;;
*--skip-password*) [ "\${state#* }" = nothing ] ;;
*MYSQL_PWD*) echo asked >>"$W/asked"; [ "\${state#* }" = password ] ;;
esac
STUB
printf '#!/bin/bash\necho "$1" >>"%s"\n' "$W/slept" >"$W/bin/sleep"
chmod +x "$W/bin/"*

run() { # <limit> <state per attempt>...
    local limit=$1
    shift
    printf '%s\n' "$@" >"$W/states"
    : >"$W/slept"; : >"$W/asked"; : >"$W/setup"; rm -f "$W/finished"
    STATUS=0
    PATH="$W/bin:$PATH" bash "$ROOT/scripts/sites-db-ready.sh" compose.yml "$limit" 2>"$W/err" || STATUS=$?
}
lines() { wc -l <"$W/$1" | tr -d ' '; }

run 120 'mariadbd password'
expect "a database that is up is ready at once, without a message" "0|0|0|" "$STATUS|$(lines slept)|$(lines setup)|$(cat "$W/err")"

run 120 'docker-entrypoi neither' 'docker-entrypoi nothing' 'docker-entrypoi password' 'mariadbd neither' 'mariadbd password'
expect "it waits for the server that stays" "0|4" "$STATUS|$(lines slept)"
expect "  never asks the temporary one, nor sets it up" "2|0" "$(lines asked)|$(lines setup)"
expect "  and says once that it waits" 1 "$(grep -c 'waiting for the sites database' "$W/err")"

run 120 'mariadbd nothing'
expect "a first start that was cut short is finished once" "0|1|0" "$STATUS|$(lines setup)|$(lines slept)"
expect "  saying so" 1 "$(grep -c 'cut short; finishing its setup' "$W/err")"

touch "$W/setup-fails"
run 4 'mariadbd nothing'
expect "a setup that does not help fails after the limit" "1|1" "$STATUS|$(grep -c 'did not let root in within 4s' "$W/err")"
rm "$W/setup-fails"

run 4 'mariadbd neither'
expect "a root with another password is never set up again" "1|0" "$STATUS|$(lines setup)"

expect "the move from Engine 1.0 waits for it before its first query" "sites-db-ready.sh existing=" \
    "$(grep -oE 'sites-db-ready\.sh|^existing=' "$ROOT/scripts/migrate-v1/import-v2.sh" | xargs)"

[ "$failures" = 0 ]
