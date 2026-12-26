#!/bin/bash
# installer.sh --import-1x: the panel 1.x loaded into the panel the run deployed, and the old panel started
# again whenever that does not happen. docker, ssh and the migrate-v1 tools are stubs that log their calls.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

sed -n '/^import_1x_prepare() {/,/^rollback_import_1x() {/p' "${SCRIPT_DIR}/installer.sh" >"${WORK_DIR}/funcs.sh"
sed -n '/^rollback_import_1x() {/,/^}$/p' "${SCRIPT_DIR}/installer.sh" | tail -n +2 >>"${WORK_DIR}/funcs.sh"
sed -n '/^url_host() {/,/^}$/p; /^is_ip_address() {/,/^}$/p' "${SCRIPT_DIR}/installer.sh" >>"${WORK_DIR}/funcs.sh"
PANEL_URL=https://panel.example.test
# shellcheck source=/dev/null
source "${WORK_DIR}/funcs.sh"

failures=0
pass() { echo "PASS: $1"; }
fail() {
    echo "FAIL: $1 -- expected '$2', got '$3'"
    failures=$((failures + 1))
}
expect() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1" "$2" "$3"; fi; }
expect_in() { if grep -qF -- "$2" "$3"; then pass "$1"; else fail "$1" "$2" "$(tr '\n' '|' <"$3")"; fi; }
expect_not_in() { if grep -qF -- "$2" "$3"; then fail "$1" "no $2" "$(tr '\n' '|' <"$3")"; else pass "$1"; fi; }

LOG="$WORK_DIR/calls.log"
echo_info() { echo "info:$1" >>"$LOG"; }
echo_warning() { echo "warn:$1" >>"$LOG"; }
echo_error() {
    echo "error:$1" >>"$LOG"
    exit 101
}

MIGRATION_DIR="$WORK_DIR/migration"
mkdir -p "$MIGRATION_DIR/bin"
echo 'the export' >"$MIGRATION_DIR/bin/export-panel-1x.sh"
IMPORT_OUTPUT='  INFO  Imported 1205 rows into 90 tables; 10 items not carried over.'
IMPORT_EXIT=0
SSH_FAILS=''

ssh() {
    while [ "$1" = -o ]; do shift 2; done
    local target=$1
    shift
    echo "ssh:$target:$*" >>"$LOG"
    if [ -n "$SSH_FAILS" ] && [[ "$*" == *"$SSH_FAILS"* ]]; then
        return 1
    fi
    case "$*" in
    "bash -s -- "*) cat >/dev/null ;;
    cat\ *) printf 'archive' ;;
    esac
    return 0
}
docker() {
    echo "docker:$*" >>"$LOG"
    case "$*" in
    *"php artisan panel:import-1x"*)
        printf '%s\n' "$IMPORT_OUTPUT"
        return "$IMPORT_EXIT"
        ;;
    *" -i "*) cat >/dev/null ;;
    esac
    return 0
}
bash() { echo "bash:$*" >>"$LOG"; }

run() { # run <function>: in a subshell, as echo_error exits; prints the state after it
    : >"$LOG"
    (
        "$@"
        echo "armed=$IMPORT_1X_ARMED result=$IMPORT_1X_RESULT" >>"$LOG"
    ) >/dev/null
}

# ---- from another host, over SSH --------------------------------------------

IMPORT_1X=root@old.example.test
IMPORT_1X_ARMED=0 IMPORT_1X_RESULT='' DEPLOY_FAILED=0 DEPLOY_PROJECT_NAME=panelx
run import_1x_run
expect_in 'remote: the export runs on the old host' 'ssh:root@old.example.test:bash -s -- /opt/panelalpha/panel-export-' "$LOG"
expect_in 'remote: the archive is copied back' 'ssh:root@old.example.test:cat /opt/panelalpha/panel-export-' "$LOG"
expect 'remote: the archive lands in the migration dir' 'archive' "$(cat "$MIGRATION_DIR/panel-1x.tar.gz")"
expect_in 'remote: the import runs as www-data in the panel' 'docker:exec panelx docker exec -u www-data -w /app/backend panelalpha-single-server php artisan panel:import-1x /app/data/import-1x.tar.gz' "$LOG"
expect_in 'remote: the copy inside the panel is removed' 'rm -f /app/data/import-1x.tar.gz' "$LOG"
expect_in 'remote: the summary is kept and the old panel stays stopped' 'armed=0 result=Imported 1205 rows into 90 tables; 10 items not carried over.' "$LOG"
expect_not_in 'remote: the old panel is not started again' 'docker compose up -d' "$LOG"
expect_in 'a panel this run created: --force replaces its first-start default user' 'panel:import-1x /app/data/import-1x.tar.gz --force' "$LOG"
DEPLOY_UPDATED=1
run import_1x_run
expect_not_in 'a panel that ran before: no --force' 'import-1x.tar.gz --force' "$LOG"
DEPLOY_UPDATED=0

IMPORT_EXIT=1 IMPORT_OUTPUT='  ERROR  The panel already has users. Run with --force to replace them.'
run import_1x_run
expect_in 'remote, import fails: the old panel is started again' 'ssh:root@old.example.test:cd /opt/panelalpha/app && docker compose up -d' "$LOG"
expect_in 'remote, import fails: the reason stops the run' 'error:The panel 1.x was not imported: The panel already has users. Run with --force to replace them.' "$LOG"
IMPORT_EXIT=0 IMPORT_OUTPUT='  INFO  Imported 1205 rows into 90 tables; 10 items not carried over.'

