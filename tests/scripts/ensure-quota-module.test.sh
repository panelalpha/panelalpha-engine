#!/bin/bash
#
# scripts/ensure-quota-module.sh, which the installer runs and the root broker's quota-module service runs at every
# start and daily: on a host where quota is wanted and the running kernel has no quota_v2 (a cloud image, or a boot
# into a kernel an update installed without it), Ubuntu gets linux-modules-extra for that kernel alone, the module is
# loaded and quota turned on again; what cannot be done exits 1 with the reason as the last line, which the broker
# records for GET /system/info.
#
#   bash tests/scripts/ensure-quota-module.test.sh
#
# Needs bash and coreutils; no root, no apt.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
SCRIPT="$ROOT/scripts/ensure-quota-module.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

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

# The host's tools, recording each call: modinfo finds quota_v2 once has-module exists, apt-get install creates it.
BIN="$TMP/bin"
mkdir -p "$BIN"
stub() { # <name> <body>
    printf '#!/bin/bash\necho "%s $*" >>"$TMP/calls"\n%s\n' "$1" "$2" >"$BIN/$1"
    chmod +x "$BIN/$1"
}
stub modinfo '[ -f "$TMP/has-module" ]'
stub uname 'cat "$TMP/kernel"'
stub apt-get 'case "$1" in
update) [ -f "$TMP/update-fails" ] && exit 100; rm -f "$TMP/stale-list"; exit 0 ;;
download) [ -f "$TMP/download-fails" ] && exit 100; echo deb >"${@: -1}_1.0_amd64.deb" ;;
install) [ -f "$TMP/apt-fails" ] || [ -f "$TMP/stale-list" ] && exit 100
    case "${@: -1}" in /*.deb) [ -f "$TMP/deb-fails" ] && exit 100 ;; esac
    touch "$TMP/has-module" ;;
esac'
stub chown 'exit 0'
stub modprobe '[ ! -f "$TMP/load-fails" ]'
printf '#!/bin/bash\necho "configure-quota $*" >>"$TMP/calls"\n' >"$TMP/configure-quota.sh"

host() { # <os id> <kernel> [state files...]
    rm -f "$TMP"/calls "$TMP"/has-module "$TMP"/apt-fails "$TMP"/load-fails "$TMP"/stale-list "$TMP"/update-fails \
        "$TMP"/wanted "$TMP"/systemd/panelalpha-quota.service "$TMP"/download-fails "$TMP"/deb-fails
    rm -rf "$TMP/prefetch"
    mkdir -p "$TMP/systemd"
    printf 'NAME="X"\nID=%s\n' "$1" >"$TMP/os-release"
    echo "$2" >"$TMP/kernel"
    shift 2
    for state in "$@"; do touch "$TMP/$state"; done
    touch "$TMP/calls"
}
run() {
    env TMP="$TMP" PATH="$BIN:$PATH" OS_RELEASE_FILE="$TMP/os-release" PANELALPHA_QUOTA_WANTED_FILE="$TMP/wanted" \
        PANELALPHA_SYSTEMD_DIR="$TMP/systemd" PANELALPHA_CONFIGURE_QUOTA="$TMP/configure-quota.sh" \
        PANELALPHA_QUOTA_PREFETCH_DIR="$TMP/prefetch" bash "$SCRIPT" "$@" 2>"$TMP/err"
}
calls() { grep -v '^modinfo\|^uname' "$TMP/calls" | tr '\n' ',' | sed 's/,$//'; }
reason() { tail -n1 "$TMP/err"; }

echo "ensure-quota-module.sh"

host ubuntu 6.8.0-147-generic wanted
run >/dev/null
check "a kernel without quota_v2 gets its own linux-modules-extra only, then the module loads and quota goes on" \
    "0 apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-147-generic,modprobe quota_v2,configure-quota " \
    "$? $(calls)"

host ubuntu 6.8.0-1073-aws wanted
run >/dev/null
check "any flavour: the running kernel's package, never a metapackage" \
    "apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-1073-aws" "$(calls | cut -d, -f1)"

host ubuntu 6.8.0-147-generic wanted has-module
run >/dev/null
check "a kernel that has quota_v2 installs and runs nothing" "0 " "$? $(calls)"

host ubuntu 6.8.0-150-generic stale-list
mkdir -p "$TMP/systemd" && touch "$TMP/systemd/panelalpha-quota.service"
run >/dev/null
check "a host from before the mark that has the boot unit is checked too, and a stale package list is refreshed" \
    "0 apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-150-generic,apt-get update -q,apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-150-generic,modprobe quota_v2,configure-quota " \
    "$? $(calls)"

host ubuntu 6.8.0-147-generic
run >/dev/null
check "quota not wanted (--no-quota): nothing is checked or installed" "0 " "$? $(calls)"

host ubuntu 6.8.0-147-generic wanted apt-fails
run >/dev/null
code=$?
check "a package that cannot be installed fails the check" "1" "$code"
check "  with the reason last, for the broker's record" \
    "quota module: the running kernel 6.8.0-147-generic has no quota_v2 module and linux-modules-extra-6.8.0-147-generic could not be installed (apt-get install linux-modules-extra-6.8.0-147-generic)" \
    "$(reason)"
check "  and quota is not touched" "0" "$(grep -c '^configure-quota' "$TMP/calls")"

host ubuntu 6.8.0-147-generic wanted load-fails
run >/dev/null
check "a module that does not load fails the check" "1 quota module: linux-modules-extra-6.8.0-147-generic is installed but quota_v2 did not load (modprobe quota_v2)" \
    "$? $(reason)"

host debian 6.1.0-28-amd64 wanted
run >/dev/null
check "another distribution without the module is reported, not changed" \
    "1 0" "$? $(grep -c '^apt-get' "$TMP/calls")"

echo "ensure-quota-module.sh --prefetch"

host ubuntu 6.8.0-147-generic
run --prefetch >/dev/null
check "a kernel without quota_v2: the running kernel's package is downloaded, nothing installed, before any mark" \
    "0 chown _apt $TMP/prefetch,apt-get download -q linux-modules-extra-6.8.0-147-generic" "$? $(calls)"
check "  into the prefetch folder" "linux-modules-extra-6.8.0-147-generic_1.0_amd64.deb" "$(ls "$TMP/prefetch")"

run >/dev/null
check "  a later run without the mark still installs nothing" "0 " "$? $(grep -v '^chown\|^apt-get download' "$TMP/calls" | grep -v '^modinfo\|^uname' | tr '\n' ',' | sed 's/,$//')"

touch "$TMP/wanted" "$TMP/calls"
: >"$TMP/calls"
run >/dev/null
check "turning quota on installs the downloaded file, not the package from the mirror" \
    "0 apt-get install -y -q --no-install-recommends $TMP/prefetch/linux-modules-extra-6.8.0-147-generic_1.0_amd64.deb,modprobe quota_v2,configure-quota " \
    "$? $(calls)"
check "  and removes it" "no" "$([ -e "$TMP/prefetch" ] && echo yes || echo no)"

host ubuntu 6.8.0-147-generic wanted
run --prefetch >/dev/null
touch "$TMP/deb-fails"
: >"$TMP/calls"
run >/dev/null
check "a downloaded file that does not install falls back to the package from the mirror" \
    "0 apt-get install -y -q --no-install-recommends $TMP/prefetch/linux-modules-extra-6.8.0-147-generic_1.0_amd64.deb,apt-get install -y -q --no-install-recommends linux-modules-extra-6.8.0-147-generic,modprobe quota_v2,configure-quota " \
    "$? $(calls)"

host ubuntu 6.8.0-147-generic has-module
run --prefetch >/dev/null
check "a kernel that has quota_v2 downloads nothing" "0 " "$? $(calls)"

host ubuntu 6.8.0-147-generic download-fails
run --prefetch >/dev/null
check "a download that fails exits 1 with the reason last" \
    "1 quota module: could not download linux-modules-extra-6.8.0-147-generic ahead; turning quota on fetches it from the mirror instead" \
    "$? $(reason)"

host debian 6.1.0-28-amd64
run --prefetch >/dev/null
check "another distribution downloads nothing" "1 0" "$? $(grep -c '^apt-get' "$TMP/calls")"

run --bogus >/dev/null
check "an unknown option is refused" "1 quota module: unknown option: --bogus" "$? $(reason)"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
