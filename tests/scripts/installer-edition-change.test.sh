#!/bin/bash
#
# installer.sh deploys another edition over a running panel and says whether the panel is upgraded or downgraded:
# the Community installer run on a Pro box used to turn it into Community without a word. The same edition (an
# update) and an image that is no edition's say nothing.
#
#   bash tests/scripts/installer-edition-change.test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in edition_of_image edition_rank panel_running_image_ref announce_edition_change keep_newer_running_panel_release release_order; do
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
echo_warning() { printf '%s\n' "$1"; }

# Prints go when the run goes on, then what it said: <wanted image> <running image> [--allow-edition-change]
said() {
    DEPLOY_IMAGE="$1" RUNNING="$2"
    if announce_edition_change >"$W/out" 2>&1; then echo go; else echo stopped; fi
    cat "$W/out"
}

echo "edition_of_image"
check "an edition's image" "single-server-pro" "$(edition_of_image ghcr.io/panelalpha/single-server-pro:develop)"
check "  without a tag" "multi-server-business" "$(edition_of_image ghcr.io/panelalpha/multi-server-business)"
check "  by digest" "single-server-community" "$(edition_of_image ghcr.io/panelalpha/single-server-community@sha256:abc)"
check "  from a registry with a port" "single-server-business" "$(edition_of_image registry.example.test:5000/pa/single-server-business:e2e)"
check "an image that is no edition's" "" "$(edition_of_image ghcr.io/acme/panel:1.0)"
check "the Community release image" "single-server-community" "$(edition_of_image ghcr.io/panelalpha/panel:v2.0.0)"

echo "announce_edition_change"
check "Community over Pro goes ahead as a downgrade" \
    "go|This host runs PanelAlpha single-server-pro: the panel will be downgraded to single-server-community." \
    "$(said ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:v2.0.0 | head -2 | paste -sd'|')"
check "  and says the Admin Area stops" "1" "$(said ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:v2.0.0 | grep -c '^single-server-community has no Admin Area')"
check "Multi Server Business over Pro is an upgrade" \
    "go|This host runs PanelAlpha single-server-pro: the panel will be upgraded to multi-server-business." \
    "$(said ghcr.io/panelalpha/multi-server-business ghcr.io/panelalpha/single-server-pro:develop | paste -sd'|')"
check "Business over Pro is an upgrade" "1" "$(said ghcr.io/panelalpha/single-server-business ghcr.io/panelalpha/single-server-pro:v2.0.0 | grep -c 'upgraded to single-server-business')"
check "Pro over Business is a downgrade" "1" "$(said ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-business:v2.0.0 | grep -c 'downgraded to single-server-pro')"
check "  without the Admin Area line" "0" "$(said ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-business:v2.0.0 | grep -c 'no Admin Area' || true)"
check "Community to Pro is an upgrade" "go|This host runs PanelAlpha single-server-community: the panel will be upgraded to single-server-pro." \
    "$(said ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-community:develop | paste -sd'|')"
check "the Community release image over Pro is a downgrade" "1" "$(said ghcr.io/panelalpha/panel ghcr.io/panelalpha/single-server-pro:v2.0.0 | grep -c 'downgraded to single-server-community')"
check "Pro over the Community release image is an upgrade" "1" "$(said ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/panel:v2.0.0 | grep -c 'upgraded to single-server-pro')"
check "the same edition (an update) says nothing" "go" "$(said ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-pro:develop)"
check "an image of no edition is not judged" "go" "$(said ghcr.io/acme/panel ghcr.io/panelalpha/single-server-pro:develop)"
check "a panel whose image cannot be read goes ahead" "go" "$(said ghcr.io/panelalpha/single-server-community '')"
check "no image to deploy, nothing to judge" "go" "$(said '' ghcr.io/panelalpha/single-server-pro:develop)"
: >"$W/docker"
EXISTS=0
check "no panel yet, nothing to judge" "go" "$(said ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:develop)"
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
SSC=ghcr.io/panelalpha/single-server-community
check "a picked tag older than the running release keeps the running one" \
    "$SSC:v2.0.1 $SSC:v2.0.1" \
    "$(kept $SSC v2.0.0 $SSC:v2.0.1)"
