#!/bin/bash
#
# installer.sh's update outro: it names the panel a browser opens (the running panel's APP_URL) when the run deployed
# no panel, and the engine's version and commit. It printed only the engine's API and MCP addresses.
#
#   bash tests/scripts/installer-update-outro.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in panel_running_url report_running_panel; do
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

PANEL_PROJECT=panel
echo_info() { echo "info:$1"; }
outro_c() { printf '%s' "$2" >>"$TMP/outro"; }
outro_nl() { echo >>"$TMP/outro"; }
panel_project_exists() { [ -f "$TMP/project" ]; }
have_deploy_target() { [ -f "$TMP/deploying" ]; }
# The project's own Docker: the panel container's environment.
docker() {
    [ "$1" = exec ] && [ "$2" = "$PANEL_PROJECT" ] || return 1
    [ -f "$TMP/env" ] || return 0
    printf 'PATH=/usr/bin\r\nAPP_URL=https://panel.example.test\r\nAPP_ENV=production\r\n'
}
setup() { rm -f "$TMP/project" "$TMP/deploying" "$TMP/env" "$TMP/outro"; touch "$TMP/project" "$TMP/env" "$TMP/outro"; }

setup
check "the running panel's address is its APP_URL" "https://panel.example.test" "$(panel_running_url)"
check "an update that deployed no panel names it" "info:Panel: https://panel.example.test (unchanged)" "$(report_running_panel)"
: >"$TMP/outro"
report_running_panel >/dev/null
check "  on the ready screen too" "Panel: https://panel.example.test (unchanged)" "$(cat "$TMP/outro")"

setup
touch "$TMP/deploying"
check "a run that deployed the panel has said where it is already" "" "$(report_running_panel)"

setup
rm "$TMP/project"
check "an engine with no panel: nothing" "" "$(report_running_panel)"

setup
rm "$TMP/env"
check "a panel that is not running: nothing" "" "$(report_running_panel)"

finish=$(sed -n '/^finish_installation() {/,/^}$/p' "$SCRIPT_DIR/installer.sh")
check "the outro names the panel after the deploy and the Hub, before the engine's addresses" \
    "$(printf '%s\n' '    report_deployed_project' '    report_hub_connection' '    report_running_panel')" \
    "$(grep -B2 '^    report_running_panel$' <<<"$finish")"
check "an update's outro says the engine's version and commit" "1" \
    "$(grep -c 'echo_info "Engine: $(engine_identity_label "$(normalize_version "$(detect_installed_engine_version)")" "$(detect_installed_engine_commit)")"' <<<"$finish")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
