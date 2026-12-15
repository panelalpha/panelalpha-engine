#!/bin/bash
#
# A panel redeploy stopped half-way left sysbox and the panel's account container stopped, and the deploy starts neither:
# each plain re-run of the installer failed on the next one in turn. The update now starts both before it deploys.
# A failed --import-1x that put the panel 1.x back removed the container (restore-panel-1x.sh): the re-run brings it
# up again from the project's compose file and waits for its Docker.
#
#   bash tests/scripts/installer-panel-wake.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n '/^wake_panel_project() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$W/funcs.sh"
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

echo_info() { :; }
echo_warning() { echo "warning: $*" >>"$W/warnings"; }

# The host: whether sysbox is installed, which daemons run, whether the panel's container runs.
SYSBOX_INSTALLED=1
MGR=active
FS=active
PANEL_RUNNING=true
systemctl() {
    echo "systemctl $*" >>"$W/calls"
    case "$1" in
    cat) [ "$SYSBOX_INSTALLED" = 1 ] ;;
    is-active)
        case "${*: -1}" in
        sysbox-mgr) [ "$MGR" = active ] ;;
        sysbox-fs) [ "$FS" = active ] ;;
        esac
        ;;
    start) MGR=active FS=active ;;
    esac
}
COMPOSE_UP_FAILS=0
INNER_DOCKER_ANSWERS=1
docker() {
    echo "docker $*" >>"$W/calls"
    case "$1" in
    inspect) [ -n "$PANEL_RUNNING" ] && echo "$PANEL_RUNNING" || return 1 ;;
    start) PANEL_RUNNING=true ;;
    compose) echo "compose in $PWD" >>"$W/calls"; [ "$COMPOSE_UP_FAILS" = 0 ] && PANEL_RUNNING=true ;;
    exec) [ "$INNER_DOCKER_ANSWERS" = 1 ] ;;
    esac
}
sleep() { echo "sleep $*" >>"$W/calls"; }
PANEL_PROJECT=panel
PANELALPHA_DIR="$W/pa"
COMPOSE_DIR="$PANELALPHA_DIR/shared-hosting/users/panel"
starts() { grep -E '^(systemctl start|docker start|docker compose)' "$W/calls" 2>/dev/null | tr '\n' ',' | sed 's/,$//'; }

: >"$W/calls"
MGR=inactive FS=inactive PANEL_RUNNING=false
wake_panel_project
check "after an interrupted redeploy: sysbox, then the panel's container, are started" \
    "systemctl start sysbox,docker start panel" "$(starts)"

: >"$W/calls"
MGR=active FS=inactive PANEL_RUNNING=true
wake_panel_project
check "one sysbox daemon down is enough to start sysbox" "systemctl start sysbox" "$(starts)"

: >"$W/calls"
MGR=active FS=active PANEL_RUNNING=true
wake_panel_project
check "a healthy host: nothing is started or restarted" "" "$(starts)"
check "and nothing restarts sysbox" "0" "$(grep -c 'restart' "$W/calls")"

: >"$W/calls"
SYSBOX_INSTALLED=0 MGR=inactive FS=inactive PANEL_RUNNING=true
wake_panel_project
check "a host without sysbox (privileged accounts): sysbox is not touched" "" "$(starts)"
SYSBOX_INSTALLED=1

: >"$W/calls"
MGR=active FS=active PANEL_RUNNING=''
wake_panel_project
check "no panel container and no compose file: nothing is started" "" "$(starts)"

mkdir -p "$COMPOSE_DIR" && : >"$COMPOSE_DIR/docker-compose.yml"
: >"$W/calls" && : >"$W/warnings"
MGR=active FS=active PANEL_RUNNING=''
wake_panel_project
check "a container removed by the panel 1.x put-back: brought up from its compose file" "docker compose up -d" "$(starts)"
check "  in the project's directory" "1" "$(grep -c "^compose in $COMPOSE_DIR\$" "$W/calls")"
check "  and the deploy waits for its Docker to answer" "1" "$(grep -c '^docker exec panel docker info' "$W/calls")"
check "  without a warning" "0" "$(wc -l <"$W/warnings" | tr -d ' ')"

: >"$W/calls" && : >"$W/warnings"
PANEL_RUNNING='' INNER_DOCKER_ANSWERS=0
wake_panel_project
check "a recreated container whose Docker stays silent: waited for a minute" "30" "$(grep -c '^docker exec panel docker info' "$W/calls")"
check "  then the run goes on with a warning" "1" "$(grep -c 'did not answer within a minute' "$W/warnings")"
INNER_DOCKER_ANSWERS=1

: >"$W/calls" && : >"$W/warnings"
PANEL_RUNNING='' COMPOSE_UP_FAILS=1
wake_panel_project
check "a compose up that fails: no wait, and the warning names the recover command" "0|1" \
    "$(grep -c '^docker exec' "$W/calls")|$(grep -c 'pae project:dind:recover --project=panel --recreate' "$W/warnings")"
COMPOSE_UP_FAILS=0
rm -rf "$PANELALPHA_DIR"

: >"$W/calls" && : >"$W/warnings"
MGR=active FS=active PANEL_RUNNING=false
docker() {
    echo "docker $*" >>"$W/calls"
    case "$1" in
    inspect) echo false ;;
    start) return 1 ;;
    esac
}
wake_panel_project
check "a container that will not start: the run goes on and says how to start it" "1" \
    "$(grep -c 'docker start panel' "$W/warnings")"

grep -A2 '^    if panel_project_exists; then$' "$SCRIPT_DIR/installer.sh" | grep -q '^        wake_panel_project$'
check "the panel update wakes the project before it reads the running image and deploys" "0" "$?"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
