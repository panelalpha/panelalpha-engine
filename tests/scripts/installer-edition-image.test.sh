#!/bin/bash
#
# installer.sh's edition image source (the engine-hosted PanelAlpha panel):
# resolve_edition_source maps --edition to its image and settles the panel URL,
# main domain and Admin Area hostname -- none of which is required, so with no
# --panel-url it leaves them for deploy time (the panel then has no domain and
# answers on this host's address) and never touches the engine's own DOMAIN; build_panel_env_args assembles the
# project's env without clobbering what the caller passed, and omits APP_URL
# when the panel URL is not known so a re-run keeps the stored one;
# build_panel_compose_archive writes the one-service compose that runs the image.
#
#   bash tests/scripts/installer-edition-image.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"
ADDRESS=$(tn_host PUBLIC 7)

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# Pull just the functions under test out of installer.sh (its top level runs an
# install), the same way the other installer-*.test.sh files do.
for fn in ghcr_tags latest_panel_release_tag resolve_edition_source panel_has_env panel_has_first_admin \
    build_panel_env_args build_panel_compose_archive deploy_retry_command url_host \
    panel_awaits_setup panel_admin_url panel_setup_url panel_env_value panel_setup_needs_token panel_setup_token random_alnum \
    ensure_panel_admin_domain https_ports_list https_ports_main env_core_set \
    panel_drop_admin_https_port ensure_panel_host_routing is_ip_address core_sees_env_or_restart; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
grep '^PANEL_IMAGE_TAG_DEFAULT=' "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
# shellcheck source=/dev/null
source "$W/funcs.sh"

# GHCR stand-in: no network in the tests. GHCR_TAGS holds the pages of the tag list, "|" between pages; an empty
# GHCR_TAGS fails like an offline host. Each request is logged to $W/curl.
GHCR_TAGS=''
curl() {
    local out='' url='' auth='' page
    while [ $# -gt 0 ]; do
        case "$1" in
        -D) out="$2"; shift ;;
        -H) auth="$2"; shift ;;
        --max-time) shift ;;
        -*) ;;
        *) url="$1" ;;
        esac
        shift
    done
    printf '%s %s\n' "$url" "$auth" >>"$W/curl"
    [ -n "$GHCR_TAGS" ] || return 7
    case "$url" in
    https://ghcr.io/token\?scope=repository:*:pull) printf '{"token":"anon"}' ;;
    https://ghcr.io/v2/*/tags/list*)
        [ "$auth" = 'Authorization: Bearer anon' ] || return 22
        page=1
        case "$url" in *last=p*) page="${url##*last=p}" ;; esac
        local IFS='|' pages
        read -ra pages <<<"$GHCR_TAGS"
        : >"$out"
        if [ "$page" -lt "${#pages[@]}" ]; then
            local path="${url#https://ghcr.io}"
            printf 'link: <%s?n=1000&last=p%s>; rel="next"\r\n' "${path%%\?*}" "$((page + 1))" >"$out"
        fi
        printf '{"name":"x","tags":[%s]}' "${pages[$((page - 1))]}"
        ;;
    *) return 22 ;;
    esac
}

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
        PANEL_DOMAIN='' PANEL_NO_ADMIN=0 DEPLOY_TARGET_LABEL='' PANEL_IMAGE_TAG_AUTO=0 PANEL_LICENSE_KEY="${PANEL_LICENSE_KEY:-}"
        if resolve_edition_source >"$W/said" 2>/dev/null; then
            cat "$W/said"
            printf 'image=%s\ntag=%s\nlabel=%s\nauto=%s\nfullpriv=%s\npanelurl=%s\ndomain=%s\npaneldomain=%s\nadmin=%s\nnoadmin=%s\nadminport=%s\n' \
                "$DEPLOY_IMAGE" "$DEPLOY_IMAGE_TAG" "$DEPLOY_TARGET_LABEL" "$PANEL_IMAGE_TAG_AUTO" \
                "$DEPLOY_FULL_PRIVILEGES" "$PANEL_URL" "$DOMAIN" "$PANEL_DOMAIN" \
                "$PANEL_ADMIN_HOST" "$PANEL_NO_ADMIN" "$PANEL_ADMIN_PORT"
        else
            printf 'exit:1\n'
        fi
    )
}
field() { sed -n "s/^$1=//p" <<<"$2"; }

