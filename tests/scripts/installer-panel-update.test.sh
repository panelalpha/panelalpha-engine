#!/bin/bash
#
# An update of the engine-hosted panel (an edition image re-deployed by a second
# installer run): the image's tag is pulled again inside the panel's project, as
# its Docker keeps the copy it pulled first and a moving tag (develop, e2e) would
# otherwise start the old build; the run then says what it runs now -- already up
# to date, or the image IDs before and after -- read from the panel's container.
#
#   bash tests/scripts/installer-panel-update.test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in panel_running_image_id short_image_id refresh_panel_image panel_update_summary panel_container_state panel_health_problem; do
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

WARNINGS="$W/warnings"
echo_warning() { printf '%s\n' "$*" >>"$WARNINGS"; }

# docker on the host: `docker exec <project> ...` runs in the project's own Docker,
# here a shell that answers `docker ps`, `docker inspect` and `docker pull`.
DOCKER_LOG="$W/docker.log"
INNER_IMAGE='sha256:1111111111111111aaaa'
PULL_FAILS=0
docker() {
    printf '%s\n' "$*" >>"$DOCKER_LOG"
    [ "$1" = exec ] || return 1
    shift 2
    if [ "$1" = docker ] && [ "$2" = pull ]; then
        if [ "$PULL_FAILS" = 1 ]; then
            echo 'Error response from daemon: unauthorized' >&2
            return 1
        fi
        return 0
    fi
    if [ "$1" = sh ] && [ "$2" = -c ]; then
        local inner
        inner=$(mktemp -d)
        cat >"$inner/docker" <<INNER
#!/bin/sh
case "\$1" in
    ps) [ -n "$INNER_IMAGE" ] && echo c0ffee ;;
    inspect) echo "$INNER_IMAGE" ;;
esac
INNER
        chmod +x "$inner/docker"
        PATH="$inner:$PATH" sh -c "$3"
        local rc=$?
        rm -rf "$inner"
        return $rc
    fi
    return 1
}

PANEL_PROJECT=panel
DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-business
DEPLOY_IMAGE_TAG=e2e
DEPLOY_TARGET_LABEL="${DEPLOY_IMAGE}:${DEPLOY_IMAGE_TAG}"
DEPLOY_PROJECT_NAME=panel

echo "panel_running_image_id:"
check "reads the image ID of the panel's container in its project" 'sha256:1111111111111111aaaa' "$(panel_running_image_id)"
INNER_IMAGE=''
check "nothing when no panel container runs" '' "$(panel_running_image_id)"
INNER_IMAGE='sha256:1111111111111111aaaa'

echo "refresh_panel_image:"
: >"$DOCKER_LOG"
refresh_panel_image
check "pulls the tag in the panel's own Docker" 'exec panel docker pull -q ghcr.io/panelalpha/single-server-business:e2e' "$(head -n 1 "$DOCKER_LOG")"
: >"$WARNINGS"
PULL_FAILS=1
refresh_panel_image
check "a failed pull is a warning, not a failed run" 'Could not pull ghcr.io/panelalpha/single-server-business:e2e again; the deploy starts the copy this host already has: Error response from daemon: unauthorized' "$(cat "$WARNINGS")"
PULL_FAILS=0

echo "panel_update_summary:"
PANEL_IMAGE_BEFORE='sha256:1111111111111111aaaa' PANEL_IMAGE_AFTER='sha256:1111111111111111aaaa'
check "the same image is reported as already up to date" \
    'panel is already up to date: ghcr.io/panelalpha/single-server-business:e2e is still sha256:111111111111' "$(panel_update_summary)"
PANEL_IMAGE_AFTER='sha256:2222222222222222bbbb'
check "a new image is reported as old -> new" \
    'Updated panel: ghcr.io/panelalpha/single-server-business:e2e sha256:111111111111 → sha256:222222222222' "$(panel_update_summary)"
PANEL_IMAGE_BEFORE=''
check "an update with nothing running before names the new image" \
    'Updated panel to ghcr.io/panelalpha/single-server-business:e2e (sha256:222222222222)' "$(panel_update_summary)"
