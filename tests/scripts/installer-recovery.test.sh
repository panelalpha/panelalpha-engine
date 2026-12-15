#!/bin/bash
#
# installer.sh after a run that stopped part way: an engine whose stack came up but whose database was never
# migrated, or whose pae commands were never installed, is installed again by the next run instead of taking the
# "already installed, deploy only" path that failed on it ("no such table: users", hidden by 2>/dev/null). The run
# checks root before it writes anything, and its last words say what happened: a panel that was deployed but does
# not stay up is "deployed, but not running", not "not deployed" and not "successfully installed", and a deploy that
# finished with warnings says so.
#
#   bash tests/scripts/installer-recovery.test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
INSTALLER="$SCRIPT_DIR/installer.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

sed -n '/^ENGINE_UPDATING_FLAG=/p' "$INSTALLER" >"$W/funcs.sh"
for fn in engine_install_unfinished engine_never_started engine_updating_flag_left define_variables deploy_warning_of \
    report_deployed_project; do
    sed -n "/^${fn}() {/,/^}\$/p" "$INSTALLER" >>"$W/funcs.sh"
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

echo "engine_install_unfinished"
MIGRATE_OUT='' MIGRATE_RC=0
core_artisan() {
    [ "$1" = migrate:status ] || return 1
    printf '%s\n' "$MIGRATE_OUT"
    return "$MIGRATE_RC"
}
export PAE_ARTISAN_PATH="$W/pae-artisan"
touch "$PAE_ARTISAN_PATH" && chmod +x "$PAE_ARTISAN_PATH"

# core's storage as an update left it: the maintenance flag is there only when a run died before leaving maintenance.
FLAG_LEFT=0
docker() {
    [ "$*" = "compose -f $W/flagged/shared-hosting/docker-compose.yml exec -T core test -e storage/framework/engine-updating" ] ||
        return 99
    [ "$FLAG_LEFT" = 1 ]
}
PANELALPHA_DIR="$W/flagged"
MIGRATE_OUT='  2026_01_01_000000_create_users_table ......... [1] Ran' MIGRATE_RC=0
check "a finished install is finished" "" "$(engine_install_unfinished)"
MIGRATE_OUT='  2026_12_01_000000_add_x ......... Pending' MIGRATE_RC=0
check "pending migrations are named" "database migrations pending" "$(engine_install_unfinished)"
FLAG_LEFT=1
check "an update killed while the API answered 503 (its flag left in core's storage) is unfinished" \
    "database migrations pending, an update stopped part way: the API answers 503" "$(engine_install_unfinished)"
MIGRATE_OUT='  2026_01_01_000000_create_users_table ......... [1] Ran' MIGRATE_RC=0
check "  with every migration run as well" "an update stopped part way: the API answers 503" "$(engine_install_unfinished)"
FLAG_LEFT=0
check "  and finished once the flag is gone" "" "$(engine_install_unfinished)"
unset -f docker
unset PANELALPHA_DIR
MIGRATE_OUT='   ERROR  Migration table not found.' MIGRATE_RC=1
rm -f "$PAE_ARTISAN_PATH"
check "a database never migrated and no pae (the run killed after the engine came up)" "database not migrated, pae not installed" "$(engine_install_unfinished)"
# A stack that was started once: its core container is there (stopped) and so is the webserver's compose file.
PANELALPHA_DIR="$W/pa"
mkdir -p "$PANELALPHA_DIR/shared-hosting"
touch "$PANELALPHA_DIR/shared-hosting/docker-compose.yml" "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
CORE_IDS='f00dcafe' DOCKER_RC=0
# docker as the host has it: compose loads docker-compose.yml with its includes, so it fails outright while
# docker-compose.yml-webserver is missing (as it is until the install's engine step); docker ps answers from the
# containers' compose labels.
docker() {
    [ "$DOCKER_RC" = 0 ] || return "$DOCKER_RC"
    if [ "$1" = compose ]; then
        if [ ! -e "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver" ]; then
            echo "open $PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver: no such file or directory" >&2
            return 1
        fi
        [ "$*" = "compose -f $PANELALPHA_DIR/shared-hosting/docker-compose.yml ps -a -q core" ] || return 99
    else
        [ "$*" = "ps -aq --filter label=com.docker.compose.project=shared-hosting --filter label=com.docker.compose.service=core" ] ||
            return 99
    fi
    [ -z "$CORE_IDS" ] || printf '%s\n' "$CORE_IDS"
}
MIGRATE_OUT='service "core" is not running' MIGRATE_RC=1
check "a core that does not answer decides nothing" "" "$(engine_install_unfinished)"
touch "$PAE_ARTISAN_PATH" && chmod +x "$PAE_ARTISAN_PATH"
check "  pae there too: still nothing" "" "$(engine_install_unfinished)"

