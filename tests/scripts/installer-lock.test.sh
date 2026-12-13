#!/bin/bash
#
# Two installer.sh runs on one host shared /opt/panelalpha/tmp/engine: the later one deleted the sources the earlier one
# was reading, and the earlier one failed blaming the release. The second run is now refused before it changes anything.
#
#   bash tests/scripts/installer-lock.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'kill "${HOLDER:-}" 2>/dev/null; rm -rf "$W"' EXIT

sed -n '/^hold_installer_lock() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$W/funcs.sh"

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

# One installer run up to the lock, then what it would do next; the exit trap stands for the installer's own.
cat >"$W/run.sh" <<EOF
red_color='' default_color=''
INSTALLER_LOCK_FILE='$W/installer.lock'
source '$W/funcs.sh'
trap 'echo exit-trap-ran' EXIT
hold_installer_lock
echo continued
# exec: a child sleep would inherit the lock and hold it after the run is killed.
[ -z "\${HOLD:-}" ] || { touch '$W/held'; exec sleep "\$HOLD"; }
EOF

HOLD=30 bash "$W/run.sh" >"$W/first.out" 2>&1 &
HOLDER=$!
for _ in $(seq 1 50); do
    [ -e "$W/held" ] && break
    sleep 0.1
done
check "the first run takes the lock and goes on" "yes" "$([ -e "$W/held" ] && echo yes || echo no)"

second=$(bash "$W/run.sh" 2>&1)
rc=$?
check "a second run is refused" "101" "$rc"
check "it says another installation runs, and which" "1" \
    "$(printf '%s\n' "$second" | grep -c "Another PanelAlpha installation is running on this host (pid ${HOLDER})")"
check "it does nothing after the refusal" "0" "$(printf '%s\n' "$second" | grep -c '^continued$')"
check "the exit trap does not report it as a failed install" "0" "$(printf '%s\n' "$second" | grep -c 'exit-trap-ran')"

kill "$HOLDER" 2>/dev/null
wait "$HOLDER" 2>/dev/null
HOLDER=''
third=$(bash "$W/run.sh" 2>&1)
check "once the first run ends, the next one runs" "0" "$?"
check "and goes on" "1" "$(printf '%s\n' "$third" | grep -c '^continued$')"

# The get.panelalpha.com wrapper holds its own lock while it runs this script: that one must not refuse it.
exec 200>"$W/wrapper.lock"
flock -n 200
wrapped=$(bash "$W/run.sh" 200>&- 2>&1)
check "the wrapper's lock does not refuse the run it started" "1" "$(printf '%s\n' "$wrapped" | grep -c '^continued$')"
exec 200>&-

main_order=$(grep -n -A1 '^define_variables$' "$SCRIPT_DIR/installer.sh" | sed -n '2p' | sed 's/^[0-9]*-//')
check "the main path takes the lock straight after define_variables, before anything is written" "hold_installer_lock" "$main_order"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
