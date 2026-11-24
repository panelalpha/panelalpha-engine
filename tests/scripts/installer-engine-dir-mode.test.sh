#!/bin/bash
#
# installer.sh opens /opt/panelalpha to www-data whatever umask created it:
# a 0700 directory left every deploy unable to read the engine's templates.
#
#   bash tests/scripts/installer-engine-dir-mode.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n "/^define_variables() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" | sed "s|/opt/panelalpha|$W/opt/panelalpha|g" >"$W/funcs.sh"
# shellcheck source=/dev/null
source "$W/funcs.sh"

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

(umask 077 && mkdir -p "$W/opt/panelalpha/log")
define_variables

check "a 0700 engine directory is opened to other users" 755 "$(stat -c %a "$W/opt/panelalpha")"
check "the variables point into it" "$W/opt/panelalpha" "$PANELALPHA_DIR"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
