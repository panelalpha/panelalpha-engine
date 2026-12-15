#!/bin/bash
#
# installer.sh refuses to deploy another edition over a panel that runs a paid one unless --allow-edition-change
# says so: the Community installer run on a Pro box turned it into Community without a word, its Admin Area gone.
# The same edition (an update) and Community to a paid edition (the upgrade path) go ahead, and so does an image
# that is no edition's.
#
#   bash tests/scripts/installer-edition-change.test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in edition_of_image panel_running_image_ref refuse_edition_change keep_newer_running_panel_release release_order; do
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

PANEL_PROJECT=panel
RUNNING=''
EXISTS=1
panel_project_exists() { [ "$EXISTS" = 1 ]; }
docker() { printf '%s\n' "$*" >>"$W/docker"; [ -n "$RUNNING" ] && printf '%s\r\n' "$RUNNING"; return 0; }

verdict() { # <wanted image> <running image> [allow]
    DEPLOY_IMAGE="$1" RUNNING="$2" ALLOW_EDITION_CHANGE="${3:-0}"
    if refuse_edition_change 2>"$W/err"; then echo go; else echo refused; fi
}

echo "edition_of_image"
check "an edition's image" "single-server-pro" "$(edition_of_image ghcr.io/panelalpha/single-server-pro:develop)"
check "  without a tag" "multi-server-business" "$(edition_of_image ghcr.io/panelalpha/multi-server-business)"
check "  by digest" "single-server-community" "$(edition_of_image ghcr.io/panelalpha/single-server-community@sha256:abc)"
check "  from a registry with a port" "single-server-business" "$(edition_of_image registry.example.test:5000/pa/single-server-business:e2e)"
check "an image that is no edition's" "" "$(edition_of_image ghcr.io/acme/panel:1.0)"
check "the Community release image" "single-server-community" "$(edition_of_image ghcr.io/panelalpha/panel:v2.0.0)"

echo "refuse_edition_change"
check "Community over Pro is refused" "refused" "$(verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:v2.0.0)"
verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:v2.0.0 >/dev/null
check "  and says what would be lost" "1" "$(grep -c '^This host runs PanelAlpha single-server-pro. single-server-community has no Admin Area' "$W/err")"
check "  and how to switch anyway" "1" "$(grep -c 'run this again with --allow-edition-change' "$W/err")"
check "Multi Server Business over Pro is refused" "refused" "$(verdict ghcr.io/panelalpha/multi-server-business ghcr.io/panelalpha/single-server-pro:develop)"
check "--allow-edition-change lets it through" "go" "$(verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:develop 1)"
check "the same edition (an update) goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-pro:develop)"
check "Community to Pro (the upgrade) goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-community:develop)"
check "the Community release image over Pro is refused" "refused" "$(verdict ghcr.io/panelalpha/panel ghcr.io/panelalpha/single-server-pro:v2.0.0)"
check "Pro over the Community release image goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/panel:v2.0.0)"
check "an image of no edition is not judged" "go" "$(verdict ghcr.io/acme/panel ghcr.io/panelalpha/single-server-pro:develop)"
check "a panel whose image cannot be read goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-community '')"
check "no image to deploy, nothing to judge" "go" "$(verdict '' ghcr.io/panelalpha/single-server-pro:develop)"
: >"$W/docker"
EXISTS=0
check "no panel yet, nothing to judge" "go" "$(verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:develop)"
check "  and its Docker is not asked" "" "$(cat "$W/docker")"

echo "keep_newer_running_panel_release"
# Prints the image:tag the update deploys: <wanted image> <wanted tag> <running image> [auto]
kept() {
    (
        DEPLOY_IMAGE="$1" DEPLOY_IMAGE_TAG="$2" RUNNING="$3" PANEL_IMAGE_TAG_AUTO="${4:-1}" DEPLOY_TARGET_LABEL=''
        keep_newer_running_panel_release >/dev/null
        printf '%s:%s %s' "$DEPLOY_IMAGE" "$DEPLOY_IMAGE_TAG" "$DEPLOY_TARGET_LABEL"
    )
}
EXISTS=1
check "a picked tag older than the running release keeps the running one" \
    "ghcr.io/panelalpha/panel:v2.0.1 ghcr.io/panelalpha/panel:v2.0.1" \
    "$(kept ghcr.io/panelalpha/panel v2.0.0 ghcr.io/panelalpha/panel:v2.0.1)"
check "  for a paid edition too" "ghcr.io/panelalpha/single-server-pro:v2.1.0" \
    "$(kept ghcr.io/panelalpha/single-server-pro v2.0.3 ghcr.io/panelalpha/single-server-pro:v2.1.0 | cut -d' ' -f1)"
check "  versions compare as numbers (2.0.10 > 2.0.9)" "ghcr.io/panelalpha/panel:v2.0.10" \
    "$(kept ghcr.io/panelalpha/panel v2.0.9 ghcr.io/panelalpha/panel:v2.0.10 | cut -d' ' -f1)"
check "a newer picked tag is the update" "ghcr.io/panelalpha/panel:v2.0.2" \
    "$(kept ghcr.io/panelalpha/panel v2.0.2 ghcr.io/panelalpha/panel:v2.0.1 | cut -d' ' -f1)"
check "a development Community panel moves to the release" "ghcr.io/panelalpha/panel:v2.0.0" \
    "$(kept ghcr.io/panelalpha/panel v2.0.0 ghcr.io/panelalpha/single-server-community:develop | cut -d' ' -f1)"
check "an explicit --image-tag may go back" "ghcr.io/panelalpha/panel:v2.0.0" \
    "$(kept ghcr.io/panelalpha/panel v2.0.0 ghcr.io/panelalpha/panel:v2.0.1 0 | cut -d' ' -f1)"
check "another edition's release is not compared" "ghcr.io/panelalpha/single-server-pro:v2.0.0" \
    "$(kept ghcr.io/panelalpha/single-server-pro v2.0.0 ghcr.io/panelalpha/panel:v2.0.1 | cut -d' ' -f1)"
EXISTS=0
check "no panel yet, nothing to keep" "ghcr.io/panelalpha/panel:v2.0.0" \
    "$(kept ghcr.io/panelalpha/panel v2.0.0 ghcr.io/panelalpha/panel:v2.0.1 | cut -d' ' -f1)"
EXISTS=1

echo "installer.sh"
check "refuses before it touches the engine" "1" "$(grep -A1 '^refuse_engine_v1_to_v2_upgrade$' "$SCRIPT_DIR/installer.sh" | grep -c '^refuse_edition_change ||')"
check "keeps a newer running release before it touches the engine" "1" "$(grep -A4 '^refuse_edition_change ||' "$SCRIPT_DIR/installer.sh" | grep -c '^keep_newer_running_panel_release$')"
check "takes the flag" "1" "$(grep -c '^    --allow-edition-change)$' "$SCRIPT_DIR/installer.sh")"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
