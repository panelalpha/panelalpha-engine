#!/bin/bash
#
# installer.sh replaces the copy of itself the get.panelalpha.com wrapper saved (/opt/panelalpha/engine-installer.sh)
# with the installer of the release it installed. Otherwise an update started from that saved copy
# leaves the install-time installer in place, and the next update runs an old one.
#
#   bash tests/scripts/installer-saved-installer.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

sed -n "/^refresh_saved_installer() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >"$TMP/funcs.sh"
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

echo_info() { echo "info:$1"; }
echo_warning() { echo "warning:$1"; }

D="$TMP/opt"
setup() {
    rm -rf "$D"
    mkdir -p "$D/shared-hosting/scripts"
    echo 'new release installer' >"$D/shared-hosting/scripts/installer.sh"
    echo 'install-time installer' >"$D/engine-installer.sh"
    chmod 700 "$D/engine-installer.sh"
}

setup
inode_before=$(stat -c %i "$D/engine-installer.sh")
out=$(refresh_saved_installer "$D")
check "an older saved installer is replaced" "new release installer" "$(cat "$D/engine-installer.sh")"
check "  and the run says so" "info:Replaced $D/engine-installer.sh with this release's installer" "$out"
check "  keeping its mode" "700" "$(stat -c %a "$D/engine-installer.sh")"
# A running bash reads its script as it goes: the copy it runs must not change under it.
check "  through a rename, not a write into the running file" "yes" \
    "$([ "$(stat -c %i "$D/engine-installer.sh")" != "$inode_before" ] && echo yes || echo no)"
check "  leaving no temporary file" "" "$(ls "$D" | grep pa-new || true)"

setup
cp "$D/shared-hosting/scripts/installer.sh" "$D/engine-installer.sh"
inode_before=$(stat -c %i "$D/engine-installer.sh")
check "the same installer: nothing is said" "" "$(refresh_saved_installer "$D")"
check "  or touched" "$inode_before" "$(stat -c %i "$D/engine-installer.sh")"

setup
rm "$D/engine-installer.sh"
check "a host installed without the wrapper gets no saved copy" "" "$(refresh_saved_installer "$D")"
check "  none is created" "no" "$([ -e "$D/engine-installer.sh" ] && echo yes || echo no)"

setup
rm "$D/shared-hosting/scripts/installer.sh"
check "no release installer: the saved one stays" "" "$(refresh_saved_installer "$D")"
check "  as it was" "install-time installer" "$(cat "$D/engine-installer.sh")"

setup
echo 'an operator file' >"$TMP/elsewhere"
rm "$D/engine-installer.sh"
ln -s "$TMP/elsewhere" "$D/engine-installer.sh"
refresh_saved_installer "$D" >/dev/null
check "a link in its place is not followed or replaced" "an operator file" "$(cat "$TMP/elsewhere")"

setup
# The rename fails: the run warns, keeps the old one and removes its copy.
mv() { return 1; }
out=$(refresh_saved_installer "$D")
unset -f mv
check "a failed refresh warns" "warning:Could not replace $D/engine-installer.sh with this release's installer; run the next update through get.panelalpha.com" "$out"
check "  and keeps the saved installer" "install-time installer" "$(cat "$D/engine-installer.sh")"
check "  removing its copy" "" "$(ls "$D" | grep pa-new || true)"

# The main flow refreshes it once the new release runs, not before: a failed update keeps the installer it ran.
main_order=$(grep -n '^install_panelalpha_engine$\|^discard_engine_snapshot$\|^refresh_saved_installer$' "$SCRIPT_DIR/installer.sh" | cut -d: -f2 | tr '\n' ' ')
check "the main flow refreshes it after the release is in place" \
    "install_panelalpha_engine discard_engine_snapshot refresh_saved_installer " "$main_order"

echo ""
echo "${PASS} passed, ${FAIL} failed"
[ "$FAIL" -eq 0 ]
