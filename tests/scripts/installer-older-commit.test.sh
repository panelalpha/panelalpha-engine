#!/bin/bash
#
# installer.sh against an older commit of the running release: the release version is the same, so only the history
# tells it apart from a newer one. The download reads it from the clone (fetching the running commit when the
# target's branch does not hold it), and the update refuses such a target unless --allow-downgrade, as it refuses an
# older release. A newer commit, a diverged one (a rewritten branch) and one that cannot be read still update.
#
#   bash tests/scripts/installer-older-commit.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in download_engine_from_repository target_behind_running_commit record_run normalize_version \
    version_from_system_php release_order stop_update check_update_target; do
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
yesno() { "$@" && echo yes || echo no; }

red_color='' default_color=''
echo_info() { echo "info:$1"; }
echo_warning() { echo "warn:$1"; }
echo_error() {
    echo "error:$1"
    exit 101
}
redact_repo_url() { printf '%s' "$1"; }
list_dropped_engine_files() { :; }
list_shipped_modsecurity_rules() { :; }
finish_shell_run_record() { :; }
clean_installer() { rm -rf "$INSTALL_DIR"; }

export GIT_CONFIG_GLOBAL="$W/gitconfig" GIT_CONFIG_NOSYSTEM=1
git config --global user.email t@example.test
git config --global user.name t
git config --global init.defaultBranch main
git config --global advice.detachedHead false

# The engine's repository: a release tag, the release branch two commits past it, and a rewritten branch that shares
# no history with either.
REPO="$W/repo"
git init -q "$REPO"
commit() { printf '%s\n' "$1" >"$REPO/f" && git -C "$REPO" add f && git -C "$REPO" commit -qm "$1" && git -C "$REPO" rev-parse HEAD; }
OLD=$(commit one)
git -C "$REPO" tag v2.5.0
MID=$(commit two)
NEW=$(commit three)
git -C "$REPO" checkout -q --orphan rewritten
OTHER=$(commit rewritten)
git -C "$REPO" checkout -q main

PANELALPHA_DIR="$W/pa"
INSTALL_DIR="$PANELALPHA_DIR/tmp/engine"
ENGINE_REPO="file://$REPO"
running() { mkdir -p "$PANELALPHA_DIR/shared-hosting" && printf '%s\n' "$1" >"$PANELALPHA_DIR/shared-hosting/version"; }
# The download as an update runs it; prints whether it found the target behind the running commit.
download() { # <ref>
    PANELALPHA_ENGINE_VERSION=$1
    TARGET_BEHIND_RUNNING=unset
    download_engine_from_repository >"$W/download-out" 2>&1
    printf '%s' "$TARGET_BEHIND_RUNNING"
}

echo "the download"
running "$NEW"
check "a tag behind the running branch commit is behind it" "1" "$(download v2.5.0)"
check "  the download itself went through" "yes" \
    "$(yesno grep -q 'Package has been downloaded' "$W/download-out")"
check "  and the clone's history is gone afterwards, as before" "no" "$(yesno test -d "$INSTALL_DIR/src/.git")"
check "  its version file names the target" "$OLD" "$(cat "$INSTALL_DIR/src/version")"
running "$MID"
check "a newer commit is not behind" "0" "$(download main)"
running "$NEW"
check "the running commit itself is not behind (--reinstall decides)" "0" "$(download main)"
running "$OTHER"
check "a diverged history (a rewritten branch) is not behind" "0" "$(download main)"
running "0000000000000000000000000000000000000000"
check "a running commit the repository does not have is not behind" "0" "$(download main)"
running "unknown"
check "a version file without a commit is not behind" "0" "$(download main)"
rm -rf "$PANELALPHA_DIR"
check "a fresh install is not behind" "0" "$(download v2.5.0)"
check "  and says nothing of the version file it does not have yet" "0" "$(grep -c 'shared-hosting/version' "$W/download-out")"

echo "the version guard"
put() { mkdir -p "$(dirname "$1")" && printf '%s\n' "$2" >"$1"; }
detect_installed_engine_version() { printf '2.5.0'; }
detect_installed_engine_commit() { printf '%.8s' "$NEW"; }
engine_install_unfinished() { :; }
guard() { # <target behind running: 0|1>
    rm -rf "$W/run" "$INSTALL_DIR"
    mkdir -p "$W/run"
    put "$INSTALL_DIR/src/core/config/system.php" "<?php return ['version' => '2.5.0'];"
    put "$INSTALL_DIR/src/version" "$OLD"
    TARGET_BEHIND_RUNNING=$1
    (
        check_update_target >"$W/guard-out" 2>&1
        echo continued
    )
    echo "exit:$?"
}
field() { cat "$W/run/$1" 2>/dev/null; }
RUN_DIR="$W/run" PANELALPHA_ENGINE_VERSION=v2.5.0 ENGINE_OP=update ALLOW_DOWNGRADE=0 REINSTALL=0 UPDATE_ENGINE=0 UPDATE_NOTE=''

check "an older commit of the running release is refused" "exit:101" "$(guard 1)"
check "  as refused" "refused" "$(field result)"
check "  with a reason that names both commits and the flag" "yes" "$(yesno grep -q "^Refusing to install ${OLD:0:8} (v2.5.0) over the running ${NEW:0:8}: it is an older commit of 2.5.0. Nothing was changed. Pass --allow-downgrade to install it anyway.$" "$W/run/reason")"
check "  before anything was replaced: the clone is gone" "no" "$(yesno test -d "$INSTALL_DIR")"
check "--reinstall does not let it through" "exit:101" "$(REINSTALL=1 guard 1)"
check "--allow-downgrade lets it through" "continued exit:0" "$(ALLOW_DOWNGRADE=1 guard 1 | tr '\n' ' ' | sed 's/ $//')"
check "  and says it updates within the release" "yes" "$(yesno grep -q "Updating within 2.5.0: ${NEW:0:8} → ${OLD:0:8} (v2.5.0)" "$W/guard-out")"
check "another commit not behind the running one still updates" "continued exit:0" "$(guard 0 | tr '\n' ' ' | sed 's/ $//')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
