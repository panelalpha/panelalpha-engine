#!/bin/bash
#
# An install or update whose engine finished but whose requested deploy (the edition's panel, or --repo) did not ends
# with exit code 1, as --deploy-only does; one whose deploy worked ends 0. Either way the exit trap does what it does
# for a finished install: nothing is rolled back, and the run is recorded as installed. A --hub-code connect that
# failed ends it with 1 too, and the last line of a run ending with 1 says what is not working.
#
#   bash tests/scripts/installer-deploy-exit.test.sh
#
# Needs bash; no root, no docker.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
INSTALLER="$SCRIPT_DIR/installer.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# installer.sh installs an engine when sourced, so cut out the functions the end of a run needs.
: >"$W/funcs.sh"
for fn in die exit_with_deploy_status say_what_is_not_working; do
    sed -n "/^${fn}() {/,/^}\$/p" "$INSTALLER" >>"$W/funcs.sh"
done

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

# One run's end, in a shell of its own as the installer's: the exit trap armed, the handlers recording what they
# were told in $HANDLERS.
export HANDLERS="$W/handlers"
run_end() { # <DEPLOY_FAILED> [HUB_FAILED] [DEPLOY_UNHEALTHY]
    : >"$HANDLERS"
    bash -c '
        set -e
        source "$1"
        red_color="" yellow_color="" default_color=""
        rollback_engine_update() { echo "rollback_engine_update $1" >>"$HANDLERS"; }
        rollback_migration() { echo "rollback_migration $1" >>"$HANDLERS"; }
        record_run_outcome() { echo "record_run_outcome $1" >>"$HANDLERS"; }
        send_update_status() { echo "send_update_status $1" >>"$HANDLERS"; }
        trap die EXIT
        DEPLOY_FAILED=$2
        HUB_FAILED=$3
        DEPLOY_UNHEALTHY=$4
        DEPLOY_REPO_LABEL="ghcr.io/panelalpha/single-server-business:develop"
        if [ "$4" = 1 ]; then
            DEPLOY_ERROR="ghcr.io/panelalpha/single-server-business:develop was deployed into panel, but its container keeps restarting"
        else
            DEPLOY_ERROR="could not create the panel self-project panel: The domain format is invalid."
        fi
        HUB_ERROR="The code has expired."
        echo "the API, docs and token lines"
        exit_with_deploy_status
    ' run "$W/funcs.sh" "$1" "${2:-0}" "${3:-0}" >"$W/out" 2>&1
}

echo "a requested deploy that failed"
run_end 1
check "exits 1" "1" "$?"
check "the exit trap ran once, as for a finished install" \
    "rollback_engine_update 0|rollback_migration 0|record_run_outcome 0|send_update_status 0" \
    "$(paste -sd'|' "$HANDLERS")"
check "the last line says the panel was not deployed, why, and the exit code" \
    ">>> ghcr.io/panelalpha/single-server-business:develop was not deployed: could not create the panel self-project panel: The domain format is invalid. (exit code 1)" \
    "$(tail -n 1 "$W/out")"

echo "a deploy that is up but not running"
run_end 1 0 1
check "exits 1" "1" "$?"
check "the last line says it is not running" \
    ">>> ghcr.io/panelalpha/single-server-business:develop is deployed, but not running: its container keeps restarting (exit code 1)" \
    "$(tail -n 1 "$W/out")"

echo "a deploy that worked, a --hub-code connect that failed"
run_end 0 1
check "exits 1, as --deploy-only and --hub-code alone do" "1" "$?"
check "the exit trap ran once, as for a finished install" \
    "rollback_engine_update 0|rollback_migration 0|record_run_outcome 0|send_update_status 0" \
    "$(paste -sd'|' "$HANDLERS")"
check "the last line says it is not connected" \
    ">>> Not connected to PanelAlpha Connect: The code has expired. (exit code 1)" \
    "$(tail -n 1 "$W/out")"

echo "a deploy that worked"
run_end 0
check "exits 0" "0" "$?"
check "the exit trap ran once, as for a finished install" \
    "rollback_engine_update 0|rollback_migration 0|record_run_outcome 0|send_update_status 0" \
    "$(paste -sd'|' "$HANDLERS")"
check "nothing is added after the run's own last line" "the API, docs and token lines" "$(tail -n 1 "$W/out")"

echo "the installer ends with it"
check "the last line after finish_installation" "finish_installation|exit_with_deploy_status" \
    "$(grep -v '^\s*$' "$INSTALLER" | tail -n 2 | paste -sd'|')"
check "--deploy-only still ends on its own exit" "1" \
    "$(grep -c 'exit \$((DEPLOY_FAILED | HUB_FAILED))' "$INSTALLER")"
check "--deploy-only and --hub-code alone say what is not working last" "2" \
    "$(grep -B1 -E '^    exit (\$\(\(DEPLOY_FAILED \| HUB_FAILED\)\)|"\$HUB_FAILED")$' "$INSTALLER" | grep -c '^    say_what_is_not_working$')"

echo
echo "passed: $PASS, failed: $FAIL"
[ "$FAIL" = 0 ]