# The run that stopped on the sysbox download: the tree and its version are unpacked, nothing was ever started.
rm -f "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
CORE_IDS=''
# Here compose cannot load the project at all (its include is missing): "never started" must not hang on it.
check "a stack never started (no core container, no webserver compose) is unfinished" "engine never started" \
    "$(engine_install_unfinished)"
rm -f "$PAE_ARTISAN_PATH"
check "  and names the missing pae too" "engine never started, pae not installed" "$(engine_install_unfinished)"
touch "$PAE_ARTISAN_PATH" && chmod +x "$PAE_ARTISAN_PATH"
CORE_IDS='f00dcafe'
check "  a core container that exists (stopped) decides nothing" "" "$(engine_install_unfinished)"
CORE_IDS='' DOCKER_RC=1
check "  docker that does not answer decides nothing" "" "$(engine_install_unfinished)"
DOCKER_RC=0
touch "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
check "  a webserver compose in place, pae installed (an engine taken down) decides nothing" "" "$(engine_install_unfinished)"
# The run killed inside the engine step, after it wrote the configuration (the webserver compose among it) and before
# it started the stack: compose loads now and says core is not running, no core container was ever created, and pae,
# installed only once the stack is up, is missing.
rm -f "$PAE_ARTISAN_PATH"
check "a stack configured but never started (webserver compose, no core container, no pae) is unfinished" \
    "engine never started, pae not installed" "$(engine_install_unfinished)"
CORE_IDS='f00dcafe'
check "  with a core container (stopped) it decides nothing" "" "$(engine_install_unfinished)"
CORE_IDS='' DOCKER_RC=1
check "  docker that does not answer decides nothing" "" "$(engine_install_unfinished)"
DOCKER_RC=0
touch "$PAE_ARTISAN_PATH" && chmod +x "$PAE_ARTISAN_PATH"
rm -f "$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
check "  no stack at all is not this installer's to resume here" "" "$(engine_install_unfinished)"
unset -f docker

echo "the paths that use it"
decide=$(sed -n '/^decide_repo_deploy_mode() {/,/^}$/p' "$INSTALLER")
check "the deploy-only decision installs an unfinished engine again" "1" \
    "$(grep -c 'ENGINE_OP=update' <<<"$(sed -n '/unfinished=\$(engine_install_unfinished)/,/return 0/p' <<<"$decide")")"
check "  as a reinstall, which the same-commit check lets through" "1" "$(grep -c 'REINSTALL=1' <<<"$decide")"
check "  before the version comparison that picks deploy-only" "yes" \
    "$(awk '/engine_install_unfinished/ { u = NR } /engine_update_available/ { e = NR } END { print (u && e && u < e) ? "yes" : "no" }' <<<"$decide")"
check "--deploy-only is honoured, with a warning" "1" "$(grep -c 'deploy-only deploys anyway' <<<"$decide")"
check "a plain re-run at the same commit is not 'already up to date' when unfinished" "1" \
    "$(sed -n '/^check_update_target() {/,/^}$/p' "$INSTALLER" | grep -c 'unfinished=\$(engine_install_unfinished)')"
create=$(sed -n '/^deploy_panel_image() {/,/^}$/p' "$INSTALLER")
check "project:create's error is no longer thrown away" "0" "$(grep -c 'create_args\[@\]}" 2>/dev/null' <<<"$create")"
check "  it is kept and shown" "1" "$(grep -c 'create_out=\$(core_artisan "\${create_args\[@\]}" 2>&1)' <<<"$create")"

