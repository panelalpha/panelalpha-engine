#!/bin/bash
#
# --update-engine at the running commit says so and stops before the update (apt, images, composer, sysbox,
# certificate, migrations, stack restart), about four minutes of work and risk for no change; --reinstall
# still runs the update, and a run that was asked for something else (a deploy, a Hub connection, an
# account or network setting) or whose stack does not answer still gets the full run.
#
#   bash tests/scripts/installer-update-already-current.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in normalize_version engine_identity_label engine_update_available record_run clean_installer stop_update \
    have_deploy_target _persist_repo_deploy_choice decide_repo_deploy_mode stop_if_update_is_pointless; do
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
there() { { [ -e "$1" ] || [ -L "$1" ]; } && echo yes || echo no; }

PANELALPHA_DIR="$W/pa"
INSTALL_DIR="$PANELALPHA_DIR/tmp/engine"
RUN_DIR="$W/run"
mkdir -p "$RUN_DIR"
red_color='' default_color=''
echo_info() { printf 'info:%s\n' "$1"; }
echo_warning() { printf 'warn:%s\n' "$1"; }
echo_error() { echo "error:$1"; exit 101; }

# What the host is: the engine installed, the engine the command names, and whether its stack answers.
INSTALLED_VERSION='2.5.0'
INSTALLED_SHA='2b68c7a8'
TARGET_VERSION='2.5.0'
TARGET_SHA='2b68c7a8'
CORE_ANSWERS=1
UNFINISHED=''
detect_installed_engine_version() { printf '%s' "$INSTALLED_VERSION"; }
detect_installed_engine_commit() { printf '%s' "$INSTALLED_SHA"; }
core_artisan() { printf '%s\n' "$*" >>"$W/core"; [ "$CORE_ANSWERS" = 1 ]; }
engine_install_unfinished() { printf '%s' "$UNFINISHED"; }
peek_target_engine_identity() {
    printf 'peek\n' >>"$W/peeks"
    PEEK_TARGET_VERSION="$TARGET_VERSION"
    PEEK_TARGET_COMMIT="$TARGET_SHA"
}
resolve_engine_version() { :; }
update_progress() { printf 'progress:%s %s\n' "$1" "$2" >>"$W/progress"; }

