#!/bin/bash
#
# installer.sh's composer step: a production install or update gets core's
# runtime packages only, with an optimised autoloader.
#
#   bash tests/scripts/installer-composer.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n "/^install_composer_dependencies() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >"$W/funcs.sh"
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

PANELALPHA_DIR=/opt/panelalpha
resolve_composer_image() { COMPOSER_IMAGE=composer:2; }
docker() { printf '%s\n' "$*" >"$W/docker.args"; }

install_composer_dependencies
args=$(cat "$W/docker.args")
has() { [[ " $args " == *" $1 "* ]] && echo yes || echo no; }

check "composer install runs in the composer image" yes "$(has "composer:2 composer install")"
check "it leaves the dev packages out" yes "$(has --no-dev)"
check "it optimises the autoloader" yes "$(has --optimize-autoloader)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
