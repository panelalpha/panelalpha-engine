#!/bin/bash
# installer.sh on a host that holds a PanelAlpha 1.x: a panel 1.x or Engine 1.0 is refused, before anything is
# installed, unless the run moves it (--import-1x, --migrate-v1); a host a move already finished is not. The
# /opt/panelalpha trees are faked under a temporary PANELALPHA_DIR, and docker is a stub whose engine is stopped.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"
INSTALLER="${SCRIPT_DIR}/installer.sh"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

for f in detect_installed_engine_version engine_v1_installed refuse_engine_v1_to_v2_upgrade panel_1x_dir \
    refuse_over_panel_1x; do
    sed -n "/^${f}() {/,/^}/p" "$INSTALLER" >>"${WORK_DIR}/funcs.sh"
done
# shellcheck source=/dev/null
source "${WORK_DIR}/funcs.sh"

failures=0
pass() { echo "PASS: $1"; }
fail() {
    echo "FAIL: $1 -- expected '$2', got '$3'"
    failures=$((failures + 1))
}
expect() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1" "$2" "$3"; fi; }
expect_in() { case "$3" in *"$2"*) pass "$1" ;; *) fail "$1" "$2" "$3" ;; esac; }
expect_not_in() { case "$3" in *"$2"*) fail "$1" "no $2" "$3" ;; *) pass "$1" ;; esac; }

docker() { return 1; }
echo_error() {
    echo "error:$1"
    exit 101
}
red_color='' yellow_color='' default_color=''

PANELALPHA_DIR="$WORK_DIR/pa"
host() { # a fresh /opt/panelalpha
    rm -rf "$PANELALPHA_DIR"
    mkdir -p "$PANELALPHA_DIR"
}
engine() { # <version, or '' for one that cannot be read>
    mkdir -p "$PANELALPHA_DIR/shared-hosting/core/config"
    echo 'services: {}' >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
    if [ -n "$1" ]; then
        printf "<?php\nreturn [\n    'version' => '%s',\n];\n" "$1" >"$PANELALPHA_DIR/shared-hosting/core/config/system.php"
    else
        rm -f "$PANELALPHA_DIR/shared-hosting/core/config/system.php"
    fi
}
panel_ms() { # the multi-server panel 1.x, in <dir name>
    mkdir -p "$PANELALPHA_DIR/${1:-app}"
    echo 'APP_KEY=base64:x' >"$PANELALPHA_DIR/${1:-app}/.env-api"
    echo 'API_MYSQL_PASSWORD=x' >"$PANELALPHA_DIR/${1:-app}/.env"
    echo 'services: {}' >"$PANELALPHA_DIR/${1:-app}/docker-compose.yml"
}
STATUS=0 OUT=''
run() { # <IMPORT_1X> <MIGRATE_V1>: both checks, in the installer's order
    OUT=$(
        IMPORT_1X=$1 MIGRATE_V1=$2
        refuse_engine_v1_to_v2_upgrade
        refuse_over_panel_1x
        echo 'went on'
    )
    STATUS=$?
}

# ---- refused --------------------------------------------------------------------

host
panel_ms
run '' 0
expect 'multi-server panel 1.x, fresh install: refused' 101 "$STATUS"
expect_in 'multi-server: names the panel' "A PanelAlpha panel 1.x is installed on this host (${PANELALPHA_DIR}/app)" "$OUT"
expect_in 'multi-server: the upgrade command' "sh -s -- --edition multi-server-business --import-1x local" "$OUT"
expect_not_in 'multi-server: no --migrate-v1 without Engine 1.0' '--migrate-v1' "$OUT"
expect_in 'multi-server: the legacy updater' 'bash /opt/panelalpha/updater.sh' "$OUT"
expect_in 'multi-server: the reason' 'error:Refusing to install over a PanelAlpha panel 1.x without --import-1x' "$OUT"
expect_not_in 'multi-server: nothing after the refusal' 'went on' "$OUT"

# A panel stopped by a trial export (export-panel-1x.sh without --set-aside) is still there.
host
panel_ms
engine 2.5.1
run '' 0
expect 'multi-server panel 1.x next to an Engine 2.x (--update-engine): refused' 101 "$STATUS"

host
engine 1.0.38
panel_ms
run '' 0
expect 'panel 1.x and Engine 1.0: refused' 101 "$STATUS"
expect_in 'with Engine 1.0: the Engine refusal comes first' 'In-place upgrade from PanelAlpha Engine 1.0 to 2.0 is not supported.' "$OUT"
expect_in 'with Engine 1.0: the Engine refusal names the panel' "The PanelAlpha panel 1.x in ${PANELALPHA_DIR}/app moves with it" "$OUT"
expect_in 'with Engine 1.0: the Engine refusal gives both flags' 'sh -s -- --migrate-v1 --edition multi-server-business --import-1x local' "$OUT"

