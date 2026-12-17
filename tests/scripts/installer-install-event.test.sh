#!/bin/bash
#
# installer.sh's install event: `software` single-server for the panel, `deploy_result` for --repo, and the panel's
# own panel.install / panel.update event beside it once the run deployed the panel.
#
#   bash tests/scripts/installer-install-event.test.sh
#
# shellcheck disable=SC2034 # the sourced send_update_status reads the DEPLOY_* globals set here

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"
ADDRESS=$(tn_host PUBLIC 7)
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in normalize_ref redact_repo_url installer_error_message installer_signal_name install_event_deploy_result is_panel_deploy image_ref_tag panel_install_event send_update_status post_install_events send_panel_status close_inherited_fds; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
# shellcheck source=/dev/null
source "$W/funcs.sh"
# The event is posted in the background. Each post here waits for it in the shell that started it, the pipeline's own,
# as the stub writes what it was sent.
eval "detached_$(declare -f post_install_events)"
post_install_events() { detached_post_install_events; wait; }

# curl keeps the event it was sent.
mkdir -p "$W/bin"
cat >"$W/bin/curl" <<STUB
#!/bin/bash
cat >"$W/event.json"
STUB
chmod +x "$W/bin/curl"
PATH="$W/bin:$PATH"

# The installer's own globals.
MONITORING_HOST=monitoring.example.test
STARTED_AT=0
INSTALL_EMAIL=''
REF=''
APP_UID=''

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

# The event a run sends, as "<software> <deploy_result or -> <type>".
sent() {
    rm -f "$W/event.json"
    send_update_status "${1:-0}"
    jq -r '.events[0] | "\(.payload.software) \(.payload.deploy_result // "-") \(.type)"' "$W/event.json"
}

reset() {
    DEPLOY_REPO='' DEPLOY_EDITION='' DEPLOY_IMAGE='' DEPLOY_FULL_PRIVILEGES=0 DEPLOY_FAILED=0 DEPLOY_UPDATED=0 DEPLOY_PROJECT_NAME='' ENGINE_OP=install
    DEPLOY_IMAGE_TAG='' DEPLOY_ERROR='' DEPLOY_WARNING='' DEPLOY_PROJECT_URL='' PANEL_URL='' PANELALPHA_ENGINE_VERSION=''
    PANEL_DEPLOY_RAN=0 PANEL_DEPLOY_OP='' PANEL_FROM_IMAGE=''
}

# The panel event of the last run, as "<type> <exit_code> <deploy_result> <to>-<from>", or "none".
panel_sent() {
    jq -r '.events[1] // empty | "\(.type) \(.payload.exit_code) \(.payload.deploy_result) \(.payload.to_version // "")-\(.payload.from_version // "")"' \
        "$W/event.json" | grep . || echo none
}

reset
check "an engine alone" "engine - engine.install" "$(sent)"

reset
DEPLOY_REPO='https://github.com/n8n-io/n8n' DEPLOY_PROJECT_NAME='n8n3163'
check "an engine with a project" "engine deployed engine.install" "$(sent)"

reset
DEPLOY_REPO='https://x-access-token:secret@github.com/panelalpha/panelalpha-single-server.git'
DEPLOY_FULL_PRIVILEGES=1 DEPLOY_PROJECT_NAME='panelalphasingl'
check "the panel" "single-server deployed engine.install" "$(sent)"
check "its repository without the token" 'https://***@github.com/panelalpha/panelalpha-single-server.git' \
    "$(jq -r '.events[0].payload.repo' "$W/event.json")"

DEPLOY_UPDATED=1 ENGINE_OP=update
check "the panel run again" "single-server updated engine.update" "$(sent)"

reset
DEPLOY_REPO='https://github.com/panelalpha/panelalpha-single-server' DEPLOY_FULL_PRIVILEGES=1 DEPLOY_FAILED=1
check "a panel that failed to deploy, on an engine that installed" "single-server failed engine.install" "$(sent 0)"

reset
DEPLOY_REPO='https://github.com/panelalpha/panelalpha-single-server' DEPLOY_FULL_PRIVILEGES=1
check "an engine install that stopped before the panel" "single-server not_run engine.install" "$(sent 101)"

reset
DEPLOY_EDITION='single-server-pro' DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_FULL_PRIVILEGES=1
check "a panel edition image" "single-server - engine.install" "$(sent)"

reset
DEPLOY_EDITION='multi-server-business'
check "an edition install that stopped before the image was resolved" "single-server - engine.install" "$(sent 1)"

reset
DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-community' DEPLOY_FULL_PRIVILEGES=1
check "a panel --image" "single-server - engine.install" "$(sent)"

reset
DEPLOY_FULL_PRIVILEGES=1
check "--full-privileges without --repo is no panel" "engine - engine.install" "$(sent)"

# --- the panel's own event --------------------------------------------------------------------------------------

reset
check "an engine alone sends one event" "1" "$(sent >/dev/null; jq '.events | length' "$W/event.json")"

reset
DEPLOY_EDITION='single-server-pro' DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='v2.5.1'
DEPLOY_FULL_PRIVILEGES=1
check "an edition install stopped before the panel: no panel event" "none" "$(sent 1 >/dev/null; panel_sent)"

PANEL_DEPLOY_RAN=1 PANEL_DEPLOY_OP=install DEPLOY_PROJECT_NAME='panelalpha' PANEL_URL="https://$ADDRESS"
PANELALPHA_ENGINE_VERSION='v2.5.1'
check "a panel edition installed" "panel.install 0 deployed v2.5.1-" "$(sent >/dev/null; panel_sent)"
check "the engine event stays first" "engine.install single-server" \
    "$(jq -r '.events[0] | "\(.type) \(.payload.software)"' "$W/event.json")"