check "  for a paid edition too" "ghcr.io/panelalpha/single-server-pro:v2.1.0" \
    "$(kept ghcr.io/panelalpha/single-server-pro v2.0.3 ghcr.io/panelalpha/single-server-pro:v2.1.0 | cut -d' ' -f1)"
check "  versions compare as numbers (2.0.10 > 2.0.9)" "$SSC:v2.0.10" \
    "$(kept $SSC v2.0.9 $SSC:v2.0.10 | cut -d' ' -f1)"
check "a newer picked tag is the update" "$SSC:v2.0.2" \
    "$(kept $SSC v2.0.2 $SSC:v2.0.1 | cut -d' ' -f1)"
check "a development Community panel moves to the release" "$SSC:v2.0.0" \
    "$(kept $SSC v2.0.0 $SSC:develop | cut -d' ' -f1)"
check "a panel on the old Community image moves to the edition's image at the same release" "$SSC:v2.0.0" \
    "$(kept $SSC v2.0.0 ghcr.io/panelalpha/panel:v2.0.0 | cut -d' ' -f1)"
check "  and at a newer one" "$SSC:v2.0.1" \
    "$(kept $SSC v2.0.1 ghcr.io/panelalpha/panel:v2.0.0 | cut -d' ' -f1)"
check "  but keeps the image it runs when that release is newer" "ghcr.io/panelalpha/panel:v2.0.1" \
    "$(kept $SSC v2.0.0 ghcr.io/panelalpha/panel:v2.0.1 | cut -d' ' -f1)"
check "  and at the same release when GHCR could not be read (only that copy is here)" "ghcr.io/panelalpha/panel:v2.0.0" \
    "$(kept $SSC v2.0.0 ghcr.io/panelalpha/panel:v2.0.0 2 | cut -d' ' -f1)"
check "a picked tag the installer fell back to never takes a panel back" "$SSC:v2.0.1" \
    "$(kept $SSC v2.0.0 $SSC:v2.0.1 2 | cut -d' ' -f1)"
check "a dated build of the picked release is kept" "$SSC:v2.0.1-20261220" \
    "$(kept $SSC v2.0.1 $SSC:v2.0.1-20261220 | cut -d' ' -f1)"
check "an explicit --image-tag may go back" "$SSC:v2.0.0" \
    "$(kept $SSC v2.0.0 $SSC:v2.0.1 0 | cut -d' ' -f1)"
check "another edition's release is not compared" "ghcr.io/panelalpha/single-server-pro:v2.0.0" \
    "$(kept ghcr.io/panelalpha/single-server-pro v2.0.0 $SSC:v2.0.1 | cut -d' ' -f1)"
check "  nor the old Community image's" "ghcr.io/panelalpha/single-server-pro:v2.0.0" \
    "$(kept ghcr.io/panelalpha/single-server-pro v2.0.0 ghcr.io/panelalpha/panel:v2.0.1 | cut -d' ' -f1)"
EXISTS=0
check "no panel yet, nothing to keep" "$SSC:v2.0.0" \
    "$(kept $SSC v2.0.0 $SSC:v2.0.1 | cut -d' ' -f1)"
EXISTS=1

echo "installer.sh"
check "announces before it touches the engine" "1" "$(grep -A1 '^refuse_engine_v1_to_v2_upgrade$' "$SCRIPT_DIR/installer.sh" | grep -c '^announce_edition_change$')"
check "keeps a newer running release before it touches the engine" "1" "$(grep -A1 '^announce_edition_change$' "$SCRIPT_DIR/installer.sh" | grep -c '^keep_newer_running_panel_release$')"
check "still takes the flag of older callers" "1" "$(grep -c '^    --allow-edition-change)$' "$SCRIPT_DIR/installer.sh")"
check "nothing refuses an edition change any more" "0" "$(grep -c 'refuse_edition_change\|To switch anyway' "$SCRIPT_DIR/installer.sh" || true)"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
