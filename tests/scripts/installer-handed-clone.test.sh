#!/bin/bash
#
# The downloader (panelalpha-installer.sh) clones the engine on a first install to read installer.sh from it and hands
# that clone over in PANELALPHA_ENGINE_CLONE, so the installer does not clone the engine a second time. The installer
# takes it only when it is what it would clone itself: the same repository and ref, the whole history, the whole tree
# checked out and unchanged. Anything else is cloned as before.
#
#   bash tests/scripts/installer-handed-clone.test.sh
#
# Needs bash, git and coreutils; no root, no docker, no network.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

: >"$W/funcs.sh"
for fn in take_handed_engine_clone download_engine_from_repository engine_tree_on_host; do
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

echo_info() { echo "info:$1"; }
echo_warning() { echo "warning:$1"; }
echo_error() {
    echo "error:$1"
    exit 101
}
redact_repo_url() { printf '%s' "$1"; }
list_dropped_engine_files() { :; }
list_shipped_modsecurity_rules() { :; }
target_behind_running_commit() { return 1; }

REPO="$W/repo"
g() { git -C "$REPO" -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false "$@" >/dev/null 2>&1; }
git init -q -b main "$REPO"
git -C "$REPO" config uploadpack.allowFilter true
mkdir -p "$REPO/scripts" "$REPO/core/config"
echo installer >"$REPO/scripts/installer.sh"
echo app >"$REPO/core/app.php"
g add -A && g commit -m one && g tag v1.0.0
echo two >>"$REPO/core/app.php"
g add -A && g commit -m two
TIP=$(git -C "$REPO" rev-parse HEAD)

ENGINE_REPO="file://$REPO"
PANELALPHA_DIR="$W/opt/panelalpha"
INSTALL_DIR="$PANELALPHA_DIR/tmp/engine"
handed() { # <ref> [git clone options...]
    local ref="$1"
    shift
    rm -rf "$W/handed" "$INSTALL_DIR"
    git clone -q --filter=blob:none --single-branch --branch "$ref" "$@" "$ENGINE_REPO" "$W/handed" 2>/dev/null
    export PANELALPHA_ENGINE_CLONE="$W/handed"
}
took() {
    take_handed_engine_clone "$INSTALL_DIR/src" && echo yes || echo no
}

PANELALPHA_ENGINE_VERSION=main
handed main
out=$(download_engine_from_repository)
check "the downloader's clone of the same repository and ref is taken over" "info:Using the clone the downloader made ($W/handed)" \
    "$(grep '^info:Using' <<<"$out")"
check "  moved, not copied" "no|$TIP" "$([ -e "$W/handed" ] && echo yes || echo no)|$(cat "$INSTALL_DIR/src/version")"

PANELALPHA_ENGINE_VERSION=v1.0.0
handed v1.0.0
check "a tag's clone is taken for that tag" yes "$(took)"

PANELALPHA_ENGINE_VERSION=main
handed v1.0.0
check "a clone of another ref is not" no "$(took)"

handed main
git -C "$W/handed" remote set-url origin "file://$W/elsewhere"
check "nor one of another repository" no "$(took)"

handed main --depth 1
check "nor a shallow one, which has no history for an update" no "$(took)"

handed main
git -C "$W/handed" sparse-checkout set --no-cone /scripts/installer.sh 2>/dev/null
check "nor one with only some files checked out" no "$(took)"

handed main
echo changed >>"$W/handed/core/app.php"
check "nor one whose files were changed" no "$(took)"

handed main
chmod -R go-rwx "$W/handed"
check "nor one only root can read, as a clone made under umask 077 is" no "$(took)"

handed main
unset PANELALPHA_ENGINE_CLONE
check "with none handed over, the run clones" no "$(took)"
rm -rf "$INSTALL_DIR"
out=$(download_engine_from_repository)
check "  as before" "$TIP" "$(cat "$INSTALL_DIR/src/version")"

PANELALPHA_ENGINE_CLONE="$W/missing"
check "a clone that is not there is not taken" no "$(took)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
