#!/bin/bash
#
# installer.sh downloads the app recipes at every install and update, through core's own recipes:update, and a failed
# download is a warning, never a failed install.
#
#   bash tests/scripts/installer-recipes.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n '/^update_recipes() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$W/funcs.sh"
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

echo_warning() { echo "warn:$1"; }
docker() {
    printf '%s\n' "$*" >"$W/calls"
    return "${DOCKER_EXIT:-0}"
}
calls() { cat "$W/calls"; }

update_recipes
check "the download is core's own command, the one the daily job runs" \
    "compose -f /opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan recipes:update" \
    "$(calls)"

DOCKER_EXIT=1
out=$(update_recipes)
rc=$?
check "a failed download does not fail the install" "0" "$rc"
check "it is a warning" "yes" "$(case "$out" in warn:*) echo yes ;; *) echo no ;; esac)"
check "that names the command that retries" "yes" "$(case "$out" in *'pae recipes:update'*) echo yes ;; *) echo no ;; esac)"
DOCKER_EXIT=0

migrate_line=$(grep -n 'php artisan migrate --force' "$SCRIPT_DIR/installer.sh" | head -1 | cut -d: -f1)
update_line=$(grep -n '^    update_recipes$' "$SCRIPT_DIR/installer.sh" | head -1 | cut -d: -f1)
check "installer.sh downloads after the migrations, on install and update alike" "yes" \
    "$([ -n "$update_line" ] && [ "$update_line" -gt "$migrate_line" ] && echo yes)"

check "the source deploy does the same" "yes" \
    "$(grep -q 'core_artisan recipes:update' "$SCRIPT_DIR/bootstrap-from-source.sh" && echo yes)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