# One run of the stop check: its exit code, and whether the run went on to the update.
attempt() {
    rm -f "$RUN_DIR"/* "$W/progress"
    (stop_if_update_is_pointless && echo continued) >"$W/out" 2>&1
    printf 'exit:%s' "$?"
    grep -qx continued "$W/out" && printf ' continued'
}
went_on() { yesno grep -qx continued "$W/out"; }
said() { yesno grep -qF -- "$1" "$W/out"; }
field() { cat "$RUN_DIR/$1" 2>/dev/null; }
host() {
    rm -rf "$PANELALPHA_DIR" "$W/out"
    mkdir -p "$PANELALPHA_DIR/shared-hosting" "$INSTALL_DIR/src"
    : >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
    INSTALLED_VERSION='2.5.0' INSTALLED_SHA='2b68c7a8'
    TARGET_VERSION='2.5.0' TARGET_SHA='2b68c7a8'
    CORE_ANSWERS=1 UNFINISHED=''
    ENGINE_OP=update UPDATE_ENGINE=1 REINSTALL=0 ALLOW_DOWNGRADE=0 FORCE_DEPLOY_ONLY=0
    HUB_CODE=''
    # What installer.sh leaves after its load-time defaults on every run (the guard must not read the 1500
    # default as "an MTU was asked for").
    DIND_RUNTIME='' DOCKER_NETWORK_MTU='1500' ASKED_DIND_RUNTIME=0 ASKED_NETWORK_MTU=0
    DEPLOY_REPO='' DEPLOY_IMAGE='' DEPLOY_REPO_LABEL='owner/app'
    PANELALPHA_ENGINE_VERSION='develop-2-5-0'
    ENGINE_ROLLBACK='' ENGINE_ROLLBACK_RESULT='' PEEK_TARGET_VERSION='' PEEK_TARGET_COMMIT=''
}

echo "an update that is already there"
host
check "it stops" "exit:0" "$(attempt)"
check "before the update, not in the middle of it" "no" "$(went_on)"
check "and says which version and commit is running" "yes" \
    "$(said 'Engine is already at 2.5.0 (2b68c7a8): develop-2-5-0 is the same commit. Nothing was changed. Pass --reinstall to install it again.')"
check "the run's record says up to date" "up_to_date" "$(field result)"
check "with the reason an operator reads" "yes" "$(yesno grep -q '^Engine is already at 2.5.0 (2b68c7a8)' "$RUN_DIR/reason")"
check "and the ready screen shows it" "yes" "$(yesno grep -q '^Engine is already at 2.5.0' "$RUN_DIR/outro")"
check "the TUI bar completes, named after the running commit" "progress:100 Engine already at 2b68c7a8" "$(cat "$W/progress")"
check "nothing was downloaded or replaced" "no" "$(there "$INSTALL_DIR")"
check "the stack was asked whether migrations are pending first" "yes" "$(yesno grep -q '^migrate:status --no-ansi$' "$W/core")"
check "no update was recorded" "" "$(field from_version)"
check "a v-prefixed running version compares equal too" "exit:0" "$(INSTALLED_VERSION='v2.5.0' attempt)"

echo
echo "a full run is still possible"
host
check "--reinstall runs the update at the same commit" "exit:0 continued" "$(REINSTALL=1 attempt | tr '\n' ' ' | sed 's/ $//')"
check "and records nothing about being up to date" "" "$(field result)"
check "a different commit of the same release updates" "exit:0 continued" "$(TARGET_SHA='d1e2f3a4' attempt | tr '\n' ' ' | sed 's/ $//')"
check "a newer release updates" "exit:0 continued" "$(TARGET_VERSION='2.6.0' TARGET_SHA='d1e2f3a4' attempt | tr '\n' ' ' | sed 's/ $//')"
check "without --update-engine the install path decides (check_update_target)" "exit:0 continued" \
    "$(UPDATE_ENGINE=0 attempt | tr '\n' ' ' | sed 's/ $//')"
check "an install is never stopped here" "exit:0 continued" "$(ENGINE_OP=install attempt | tr '\n' ' ' | sed 's/ $//')"

echo
echo "what needs the whole run"
host
check "a stack that does not answer is repaired" "exit:0 continued" "$(CORE_ANSWERS=0 attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "an install an earlier run left unfinished is finished" "exit:0 continued" \
    "$(UNFINISHED='database migrations pending' attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "a Hub code is delivered" "exit:0 continued" "$(HUB_CODE='code-123' attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "an account isolation setting is applied" "exit:0 continued" \
    "$(DIND_RUNTIME='privileged' ASKED_DIND_RUNTIME=1 attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "a network MTU is applied" "exit:0 continued" \
    "$(DOCKER_NETWORK_MTU='1400' ASKED_NETWORK_MTU=1 attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "the load-time MTU default alone does not count as asked" "exit:0" "$(DOCKER_NETWORK_MTU='1500' attempt)"
host
check "nor do the in-container defaults (privileged, 1400)" "exit:0" \
    "$(DIND_RUNTIME='privileged' DOCKER_NETWORK_MTU='1400' attempt)"
host
check "a repo to deploy is deployed" "exit:0 continued" \
    "$(DEPLOY_REPO='https://git.example.test/owner/app.git' attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "a panel image to deploy is deployed" "exit:0 continued" \
    "$(DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-community:develop' attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "an installed commit that cannot be read is not compared" "exit:0 continued" \
    "$(INSTALLED_SHA='' attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "an installed version that cannot be read is not compared" "exit:0 continued" \
    "$(INSTALLED_VERSION='' attempt | tr '\n' ' ' | sed 's/ $//')"
host
check "a target that cannot be read leaves it to the download" "exit:0 continued" \
    "$(TARGET_SHA='' attempt | tr '\n' ' ' | sed 's/ $//')"

echo
echo "--update-engine with a project or a panel image: the deploy decision"
# decide_repo_deploy_mode sets DEPLOY_ONLY and ENGINE_OP in this shell, so it runs here, not in $().
decide() {
    # As the installer has it by then: the engine op is an update, and no choice was persisted yet.
    ENGINE_OP=update
    rm -f "$RUN_DIR/repo_deploy_only" "$RUN_DIR/repo_engine_op"
    DEPLOY_ONLY=''
    [ -n "$DEPLOY_REPO" ] || [ -n "$DEPLOY_IMAGE" ] || DEPLOY_REPO='https://git.example.test/owner/app.git'
    decide_repo_deploy_mode >"$W/decided" 2>&1
}
choice() { printf '%s %s' "$DEPLOY_ONLY" "$ENGINE_OP"; }
decided() { yesno grep -qF -- "$1" "$W/decided"; }

host
decide
check "a deploy at the running commit is a deploy only" "1 update" "$(choice)"
check "and says why" "yes" \
    "$(decided 'Engine is already at 2.5.0 (2b68c7a8); deploying owner/app only. Pass --reinstall to install the engine again.')"

host
REINSTALL=1 decide
check "--reinstall with a deploy updates, then deploys" "0 update" "$(choice)"
check "and says so" "yes" "$(decided 'Updating engine and deploying owner/app')"
REINSTALL=0

host
TARGET_SHA='d1e2f3a4' decide
check "a newer commit with a deploy updates, then deploys" "0 update" "$(choice)"

host
DEPLOY_REPO='' DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-community:develop' decide
check "the panel image path decides the same way" "1 update" "$(choice)"

host
UPDATE_ENGINE=0 decide
check "without --update-engine a deploy at the running commit is a deploy only" "1 update" "$(choice)"

host
rm -f "$W/peeks"
UPDATE_ENGINE=0 FORCE_DEPLOY_ONLY=1 decide
check "--deploy-only deploys only" "1 update" "$(choice)"
check "and says so" "yes" "$(decided 'Deploying owner/app only (--deploy-only)')"
check "without reading the target at all" "no" "$(there "$W/peeks")"

host
rm -f "$W/peeks"
decide
check "a deploy that has to know whether there is an update reads the target once" "1" "$(wc -l <"$W/peeks" | tr -d ' ')"

host
UNFINISHED='pae not installed' decide
check "an unfinished install is finished before the deploy" "0 update" "$(choice)"
check "and the choice is kept for the wrapper" "0|update" \
    "$(printf '%s|%s' "$(cat "$RUN_DIR/repo_deploy_only" 2>/dev/null)" "$(cat "$RUN_DIR/repo_engine_op" 2>/dev/null)")"

host
# The choice the TUI wrapper made before the target was read (repo_deploy_only=0, repo_engine_op=update).
persisted() {
    rm -f "$RUN_DIR/repo_deploy_only" "$RUN_DIR/repo_engine_op"
    printf '0\n' >"$RUN_DIR/repo_deploy_only"
    printf 'update\n' >"$RUN_DIR/repo_engine_op"
    DEPLOY_ONLY='' ENGINE_OP=install UPDATE_ENGINE=0
    [ -n "$DEPLOY_REPO" ] || [ -n "$DEPLOY_IMAGE" ] || DEPLOY_REPO='https://git.example.test/owner/app.git'
    decide_repo_deploy_mode >"$W/decided" 2>&1
}
persisted
check "a persisted update at the running commit is a deploy only" "1 update" "$(choice)"
check "and says why" "yes" "$(decided 'Engine is already at 2.5.0 (2b68c7a8); deploying owner/app only')"
check "and the choice is kept for the wrapper" "1" "$(cat "$RUN_DIR/repo_deploy_only")"

host
TARGET_SHA='d1e2f3a4' persisted
check "a persisted update with a newer commit updates, then deploys" "0 update" "$(choice)"

echo
echo "the real script: only the command line sets the asked-for flags"
# The function checks above run on extracted copies, which never see installer.sh's load-time defaults; this reads
# the script itself so a default that sets one of the flags cannot hide again.
for flag in ASKED_DIND_RUNTIME ASKED_NETWORK_MTU; do
    check "$flag is set to 1 in exactly one place" "1" "$(grep -cE "^[[:space:]]*${flag}=1\$" "$SCRIPT_DIR/installer.sh")"
done
check "--dind-runtime sets it" "yes" "$(yesno grep -qzP -- '--dind-runtime\)\n\s+DIND_RUNTIME="\$2"\n\s+ASKED_DIND_RUNTIME=1\n' "$SCRIPT_DIR/installer.sh")"
check "--mtu sets it" "yes" "$(yesno grep -qzP -- '--mtu\)\n\s+DOCKER_NETWORK_MTU="\$2"\n\s+ASKED_NETWORK_MTU=1\n' "$SCRIPT_DIR/installer.sh")"
check "the guard reads the flags, not the defaulted values" "no" \
    "$(yesno grep -qE '\[ -z "\$\{(DOCKER_NETWORK_MTU|DIND_RUNTIME):-\}" \] \|\| return 0' "$W/funcs.sh")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