echo "latest_panel_release_tag:"
: >"$W/curl"
out=$(GHCR_TAGS='"develop","v2.0.0-beta","v2.0.0","v2.0.1-20261220","v2.0.1","v2.0.2-beta","e2e"' latest_panel_release_tag panelalpha/single-server-community)
check "the newest stable release wins over betas, dated and develop tags" "v2.0.1" "$out"
check "it asks for an anonymous pull token of that repository" "1" "$(grep -c '^https://ghcr.io/token?scope=repository:panelalpha/single-server-community:pull ' "$W/curl")"
out=$(GHCR_TAGS='"v2.0.9","develop"|"v2.0.10","v2.1.0-beta"|"v1.9.0"' latest_panel_release_tag panelalpha/single-server-community)
check "it follows the pages and compares versions as numbers" "v2.0.10" "$out"
out=$(GHCR_TAGS='"develop","v2.0.0-beta"' latest_panel_release_tag panelalpha/single-server-community || echo failed)
check "no stable release is a failed lookup" "failed" "$out"
out=$(latest_panel_release_tag panelalpha/single-server-community || echo failed)
check "an unreachable registry is a failed lookup" "failed" "$out"

echo
echo "resolve_edition_source:"
check "the default panel tag is a release tag" "yes" "$([[ "$PANEL_IMAGE_TAG_DEFAULT" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] && echo yes)"
out=$(resolve single-server-community '' '' p.test '' '' '')
check "community releases come from its edition's image" "ghcr.io/panelalpha/single-server-community" "$(field image "$out")"
check "default tag is the panel release" "$PANEL_IMAGE_TAG_DEFAULT" "$(field tag "$out")"
check "image mode implies full privileges" "1" "$(field fullpriv "$out")"
check "community gets no Admin Area host" "" "$(field admin "$out")"
check "community gets no Admin Area port" "" "$(field adminport "$out")"
check "a bare panel-url becomes https" "https://p.test" "$(field panelurl "$out")"
check "the panel host becomes the project's main domain" "p.test" "$(field paneldomain "$out")"
check "a bare panel-url leaves the engine DOMAIN untouched" "" "$(field domain "$out")"

: >"$W/curl"
out=$(GHCR_TAGS='"develop","v2.0.0","v2.0.1"|"v2.0.2"' resolve single-server-community '' '' p.test '' '' '')
check "community's default is the newest Community release" "ghcr.io/panelalpha/single-server-community:v2.0.2" "$(field label "$out")"
check "  looked up on the Community edition's image" "2" "$(grep -c '^https://ghcr.io/v2/panelalpha/single-server-community/tags/list' "$W/curl")"
check "  never on the old Community image" "0" "$(grep -c 'panelalpha/panel[/:]' "$W/curl" || true)"
check "  and says where the tag came from" "Panel image tag: v2.0.2 (the newest release of ghcr.io/panelalpha/single-server-community)" "$(head -n 1 <<<"$out")"
check "  a tag read from GHCR" "1" "$(field auto "$out")"
out=$(resolve single-server-community '' v2.0.1 p.test '' '' '')
check "an explicit Community release tag keeps the edition's image" "ghcr.io/panelalpha/single-server-community:v2.0.1" "$(field label "$out")"
out=$(resolve single-server-community '' '' p.test '' '' '')
check "a failed Community lookup falls back to the installer's default" "ghcr.io/panelalpha/single-server-community:$PANEL_IMAGE_TAG_DEFAULT" "$(field label "$out")"
check "  and names the edition's image" \
    "Panel image tag: $PANEL_IMAGE_TAG_DEFAULT (this installer's default: the releases on ghcr.io/panelalpha/single-server-community could not be read)" \
    "$(head -n 1 <<<"$out")"