echo "define_variables"
check_root() {
    echo root-checked
    exit 101
}
out=$(define_variables 2>&1) || true
check "root is checked before anything is written" "root-checked" "$out"

echo "deploy_warning_of"
check "the finish line's warnings" "The application is restarting, not running." \
    "$(deploy_warning_of $'Building\nDeploy finished with warnings: The application is restarting, not running.\n{"data":{}}')"
check "a clean deploy has none" "" "$(deploy_warning_of $'Deploy finished successfully\n{"data":{}}')"

echo "report_deployed_project"
have_deploy_target() { return 0; }
deploy_retry_command() { echo 'bash installer.sh --edition single-server-community'; }
panel_update_summary() { echo 'summary'; }
panel_awaits_setup() { return 0; }
panel_setup_url() { echo 'https://panel.example.test/setup'; }
say_secret() { :; }
outro_say() { :; }
outro_c() { :; }
outro_nl() { :; }
echo_info() { printf 'INFO %s\n' "$*"; }
echo_warning() { printf 'WARN %s\n' "$*"; }
DEPLOY_REPO_LABEL='ghcr.io/panelalpha/single-server-community:e2e' DEPLOY_IMAGE=x DEPLOY_PROJECT_NAME=panel
DEPLOY_PROJECT_URL=https://panel.example.test DEPLOY_UPDATED=0 DEPLOY_PASSWORD_SET=0 PANEL_HUB_CODE='' PANEL_EDITION_PAID=0

DEPLOY_FAILED=1 DEPLOY_UNHEALTHY=1 DEPLOY_WARNING=''
DEPLOY_ERROR='ghcr.io/panelalpha/single-server-community:e2e was deployed into panel, but its container is restarting (exit 1)'
out=$(report_deployed_project)
check "a panel that does not stay up is not called 'not deployed'" "0" "$(grep -c 'was not deployed' <<<"$out" || true)"
check "  it says it is deployed but not running, with the reason" "1" "$(grep -c '^WARN .* was deployed into panel, but its container is restarting' <<<"$out")"
check "  and where its logs are and how to try again" "1" "$(grep -c '^WARN Its logs: pae project:deploy:log panel. Try again with: bash installer.sh' <<<"$out")"
check "  and sends no one to the setup wizard" "0" "$(grep -c 'setup wizard' <<<"$out" || true)"

DEPLOY_FAILED=1 DEPLOY_UNHEALTHY=0 DEPLOY_ERROR='deploy of x into panel failed'
check "a deploy that failed is still 'not deployed'" "1" "$(report_deployed_project | grep -c 'was not deployed')"

DEPLOY_FAILED=0 DEPLOY_UNHEALTHY=0 DEPLOY_ERROR='' DEPLOY_WARNING='The application is restarting, not running.'
out=$(report_deployed_project)
check "warnings are said before the address" "WARN ghcr.io/panelalpha/single-server-community:e2e was deployed with warnings: The application is restarting, not running." "$(head -n 1 <<<"$out")"

echo "finish_installation's headline"
finish=$(sed -n '/^finish_installation() {/,/^}$/p' "$INSTALLER")
check "no 'successfully installed' while what it deployed failed or warned" "yes" \
    "$(awk '/needs a look, see below/ { n = NR } /successfully installed!/ { s = NR } END { print (n && s && n < s) ? "yes" : "no" }' <<<"$finish")"
check "  the headline is a warning for both" "1" "$(grep -c 'elif \[ "\${DEPLOY_FAILED:-0}" = 1 \] || \[ -n "\${DEPLOY_WARNING:-}" \]; then' <<<"$finish")"
check "the outro says it finished an install an earlier run left unfinished, in the log and on the ready screen" "2" \
    "$(grep -c 'This run finished the install an earlier run left unfinished (${RESUMED_INSTALL})' <<<"$finish")"
check "  both places that find one remember why" "2" "$(grep -c '^ *RESUMED_INSTALL=$unfinished$' "$INSTALLER")"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
