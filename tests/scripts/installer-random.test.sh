#!/bin/bash
#
# installer.sh's random strings read a bounded amount of /dev/urandom: a pipe reading it until its reader exits
# (cat /dev/urandom | tr | head) hung the install under a systemd unit, where SIGPIPE is ignored (IgnoreSIGPIPE=yes).
#
#   bash tests/scripts/installer-random.test.sh

set -uo pipefail

SCRIPTS="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
sed -n '/^random_alnum() {/,/^}$/p' "$SCRIPTS/installer.sh" >"$TMP/funcs.sh"

PASS=0
FAIL=0
check() {
    if [[ "$3" == "$2" ]]; then
        printf '  ok    %s\n' "$1"
        PASS=$((PASS + 1))
    else
        printf '  FAIL  %s\n        expected: %s\n        actual:   %s\n' "$1" "$2" "$3"
        FAIL=$((FAIL + 1))
    fi
}

out=$(timeout 10 bash -c "trap '' PIPE; . '$TMP/funcs.sh'; random_alnum 64")
check "64 letters and digits, with SIGPIPE ignored" "64 yes" "${#out} $([[ "$out" =~ ^[A-Za-z0-9]+$ ]] && echo yes || echo no)"
out=$(timeout 10 bash -c ". '$TMP/funcs.sh'; random_alnum")
check "32 by default" "32" "${#out}"
check "two draws differ" "yes" "$([ "$(bash -c ". '$TMP/funcs.sh'; random_alnum 24")" != "$(bash -c ". '$TMP/funcs.sh'; random_alnum 24")" ] && echo yes || echo no)"
check "the installer's random-string and site password use it" "1 1" \
    "$(sed -n '/^random-string() {/,/^}$/p' "$SCRIPTS/installer.sh" | grep -c 'random_alnum') $(sed -n '/^generate_deploy_site_password() {/,/^}$/p' "$SCRIPTS/installer.sh" | grep -c 'random_alnum 16')"
check "no script reads /dev/urandom until its reader exits" "" \
    "$(grep -rnE 'cat /dev/urandom|</dev/urandom' "$SCRIPTS" | grep -v '^[^:]*:[0-9]*:#' | grep -v '^[^:]*:[0-9]*: *#' || true)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