check "  a tag the installer fell back to" "2" "$(field auto "$out")"
out=$(GHCR_TAGS='"develop","v2.0.3"' resolve single-server-pro '' '' p.test '' '' '')
check "pro's default is its own newest release" "ghcr.io/panelalpha/single-server-pro:v2.0.3" "$(field label "$out")"
out=$(resolve single-server-pro '' '' p.test '' '' '')
check "a failed lookup falls back to the installer's default" "ghcr.io/panelalpha/single-server-pro:$PANEL_IMAGE_TAG_DEFAULT" "$(field label "$out")"
check "  and says so" "1" "$(grep -c "^Panel image tag: $PANEL_IMAGE_TAG_DEFAULT (this installer's default" <<<"$out")"
: >"$W/curl"
out=$(GHCR_TAGS='"v2.0.9"' resolve single-server-pro '' v2.0.0 p.test '' '' '')
check "an explicit --image-tag wins" "ghcr.io/panelalpha/single-server-pro:v2.0.0" "$(field label "$out")"
check "  and GHCR is not asked" "" "$(cat "$W/curl")"
out=$(GHCR_TAGS='"v2.0.9"' resolve '' ghcr.io/acme/panel '' p.test '' '' '')
check "--image without a tag is not looked up" "ghcr.io/acme/panel:$PANEL_IMAGE_TAG_DEFAULT" "$(field label "$out")"

out=$(resolve single-server-community '' develop p.test '' '' '')
check "community develop keeps the development image" "ghcr.io/panelalpha/single-server-community:develop" "$(field label "$out")"
out=$(resolve single-server-community '' e2e p.test '' '' '')
check "community e2e keeps the development image" "ghcr.io/panelalpha/single-server-community:e2e" "$(field label "$out")"
out=$(resolve single-server-community registry.example.test/pa/single-server-community v2.0.0 p.test '' '' '')
check "an explicit --image wins over the Community edition's image" "registry.example.test/pa/single-server-community:v2.0.0" "$(field label "$out")"

out=$(resolve single-server-pro '' '' https://panel.example '' '' '')
check "pro pulls its release by default" "ghcr.io/panelalpha/single-server-pro:$PANEL_IMAGE_TAG_DEFAULT" "$(field label "$out")"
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
out=$(resolve single-server-pro '' '' https://panel.example '' '' '' 80)
check "--admin-port 80 is refused" "exit:1" "$out"
out=$(resolve single-server-pro '' '' https://panel.example '' '' '' abc)
check "a non-numeric --admin-port is refused" "exit:1" "$out"

out=$(resolve single-server-business '' '' https://panel.example '' '' admin.custom.example)
check "an explicit --admin-host is kept" "admin.custom.example" "$(field admin "$out")"
check "an explicit --admin-host keeps the admin port" "8443" "$(field adminport "$out")"

out=$(resolve '' ghcr.io/acme/panel '' https://panel.example '' '' '')
check "--image without --edition uses the given image" "ghcr.io/acme/panel" "$(field image "$out")"
check "--image without --edition gets no admin host" "" "$(field admin "$out")"

# An address in --panel-url (or --hostname) is the panel's URL, not a
# domain of its project: the create refused it ("The domain format is invalid")
# and left an engine with no panel. The project has no domain then.
out=$(resolve single-server-community '' '' "https://$ADDRESS" '' '' '')
check "an address panel-url is kept as the URL" "https://$ADDRESS" "$(field panelurl "$out")"
check "an address panel-url gives the project no main domain" "" "$(field paneldomain "$out")"
out=$(resolve single-server-community '' '' '' '' "$ADDRESS" '')
check "an address --hostname gives the project no main domain" "" "$(field paneldomain "$out")"
out=$(resolve single-server-community '' '' 'https://[2001:db8::1]' '' '' '')
check "an IPv6 panel-url gives the project no main domain" "" "$(field paneldomain "$out")"

# No --panel-url / --domain is accepted: the URL, main domain and Admin Area
# host are deferred to deploy time, where the panel gets this host's address.
out=$(resolve single-server-pro '' '' '' '' '' '')
check "no panel url is accepted (not refused)" "" "$(field panelurl "$out")"
check "no panel url defers the main domain" "" "$(field paneldomain "$out")"
check "no panel url derives no admin host" "" "$(field admin "$out")"
check "no panel url still sets the admin port" "8443" "$(field adminport "$out")"
check "no panel url leaves the engine DOMAIN empty" "" "$(field domain "$out")"
check "no panel url does not suppress the admin host" "0" "$(field noadmin "$out")"

out=$(resolve single-server-community '' '' '' '' '' '')
check "community with no panel url is accepted too" "ghcr.io/panelalpha/single-server-community" "$(field image "$out")"

echo
echo "deploy_panel_image with no panel domain:"
# The panel is served on this host's address: a core that knows --no-domain
# creates it with none, and no allocated name is adopted as its URL.
create=$(sed -n '/^deploy_panel_image() {/,/^}$/p' "$SCRIPT_DIR/installer.sh")
check "a core that knows it is asked for no domain" "1" \
    "$(grep -A3 'elif core_create_takes_no_domain; then' <<<"$create" | grep -c 'create_args+=(--no-domain)')"
check "  --domain only when the panel URL names one" "1" "$(grep -c 'create_args+=("--domain=${PANEL_DOMAIN}")' <<<"$create")"
check "  with no domain nothing allocated is adopted" "1" \
    "$(grep -A3 'if \[ -z "$PANEL_URL" \] && \[ "$no_domain" = 1 \]; then' <<<"$create" | grep -c 'settings:get default_ipv4')"
check "  an older core still adopts the name it allocated" "1" \
    "$(grep -A4 'elif \[ -z "$PANEL_URL" \]; then' <<<"$create" | grep -c 'panel_adopt_domain')"
check "  and is still kept off panelalpha.online" "1" "$(grep -c 'core_create_takes_tunnel && create_args+=(--tunnel=none)' <<<"$create")"
check "an update withdraws a generated name before the deploy" "yes" \
    "$(awk '/panel_withdraw_generated_domain/ { w = NR } /core_artisan "\$\{deploy_args\[@\]\}"/ { d = NR } END { print (w && d && w < d) ? "yes" : "no" }' <<<"$create")"
check "the probe asks project:create for --no-domain" "1" \
    "$(sed -n '/^core_create_takes_no_domain() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" | grep -c "grep -q -- '--no-domain'")"

# The create's own output: with --no-domain the JSON carries no domain.
core_artisan() {
    printf '%s\n' "$*" >>"$W/artisan"
    case "$1" in
    settings:get) [ "$2" = default_ipv4 ] && printf '%s\n' "$ADDRESS" ;;
    esac
}
fresh() {
    (
        for fn in deploy_panel_image json_field panel_adopt_domain; do
            sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh"
        done >"$W/deploy.sh"
        # shellcheck source=/dev/null
        source "$W/deploy.sh"
        check_panel_url_host() { :; }
        panel_default_url() { :; }
        panel_resolve_existing_url() { :; }
        build_panel_compose_archive() { :; }
        panel_project_exists() { return 1; }
        core_create_takes_no_domain() { [ "$NEW_CORE" = 1 ]; }
        core_create_takes_tunnel() { return 0; }
        mkdir() { :; }
        build_panel_env_args() { PANEL_ENV_ARGS=(); }
        panel_health_problem() { :; }
        ensure_panel_url_domain() { :; }
        ensure_panel_admin_domain() { :; }
        ensure_panel_host_routing() { :; }
        keep_panel_1x_certificate() { :; }
        ensure_panel_url_certificate() { :; }
        tee() { cat >/dev/null; }
        rm() { :; }
        deploy_warning_of() { :; }
        echo_warning() { :; }
        PANEL_PROJECT=panel PANEL_URL='' PANEL_DOMAIN='' PANEL_HOST='' INSTALL_EMAIL='' DEPLOY_TARGET_LABEL=x
        deploy_panel_image
        printf 'url=%s\ndomain=%s\n' "$PANEL_URL" "$PANEL_DOMAIN"
    )
}
: >"$W/artisan"
out=$(NEW_CORE=1 fresh)
check "a new core creates the panel with --no-domain" "1" "$(grep -c '^project:create .*--no-domain' "$W/artisan")"
check "  and no --tunnel" "0" "$(grep -c '^project:create .*--tunnel' "$W/artisan" || true)"
check "  its URL is the engine's address when none was read" "https://$ADDRESS" "$(field url "$out")"
check "  and it adopts no domain" "" "$(field domain "$out")"
: >"$W/artisan"
out=$(NEW_CORE=0 fresh)
check "an older core creates it without --no-domain" "0" "$(grep -c '^project:create .*--no-domain' "$W/artisan" || true)"
check "  on this host's own name" "1" "$(grep -c '^project:create .*--tunnel=none' "$W/artisan")"
check "  and the engine's address is not asked" "0" "$(grep -c '^settings:get' "$W/artisan" || true)"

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
out=$(
    DEPLOY_IMAGE='ghcr.io/panelalpha/single-server-pro' DEPLOY_IMAGE_TAG='develop' \
        DEPLOY_EDITION='single-server-pro' PANEL_URL='https://panel.example' \
        PANEL_LICENSE_KEY='7035796c-8895-45c0-bd4b-86edeef7ba7f' \
        DEPLOY_REPO='' DEPLOY_FULL_PRIVILEGES=1 deploy_retry_command
)
check "a retry of an install given --key asks for the key again, without printing it" \
    "installer.sh --edition single-server-pro --image ghcr.io/panelalpha/single-server-pro --image-tag develop --panel-url https://panel.example --key <your licence key>" \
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
out=$(PANEL_ADMIN_PORT_OPEN=1 PANEL_ADMIN_PORT=8443 PANEL_DOMAIN='panel-1.panelalpha.direct' \
    PANEL_ADMIN_HOST='admin.panel.example' PANEL_URL="https://${ADDRESS}" panel_admin_url)
check "the Admin Area is on :8443 of the panel URL's host" "https://${ADDRESS}:8443/" "$out"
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
echo "ensure_panel_host_routing:"
# A fake engine CLI: https-ports prints PORTS for the panel domain and logs a
# change; every other command is logged. .env-core is a temp file.
host_routing() { # host_routing <admin port> <current https ports> [rebuild rc]; prints env + calls + url
    (
        PORTS="$2" RC="${3:-0}"
        core_artisan() {
            case "$1" in
            project:domain:https-ports)
                case "$*" in
                *--ports=*) echo "https-ports ${4#--ports=} ${5}" >>"$W/calls" ;;
                *) echo "panel.example answers HTTPS on ${PORTS}; its main port is 443." ;;
                esac
                ;;
            system:domain:rebuild) echo "rebuild" >>"$W/calls"; return "$RC" ;;
            *) echo "$1" >>"$W/calls" ;;
            esac
        }
        echo_info() { :; }
        echo_warning() { :; }
        core_sees_env_or_restart() { :; }
        : >"$W/calls"
        printf 'APP_URL=https://%s:2011\nAPP_LITE_AA_PORT=9999' "$ADDRESS" >"$W/env-core"
        ENV_CORE_FILE="$W/env-core" PANEL_PROJECT=panel PANEL_DOMAIN='panel.example'
        PANEL_URL="https://${ADDRESS}" PANEL_ADMIN_HOST='' PANEL_ADMIN_PORT="$1" PANEL_ADMIN_PORT_DEFAULT=8443
        ensure_panel_host_routing
        printf 'env:%s\ncalls:%s\nopen=%s url=%s\n' \
            "$(grep '^APP_LITE' "$W/env-core" | tr '\n' ' ')" "$(tr '\n' ' ' <"$W/calls")" \
            "$PANEL_ADMIN_PORT_OPEN" "$(panel_admin_url)"
    )
}
out=$(host_routing 8443 '443')
check "a paid panel turns on the engine's 1.X front" \
    "env:APP_LITE_AA_PORT=8443 APP_LITE_PROXY_ENABLED=1 APP_LITE_PROXY_CA_HOST=panel APP_LITE_PROXY_CA_PORT=80 APP_LITE_PROXY_AA_HOST=panel APP_LITE_PROXY_AA_PORT=80 APP_LITE_CA_PORT= APP_LITE_CA_DOMAIN= APP_LITE_AA_DOMAIN= " \
    "$(sed -n 's/^\(env:.*\)$/\1/p' <<<"$out")"
