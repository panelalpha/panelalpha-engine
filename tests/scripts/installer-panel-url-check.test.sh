#!/bin/bash
#
# installer.sh with --panel-url: the panel finishes its setup and logs in only at that URL (APP_URL), so a name that
# does not resolve, or resolves elsewhere, is said out loud instead of being accepted without a word, and the panel
# project gets a domain for it also when it was made before with another one. The line after the routing names the
# address to open, not "this host's own address" beside a different printed URL.
#
#   bash tests/scripts/installer-panel-url-check.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in is_ip_address this_host_addresses check_panel_url_host ensure_panel_url_domain; do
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

OWN=$TN_PRIVATE_10
PUBLIC=$TN_DOCUMENTATION_2
ELSEWHERE=$TN_DOCUMENTATION_3
RESOLVES=''
hostname() { printf '%s %s\n' "$OWN" "$TN_PRIVATE_172"; }
curl() { printf '%s\n' "$PUBLIC"; }
getent() { [ -n "$RESOLVES" ] && printf '%s STREAM %s\n' "$RESOLVES" "$2"; return 0; }
echo_warning() { printf 'WARN %s\n' "$*"; }
echo_info() { printf 'INFO %s\n' "$*"; }

echo "is_ip_address"
check "an IPv4 address" "yes" "$(is_ip_address "$OWN" && echo yes || echo no)"
check "an IPv6 address" "yes" "$(is_ip_address 2001:db8::7 && echo yes || echo no)"
check "a name" "no" "$(is_ip_address panel.example.test && echo yes || echo no)"

echo "check_panel_url_host"
RESOLVES=''
check "a name that does not resolve is said so" "1" "$(check_panel_url_host panel-does-not-exist.invalid | grep -c '^WARN --panel-url panel-does-not-exist.invalid does not resolve')"
RESOLVES=$ELSEWHERE
check "a name that resolves elsewhere names where" "1" "$(check_panel_url_host panel.example.test | grep -c "^WARN --panel-url panel.example.test resolves to ${ELSEWHERE}, not to this host")"
RESOLVES=$PUBLIC
check "a name on the address the internet sees is fine" "" "$(check_panel_url_host panel.example.test)"
RESOLVES=$OWN
check "a name on this host's own address is fine" "" "$(check_panel_url_host panel.example.test)"
RESOLVES=''
check "an address is not looked up" "" "$(check_panel_url_host "$ELSEWHERE")"
check "no --panel-url, nothing to check" "" "$(check_panel_url_host '')"

echo "ensure_panel_url_domain"
PANEL_PROJECT=panel
KNOWN=''
core_artisan() {
    printf '%s\n' "$*" >>"$W/artisan"
    case "$1" in
    domain:show) [ "$2" = "$KNOWN" ] ;;
    domain:create) [ "$2" != refused.example.test ] || { echo 'The domain is not valid.'; return 1; } ;;
    esac
}
: >"$W/artisan"
PANEL_DOMAIN=panel.example.test KNOWN=''
out=$(ensure_panel_url_domain)
check "a panel URL the project has no domain for gets one" "domain:create panel.example.test --project=panel --type=addon --proxy-to=80 --force" "$(grep '^domain:create' "$W/artisan")"
check "  and says so" "INFO Panel hostname panel.example.test -> panel:80" "$out"
: >"$W/artisan"
PANEL_DOMAIN=panel.example.test KNOWN=panel.example.test
ensure_panel_url_domain >/dev/null
check "one it has is left alone" "0" "$(grep -c '^domain:create' "$W/artisan" || true)"
: >"$W/artisan"
PANEL_DOMAIN=$OWN
ensure_panel_url_domain >/dev/null
check "an address gets no domain (the catch-all serves it)" "" "$(cat "$W/artisan")"
PANEL_DOMAIN=refused.example.test KNOWN=''
check "a refused domain says why and how to retry" "1" "$(ensure_panel_url_domain | grep -c '^WARN Could not add the panel hostname refused.example.test: The domain is not valid. (try: pae domain:create')"

echo "the routing line"
check "no longer claims the host's own address serves a panel printed elsewhere" "0" "$(grep -c "This host's own address serves the panel" "$SCRIPT_DIR/installer.sh" || true)"
check "it names the address to open" "1" "$(grep -c 'leads to the panel; open it at \${PANEL_URL}' "$SCRIPT_DIR/installer.sh")"
check "deploy_panel_image checks the URL and adds its domain" "2" "$(sed -n '/^deploy_panel_image() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" | grep -c 'check_panel_url_host "\$PANEL_DOMAIN"\|ensure_panel_url_domain')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
