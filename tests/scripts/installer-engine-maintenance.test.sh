#!/bin/bash
#
# installer.sh's update puts core's API in maintenance while it replaces the
# code: the flag core/public/engine-updating.php answers 503 for is written in
# core before the copy and removed once the new release has started and
# migrated, before every project gets its turn, and by the exit trap of a run
# that failed. A request served from half of each release died with a PHP fatal,
# answered 500, so putting the previous release back writes it again.
#
#   bash tests/scripts/installer-engine-maintenance.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
INSTALLER="$SCRIPT_DIR/installer.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n '/^ENGINE_UPDATING_FLAG=/p;/^ENGINE_MAINTENANCE=/p' "$INSTALLER" >"$W/funcs.sh"
for fn in enter_engine_maintenance leave_engine_maintenance; do
    sed -n "/^${fn}() {/,/^}\$/p" "$INSTALLER" >>"$W/funcs.sh"
done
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

echo_info() { :; }
echo_warning() { echo "warn:$1" >>"$W/warnings"; }
docker() { printf '%s\n' "$*" >>"$W/docker"; }

# The line of the first call of <name> in the installer's main flow, after every function definition.
main_flow_line() {
    awk -v fn="$1" 'started && $0 ~ "^[[:space:]]*" fn "$" { print NR; exit } /^update_progress 15 / { started = 1 }' "$INSTALLER"
}

# The calls of a function of the installer that match <pattern>, in their order.
calls_in() { # <function> <pattern>
    sed -n "/^$1() {/,/^}\$/p" "$INSTALLER" | grep -v '^ *#' | grep -oE "$2" | paste -sd' '
}

echo "the flag is written in core and removed once"
: >"$W/docker"
enter_engine_maintenance
check "entering touches the flag in core's storage" "1" "$(grep -c 'exec -T core sh -c mkdir -p storage/framework && touch storage/framework/engine-updating' "$W/docker")"
check "and is remembered" "1" "${ENGINE_MAINTENANCE:-0}"
leave_engine_maintenance
leave_engine_maintenance
check "leaving removes it once" "1" "$(grep -c 'exec -T core rm -f storage/framework/engine-updating' "$W/docker")"

echo "a flag core could not take is not removed"
: >"$W/docker"
docker() { printf '%s\n' "$*" >>"$W/docker"; return 1; }
ENGINE_MAINTENANCE=0
enter_engine_maintenance
leave_engine_maintenance
check "nothing to remove" "0" "$(grep -c 'rm -f' "$W/docker")"

echo "the update's order"
enter=$(main_flow_line enter_engine_maintenance)
unzip=$(main_flow_line unzip_panelalpha_engine)
check "maintenance starts before the code is replaced" "yes" "$([ -n "$enter" ] && [ -n "$unzip" ] && [ "$enter" -lt "$unzip" ] && echo yes || echo no)"
check "it ends once the new release has migrated and stays, before the steps over every project" \
    "migrate --force resume_core_background discard_engine_snapshot leave_engine_maintenance keep_installs_from_repeating move_projects_off_core_network refresh_project_configuration" \
    "$(calls_in install_panelalpha_engine 'migrate --force|resume_core_background|discard_engine_snapshot|leave_engine_maintenance|keep_installs_from_repeating|move_projects_off_core_network|refresh_project_configuration')"
check "putting the previous release back starts it again, before a file changes" "enter_engine_maintenance restore_engine_tree" \
    "$(calls_in restore_previous_release 'enter_engine_maintenance|restore_engine_tree')"
check "and it ends after a release an earlier update left half replaced is back" "restore_previous_release leave_engine_maintenance" \
    "$(calls_in restore_interrupted_update 'restore_previous_release|leave_engine_maintenance')"
check "the exit trap ends it too" "1" "$(sed -n '/^die() {/,/^}$/p' "$INSTALLER" | grep -c 'leave_engine_maintenance')"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
