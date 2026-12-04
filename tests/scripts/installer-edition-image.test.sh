#!/bin/bash
#
# installer.sh's edition image source (the engine-hosted PanelAlpha panel):
# resolve_edition_source maps --edition to its image and settles the panel URL,
# main domain and Admin Area hostname; build_panel_env_args assembles the
# project's env without clobbering what the caller passed; build_panel_compose_
# archive writes the one-service compose that runs the published image.
#
#   bash tests/scripts/installer-edition-image.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# Pull just the functions under test out of installer.sh (its top level runs an
# install), the same way the other installer-*.test.sh files do.
for fn in resolve_edition_source panel_has_env build_panel_env_args \
    build_panel_compose_archive deploy_retry_command panel_awaits_setup; do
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

# Run resolve_edition_source in a subshell with fresh globals, then print the
# resolved values (or "exit:<code>" when it refused the request). Args are the
# globals the parser would have set: edition image tag panelurl domain host admin.
resolve() {
    (
        DEPLOY_EDITION="$1" DEPLOY_IMAGE="$2" DEPLOY_IMAGE_TAG="$3"
        PANEL_URL="$4" DOMAIN="$5" PANELALPHA_HOST="$6" PANEL_ADMIN_HOST="$7"
        DEPLOY_REPO='' DEPLOY_FULL_PRIVILEGES=0 PANEL_EDITION_PAID=0 PANEL_HOST=''
        DEPLOY_TARGET_LABEL=''
        if resolve_edition_source 2>/dev/null; then
            printf 'image=%s\ntag=%s\nlabel=%s\nfullpriv=%s\npanelurl=%s\ndomain=%s\nadmin=%s\n' \
                "$DEPLOY_IMAGE" "$DEPLOY_IMAGE_TAG" "$DEPLOY_TARGET_LABEL" \
                "$DEPLOY_FULL_PRIVILEGES" "$PANEL_URL" "$DOMAIN" "$PANEL_ADMIN_HOST"
        else
            printf 'exit:1\n'
        fi
    )
}

echo "resolve_edition_source:"
out=$(resolve single-server-community '' '' p.test '' '' '')
check "community maps to its public image" "ghcr.io/panelalpha/single-server-community" "$(sed -n 's/^image=//p' <<<"$out")"
check "default tag is develop" "develop" "$(sed -n 's/^tag=//p' <<<"$out")"
check "image mode implies full privileges" "1" "$(sed -n 's/^fullpriv=//p' <<<"$out")"
check "community gets no Admin Area host" "" "$(sed -n 's/^admin=//p' <<<"$out")"
check "a bare panel-url becomes https" "https://p.test" "$(sed -n 's/^panelurl=//p' <<<"$out")"
check "the panel host becomes the main domain" "p.test" "$(sed -n 's/^domain=//p' <<<"$out")"