check "it clears config, restarts the workers, rebuilds the webserver" \
    "calls:optimize:clear queue:restart rebuild " "$(sed -n 's/^\(calls:.*\)$/\1/p' <<<"$out")"
check "the Admin Area is on :8443 of the host address" "open=1 url=https://${ADDRESS}:8443/" "$(tail -n1 <<<"$out")"
out=$(host_routing '' '443')
check "community has no Admin Area port" "APP_LITE_AA_PORT=" "$(grep -o 'APP_LITE_AA_PORT=[0-9]*' <<<"$out")"
check "community's panel is the catch-all too" "APP_LITE_PROXY_ENABLED=1" "$(grep -o 'APP_LITE_PROXY_ENABLED=1' <<<"$out")"
check "community points nowhere for the Admin Area" "open=0 url=https://${ADDRESS}/admin/" "$(tail -n1 <<<"$out")"
out=$(host_routing 8443 '443, 8443')
check "a leftover :8443 on the panel domain is taken off" \
    "calls:https-ports 443 --main=443 optimize:clear queue:restart rebuild " "$(sed -n 's/^\(calls:.*\)$/\1/p' <<<"$out")"
out=$(host_routing 8443 '443' 1)
check "a failed rebuild leaves the Admin Area at /admin/" "open=0 url=https://${ADDRESS}/admin/" "$(tail -n1 <<<"$out")"

