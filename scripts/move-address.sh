#!/bin/bash
#
# Moves the engine and its panel onto this host's public address when it changed: an EC2 instance with no Elastic IP
# gets a new one on every stop and start. default_ipv4 and default_ipv6, APP_URL, the IP certificate, the webserver
# and the mail config follow, and the panel is redeployed on the new address when it was served on the old one. A
# name the operator gave (cert_domain, a panel URL with a name) stays; only DNS can move it.
#
# Usage: move-address.sh [--if-changed] [--ipv4 ADDRESS] [--panel-project NAME]
#   --if-changed  do nothing when the address is the one the engine has
#   --ipv4        the new address (default: what public-address.sh finds)

set -uo pipefail

SCRIPTS_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)"
ENGINE_DIR="${PANELALPHA_ENGINE_DIR:-$(dirname "$SCRIPTS_DIR")}"
COMPOSE_FILE="${ENGINE_DIR}/docker-compose.yml"
CORE_WAIT_SECONDS="${CORE_WAIT_SECONDS:-600}"
IF_CHANGED=0
NEW_IPV4=''
PANEL_PROJECT=panel
PANEL_EDITIONS='single-server-community single-server-pro single-server-business multi-server-business'

say() {
    printf '>>> %s\n' "$*"
}

warn() {
    printf '>>> %s\n' "$*" >&2
}

fail() {
    printf '>>> move-address.sh: %s\n' "$*" >&2
    exit 1
}

core_artisan() {
    docker compose -f "$COMPOSE_FILE" exec -T core php artisan "$@" 2>/dev/null | tr -d '\r'
}

setting() { # <name>
    core_artisan settings:get "$1" | tail -n 1
}

wait_for_core() {
    local waited=0
    until grep -q 'Test successful' <<<"$(core_artisan system:database:test)"; do
        [ "$waited" -lt "$CORE_WAIT_SECONDS" ] || fail "core did not answer within ${CORE_WAIT_SECONDS}s"
        sleep 5
        waited=$((waited + 5))
    done
}

is_public_ipv4() { # <address>
    # shellcheck source=/dev/null
    (. "${SCRIPTS_DIR}/public-address.sh" && is_ipv4 "$1" && ! is_private_ipv4 "$1")
}

dashed() { # <ipv4>
    printf '%s' "${1//./-}"
}

move_settings() { # <old ipv4> <new ipv4>
    core_artisan settings:set default_ipv4 "$2" >/dev/null || fail "could not set default_ipv4"
    local ipv6
    ipv6=$(bash "${SCRIPTS_DIR}/public-address.sh" --ipv6 || true)
    [ -z "$ipv6" ] || core_artisan settings:set default_ipv6 "$ipv6" >/dev/null || warn "could not set default_ipv6"
    say "default_ipv4: ${1:-none} -> $2${ipv6:+, default_ipv6: ${ipv6}}"
}

# The engine served on its address takes the new one's certificate and URL; one served on a name keeps both.
move_engine_url() { # <old ipv4> <new ipv4>
    local cert_domain
    cert_domain=$(setting cert_domain)
    if [ -n "$cert_domain" ]; then
        say "The engine keeps its name ${cert_domain}; point its DNS at $2"
        is_public_ipv4 "$2" && bash "${SCRIPTS_DIR}/letsencrypt-request-ip-cert.sh" "$2" >/dev/null 2>&1
        return 0
    fi
    if is_public_ipv4 "$2" && bash "${SCRIPTS_DIR}/letsencrypt-request-ip-cert.sh" "$2" --install; then
        return 0
    fi
    warn "No Let's Encrypt certificate for $2; the engine keeps the certificate it had"
    (
        # shellcheck source=/dev/null
        . "${SCRIPTS_DIR}/letsencrypt-lib.sh"
        le_update_app_url "$2" "$1"
    )
}

refresh_services() {
    core_artisan system:webserver:render --reload >/dev/null || warn "could not render the webserver config again"
    core_artisan system:exim:rebuild --networks >/dev/null || warn "could not rebuild the mail config for the new address"
}

panel_inner() {
    docker exec "$PANEL_PROJECT" docker "$@" 2>/dev/null | tr -d '\r'
}