out=$(resolve single-server-pro '' '' https://panel.example '' '' '')
check "pro derives admin.<panel host>" "admin.panel.example" "$(sed -n 's/^admin=//p' <<<"$out")"
check "a full https panel-url is kept" "https://panel.example" "$(sed -n 's/^panelurl=//p' <<<"$out")"

out=$(resolve multi-server-business '' v2.0.0 panel.me '' '' '')
check "an explicit tag is kept" "v2.0.0" "$(sed -n 's/^tag=//p' <<<"$out")"
check "the label is image:tag" "ghcr.io/panelalpha/multi-server-business:v2.0.0" "$(sed -n 's/^label=//p' <<<"$out")"
check "multi-server-business is paid (gets admin)" "admin.panel.me" "$(sed -n 's/^admin=//p' <<<"$out")"

out=$(resolve single-server-pro '' '' https://panel.example '' '' '-')
check "--no-admin-host wins over a paid edition" "" "$(sed -n 's/^admin=//p' <<<"$out")"

out=$(resolve single-server-business '' '' https://panel.example '' '' admin.custom.example)
check "an explicit --admin-host is kept" "admin.custom.example" "$(sed -n 's/^admin=//p' <<<"$out")"

out=$(resolve '' ghcr.io/acme/panel '' https://panel.example '' '' '')
check "--image without --edition uses the given image" "ghcr.io/acme/panel" "$(sed -n 's/^image=//p' <<<"$out")"
check "--image without --edition gets no admin host" "" "$(sed -n 's/^admin=//p' <<<"$out")"

out=$(resolve single-server-pro '' '' '' '' '' '')
check "no panel url is refused" "exit:1" "$out"
out=$(resolve not-an-edition '' '' http://p.test '' '' '')
check "an unknown edition is refused" "exit:1" "$out"
out=$(resolve single-server-pro '' '' '' engine-domain.example '' '')
check "panel-url falls back to --domain" "https://engine-domain.example" "$(sed -n 's/^panelurl=//p' <<<"$out")"

echo
echo "build_panel_env_args:"
# The worker adds APP_URL, PANELALPHA_SELF_PROJECT and the trusted proxies, and
# the Hub pair, without clobbering a key the caller already set.
env_args() {
    (
        DEPLOY_ENV_VARS=("$@")
        PANEL_URL='https://panel.example'
        PANEL_TRUSTED_PROXIES="$TN_PRIVATE_10_CIDR"
        PANEL_HUB_CODE="${HUBCODE:-}" PANEL_HUB_EMAIL="${HUBEMAIL:-}"
        build_panel_env_args
        printf '%s\n' "${PANEL_ENV_ARGS[@]}"
    )
}

out=$(env_args 'PANELALPHA_USER_EMAIL=a@b.c' 'PANELALPHA_USER_PASSWORD=p#1')
check "keeps the caller's first-admin email" "1" "$(grep -c '^--env-var=PANELALPHA_USER_EMAIL=a@b.c$' <<<"$out")"
check "keeps the caller's first-admin password" "1" "$(grep -c '^--env-var=PANELALPHA_USER_PASSWORD=p#1$' <<<"$out")"
check "adds APP_URL from the panel url" "1" "$(grep -c '^--env-var=APP_URL=https://panel.example$' <<<"$out")"
check "adds PANELALPHA_SELF_PROJECT=true" "1" "$(grep -c '^--env-var=PANELALPHA_SELF_PROJECT=true$' <<<"$out")"
check "adds the trusted front proxies" "1" "$(grep -c "^--env-var=TRUSTED_FRONT_PROXIES=${TN_PRIVATE_10_CIDR}\$" <<<"$out")"

out=$(env_args 'APP_URL=https://caller.example' 'PANELALPHA_SELF_PROJECT=false')
check "does not override a caller-set APP_URL" "0" "$(grep -c '^--env-var=APP_URL=https://panel.example$' <<<"$out")"
check "keeps the caller's APP_URL" "1" "$(grep -c '^--env-var=APP_URL=https://caller.example$' <<<"$out")"
check "does not add a second PANELALPHA_SELF_PROJECT" "1" "$(grep -c '^--env-var=PANELALPHA_SELF_PROJECT=' <<<"$out")"

out=$(HUBCODE='ABC-123' HUBEMAIL='owner@acme.com' env_args)
check "adds the Hub install code when given" "1" "$(grep -c '^--env-var=PANELALPHA_HUB_CODE=ABC-123$' <<<"$out")"
check "adds the Hub account email when given" "1" "$(grep -c '^--env-var=PANELALPHA_USER_EMAIL=owner@acme.com$' <<<"$out")"
out=$(env_args)
check "no Hub pair without a code" "0" "$(grep -c '^--env-var=PANELALPHA_HUB_CODE=' <<<"$out")"

echo
echo "build_panel_compose_archive:"
DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='develop' \
    build_panel_compose_archive "$W/arc.tar.gz"
tar -xzf "$W/arc.tar.gz" -C "$W"
compose="$W/docker-compose.yml"
check "the archive carries a docker-compose.yml" "yes" "$([ -f "$compose" ] && echo yes || echo no)"
check "it references the edition image:tag" "1" "$(grep -c 'image: ghcr.io/panelalpha/single-server-pro:develop' "$compose")"
check "it exposes port 80" "1" "$(grep -cE '^\s*- "80"' "$compose")"
check "it keeps state on the /app/data volume" "1" "$(grep -c ':/app/data' "$compose")"
# docker compose must accept it.
if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    check "docker compose parses it" "0" "$(docker compose -f "$compose" config >/dev/null 2>&1; echo $?)"
else
    printf '  skip  docker compose parse (docker not available)\n'
fi

echo
echo "deploy_retry_command / panel_awaits_setup:"
out=$(
    DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='develop' \
        DEPLOY_EDITION='single-server-pro' PANEL_URL='https://panel.example' \
        DEPLOY_REPO='' DEPLOY_FULL_PRIVILEGES=1 deploy_retry_command
)
check "retry command re-runs the edition installer" \
    "installer.sh --edition single-server-pro --image ghcr.io/panelalpha/single-server-pro --image-tag develop --panel-url https://panel.example" \
    "$out"
rc=0
(DEPLOY_IMAGE='x' DEPLOY_FULL_PRIVILEGES=1 DEPLOY_UPDATED=0 DEPLOY_FAILED=0 panel_awaits_setup) || rc=$?
check "the engine-hosted panel does not wait on the setup wizard" "1" "$rc"
rc=0
(DEPLOY_IMAGE='' DEPLOY_FULL_PRIVILEGES=1 DEPLOY_UPDATED=0 DEPLOY_FAILED=0 panel_awaits_setup) || rc=$?
check "a --repo full-privileges panel still awaits its wizard" "0" "$rc"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
