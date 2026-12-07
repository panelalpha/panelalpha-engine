#!/bin/bash
#
# The ftp container's entry point (templates/config/pure-ftpd/entrypoint.sh) turns on explicit FTPS with the engine's
# certificate only when pure-ftpd keeps running with it, and starts plain FTP otherwise: a pair pure-ftpd refuses must
# not take FTP down. A fake pure-ftpd stands in: it keeps running when the certificate file says "good", and exits as
# pure-ftpd's die() does (252) otherwise.
#
#   bash tests/scripts/pure-ftpd-entrypoint.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
ENTRYPOINT="$ROOT/templates/config/pure-ftpd/entrypoint.sh"
# shellcheck source=test-network.sh
. "$ROOT/tests/scripts/test-network.sh"
TMP="$(mktemp -d)"
trap 'pkill -f "$TMP/pure-ftpd" 2>/dev/null; rm -rf "$TMP"' EXIT

PASS=0
FAIL=0
check() {
    local what="$1" expected="$2" actual="$3"
    if [[ "$actual" == "$expected" ]]; then
        printf '  ok    %s\n' "$what"
        PASS=$((PASS + 1))
    else
        printf '  FAIL  %s\n        expected: %s\n        actual:   %s\n' "$what" "$expected" "$actual"
        FAIL=$((FAIL + 1))
    fi
}

cat >"$TMP/pure-ftpd" <<'FAKE'
#!/bin/bash
echo "$*" >>"$CALLS"
for arg in "$@"; do
    case "$arg" in
    *server.cert,*) grep -q good "${arg%%,*}" 2>/dev/null || exit 252 ;;
    esac
done
exec sleep 30
FAKE
chmod +x "$TMP/pure-ftpd"
export CALLS="$TMP/calls" PURE_FTPD_BIN="$TMP/pure-ftpd" PURE_FTPD_CERT_DIR="$TMP/crt" PURE_FTPD_TLS_PROBE_SECONDS=0.5

# Runs the entry point with a command that prints what it was given, as the compose command appends it.
run() {
    : >"$CALLS"
    tls=$(bash "$ENTRYPOINT" sh -c 'echo "[$PURE_FTPD_TLS]"' 2>"$TMP/err" | tail -n1)
    code=$?
    err=$(cat "$TMP/err")
}

mkdir -p "$TMP/crt"
echo good >"$TMP/crt/server.cert"
echo key >"$TMP/crt/server.key"
run
check "a pair pure-ftpd loads: explicit TLS, plain FTP still accepted" \
    "0 [-Y 1 -2 $TMP/crt/server.cert,$TMP/crt/server.key]" "$code $tls"
check "  tried first on a loopback port, without the account database" \
    "-S $TN_LOOPBACK,2121 -E -Y 1 -2 $TMP/crt/server.cert,$TMP/crt/server.key" "$(cat "$CALLS")"
check "  and the trial copy is gone" "" "$(pgrep -f "$TMP/pure-ftpd" || true)"

echo bad >"$TMP/crt/server.cert"
run
check "a pair pure-ftpd refuses: plain FTP, and it says why" "0 [] 1" \
    "$code $tls $(grep -c 'refused .*server.cert with its key; serving plain FTP only' <<<"$err")"

rm -f "$TMP/crt/server.key"
run
check "no key: plain FTP without trying" "0 [] 0 1" \
    "$code $tls $(grep -c . "$CALLS") $(grep -c 'no engine certificate' <<<"$err")"

: >"$TMP/crt/server.key"
echo good >"$TMP/crt/server.cert"
run
check "an empty key file counts as none" "[]" "$tls"

check "the server is still PID 1: the entry point ends in exec" "exec \"\$@\"" "$(tail -n1 "$ENTRYPOINT")"
compose_command=$(sed -n '/^  ftp:/,/^  [a-z]/p' "$ROOT/docker-compose.yml" | grep 'command:')
check "the compose command appends the TLS options to pure-ftpd's" "1" "$(grep -c 'exec /usr/sbin/pure-ftpd .* -E -j -R \$\$PURE_FTPD_TLS"' <<<"$compose_command")"
check "and the certificate directory is mounted read-only" "1" \
    "$(sed -n '/^  ftp:/,/^  [a-z]/p' "$ROOT/docker-compose.yml" | grep -c -- '- ./crt:/etc/ssl/panelalpha:ro')"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
