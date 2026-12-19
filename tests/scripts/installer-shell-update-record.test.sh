#!/bin/bash
#
# An engine update run from a shell (installer.sh --update-engine, no wrapper and so no --run-dir) keeps the record
# core reads back as latest_update, where an update the API started keeps it: a run directory under
# engine-updates that `latest` names, with its pid, result, reason, exit code, and the installer's progress and step.
#
#   bash tests/scripts/installer-shell-update-record.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# installer.sh installs an engine when sourced, so cut out the functions the record needs.
: >"$W/funcs.sh"
for fn in die installer_error_message installer_signal_name record_run record_run_outcome start_shell_run_record \
    finish_shell_run_record stop_update update_progress have_deploy_target; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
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

red_color='' yellow_color='' default_color=''
echo_info() { echo "info:$1"; }
clean_installer() { :; }

LOGS="$W/log/engine-updates"
latest() { cat "$LOGS/latest/$1" 2>/dev/null; }
fresh() {
    rm -rf "$W/log"
    mkdir -p "$W/log"
    LOG_DIR="$W/log" RUN_DIR='' SHELL_RUN_DIR='' ENGINE_OP=update UPDATE_NOTE='' ENGINE_ROLLBACK='' ENGINE_ROLLBACK_RESULT=''
    INSTALLER_ERROR='' DEPLOY_REPO='' DEPLOY_IMAGE='' DEPLOY_ONLY=0 INSTALLER_PHASE=engine
}
# An earlier update the API started, finished a day ago.
api_run() {
    mkdir -p "$LOGS/1000-1"
    echo 1 >"$LOGS/1000-1/pid"
    printf updated >"$LOGS/1000-1/result"
    echo 0 >"$LOGS/1000-1/exit_code"
    ln -sfn "$LOGS/1000-1" "$LOGS/latest"
}

# A shell update that ends well: `latest` is its own run, with what core reads.
fresh
api_run
(
    start_shell_run_record
    UPDATE_NOTE="Updating within 2.5.0: aaaaaaaa → bbbbbbbb (test/x)"
    record_run from_version 2.5.0
    record_run to_version 2.5.0
    die
) >/dev/null 2>&1
check "a shell update points latest at a run of its own" "yes" "$([ "$(readlink -f "$LOGS/latest")" != "$LOGS/1000-1" ] && echo yes || echo no)"
check "  its pid, result, reason, versions and exit code" \
    "yes|updated|Updating within 2.5.0: aaaaaaaa → bbbbbbbb (test/x)|2.5.0|2.5.0|0" \
    "$([ -n "$(latest pid)" ] && echo yes || echo no)|$(latest result)|$(latest reason)|$(latest from_version)|$(latest to_version)|$(latest exit_code)"
check "  the API's earlier run is kept" "updated" "$(cat "$LOGS/1000-1/result")"

# While it runs, a shell update reports the installer's progress and step there, as the wrapper's run does.
fresh
api_run
(
    start_shell_run_record
    update_progress 5 "Preparing update"
    update_progress 25 "Download PanelAlpha engine package"
) >/dev/null 2>&1
check "a shell update writes progress and step into its own run" "25|Download PanelAlpha engine package" \
    "$(latest progress)|$(latest step)"
check "  and leaves the API's earlier run alone" "no|no" \
    "$([ -e "$LOGS/1000-1/progress" ] && echo yes || echo no)|$([ -e "$LOGS/1000-1/step" ] && echo yes || echo no)"

# One that fails: the reason and the exit code are recorded, as the wrapper would.
fresh
(
    start_shell_run_record
    INSTALLER_ERROR="Could not download the engine"
    trap die EXIT
    exit 101
) >/dev/null 2>&1
check "a failed shell update records failed, its reason and the exit code" \
    "failed|Could not download the engine|101" "$(latest result)|$(latest reason)|$(latest exit_code)"

# One that stops before anything changed: stop_update leaves without the exit trap.
fresh
(
    start_shell_run_record
    trap die EXIT
    stop_update 0 up_to_date "Already up to date"
) >/dev/null 2>&1
check "an update that stops early records its result and exit code" "up_to_date|Already up to date|0" \
    "$(latest result)|$(latest reason)|$(latest exit_code)"

# The wrapper keeps its own record (--run-dir): nothing else is written.
fresh
api_run
mkdir -p "$W/wrapper-run"
(
    RUN_DIR="$W/wrapper-run"
    start_shell_run_record
    trap die EXIT
    exit 0
) >/dev/null 2>&1
check "a run with --run-dir writes into that one only" "1000-1|updated|no" \
    "$(basename "$(readlink -f "$LOGS/latest")")|$(cat "$W/wrapper-run/result")|$([ -e "$W/wrapper-run/exit_code" ] && echo yes || echo no)"
check "  and makes no run directory of its own" "1" "$(find "$LOGS" -mindepth 1 -maxdepth 1 -type d | wc -l)"
fresh
mkdir -p "$W/wrapper-run"
(
    RUN_DIR="$W/wrapper-run"
    start_shell_run_record
    update_progress 70 "Installing PanelAlpha engine"
) >/dev/null 2>&1
check "  its progress and step go into --run-dir" "70|Installing PanelAlpha engine|no" \
    "$(cat "$W/wrapper-run/progress")|$(cat "$W/wrapper-run/step")|$([ -e "$LOGS" ] && echo yes || echo no)"

# An install is not an update.
fresh
(
    ENGINE_OP=install
    start_shell_run_record
    trap die EXIT
    exit 0
) >/dev/null 2>&1
check "an install keeps no update record" "no" "$([ -e "$LOGS" ] && echo yes || echo no)"

# An update that is still running (no exit code, its process alive) keeps `latest`.
fresh
mkdir -p "$LOGS/2000-2"
echo $$ >"$LOGS/2000-2/pid"
ln -sfn "$LOGS/2000-2" "$LOGS/latest"
(
    start_shell_run_record
    trap die EXIT
    exit 0
) >/dev/null 2>&1
check "an update still running keeps latest" "2000-2|no" \
    "$(basename "$(readlink -f "$LOGS/latest")")|$([ -e "$LOGS/2000-2/exit_code" ] && echo yes || echo no)"

# The run starts its record before anything that can fail, once the panel-only and deploy-only paths have left.
main_flow=$(sed -n '/^if \[ "\$DEPLOY_ONLY" = 1 \]; then/,$p' "$SCRIPT_DIR/installer.sh")
check "the main flow starts the record after the deploy-only path and before the engine version is resolved" \
    "start_shell_run_record,resolve_engine_version" \
    "$(grep -E '^(start_shell_run_record|resolve_engine_version)$' <<<"$main_flow" | paste -sd,)"

check "  and before the first progress it reports" "start_shell_run_record,update_progress" \
    "$(grep -oE '^(start_shell_run_record|update_progress)\b' <<<"$main_flow" | head -2 | paste -sd,)"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