PANEL_IMAGE_AFTER=''
check "an unreadable result says so rather than claiming an update" \
    'Redeployed ghcr.io/panelalpha/single-server-business:e2e in panel; could not read which image it runs' "$(panel_update_summary)"

echo "panel_health_problem:"
# The container's state per poll, from a file the stub reads one line of each time; the log line it would print.
STATES="$W/states"
panel_container_state() {
    local line
    line=$(head -n 1 "$STATES")
    [ "$(wc -l <"$STATES")" -gt 1 ] && sed -i 1d "$STATES"
    printf '%s' "$line"
}
docker() {
    [ "$1 $3 $4" = "exec docker logs" ] && printf 'booting\n  SQLSTATE[HY000]: General error: 1 no such table: settings\n'
    return 0
}
sleep() { :; }
PANEL_HEALTH_SECONDS=30 PANEL_SETTLE_SECONDS=10
printf 'project-panel-1 running 0 \n' >"$STATES"
check "a container that runs and stays up is no problem" '' "$(panel_health_problem)"
printf 'project-panel-1 running 0 starting\nproject-panel-1 running 0 healthy\n' >"$STATES"
check "a healthcheck still starting is waited for" '' "$(panel_health_problem)"
printf 'project-panel-1 restarting 12 \n' >"$STATES"
check "a restart loop is named, with its last log line" \
    "the panel keeps restarting (12 restarts):   SQLSTATE[HY000]: General error: 1 no such table: settings (all of it: docker exec panel docker logs project-panel-1)" "$(panel_health_problem)"
for n in 3 4 5 6 7 8 9 10 11 12; do printf 'project-panel-1 running %s \n' "$n"; done >"$STATES"
check "a container that keeps coming back is not taken for running" 1 "$(panel_health_problem | grep -c 'restarted 9 times while it was watched')"
printf 'project-panel-1 exited 0 \n' >"$STATES"
check "an exited container is named" 1 "$(panel_health_problem | grep -c "^the panel's container is exited: ")"
printf '\n' >"$STATES"
check "no container at all is named" "the panel's container is not there" "$(panel_health_problem)"

echo "deploy_panel_image wiring:"
body=$(sed -n '/^deploy_panel_image() {/,/^}$/p' "$SCRIPT_DIR/installer.sh")
check "an existing panel's image is read before the deploy" 1 "$(grep -c 'PANEL_IMAGE_BEFORE=$(panel_running_image_id)' <<<"$body")"
check "and pulled again before the deploy" 1 "$(grep -c '^        refresh_panel_image$' <<<"$body")"
check "and read again after it" 1 "$(grep -c 'PANEL_IMAGE_AFTER=$(panel_running_image_id)' <<<"$body")"
before=$(grep -n 'refresh_panel_image' <<<"$body" | head -n 1 | cut -d: -f1)
deploy=$(grep -n 'core_artisan "${deploy_args\[@\]}"' <<<"$body" | cut -d: -f1)
check "the pull comes before project:deploy-archive" 1 "$([ "$before" -lt "$deploy" ] && echo 1 || echo 0)"
check "a panel that is not up after its deploy fails the deploy" 1 "$(grep -c 'problem=$(panel_health_problem)' <<<"$body")"
check "with the reason" 1 "$(grep -c 'DEPLOY_ERROR="${DEPLOY_TARGET_LABEL} was deployed into ${PANEL_PROJECT}, but ${problem}"' <<<"$body")"
check "a panel deploy that finished with warnings says so, as a repository deploy does" 1 \
    "$(grep -c 'DEPLOY_WARNING=$(deploy_warning_of "$(cat "$deploy_log")")' <<<"$body")"
check "  its output still shown as it runs, and its exit status the deploy's" "1 1" \
    "$(grep -c 'core_artisan "${deploy_args\[@\]}" 2>&1 | tee "$deploy_log"' <<<"$body") $(grep -c 'ec=${PIPESTATUS\[0\]}' <<<"$body")"

echo
echo "${PASS} passed, ${FAIL} failed"
[ "$FAIL" -eq 0 ]