SSH_FAILS='bash -s'
run import_1x_run
expect_in 'remote, export fails: the old panel is started again' 'ssh:root@old.example.test:cd /opt/panelalpha/app && docker compose up -d' "$LOG"
expect_not_in 'remote, export fails: nothing is imported' 'panel:import-1x' "$LOG"
SSH_FAILS=''

DEPLOY_FAILED=1
run import_1x_run
expect_in 'remote, deploy failed: not imported' 'error:The panel 1.x was not imported: the panel was not deployed' "$LOG"
expect_not_in 'remote, deploy failed: the old panel was never stopped' 'bash -s' "$LOG"
DEPLOY_FAILED=0

# ---- on the old panel's own host ---------------------------------------------

IMPORT_1X=local IMPORT_1X_ARMED=1
run import_1x_run
expect_in 'local: the archive from the set-aside export is imported' 'docker:exec -i panelx docker exec -i panelalpha-single-server' "$LOG"
expect_not_in 'local: no SSH' 'ssh:' "$LOG"
expect_in 'local: disarmed after the import' 'armed=0' "$LOG"

IMPORT_1X_ARMED=1 DEPLOY_FAILED=1
run import_1x_run
expect_in 'local, deploy failed: the old panel is moved back' "bash:${MIGRATION_DIR}/bin/restore-panel-1x.sh ${MIGRATION_DIR}/panel-1x" "$LOG"
DEPLOY_FAILED=0

IMPORT_1X_ARMED=1
: >"$LOG"
(rollback_import_1x 101)
expect_in 'local, the run fails anywhere: the exit trap moves it back' 'restore-panel-1x.sh' "$LOG"
IMPORT_1X_ARMED=1
: >"$LOG"
(rollback_import_1x 0)
expect_not_in 'a run that succeeded leaves it set aside' 'restore-panel-1x.sh' "$LOG"

# ---- an archive made by hand ----------------------------------------------------

printf 'archive' >"$WORK_DIR/panel-export.tar.gz"
IMPORT_1X="$WORK_DIR/panel-export.tar.gz" IMPORT_1X_ARMED=0
run import_1x_run
expect_not_in 'archive: no SSH' 'ssh:' "$LOG"
expect_in 'archive: imported' 'result=Imported 1205 rows' "$LOG"
IMPORT_EXIT=1 IMPORT_OUTPUT='  ERROR  Engine server #4 matches no Engine of this panel.'
run import_1x_run
expect_not_in 'archive, import fails: no old panel to start' 'docker compose up -d' "$LOG"
IMPORT_EXIT=0

# ---- option checks, before anything is installed ---------------------------------

out=$(command bash "${SCRIPT_DIR}/installer.sh" --import-1x local 2>&1)
expect 'without the panel: refused' 1 "$?"
case "$out" in *"install the panel with it"*) pass 'without the panel: says how' ;; *) fail 'without the panel: says how' 'install the panel with it' "$out" ;; esac
out=$(command bash "${SCRIPT_DIR}/installer.sh" --repo x/y --full-privileges --import-1x local --hub-code ABCD --email a@example.test 2>&1)
expect 'with --hub-code: refused' 1 "$?"
case "$out" in *"Leave --hub-code out"*) pass 'with --hub-code: says why' ;; *) fail 'with --hub-code: says why' 'Leave --hub-code out' "$out" ;; esac
# The engine-hosted panel (--edition) is the panel too: it gets past the panel check to the next one.
out=$(command bash "${SCRIPT_DIR}/installer.sh" --edition single-server-community --import-1x local --hub-code ABCD --email a@example.test 2>&1)
expect 'with --edition: refused only for --hub-code' 1 "$?"
case "$out" in *"Leave --hub-code out"*) pass 'with --edition: takes it as the panel' ;; *) fail 'with --edition: takes it as the panel' 'Leave --hub-code out' "$out" ;; esac

# ---- the put-back tells the next run to install the engine again ---------

# restore-panel-1x.sh removes the engine's account containers and takes its stack down; the installer reads the marker
# it leaves (engine_stopped_for_panel_1x) and installs the engine again instead of only deploying into it.
marker=$(sed -n "/^engine_stopped_for_panel_1x() {/,/^}\$/p" "${SCRIPT_DIR}/installer.sh" | grep -o '/engine-stopped-for-panel-1x')
expect 'the installer names the marker' '/engine-stopped-for-panel-1x' "$marker"
grep -q '>/opt/panelalpha/engine-stopped-for-panel-1x$' "${SCRIPT_DIR}/migrate-v1/restore-panel-1x.sh"
expect 'restore-panel-1x.sh leaves the marker the installer reads' 0 "$?"
expect '  only where it stops the engine' 'Stopping the Engine' \
    "$(grep -B4 '>/opt/panelalpha/engine-stopped-for-panel-1x$' "${SCRIPT_DIR}/migrate-v1/restore-panel-1x.sh" | grep -o 'Stopping the Engine')"
# Right after maintenance ends, which itself follows the install at once (installer-engine-maintenance.test.sh).
grep -A1 '^install_panelalpha_engine$' "${SCRIPT_DIR}/installer.sh" | tail -n1 | grep -qxF 'rm -f "$(engine_stopped_for_panel_1x)"'
expect 'the installer removes the marker once the engine is installed again' 0 "$?"

echo
if [ "$failures" -gt 0 ]; then
    echo "$failures failure(s)"
    exit 1
fi
echo "All tests passed"
