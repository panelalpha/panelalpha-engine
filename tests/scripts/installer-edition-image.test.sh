#!/bin/bash
#
# installer.sh's edition image source (the engine-hosted PanelAlpha panel):
# resolve_edition_source maps --edition to its image and settles the panel URL,
# main domain and Admin Area hostname -- none of which is required, so with no
# --panel-url it leaves them for deploy time (the engine allocates the domain)
# and never touches the engine's own DOMAIN; build_panel_env_args assembles the
# project's env without clobbering what the caller passed, and omits APP_URL
# when the panel URL is not known so a re-run keeps the stored one;
# build_panel_compose_archive writes the one-service compose that runs the image.
#
#   bash tests/scripts/installer-edition-image.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# Pull just the functions under test out of installer.sh (its top level runs an
# install), the same way the other installer-*.test.sh files do.
for fn in resolve_edition_source panel_has_env panel_has_first_admin \
    build_panel_env_args build_panel_compose_archive deploy_retry_command \
    panel_awaits_setup panel_domain_tunneled panel_admin_url panel_setup_url \
    ensure_panel_admin_domain https_ports_list https_ports_main \
    ensure_panel_admin_port; do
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
# globals the parser would have set: edition image tag panelurl domain host
# admin [adminport].
resolve() {
    (
        DEPLOY_EDITION="$1" DEPLOY_IMAGE="$2" DEPLOY_IMAGE_TAG="$3"
        PANEL_URL="$4" DOMAIN="$5" PANELALPHA_HOST="$6" PANEL_ADMIN_HOST="$7"
        PANEL_ADMIN_PORT="${8:-}" PANEL_ADMIN_PORT_DEFAULT=8443
        DEPLOY_REPO='' DEPLOY_FULL_PRIVILEGES=0 PANEL_EDITION_PAID=0 PANEL_HOST=''
        PANEL_DOMAIN='' PANEL_NO_ADMIN=0 DEPLOY_TARGET_LABEL=''
        if resolve_edition_source 2>/dev/null; then
            printf 'image=%s\ntag=%s\nlabel=%s\nfullpriv=%s\npanelurl=%s\ndomain=%s\npaneldomain=%s\nadmin=%s\nnoadmin=%s\nadminport=%s\n' \
                "$DEPLOY_IMAGE" "$DEPLOY_IMAGE_TAG" "$DEPLOY_TARGET_LABEL" \
                "$DEPLOY_FULL_PRIVILEGES" "$PANEL_URL" "$DOMAIN" "$PANEL_DOMAIN" \
                "$PANEL_ADMIN_HOST" "$PANEL_NO_ADMIN" "$PANEL_ADMIN_PORT"
        else
            printf 'exit:1\n'
        fi
    )
}
field() { sed -n "s/^$1=//p" <<<"$2"; }

echo "resolve_edition_source:"
out=$(resolve single-server-community '' '' p.test '' '' '')
check "community maps to its public image" "ghcr.io/panelalpha/single-server-community" "$(field image "$out")"
check "default tag is develop" "develop" "$(field tag "$out")"
check "image mode implies full privileges" "1" "$(field fullpriv "$out")"
check "community gets no Admin Area host" "" "$(field admin "$out")"
check "community gets no Admin Area port" "" "$(field adminport "$out")"
check "a bare panel-url becomes https" "https://p.test" "$(field panelurl "$out")"
check "the panel host becomes the project's main domain" "p.test" "$(field paneldomain "$out")"
check "a bare panel-url leaves the engine DOMAIN untouched" "" "$(field domain "$out")"

