#!/bin/bash
#
# installer.sh's update_progress(): with something to deploy after a full install or update, a repository (--repo)
# or an image (--edition, --image), the engine's steps fill 0-50% of the bar, so the deploy's own 55% and 100% come
# after them and the progress the downloader's bar reads never runs backwards. With nothing to deploy, and on a
# deploy-only run, a step reports its own percentage.
#
#   bash tests/scripts/installer-progress.test.sh
#
# Needs bash and coreutils.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in update_progress set_installer_phase have_deploy_target; do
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

# The percentages a full run writes, in the order the installer's main flow reports them.
full_run() { # <DEPLOY_REPO> <DEPLOY_IMAGE> <DEPLOY_ONLY>
    RUN_DIR="$W/run" SHELL_RUN_DIR='' DEPLOY_REPO="$1" DEPLOY_IMAGE="$2" DEPLOY_ONLY="$3" INSTALLER_PHASE=''
    rm -rf "$RUN_DIR"
    mkdir -p "$RUN_DIR"
    local pct seen=()
    set_installer_phase engine
    for pct in 5 15 25 30 35 45 55 70 85 90 92; do
        update_progress "$pct" step
        seen+=("$(cat "$RUN_DIR/progress")")
    done
    set_installer_phase deploy
    for pct in 55 100; do
        update_progress "$pct" step
        seen+=("$(cat "$RUN_DIR/progress")")
    done
    printf '%s\n' "${seen[*]}"
}

never_backwards() { # <percentages>
    local pct last=0
    for pct in $1; do
        [ "$pct" -ge "$last" ] || { echo "no: $last then $pct"; return; }
        last=$pct
    done
    echo yes
}

echo "update_progress:"

repo=$(full_run https://example.invalid/app.git '' 0)
check "--repo: the engine fills 0-50%, the deploy 50-100%" "2 7 12 15 17 22 27 35 42 45 46 55 100" "$repo"
check "  never backwards" "yes" "$(never_backwards "$repo")"

image=$(full_run '' ghcr.io/panelalpha/single-server-pro 0)
check "--edition: the same as --repo" "$repo" "$image"
check "  never backwards" "yes" "$(never_backwards "$image")"

one_step() { # <DEPLOY_REPO> <DEPLOY_IMAGE> <DEPLOY_ONLY> <percent>
    RUN_DIR="$W/run" SHELL_RUN_DIR='' DEPLOY_REPO="$1" DEPLOY_IMAGE="$2" DEPLOY_ONLY="$3" INSTALLER_PHASE=engine
    update_progress "$4" step
    cat "$RUN_DIR/progress"
}
check "nothing to deploy: a step's own percentage" "90" "$(one_step '' '' 0 90)"
check "a deploy-only run of a repository: the same" "50" "$(one_step https://example.invalid/app.git '' 1 50)"
check "a deploy-only run of an image: the same" "50" "$(one_step '' ghcr.io/panelalpha/single-server-pro 1 50)"

check "the step is written beside the progress" "step" "$(cat "$W/run/step")"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