# Core reads .env-core through a bind mount: after the file was replaced on disk
# it still reads the old one, which may hold every key but the one just written.
core_view() { # <what core reads> -> the docker calls made
    (
        docker() {
            case "$*" in
            *" exec -T core cat /var/www/html/.env") printf '%s\n' "$CORE_SEES" ;;
            *" restart core") echo restart >>"$W/docker-calls" ;;
            esac
        }
        core_artisan() { :; }
        echo_info() { :; }
        : >"$W/docker-calls"
        printf 'APP_LITE_PROXY_CA_HOST=panel\nAPP_LITE_AA_PORT=8443\n' >"$W/env-core-now"
        CORE_SEES="$1" ENV_CORE_FILE="$W/env-core-now" core_sees_env_or_restart
        tr '\n' ' ' <"$W/docker-calls"
    )
}
check "core reading an old .env-core that lacks the Admin Area port is restarted" "restart " \
    "$(core_view $'APP_LITE_PROXY_CA_HOST=panel\nAPP_LITE_AA_PORT=')"
check "core reading the file on disk is left running" "" \
    "$(core_view $'APP_LITE_PROXY_CA_HOST=panel\nAPP_LITE_AA_PORT=8443')"

f="$W/inode-env"
printf 'A=1\nB=2\n' >"$f"
before=$(stat -c %i "$f")
ENV_CORE_FILE="$f" env_core_set B 3
ENV_CORE_FILE="$f" env_core_set C 4
check "env_core_set edits .env-core in place (core bind-mounts it)" "$before A=1 B=3 C=4" \
    "$(stat -c %i "$f") $(tr '\n' ' ' <"$f" | sed 's/ $//')"

