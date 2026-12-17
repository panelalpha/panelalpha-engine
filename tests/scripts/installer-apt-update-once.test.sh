#!/bin/bash
#
# An install runs `apt-get update` once: before_install's, which the Docker install and the scripts the installer
# runs (configure-monit.sh, install-sysbox.sh) skip once it has run. The Docker repository it adds is read alone.
#
#   bash tests/scripts/installer-apt-update-once.test.sh
#
# Needs bash and coreutils; no root, no apt.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

: >"$TMP/funcs.sh"
for fn in apt_update apt_update_source ensure_packages install_docker_engine; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$TMP/funcs.sh"
done
# shellcheck source=/dev/null
source "$TMP/funcs.sh"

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

apt_get() {
    printf '%s\n' "$*" >>"$TMP/apt"
    return "${APT_RC:-0}"
}
updates() { grep -c '^update' "$TMP/apt" 2>/dev/null || true; }
dpkg() { return 1; }
curl() { :; }
gpg() { :; }
tee() { cat >/dev/null; }
mkdir() { :; }
echo_info() { :; }
SYSTEM=ubuntu

unset PANELALPHA_APT_UPDATED
: >"$TMP/apt"
apt_update
apt_update
check "a second apt_update in the same run reads nothing again" 1 "$(updates)"
check "and the scripts the run starts are told it ran" 1 "$(bash -c 'echo "${PANELALPHA_APT_UPDATED:-0}"')"

: >"$TMP/apt"
install_docker_engine
check "installing Docker after it adds one update, of its own repository" 1 "$(updates)"
check "  which reads that repository alone" yes \
    "$(grep -q 'update -y -o Dir::Etc::sourcelist=sources.list.d/docker.list -o Dir::Etc::sourceparts=-' "$TMP/apt" && echo yes || echo no)"
check "  and keeps the lists the first update read" yes "$(grep -q 'APT::Get::List-Cleanup=0' "$TMP/apt" && echo yes || echo no)"

unset PANELALPHA_APT_UPDATED
: >"$TMP/apt"
APT_RC=100 apt_update
check "an update that failed is not counted as run" 0 "${PANELALPHA_APT_UPDATED:-0}"
apt_update
check "  so the next one runs it" 2 "$(updates)"

before=$(sed -n '/^before_install() {/,/^}$/p' "$SCRIPT_DIR/installer.sh")
check "before_install runs it through apt_update alone" "1 0" \
    "$(grep -c '^ *apt_update$' <<<"$before") $(grep -c 'apt_get update' <<<"$before")"
check "no other part of the installer runs apt-get update itself" 0 \
    "$(sed '/^apt_update() {/,/^}$/d; /^apt_update_source() {/,/^}$/d' "$SCRIPT_DIR/installer.sh" | grep -v '^ *#' |
        grep -c 'apt_get update\|apt-get update')"

for script in configure-monit.sh install-sysbox.sh; do
    check "$script skips its update once the run's has run" yes \
        "$(grep 'apt-get update' "$SCRIPT_DIR/$script" | grep -qv 'PANELALPHA_APT_UPDATED' && echo no || echo yes)"
done

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