out=$(resolve single-server-pro '' '' https://panel.example '' '' '')
check "pro gets the 1.X Admin Area port" "8443" "$(field adminport "$out")"
check "pro derives no admin.<panel host>" "" "$(field admin "$out")"
check "a full https panel-url is kept" "https://panel.example" "$(field panelurl "$out")"
check "the engine DOMAIN is still untouched by --panel-url" "" "$(field domain "$out")"

out=$(resolve multi-server-business '' v2.0.0 panel.me '' '' '')
check "an explicit tag is kept" "v2.0.0" "$(field tag "$out")"
check "the label is image:tag" "ghcr.io/panelalpha/multi-server-business:v2.0.0" "$(field label "$out")"
check "multi-server-business is paid (gets the admin port)" "8443" "$(field adminport "$out")"

out=$(resolve single-server-pro '' '' https://panel.example '' '' '-')
check "--no-admin-host wins over a paid edition" "" "$(field admin "$out")"
check "--no-admin-host records the suppression" "1" "$(field noadmin "$out")"
check "--no-admin-host closes the admin port too" "" "$(field adminport "$out")"

out=$(resolve single-server-pro '' '' https://panel.example '' '' '' 9443)
check "--admin-port changes the port" "9443" "$(field adminport "$out")"
out=$(resolve single-server-pro '' '' https://panel.example '' '' '' '-')
check "--no-admin-port leaves no port" "" "$(field adminport "$out")"
check "--no-admin-port keeps the edition accepted" "https://panel.example" "$(field panelurl "$out")"
out=$(resolve single-server-pro '' '' https://panel.example '' '' '' 443)
check "--admin-port 443 is refused" "exit:1" "$out"
out=$(resolve single-server-pro '' '' https://panel.example '' '' '' abc)
check "a non-numeric --admin-port is refused" "exit:1" "$out"

out=$(resolve single-server-business '' '' https://panel.example '' '' admin.custom.example)
check "an explicit --admin-host is kept" "admin.custom.example" "$(field admin "$out")"
check "an explicit --admin-host keeps the admin port" "8443" "$(field adminport "$out")"

out=$(resolve '' ghcr.io/acme/panel '' https://panel.example '' '' '')
check "--image without --edition uses the given image" "ghcr.io/acme/panel" "$(field image "$out")"
check "--image without --edition gets no admin host" "" "$(field admin "$out")"

# No --panel-url / --domain is now accepted: the URL, main domain and Admin Area
# host are deferred to deploy time, where the engine allocates the domain.
out=$(resolve single-server-pro '' '' '' '' '' '')
check "no panel url is accepted (not refused)" "" "$(field panelurl "$out")"
check "no panel url defers the main domain" "" "$(field paneldomain "$out")"
check "no panel url derives no admin host" "" "$(field admin "$out")"
check "no panel url still sets the admin port" "8443" "$(field adminport "$out")"
check "no panel url leaves the engine DOMAIN empty" "" "$(field domain "$out")"
check "no panel url does not suppress the admin host" "0" "$(field noadmin "$out")"

out=$(resolve single-server-community '' '' '' '' '' '')
check "community with no panel url is accepted too" "ghcr.io/panelalpha/single-server-community" "$(field image "$out")"

out=$(resolve not-an-edition '' '' http://p.test '' '' '')
check "an unknown edition is refused" "exit:1" "$out"
out=$(resolve single-server-pro '' '' '' engine-domain.example '' '')
check "panel-url falls back to --domain" "https://engine-domain.example" "$(field panelurl "$out")"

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

# No panel URL known (a re-run whose domain could not be read back): APP_URL is
# omitted so the deploy keeps the panel's stored one rather than blanking it.
env_args_nourl() {
    (
        DEPLOY_ENV_VARS=("$@")
        PANEL_URL=''
        PANEL_TRUSTED_PROXIES="$TN_PRIVATE_10_CIDR"
        PANEL_HUB_CODE='' PANEL_HUB_EMAIL=''
        build_panel_env_args
        printf '%s\n' "${PANEL_ENV_ARGS[@]+"${PANEL_ENV_ARGS[@]}"}"
    )
}
out=$(env_args_nourl)
check "omits APP_URL when the panel url is unknown" "0" "$(grep -c '^--env-var=APP_URL=' <<<"$out")"
check "still adds PANELALPHA_SELF_PROJECT without a url" "1" "$(grep -c '^--env-var=PANELALPHA_SELF_PROJECT=true$' <<<"$out")"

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
echo "deploy_retry_command:"
out=$(
    DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='develop' \
        DEPLOY_EDITION='single-server-pro' PANEL_URL='https://panel.example' \
        DEPLOY_REPO='' DEPLOY_FULL_PRIVILEGES=1 deploy_retry_command
)
check "retry command re-runs the edition installer" \
    "installer.sh --edition single-server-pro --image ghcr.io/panelalpha/single-server-pro --image-tag develop --panel-url https://panel.example" \
    "$out"
out=$(
    DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='develop' \
        DEPLOY_EDITION='single-server-pro' PANEL_URL='' \
        DEPLOY_REPO='' DEPLOY_FULL_PRIVILEGES=1 deploy_retry_command
)
check "retry omits --panel-url when none was given" \
    "installer.sh --edition single-server-pro --image ghcr.io/panelalpha/single-server-pro --image-tag develop" \
    "$out"

echo
echo "panel_awaits_setup:"
awaits() { # awaits <image> <updated> <failed> [env-var...]; prints the exit code
    local image="$1" updated="$2" failed="$3"
    shift 3
    local rc=0
    (
        DEPLOY_IMAGE="$image" DEPLOY_FULL_PRIVILEGES=1
        DEPLOY_UPDATED="$updated" DEPLOY_FAILED="$failed"
        PANEL_HUB_CODE="${HUBCODE:-}" DEPLOY_ENV_VARS=("$@")
        panel_awaits_setup
    ) || rc=$?
    printf '%s' "$rc"
}
check "an engine-hosted panel with no first admin waits on the wizard" "0" \
    "$(awaits x 0 0)"
check "a first-admin password means it does not wait" "1" \
    "$(awaits x 0 0 'PANELALPHA_USER_EMAIL=a@b.c' 'PANELALPHA_USER_PASSWORD=p#1')"
check "a Hub-paired panel does not wait" "1" \
    "$(HUBCODE='ABC-123' awaits x 0 0)"
check "an updated engine-hosted panel waits on nothing" "1" \
    "$(awaits x 1 0)"
check "a failed deploy waits on nothing" "1" \
    "$(awaits x 0 1)"
check "a --repo full-privileges panel still awaits its wizard" "0" \
    "$(awaits '' 0 0)"

echo
echo "Admin Area and setup-wizard addresses:"
out=$(PANEL_ADMIN_PORT_OPEN=1 PANEL_ADMIN_PORT=8443 PANEL_DOMAIN='panel.example' \
    PANEL_ADMIN_HOST='admin.panel.example' PANEL_URL='https://panel.example' panel_admin_url)
check "the Admin Area is on its open port of the panel host" "https://panel.example:8443/" "$out"
out=$(PANEL_ADMIN_PORT_OPEN=0 PANEL_ADMIN_HOST='admin.panel.example' PANEL_URL='https://panel.example' panel_admin_url)
check "else on its own host when there is one" "https://admin.panel.example/" "$out"
out=$(PANEL_ADMIN_PORT_OPEN=0 PANEL_ADMIN_HOST='' PANEL_URL='https://panel-3bff.panelalpha.online/' panel_admin_url)
check "without one it is /admin/ under the panel URL" "https://panel-3bff.panelalpha.online/admin/" "$out"
out=$(DEPLOY_IMAGE=x PANEL_EDITION_PAID=1 PANEL_ADMIN_PORT_OPEN=0 PANEL_ADMIN_HOST='' PANEL_URL='https://p.test' \
    DEPLOY_PROJECT_URL='https://p.test' panel_setup_url)
check "a paid edition's wizard is in the Admin Area" "https://p.test/admin/" "$out"
out=$(DEPLOY_IMAGE=x PANEL_EDITION_PAID=0 PANEL_ADMIN_HOST='' PANEL_URL='https://p.test' \
    DEPLOY_PROJECT_URL='https://p.test' panel_setup_url)
check "Community's first-run setup is on the panel itself" "https://p.test" "$out"

echo
echo "ensure_panel_admin_port:"
# A fake engine CLI: domain:list prints the panel row (TUNNEL is its Tunnels
# cell); project:domain:https-ports prints PORTS, and logs a change.
admin_port() { # admin_port <tunnel cell> <current ports> [admin port]; prints open flag + url + change
    (
        TUNNEL="$1" PORTS="$2"
        core_artisan() {
            case "$1" in
            domain:list)
                printf '+---+\n| Project | Domain | Aliases | Tunnels | Created |\n+---+\n'
                printf '| panel | panel.example | | %s | 2026-12-04 |\n+---+\n' "$TUNNEL"
                ;;
            project:domain:https-ports)
                case "$*" in
                *--ports=*) echo "set:${4#--ports=} ${5}" >>"$W/changed" ;;
                *) echo "panel.example answers HTTPS on ${PORTS}; its main port is 443." ;;
                esac
                ;;
            esac
        }
        echo_info() { :; }
        echo_warning() { :; }
        : >"$W/changed"
        PANEL_PROJECT=panel PANEL_DOMAIN='panel.example' PANEL_URL='https://panel.example'
        PANEL_ADMIN_HOST='' PANEL_ADMIN_PORT="${3-8443}"
        ensure_panel_admin_port
        printf 'open=%s %s %s' "$PANEL_ADMIN_PORT_OPEN" "$(panel_admin_url)" "$(cat "$W/changed")"
    )
}
check "a direct panel domain gets 8443 next to 443" \
    "open=1 https://panel.example:8443/ set:443,8443 --main=443" "$(admin_port '' '443')"
check "a domain already on 8443 is left alone" \
    "open=1 https://panel.example:8443/ " "$(admin_port '' '443, 8443')"
check "a tunnelled panel domain keeps the Admin Area at /admin/" \
    "open=0 https://panel.example/admin/ " "$(admin_port 'panel.example (panelalpha)' '443')"
check "no admin port changes nothing" \
    "open=0 https://panel.example/admin/ " "$(admin_port '' '443' '')"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