echo
echo "Admin Area URL env:"
aaurl() { # aaurl <admin port> <panel url> [caller env...]
    (
        PANEL_ADMIN_PORT="$1" PANEL_URL="$2" PANEL_ADMIN_PORT_DEFAULT=8443 PANEL_TRUSTED_PROXIES='' PANEL_HUB_CODE=''
        shift 2
        DEPLOY_ENV_VARS=("$@")
        build_panel_env_args
        printf '%s\n' "${PANEL_ENV_ARGS[@]}" | grep '^--env-var=ADMIN_AREA_' || true
    )
}
check "a paid panel is told its Admin Area URL on :8443" "--env-var=ADMIN_AREA_URL=https://${ADDRESS}:8443" \
    "$(aaurl 8443 "https://${ADDRESS}")"
check "another port is passed with its URL" "--env-var=ADMIN_AREA_PORT=9443 --env-var=ADMIN_AREA_URL=https://panel.example:9443" \
    "$(aaurl 9443 https://panel.example/ | tr '\n' ' ' | sed 's/ $//')"
check "no Admin Area port, no URL" "" "$(aaurl '' https://panel.example)"
check "a caller's ADMIN_AREA_URL wins" "--env-var=ADMIN_AREA_URL=https://admin.example" \
    "$(aaurl 8443 https://panel.example ADMIN_AREA_URL=https://admin.example)"

echo
echo "--key:"
out=$(resolve single-server-pro '' '' https://panel.example '' '' '')
check "no key is fine" "https://panel.example" "$(field panelurl "$out")"
out=$(PANEL_LICENSE_KEY='bad key!' resolve single-server-pro '' '' https://panel.example '' '' '')
check "a malformed key is refused" "exit:1" "$out"
out=$(PANEL_LICENSE_KEY='7035796c-8895-45c0-bd4b-86edeef7ba7f' resolve single-server-pro '' '' https://panel.example '' '' '')
check "a well-formed key is accepted" "https://panel.example" "$(field panelurl "$out")"
keyenv() { # keyenv <key> [caller env...]
    (
        PANEL_LICENSE_KEY="$1" PANEL_URL='' PANEL_ADMIN_PORT='' PANEL_TRUSTED_PROXIES='' PANEL_HUB_CODE=''
        shift
        DEPLOY_ENV_VARS=("$@")
        build_panel_env_args
        printf '%s\n' "${PANEL_ENV_ARGS[@]}" | grep '^--env-var=PANELALPHA_LICENSE_KEY' || true
    )
}
check "the key reaches the panel" "--env-var=PANELALPHA_LICENSE_KEY=7035796c-8895-45c0-bd4b-86edeef7ba7f" \
    "$(keyenv 7035796c-8895-45c0-bd4b-86edeef7ba7f)"
check "no key, no env" "" "$(keyenv '')"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
