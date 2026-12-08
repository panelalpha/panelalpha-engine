#!/bin/bash
#
# installer.sh's ready screen is removed SCREEN_KEEP_SECONDS after the run, by a job that outlives the installer. That
# job must hold nothing the installer inherited: under the TUI wrapper (`bash installer.sh > >(tee …) 2> >(tee …)`)
# the installer inherits the pipes of those process substitutions, and a job holding one kept
# `curl … | sh | tee log` open until it ended, ~60 s after the outro (PA-598 O-3). Nor may it hold the wrapper's lock (fd 200).
#
#   bash tests/scripts/installer-forget-screen.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in close_inherited_fds forget_screen_once_shown; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$TMP/funcs.sh"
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

mkdir -p "$TMP/run"
# The installer's side: it writes its ready screen and leaves the job behind.
cat >"$TMP/worker.sh" <<EOF
set -euo pipefail
RUN_DIR='$TMP/run'
SCREEN_KEEP_SECONDS=3
source '$TMP/funcs.sh'
echo outro >"\$RUN_DIR/outro.tmp"
forget_screen_once_shown "\$RUN_DIR/outro.tmp"
echo 'installed'
EOF
# The wrapper's side, as panelalpha-installer.sh's run_foreground runs it: the lock on fd 200, the worker's output
# through process substitutions, the exit code recorded once the worker ends.
cat >"$TMP/wrapper.sh" <<EOF
exec 200>'$TMP/lock'
bash '$TMP/worker.sh' 200>&- > >(tee '$TMP/stdout' 200>&-) 2> >(tee '$TMP/stderr' >&2 200>&-)
echo 0 >'$TMP/run/exit_code'
EOF

started=$(date +%s%N)
out=$(bash "$TMP/wrapper.sh" | cat)
elapsed_ms=$((($(date +%s%N) - started) / 1000000))

check 'the outro reaches the pipe' 'installed' "$out"
check 'the pipe closes when the installer ends, not when the screen is forgotten' 'yes' \
    "$([ "$elapsed_ms" -lt 2000 ] && echo yes || echo "no (${elapsed_ms} ms)")"
check 'the ready screen is still there right after the run' 'yes' "$([ -e "$TMP/run/outro.tmp" ] && echo yes || echo no)"
check 'the lock is free while the job waits' 'yes' "$(flock -n "$TMP/lock" true && echo yes || echo no)"

for _ in $(seq 1 50); do
    [ -e "$TMP/run/outro.tmp" ] || break
    sleep 0.2
done
check 'the ready screen is removed after SCREEN_KEEP_SECONDS' 'no' "$([ -e "$TMP/run/outro.tmp" ] && echo yes || echo no)"

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