run '' 1
expect 'with Engine 1.0, --migrate-v1 without --import-1x: refused' 101 "$STATUS"
expect_in 'with Engine 1.0, --migrate-v1 only: the panel refusal' "A PanelAlpha panel 1.x is installed on this host (${PANELALPHA_DIR}/app)" "$OUT"

run local 0
expect 'with Engine 1.0, --import-1x without --migrate-v1: refused' 101 "$STATUS"
expect_in 'with Engine 1.0, --import-1x only: says --migrate-v1' '--migrate-v1 --edition' "$OUT"

host
engine ''
panel_ms
run '' 0
expect 'panel 1.x on a stopped Engine whose version cannot be read: refused' 101 "$STATUS"
expect_in 'stopped Engine: taken for 1.x' 'Could not determine the installed Engine version.' "$OUT"
expect_in 'stopped Engine: names the panel' 'moves with it' "$OUT"

host
engine ''
run '' 0
expect 'Engine 1.0 alone, stopped: refused' 101 "$STATUS"
expect_in 'Engine 1.0 alone: the --migrate-v1 command' "sh -s -- --migrate-v1" "$OUT"
expect_not_in 'Engine 1.0 alone: no panel flags' '--import-1x' "$OUT"

# ---- let through --------------------------------------------------------------------

host
panel_ms
run local 0
expect 'multi-server, --import-1x local: goes on' 0 "$STATUS"
run root@old.example.test 0
expect 'multi-server, --import-1x from another host: goes on' 0 "$STATUS"

host
engine 1.0.38
panel_ms
run local 1
expect 'with Engine 1.0, --migrate-v1 --import-1x local: goes on' 0 "$STATUS"

# What export-panel-1x.sh --set-aside and export-v1.sh leave once the move is done.
host
engine 2.5.1
panel_ms app-1x
mkdir -p "$PANELALPHA_DIR/app" "$PANELALPHA_DIR/migration/panel-1x"
run '' 0
expect 'multi-server panel set aside (app-1x, empty app/ left by Docker): goes on' 0 "$STATUS"

host
engine 2.5.1
panel_ms app-1x
mkdir -p "$PANELALPHA_DIR/shared-hosting-v1" "$PANELALPHA_DIR/migration/v1"
run '' 0
expect 'rollback leftovers (shared-hosting-v1, migration/v1) and the panel set aside: goes on' 0 "$STATUS"

host
engine 2.5.1
run '' 0
expect 'a plain Engine 2.x: goes on' 0 "$STATUS"

host
run '' 0
expect 'a fresh host: goes on' 0 "$STATUS"

# ---- every entry path, before anything changes ------------------------------------------

# The checks are top-level calls that every run reaches (install, --update-engine, --edition, --repo, --image,
# --reinstall): nothing between the option checks and them exits on success, and they come before the first step
# that changes the host.
line_of() { grep -n -m1 -- "^$1" "$INSTALLER" | cut -d: -f1; }
engine_check=$(line_of 'refuse_engine_v1_to_v2_upgrade$')
panel_check=$(line_of 'refuse_over_panel_1x$')
[ -n "$panel_check" ] && pass 'the panel check is a top-level call' || fail 'the panel check is a top-level call' 'refuse_over_panel_1x' 'none'
[ "${panel_check:-0}" -gt "${engine_check:-0}" ] && pass 'after the Engine check' || fail 'after the Engine check' "> $engine_check" "$panel_check"
for step in 'if \[ "\$MIGRATE_V1" = 1 \] && \[ "\$IMPORT_1X" = local \]' 'if \[ "\$MIGRATE_V1" = 1 \] && engine_v1_installed' \
    '\[ "\$IMPORT_1X_PREPARED" = 1 \] || import_1x_prepare' 'if \[ "\$HUB_ONLY" = 1 \]' 'if \[ "\$DEPLOY_ONLY" = 1 \]' 'start_shell_run_record$'; do
    at=$(line_of "$step")
    if [ -n "$at" ] && [ "$at" -gt "${panel_check:-999999}" ]; then
        pass "before: ${step}"
    else
        fail "before: ${step}" "after line ${panel_check:-?}" "${at:-missing}"
    fi
done

echo
if [ "$failures" -gt 0 ]; then
    echo "$failures failure(s)"
    exit 1
fi
echo "All tests passed"
