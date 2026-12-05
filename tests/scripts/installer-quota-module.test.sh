#!/bin/bash
#
# installer.sh's configure_quota(): with quota on it marks the host as one where quota is wanted (the root broker's
# daily check reads the mark), runs ensure-quota-module.sh, which installs linux-modules-extra for the running kernel
# when quota_v2 is missing, and then configure-quota.sh; with --no-quota it removes the mark and runs neither. A module
# that cannot be installed is a warning, never a failed install. ensure-quota-module.sh itself is
# tests/scripts/ensure-quota-module.test.sh.
#
#   bash tests/scripts/installer-quota-module.test.sh
#
# Needs bash and coreutils; no root, no apt.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

sed -n '/^QUOTA_WANTED_FILE=/p; /^configure_quota() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$TMP/funcs.sh"
# shellcheck source=/dev/null
source "$TMP/funcs.sh"
QUOTA_WANTED_FILE="$TMP/data/quota-wanted"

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

echo_info() { printf 'info:%s\n' "$1"; }
echo_warning() { printf 'warning:%s\n' "$1"; }
bash() {
    echo "${1##*/}" >>"$TMP/calls"
    [ "${1##*/}" = ensure-quota-module.sh ] && [ -f "$TMP/module-fails" ] && return 1
    return 0
}
reset() { rm -f "$TMP/calls" "$TMP/module-fails"; touch "$TMP/calls"; }
calls() { tr '\n' ',' <"$TMP/calls" | sed 's/,$//'; }

reset
QUOTA=1
out=$(configure_quota)
check "quota on: the module is ensured, then quota configured" "ensure-quota-module.sh,configure-quota.sh" "$(calls)"
check "  and the host is marked as one where quota is wanted" "yes" "$([ -f "$QUOTA_WANTED_FILE" ] && echo yes)"
check "  with nothing to warn about" "0" "$(grep -c '^warning:' <<<"$out")"

reset
touch "$TMP/module-fails"
out=$(configure_quota)
check "a module that cannot be installed warns, and configure-quota.sh still runs" "ensure-quota-module.sh,configure-quota.sh 1" \
    "$(calls) $(grep -c '^warning:The running kernel has no quota_v2 module' <<<"$out")"

reset
QUOTA=0
out=$(configure_quota)
check "--no-quota runs nothing" "" "$(calls)"
check "  removes the mark, so the daily check leaves the host alone" "no" "$([ -f "$QUOTA_WANTED_FILE" ] && echo yes || echo no)"
check "  and keeps its warning" "1" "$(grep -c '^warning:Skipping filesystem quota (--no-quota)' <<<"$out")"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
