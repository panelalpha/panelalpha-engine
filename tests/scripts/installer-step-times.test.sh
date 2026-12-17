#!/bin/bash
#
# Every step the installer announces is kept with the time it started, in the run's record (steps), so how long each
# stage took can be read after the run; the run's last lines say how long it took and where that record is.
#
#   bash tests/scripts/installer-step-times.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

: >"$W/funcs.sh"
for fn in record_step echo_info report_run_time; do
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

green_color='' default_color=''
mkdir -p "$W/run"
RUN_DIR="$W/run" SHELL_RUN_DIR=''

echo_info "Installing docker engine" >/dev/null
echo_info "" >/dev/null
echo_info "Download PanelAlpha engine package" >/dev/null

check "each announced step is kept, blank lines are not" 2 "$(wc -l <"$W/run/steps" | tr -d ' ')"
check "the step is kept with its name" "Installing docker engine" "$(sed -n 1p "$W/run/steps" | cut -f2)"
check "it starts with the time it started" yes "$(sed -n 2p "$W/run/steps" | cut -f1 | grep -qE '^[0-9]+(\.[0-9]+)?$' && echo yes || echo no)"
check "the times never go backwards" yes "$(awk -F'\t' 'NR > 1 && $1 < prev { bad = 1 } { prev = $1 } END { print bad ? "no" : "yes" }' "$W/run/steps")"
check "the message still goes to the output" ">>> Preparing" "$(echo_info Preparing)"

RUN_DIR='' SHELL_RUN_DIR="$W/shell"
mkdir -p "$W/shell"
echo_info "Preparing update" >/dev/null
check "a shell update keeps them in its own record" "Preparing update" "$(cut -f2 "$W/shell/steps")"

RUN_DIR='' SHELL_RUN_DIR=''
check "with no record, nothing is written and the message still shows" ">>> Preparing" "$(echo_info Preparing)"

RUN_DIR="$W/run" SECONDS=372
check "the run's time and the record's place close the output" ">>> Took 6m 12s; when each step started: $W/run/steps" "$(report_run_time)"
RUN_DIR="$W/none"
check "a run with no record says nothing about it" "" "$(report_run_time)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
