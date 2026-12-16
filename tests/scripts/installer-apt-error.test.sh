#!/bin/bash
#
# installer.sh's apt_get(): every apt-get the installer runs goes through it. A failure keeps apt-get's exit status
# and leaves the report (INSTALLER_ERROR, which monitoring receives) naming the apt-get step and apt's first error
# line, not only "command failed (exit 100): before_install". A success sets nothing.
#
#   bash tests/scripts/installer-apt-error.test.sh
#
# Needs bash and coreutils; no root, no apt.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

sed -n '/^apt_get() {/,/^}$/p; /^apt_get_failure() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$TMP/funcs.sh"
# shellcheck source=/dev/null
source "$TMP/funcs.sh"
red_color='' default_color=''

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

# The stub prints what $APT_OUT holds and exits with $APT_RC; it records its arguments.
apt-get() {
    printf '%s\n' "$*" >"$TMP/args"
    [ -z "${APT_OUT:-}" ] || printf '%b\n' "$APT_OUT"
    return "${APT_RC:-0}"
}

echo "a failed apt-get update"
INSTALLER_ERROR=''
APT_RC=100 APT_OUT="Hit:1 http://archive.ubuntu.com/ubuntu noble InRelease\nErr:2 https://repo.example.invalid/apt stable InRelease\n  Could not resolve 'repo.example.invalid'\nE: The repository 'https://repo.example.invalid/apt stable Release' does not have a Release file.\nE: Some index files failed to download." \
    apt_get update -y >"$TMP/shown" 2>&1
check "keeps apt-get's exit status" "100" "$?"
check "the report names the step and apt's first error" \
    "apt-get update failed (exit 100): E: The repository 'https://repo.example.invalid/apt stable Release' does not have a Release file." \
    "$INSTALLER_ERROR"
check "apt-get still waits for the dpkg lock" "-o DPkg::Lock::Timeout=300 update -y" "$(cat "$TMP/args")"
check "apt's own output is still shown" "2" "$(grep -c 'Release file' "$TMP/shown")"
check "and so is the report" "1" "$(grep -c '^>>> apt-get update failed' "$TMP/shown")"

echo "an interrupted dpkg"
INSTALLER_ERROR=''
APT_RC=100 APT_OUT="E: dpkg was interrupted, you must manually run 'dpkg --configure -a' to correct the problem." \
    apt_get install -y jq unzip >/dev/null 2>&1
check "the step is the first word that is not an option" \
    "apt-get install failed (exit 100): E: dpkg was interrupted, you must manually run 'dpkg --configure -a' to correct the problem." \
    "$INSTALLER_ERROR"

echo "a failure with no E: line"
INSTALLER_ERROR=''
APT_RC=1 APT_OUT="something else" apt_get upgrade -y >/dev/null 2>&1
check "keeps the status" "1" "$?"
check "names the step alone" "apt-get upgrade failed (exit 1)" "$INSTALLER_ERROR"

echo "a long error line"
INSTALLER_ERROR=''
APT_RC=100 APT_OUT="E: $(printf 'x%.0s' {1..400})" apt_get update -y >/dev/null 2>&1
check "is cut to 300 characters of apt's line" "334" "${#INSTALLER_ERROR}"

echo "a success"
INSTALLER_ERROR=''
APT_RC=0 APT_OUT="Reading package lists..." apt_get install -y jq >/dev/null 2>&1
check "returns 0" "0" "$?"
check "sets no report" "" "$INSTALLER_ERROR"

echo "under set -e, as in the installer"
out=$(bash -c 'set -e; source "$1"; red_color="" default_color=""
apt-get() { echo "E: Unable to locate package nosuch"; return 100; }
apt_get install -y nosuch >/dev/null; echo "not reached"' _ "$TMP/funcs.sh" 2>&1; echo "rc=$?")
check "the run stops with apt-get's status" "rc=100" "$(tail -n1 <<<"$out")"
check "and goes no further" "0" "$(grep -c 'not reached' <<<"$out")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