check "the panel event's fields" "panel install single-server-pro https://$ADDRESS v2.5.1 v2.5.1" \
    "$(jq -r '.events[1].payload | "\(.software) \(.software_op) \(.edition) \(.panel_url) \(.panel_version) \(.engine_version)"' "$W/event.json")"
check "the engine's e-mail is not repeated" "null" "$(jq -r '.events[1].payload.email' "$W/event.json")"

PANEL_DEPLOY_OP=update DEPLOY_UPDATED=1 DEPLOY_IMAGE_TAG='v2.6.0' PANEL_FROM_IMAGE='ghcr.io/panelalpha/single-server-pro:v2.5.1'
ENGINE_OP=update
check "a panel edition updated" "panel.update 0 updated v2.6.0-v2.5.1" "$(sent >/dev/null; panel_sent)"

PANEL_FROM_IMAGE='ghcr.io/panelalpha/single-server-pro@sha256:abc'
check "a running image pinned by digest has no from_version" "panel.update 0 updated v2.6.0-" "$(sent >/dev/null; panel_sent)"

reset
DEPLOY_EDITION='single-server-pro' DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='v2.6.0'
DEPLOY_FULL_PRIVILEGES=1 PANEL_DEPLOY_RAN=1 PANEL_DEPLOY_OP=update DEPLOY_FAILED=1 DEPLOY_PROJECT_NAME='panelalpha'
DEPLOY_ERROR='deploy of ghcr.io/panelalpha/single-server-pro:v2.6.0 into panelalpha failed' ENGINE_OP=update
check "a panel update that failed on an engine that updated" "panel.update 1 failed v2.6.0-" "$(sent 0 >/dev/null; panel_sent)"
check "its reason" "deploy of ghcr.io/panelalpha/single-server-pro:v2.6.0 into panelalpha failed" \
    "$(jq -r '.events[1].payload.error' "$W/event.json")"
check "the engine event still reports the engine's exit" "0" "$(jq -r '.events[0].payload.exit_code' "$W/event.json")"

reset
DEPLOY_EDITION='single-server-pro' DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_FULL_PRIVILEGES=1
PANEL_DEPLOY_RAN=1 PANEL_DEPLOY_OP=install
check "an installer killed mid panel deploy" "panel.install 143 not_run -" "$(sent 143 >/dev/null; panel_sent)"

reset
DEPLOY_REPO='https://x-access-token:secret@github.com/panelalpha/panelalpha-single-server.git'
DEPLOY_FULL_PRIVILEGES=1 PANEL_DEPLOY_RAN=1 DEPLOY_PROJECT_NAME='panelalphasingl'
DEPLOY_PROJECT_URL='https://panel.example.test'
check "a panel from --repo installed" "panel.install 0 deployed -" "$(sent >/dev/null; panel_sent)"
check "its repository without the token" 'https://***@github.com/panelalpha/panelalpha-single-server.git' \
    "$(jq -r '.events[1].payload.repo' "$W/event.json")"
DEPLOY_UPDATED=1
check "a panel from --repo run again" "panel.update 0 updated -" "$(sent >/dev/null; panel_sent)"

reset
DEPLOY_REPO='https://github.com/n8n-io/n8n' DEPLOY_PROJECT_NAME='n8n3163' PANEL_DEPLOY_RAN=1
check "a project that is not the panel sends no panel event" "none" "$(sent >/dev/null; panel_sent)"

# --- a run that only deployed the panel (the engine was already up to date) ---------------------------------------

reset
rm -f "$W/event.json"
send_panel_status
check "deploy-only without a panel deploy sends nothing" "no" "$([ -e "$W/event.json" ] && echo yes || echo no)"

DEPLOY_EDITION='single-server-community' DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-community' DEPLOY_IMAGE_TAG='v2.0.0'
DEPLOY_FULL_PRIVILEGES=1 PANEL_DEPLOY_RAN=1 DEPLOY_UPDATED=1 ENGINE_OP=update DEPLOY_PROJECT_NAME='panel'
PANEL_FROM_IMAGE='ghcr.io/panelalpha/single-server-pro:v2.0.0'
rm -f "$W/event.json"
send_panel_status
check "deploy-only sends the panel event alone" "1 panel.update 0 updated single-server-community" \
    "$(jq -r '"\(.events | length) \(.events[0].type) \(.events[0].payload.exit_code) \(.events[0].payload.deploy_result) \(.events[0].payload.edition)"' "$W/event.json")"

DEPLOY_FAILED=1 DEPLOY_ERROR='deploy of ghcr.io/panelalpha/single-server-community:v2.0.0 into panel failed'
rm -f "$W/event.json"
send_panel_status
check "a failed deploy-only panel update" "panel.update 1 failed" \
    "$(jq -r '.events[0] | "\(.type) \(.payload.exit_code) \(.payload.deploy_result)"' "$W/event.json")"

cat >"$W/bin/curl" <<STUB
#!/bin/bash
sleep 3
cat >"$W/event.json"
STUB
rm -f "$W/event.json"
began=$SECONDS
echo '{"type":"engine.install"}' | detached_post_install_events
check "the post does not hold up the run's end" "1|no" "$((SECONDS - began < 2))|$([ -e "$W/event.json" ] && echo yes || echo no)"
for _ in $(seq 50); do [ -s "$W/event.json" ] && break; sleep 0.1; done
check "  and is still sent" "engine.install" "$(jq -r '.events[0].type' "$W/event.json" 2>/dev/null)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
