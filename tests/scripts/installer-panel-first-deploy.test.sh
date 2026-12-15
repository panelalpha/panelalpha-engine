#!/bin/bash
#
# installer.sh --edition/--image on an engine with no panel yet: when the first deploy of the image fails (an image
# that cannot be pulled), the self-project the run created for it is deleted again. Left behind, it is a system
# project the API cannot list or delete, and the retry would take it for a panel that ran once. A panel that was
# already there, or one deployed but not running, is never deleted.
#
#   bash tests/scripts/installer-panel-first-deploy.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n '/^deploy_panel_image() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >"$W/funcs.sh"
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
echo_warning() { echo "warn:$1"; }
# The panel's address, archive, env and routing are other tests' business.
for fn in check_panel_url_host panel_default_url panel_resolve_existing_url build_panel_compose_archive \
    wake_panel_project refresh_panel_image panel_adopt_domain build_panel_env_args prune_replaced_panel_image \
    ensure_panel_url_domain ensure_panel_admin_domain ensure_panel_host_routing ensure_panel_url_certificate; do
    eval "${fn}() { :; }"
done
mkdir() { :; }
core_create_takes_tunnel() { return 0; }
panel_running_image_id() { echo sha256:img; }
panel_deploy_unchanged() { return 1; }
panel_health_problem() { printf '%s' "$HEALTH_PROBLEM"; }
deploy_warning_of() { :; }
json_field() { :; }
# core's artisan: project:create makes the project, project:deploy-archive pulls the image, project:delete removes it.
core_artisan() {
    printf '%s\n' "$*" >>"$W/artisan"
    case "$1" in
    project:create) PROJECT_THERE=1 && echo '{"data":{"domain":"panel.example.test"}}' ;;
    project:deploy-archive) return "$DEPLOY_RC" ;;
    project:delete) [ "$DELETE_RC" = 0 ] || return 1; PROJECT_THERE=0 ;;
    esac
}
panel_project_exists() { [ "$PROJECT_THERE" = 1 ]; }

PANEL_PROJECT=panel PANEL_URL='https://panel.example.test' PANEL_DOMAIN='' INSTALL_EMAIL=''
DEPLOY_TARGET_LABEL='ghcr.io/panelalpha/does-not-exist:tag'
run() { # <panel there before: 0|1> <deploy exit code>
    rm -f "$W/artisan"
    PROJECT_THERE=$1 DEPLOY_RC=$2 DELETE_RC=${DELETE_RC:-0} HEALTH_PROBLEM=${HEALTH_PROBLEM:-}
    DEPLOY_FAILED=0 DEPLOY_UNHEALTHY=0 DEPLOY_ERROR=''
    deploy_panel_image >"$W/out" 2>&1
}
asked() { grep -c "^$1" "$W/artisan" 2>/dev/null || true; }

echo "a first deploy that fails"
run 0 1
check "fails the deploy" "1" "$DEPLOY_FAILED"
check "deletes the self-project it created" "1" "$(asked 'project:delete panel --force')"
check "  after the deploy, not before" "project:deploy-archive project:delete" \
    "$(grep -o '^project:[a-z-]*' "$W/artisan" | grep -v create | tr '\n' ' ' | sed 's/ $//')"
check "  so nothing is left" "0" "$PROJECT_THERE"
check "  and the failure is still the deploy's" "deploy of ghcr.io/panelalpha/does-not-exist:tag into panel failed" "$DEPLOY_ERROR"
DELETE_RC=1 run 0 1
check "a delete that fails says how to remove it" "1" \
    "$(grep -c "^warn:Could not remove the empty self-project panel; 'pae project:delete panel --force' removes it$" "$W/out")"
unset DELETE_RC

echo "what is never deleted"
run 1 1
check "a panel that was already there, whose update failed" "0" "$(asked 'project:delete')"
check "  stays" "1" "$PROJECT_THERE"
HEALTH_PROBLEM='its container is restarting (exit 1)' run 0 0
check "a first deploy that went in but does not run (its logs are the way to the cause)" "0" "$(asked 'project:delete')"
check "  is reported as deployed but not running" "1" "$DEPLOY_UNHEALTHY"
unset HEALTH_PROBLEM
run 0 0
check "a first deploy that works" "0" "$(asked 'project:delete')"
check "  fails nothing" "0" "$DEPLOY_FAILED"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