panel_container() {
    panel_inner ps -q --filter label=com.docker.compose.service=panel | head -n 1
}

panel_env_value() { # <container> <key>
    panel_inner inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$1" | sed -n "s/^$2=//p" | head -n 1
}

url_host() { # <url>
    printf '%s' "$1" | sed -E 's#^[a-z]+://##; s#[:/].*$##'
}

# The installer's own panel deploy, as `installer.sh --panel-url` does by hand.
redeploy_panel() { # <image ref> <new url>
    [[ "$1" != *@* ]] || fail "the panel runs $1, pinned by digest; deploy it again with installer.sh --panel-url $2"
    local repository=$1 tag=latest edition args
    if [[ "${1##*/}" == *:* ]]; then
        repository=${1%:*}
        tag=${1##*:}
    fi
    edition=${repository#ghcr.io/panelalpha/}
    if [[ "$repository" == ghcr.io/panelalpha/* ]] && [[ " $PANEL_EDITIONS " == *" $edition "* ]]; then
        args=(--edition "$edition")
    else
        args=(--image "$repository")
    fi
    bash "${SCRIPTS_DIR}/installer.sh" "${args[@]}" --image-tag "$tag" --panel-url "$2" --deploy-only \
        --panel-project "$PANEL_PROJECT" --no-tui
}

move_panel() { # <old ipv4> <new ipv4>
    docker inspect "$PANEL_PROJECT" >/dev/null 2>&1 || return 0
    local id url image
    id=$(panel_container)
    [ -n "$id" ] || {
        warn "The panel ${PANEL_PROJECT} is not running; deploy it again with installer.sh --panel-url https://$2"
        return 0
    }
    url=$(panel_env_value "$id" APP_URL)
    if [ "$(url_host "$url")" != "$1" ]; then
        say "The panel keeps its URL ${url:-unknown}"
        return 0
    fi
    image=$(panel_inner inspect --format '{{.Config.Image}}' "$id" | tail -n 1)
    [ -n "$image" ] || fail "could not read the panel's image"
    say "Moving the panel from ${url} to https://$2"
    redeploy_panel "$image" "https://$2" || fail "the panel could not be deployed on https://$2"
}

report_project_names() { # <old ipv4>
    local stale
    stale=$(core_artisan domain:list | grep -c "$(dashed "$1")\.panelalpha\.direct" || true)
    [ "${stale:-0}" = 0 ] ||
        warn "${stale} domain(s) are still named after the old address ($(dashed "$1").panelalpha.direct) and no longer reach this host"
}

main() {
    while [ $# -gt 0 ]; do
        case "$1" in
        --if-changed) IF_CHANGED=1 ;;
        --ipv4) NEW_IPV4="${2:-}"; shift ;;
        --ipv4=*) NEW_IPV4="${1#*=}" ;;
        --panel-project) PANEL_PROJECT="${2:-}"; shift ;;
        --panel-project=*) PANEL_PROJECT="${1#*=}" ;;
        -h | --help)
            sed -n '/^# Usage/,/^$/{s/^# \{0,1\}//p}' "${BASH_SOURCE[0]}"
            return 0
            ;;
        *) fail "unknown option $1" ;;
        esac
        shift
    done
    [ "$(id -u)" = 0 ] || fail "run as root"
    [ -f "$COMPOSE_FILE" ] || fail "no engine in ${ENGINE_DIR}"
    [ -n "$NEW_IPV4" ] || NEW_IPV4=$(bash "${SCRIPTS_DIR}/public-address.sh" || true)
    [ -n "$NEW_IPV4" ] || fail "could not find this host's public address"
    wait_for_core
    local old
    old=$(setting default_ipv4)
    if [ "$old" = "$NEW_IPV4" ]; then
        [ "$IF_CHANGED" = 1 ] && return 0
        say "The engine already has ${NEW_IPV4}; refreshing what depends on it"
    fi
    move_settings "$old" "$NEW_IPV4"
    move_engine_url "$old" "$NEW_IPV4"
    refresh_services
    move_panel "$old" "$NEW_IPV4"
    [ -z "$old" ] || [ "$old" = "$NEW_IPV4" ] || report_project_names "$old"
    say "The engine answers on ${NEW_IPV4}"
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    main "$@"
fi
