#!/bin/bash
# webserver.sh keeps the newest change-webserver run directories and removes the rest (PA-396: each switch left
# about 200 KB under /opt/panelalpha/log/change-webserver, and nothing removed them).
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"
# shellcheck source=/dev/null
source "${SCRIPT_DIR}/webserver.sh" >/dev/null 2>&1
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

failures=0
check() { # <label> <expected> <actual>
    if [ "$2" = "$3" ]; then echo "PASS: $1"; else echo "FAIL: $1 -- expected '$2', got '$3'"; failures=$((failures + 1)); fi
}
runs() { for d in "$W/logs"/*/; do [ -L "${d%/}" ] || basename "$d"; done | sort -n | tr '\n' ' ' | sed 's/ $//'; }

mkdir -p "$W/logs"
for t in 1700000005 1700000001 1700000003 1700000002 1700000004 900000000; do mkdir "$W/logs/$t"; echo log >"$W/logs/$t/stdout"; done
touch "$W/logs/lock"
mkdir "$W/logs/notes"
ln -sfn "$W/logs/1700000005" "$W/logs/latest"

prune_change_runs "$W/logs" 3
check "the newest three runs are kept, by their start time" "notes 1700000003 1700000004 1700000005" "$(runs)"
check "  latest still names one of them" "yes" "$([ -f "$W/logs/latest/stdout" ] && echo yes || echo no)"
check "  the lock and anything not named as a run stay" "yes yes" "$([ -f "$W/logs/lock" ] && echo yes || echo no) $([ -d "$W/logs/notes" ] && echo yes || echo no)"

prune_change_runs "$W/logs" 5
check "fewer runs than kept: nothing goes" "notes 1700000003 1700000004 1700000005" "$(runs)"
prune_change_runs "$W/logs" 0
prune_change_runs "$W/logs" abc
check "a keep of 0 or not a number removes nothing" "notes 1700000003 1700000004 1700000005" "$(runs)"
prune_change_runs "$W/missing" 3
check "a missing directory is nothing to do" "0" "$?"
check "run_with_logging prunes right after it points latest at the new run" "1" \
    "$(sed -n '/^run_with_logging() {/,/^}/p' "${SCRIPT_DIR}/webserver.sh" | grep -A1 'ln -sfn "\$RUN_DIR" "\$LOGS_DIR/latest"' | grep -c 'prune_change_runs "\$LOGS_DIR"')"

echo
[ "$failures" = 0 ] && echo "All passed." || echo "$failures failed."
exit "$failures"
