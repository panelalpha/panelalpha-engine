#!/bin/bash
#
# installer.sh's configure_quota() installs linux-modules-extra when the running kernel has no quota_v2 module, as
# Ubuntu cloud images ship it, before configure-quota.sh runs: only on Ubuntu, only with quota on, and the metapackage
# only on the generic kernel it follows. A failed install leaves configure-quota.sh's own warning.
#
#   bash tests/scripts/installer-quota-module.test.sh
#
# Needs bash and coreutils; no root, no apt.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in configure_quota ensure_quota_module os_release_id; do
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

echo_info() { printf 'info:%s\n' "$1"; }
echo_warning() { printf 'warning:%s\n' "$1"; }

# The host, from files in $TMP: has-module (modinfo finds quota_v2), apt-fails, load-fails, and the kernel release.
log() { echo "$1" >>"$TMP/calls"; }
modinfo() { log "modinfo $*"; [ -f "$TMP/has-module" ]; }
uname() { cat "$TMP/kernel"; }
apt-get() {
    log "apt-get $*"
    [ -f "$TMP/apt-fails" ] && return 100
    touch "$TMP/has-module"
}
modprobe() { log "modprobe $*"; [ ! -f "$TMP/load-fails" ]; }
bash() { log "configure-quota $*"; }
OS_RELEASE_FILE="$TMP/os-release"

host() { # <os id> <kernel> [has-module]
    rm -f "$TMP/calls" "$TMP/has-module" "$TMP/apt-fails" "$TMP/load-fails"
    printf 'NAME="X"\nID=%s\n' "$1" >"$OS_RELEASE_FILE"
    echo "$2" >"$TMP/kernel"
    [ "${3:-}" = has-module ] && touch "$TMP/has-module"
    touch "$TMP/calls"
    QUOTA=1
}
calls() { grep -v '^modinfo' "$TMP/calls" | tr '\n' ',' | sed 's/,$//'; }

host ubuntu 6.8.0-147-generic
out=$(configure_quota)
check "a generic Ubuntu kernel without quota_v2 gets the module, for this kernel and the next ones, before configure-quota.sh" \
    "apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-147-generic linux-image-extra-virtual,modprobe quota_v2,configure-quota /opt/panelalpha/shared-hosting/scripts/configure-quota.sh" \
    "$(calls)"
check "  and says why" "1" "$(grep -c '^info:The kernel has no quota_v2 module; installing linux-modules-extra-6.8.0-147-generic linux-image-extra-virtual' <<<"$out")"

host ubuntu 6.8.0-1073-aws
configure_quota >/dev/null
check "another flavour gets only its own package: the metapackage would add a generic kernel" \
    "apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-1073-aws,modprobe quota_v2,configure-quota /opt/panelalpha/shared-hosting/scripts/configure-quota.sh" \
    "$(calls)"

host ubuntu 6.8.0-147-generic has-module
configure_quota >/dev/null
check "a kernel that has quota_v2 installs nothing" "configure-quota /opt/panelalpha/shared-hosting/scripts/configure-quota.sh" "$(calls)"

host debian 6.1.0-28-amd64
configure_quota >/dev/null
check "another distribution installs nothing: the package is Ubuntu's" "configure-quota /opt/panelalpha/shared-hosting/scripts/configure-quota.sh" "$(calls)"

host ubuntu 6.8.0-147-generic
QUOTA=0
out=$(configure_quota)
check "--no-quota installs nothing and runs nothing" "" "$(calls)"
check "  and keeps its warning" "1" "$(grep -c '^warning:Skipping filesystem quota (--no-quota)' <<<"$out")"

host ubuntu 6.8.0-147-generic
touch "$TMP/apt-fails"
out=$(configure_quota)
check "a failed install still runs configure-quota.sh, which warns that limits are not enforced" \
    "apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-147-generic linux-image-extra-virtual,configure-quota /opt/panelalpha/shared-hosting/scripts/configure-quota.sh" \
    "$(calls)"
check "  and says what it could not install" "1" "$(grep -c '^warning:Could not install linux-modules-extra-6.8.0-147-generic' <<<"$out")"

host ubuntu 6.8.0-147-generic
touch "$TMP/load-fails"
out=$(configure_quota)
check "a module that does not load is said so, and configure-quota.sh still runs" "1 1" \
    "$(grep -c '^warning:.*quota_v2 did not load' <<<"$out") $(grep -c '^configure-quota' "$TMP/calls")"

OS_RELEASE_FILE="$TMP/missing"
check "an unreadable os-release reads as no distribution" "" "$(os_release_id)"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
