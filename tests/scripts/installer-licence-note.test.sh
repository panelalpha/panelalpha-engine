#!/bin/bash
#
# installer.sh: a paid edition installed with no --key runs as Community until it
# has a licence, and the install's outro says so, with where to enter the key.
#
#   bash tests/scripts/installer-licence-note.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in panel_has_env panel_admin_url url_host panel_1x_had_licence panel_licence_note report_deployed_project; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$TMP/funcs.sh"
done
# shellcheck source=/dev/null
source "$TMP/funcs.sh"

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

NOTE='This edition needs a licence: until it has one it runs as Community. Enter the licence key in the Admin Area (https://panel.example.test:8443/, Licence), or install with --key KEY.'

setup() {
    DEPLOY_IMAGE=ghcr.io/panelalpha/multi-server-business
    DEPLOY_REPO=''
    DEPLOY_REPO_LABEL='ghcr.io/panelalpha/multi-server-business:develop'
    DEPLOY_PROJECT_NAME=panel
    DEPLOY_PROJECT_URL=https://panel.example.test
    PANEL_URL=https://panel.example.test
    PANEL_EDITION_PAID=1
    PANEL_ADMIN_PORT=8443
    PANEL_ADMIN_PORT_OPEN=1
    PANEL_ADMIN_HOST=''
    PANEL_NO_ADMIN=0
    PANEL_LICENSE_KEY=''
    PANEL_HUB_CODE=''
    DEPLOY_ENV_VARS=()
    DEPLOY_UPDATED=0
    DEPLOY_FAILED=0
    DEPLOY_UNHEALTHY=0
    DEPLOY_WARNING=''
    DEPLOY_PASSWORD_SET=0
    IMPORT_1X_RESULT=''
    : >"$TMP/outro"
}

setup
check "a paid edition installed with no --key says it needs a licence" "$NOTE" "$(panel_licence_note)"

setup
PANEL_LICENSE_KEY=ABCD-EFGH-IJKL-MNOP
check "  not when --key gave one" "" "$(panel_licence_note)"

setup
DEPLOY_ENV_VARS=(PANELALPHA_LICENSE_KEY=ABCD-EFGH-IJKL-MNOP)
check "  not when the caller's own env gave one" "" "$(panel_licence_note)"

setup
IMPORT_1X_RESULT='Imported 5 rows'
MIGRATION_DIR="$TMP/migration"
mkdir -p "$MIGRATION_DIR/panel-1x/tables"
echo '{"id": 1, "name": "licensekey", "value": ""}' >"$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"
check "a panel 1.x that had no licence: the same note" "$NOTE" "$(panel_licence_note)"
echo '{"id": 1, "name": "licensekey", "value": "TESTKEY1"}' >"$MIGRATION_DIR/panel-1x/tables/system_settings.jsonl"
check "a panel 1.x that had one: it moves on its own" "The panel 1.x's licence moves to this panel at its next licence check, within the hour; until then it runs as Community and reaches no other server. If it does not, see the Admin Area (https://panel.example.test:8443/, Licence)." "$(panel_licence_note)"

setup
DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community
PANEL_EDITION_PAID=0
check "  not for Community" "" "$(panel_licence_note)"

setup
DEPLOY_UPDATED=1
check "  not on an update (the licence may be in the Admin Area by now)" "" "$(panel_licence_note)"

setup
DEPLOY_FAILED=1
check "  not when the deploy failed" "" "$(panel_licence_note)"

setup
DEPLOY_IMAGE=''
DEPLOY_REPO=https://example.test/app.git
check "  not for a repository deploy" "" "$(panel_licence_note)"

setup
PANEL_NO_ADMIN=1
check "  with no Admin Area published, only --key" \
    'This edition needs a licence: until it has one it runs as Community. Install with --key KEY.' "$(panel_licence_note)"

# The outro: the log line, and the same line on the ready screen.
echo_info() { echo "info:$1"; }
echo_warning() { echo "warning:$1"; }
outro_c() { printf '%s' "$2" >>"$TMP/outro"; }
outro_nl() { echo >>"$TMP/outro"; }
outro_say() { outro_c "$1" "$2" && outro_nl; }
have_deploy_target() { [ -n "$DEPLOY_IMAGE" ] || [ -n "$DEPLOY_REPO" ]; }
panel_awaits_setup() { return 1; }

setup
out=$(report_deployed_project)
check "the install's log has the licence line" "1" "$(grep -cxF "warning:${NOTE}" <<<"$out")"
setup
report_deployed_project >/dev/null
check "  and the ready screen too" "1" "$(grep -cxF "$NOTE" "$TMP/outro")"

setup
PANEL_LICENSE_KEY=ABCD-EFGH-IJKL-MNOP
out=$(report_deployed_project)
check "an install with --key: no licence line" "0" "$(grep -ci 'licence' <<<"$out")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
