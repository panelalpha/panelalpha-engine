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

sed -n '/^QUOTA_PREFETCH_PID=/p; /^QUOTA_PREFETCH_LOG=/p; /^start_quota_module_prefetch() {/,/^}$/p;
    /^wait_quota_module_prefetch() {/,/^}$/p; /^QUOTA_WANTED_FILE=/p; /^configure_quota() {/,/^}$/p' \
    "$SCRIPT_DIR/installer.sh" >"$TMP/funcs.sh"
# shellcheck source=/dev/null
source "$TMP/funcs.sh"
QUOTA_WANTED_FILE="$TMP/data/quota-wanted"
QUOTA_PREFETCH_LOG="$TMP/tmp/quota-module-prefetch.log"
INSTALL_DIR="$TMP/install"
mkdir -p "$INSTALL_DIR/src/scripts" "$TMP/tmp" && touch "$INSTALL_DIR/src/scripts/ensure-quota-module.sh"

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
    echo "${1##*/}${2:+ $2}" >>"$TMP/calls"
    if [ "${2:-}" = --prefetch ]; then
        [ -f "$TMP/prefetch-fails" ] && { echo "quota module: could not download it" >&2; return 1; }
        return 0
    fi
    [ "${1##*/}" = ensure-quota-module.sh ] && [ -f "$TMP/module-fails" ] && return 1
    return 0
}
modinfo() { [ -f "$TMP/has-module" ]; }
reset() { rm -f "$TMP/calls" "$TMP/module-fails" "$TMP/has-module" "$TMP/prefetch-fails"; touch "$TMP/calls"; QUOTA_PREFETCH_PID=''; }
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

reset
QUOTA=1
start_quota_module_prefetch >/dev/null
out=$(configure_quota)
check "a kernel without the module: its package is downloaded in the background, then quota is configured" \
    "ensure-quota-module.sh --prefetch,ensure-quota-module.sh,configure-quota.sh" "$(calls)"
check "  with nothing to warn about" "0" "$(grep -c '^warning:' <<<"$out")"

reset
QUOTA=1
touch "$TMP/prefetch-fails"
start_quota_module_prefetch >/dev/null
out=$(configure_quota)
check "a failed download warns with its reason, and the module is still ensured" \
    "1 ensure-quota-module.sh --prefetch,ensure-quota-module.sh,configure-quota.sh" \
    "$(grep -c '^warning:quota module: could not download it; fetching it now' <<<"$out") $(calls)"

reset
QUOTA=1
touch "$TMP/has-module"
start_quota_module_prefetch >/dev/null
check "a kernel that has the module downloads nothing" "" "$(calls)"

reset
QUOTA=0
start_quota_module_prefetch >/dev/null
check "--no-quota downloads nothing" "" "$(calls)"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
