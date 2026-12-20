#!/bin/bash
#
# move-address.sh: with --if-changed nothing happens on the address the engine has; a new one moves default_ipv4, the
# engine's URL and IP certificate (a cert_domain stays), and the panel when it was served on the old address, by its
# edition or its image; projects still named after the old address are counted.
#
#   bash tests/scripts/move-address.test.sh

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

REAL_SCRIPTS="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# shellcheck source=/dev/null
source "$REAL_SCRIPTS/move-address.sh"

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

OLD=$(tn_host PUBLIC 7)
NEW=$TN_DOCUMENTATION_1

SCRIPTS_DIR="$W/scripts"
COMPOSE_FILE="$W/docker-compose.yml"
mkdir -p "$SCRIPTS_DIR"
: >"$COMPOSE_FILE"
cp "$REAL_SCRIPTS/public-address.sh" "$SCRIPTS_DIR/"
cat >"$SCRIPTS_DIR/letsencrypt-request-ip-cert.sh" <<EOF
printf '%s\n' "\$*" >>"$W/le.log"
exit "\${LE_EXIT:-0}"
EOF
cat >"$SCRIPTS_DIR/letsencrypt-lib.sh" <<EOF
le_update_app_url() { printf '%s\n' "\$*" >"$W/app-url.log"; }
EOF
cat >"$SCRIPTS_DIR/installer.sh" <<EOF
printf '%s\n' "\$*" >"$W/installer.log"
EOF

id() { echo 0; }
declare -A SETTINGS
core_artisan() {
    printf '%s\n' "$*" >>"$W/artisan.log"
    case "$1" in
    system:database:test) echo 'Test successful' ;;
    settings:get) echo "${SETTINGS[$2]:-}" ;;
    settings:set) SETTINGS[$2]=$3 ;;
    domain:list) printf '%s\n' "${DOMAINS:-}" ;;
    esac
}

PANEL_URL=''
PANEL_IMAGE=''
docker() {
    case "$*" in
    "inspect panel") [ -n "$PANEL_URL" ] ;;
    *"ps -q"*) echo abc123 ;;
    *"{{range .Config.Env}}"*) printf 'APP_ENV=production\nAPP_URL=%s\n' "$PANEL_URL" ;;
    *"{{.Config.Image}}"*) printf '%s\n' "$PANEL_IMAGE" ;;
    esac
}

reset() {
    SETTINGS=([default_ipv4]=$OLD [cert_domain]='')
    rm -f "$W"/*.log
    PANEL_URL=''
    DOMAINS=''
    LE_EXIT=0
    export LE_EXIT
}

echo "--if-changed"
reset
SETTINGS[default_ipv4]=$NEW
main --if-changed --ipv4 "$NEW" >/dev/null
check "the address the engine has: nothing set" "0" "$(grep -c 'settings:set' "$W/artisan.log")"
check "  and no certificate asked for" "no" "$([ -f "$W/le.log" ] && echo yes || echo no)"

echo "a new address"
reset
main --if-changed --ipv4 "$NEW" >/dev/null 2>&1
check "default_ipv4 moves" "$NEW" "${SETTINGS[default_ipv4]}"
check "an IP certificate for it, installed as APP_URL" "$NEW --install" "$(cat "$W/le.log")"
check "the webserver and mail config follow" "2" "$(grep -c 'system:webserver:render --reload\|system:exim:rebuild --networks' "$W/artisan.log")"

reset
LE_EXIT=1
main --ipv4 "$NEW" >/dev/null 2>&1
check "no certificate: APP_URL still moves" "$NEW $OLD" "$(cat "$W/app-url.log")"

reset
SETTINGS[cert_domain]=engine.example.com
main --ipv4 "$NEW" >/dev/null 2>&1
check "a cert_domain stays: an IP certificate is requested but not installed" "$NEW" "$(cat "$W/le.log")"
check "  and APP_URL is not touched" "no" "$([ -f "$W/app-url.log" ] && echo yes || echo no)"

reset
main --ipv4 "$TN_PRIVATE_10" >/dev/null 2>&1
check "a private address gets no certificate request" "no" "$([ -f "$W/le.log" ] && echo yes || echo no)"
check "  but APP_URL follows it" "$TN_PRIVATE_10 $OLD" "$(cat "$W/app-url.log")"

echo "the panel"
reset
PANEL_URL="https://$OLD"
PANEL_IMAGE=ghcr.io/panelalpha/single-server-pro:2.6.0
main --ipv4 "$NEW" >/dev/null 2>&1
check "served on the old address: redeployed by its edition on the new one" \
    "--edition single-server-pro --image-tag 2.6.0 --panel-url https://$NEW --deploy-only --panel-project panel --no-tui" \
    "$(cat "$W/installer.log")"

reset
PANEL_URL="https://$OLD:8443/"
PANEL_IMAGE=registry.example.com:5000/acme/panel:1.0
main --ipv4 "$NEW" >/dev/null 2>&1
check "a panel image of the operator's own: redeployed by --image" \
    "--image registry.example.com:5000/acme/panel --image-tag 1.0 --panel-url https://$NEW --deploy-only --panel-project panel --no-tui" \
    "$(cat "$W/installer.log")"

reset
PANEL_URL="https://$OLD"
PANEL_IMAGE=registry.example.com:5000/acme/panel
main --ipv4 "$NEW" >/dev/null 2>&1
check "  with no tag: latest" "--image registry.example.com:5000/acme/panel --image-tag latest" \
    "$(cut -d' ' -f1-4 "$W/installer.log")"

reset
PANEL_URL="https://$OLD"
PANEL_IMAGE=ghcr.io/panelalpha/single-server-pro@sha256:0123
(main --ipv4 "$NEW") >/dev/null 2>&1
check "  pinned by digest: refused, not guessed" "1" "$?"

reset
PANEL_URL="https://panel.example.com"
PANEL_IMAGE=ghcr.io/panelalpha/single-server-pro:2.6.0
main --ipv4 "$NEW" >/dev/null 2>&1
check "served on a name: left alone" "no" "$([ -f "$W/installer.log" ] && echo yes || echo no)"

echo "project names"
reset
DOMAINS="shop.${OLD//./-}.panelalpha.direct  active
blog.${OLD//./-}.panelalpha.direct  active
mysite.com  active"
check "names on the old address are counted" \
    ">>> 2 domain(s) are still named after the old address (${OLD//./-}.panelalpha.direct) and no longer reach this host" \
    "$(main --ipv4 "$NEW" 2>&1 >/dev/null)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
