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

for fn in edition_of_image panel_running_image_ref refuse_edition_change; do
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

echo "refuse_edition_change"
check "Community over Pro is refused" "refused" "$(verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:v2.0.0)"
verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:v2.0.0 >/dev/null
check "  and says what would be lost" "1" "$(grep -c '^This host runs PanelAlpha single-server-pro. single-server-community has no Admin Area' "$W/err")"
check "  and how to switch anyway" "1" "$(grep -c 'run this again with --allow-edition-change' "$W/err")"
check "Multi Server Business over Pro is refused" "refused" "$(verdict ghcr.io/panelalpha/multi-server-business ghcr.io/panelalpha/single-server-pro:develop)"
check "--allow-edition-change lets it through" "go" "$(verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:develop 1)"
check "the same edition (an update) goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-pro:develop)"
check "Community to Pro (the upgrade) goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-pro ghcr.io/panelalpha/single-server-community:develop)"
check "an image of no edition is not judged" "go" "$(verdict ghcr.io/acme/panel ghcr.io/panelalpha/single-server-pro:develop)"
check "a panel whose image cannot be read goes ahead" "go" "$(verdict ghcr.io/panelalpha/single-server-community '')"
check "no image to deploy, nothing to judge" "go" "$(verdict '' ghcr.io/panelalpha/single-server-pro:develop)"
: >"$W/docker"
EXISTS=0
check "no panel yet, nothing to judge" "go" "$(verdict ghcr.io/panelalpha/single-server-community ghcr.io/panelalpha/single-server-pro:develop)"
check "  and its Docker is not asked" "" "$(cat "$W/docker")"

echo "installer.sh"
check "refuses before it touches the engine" "1" "$(grep -A1 '^refuse_engine_v1_to_v2_upgrade$' "$SCRIPT_DIR/installer.sh" | grep -c '^refuse_edition_change ||')"
check "takes the flag" "1" "$(grep -c '^    --allow-edition-change)$' "$SCRIPT_DIR/installer.sh")"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
