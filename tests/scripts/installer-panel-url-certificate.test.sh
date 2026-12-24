#!/bin/bash
#
# installer.sh with --panel-url: the panel's name gets its trusted certificate during the install
# (ssl:project-cert:auto --domain=<name>), not minutes later from the scheduler, and a name that cannot have one yet
# is said so with the reason and the command to retry. An address is never asked about.
#
#   bash tests/scripts/installer-panel-url-certificate.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in is_ip_address ensure_panel_url_certificate; do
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

ANSWER=''
CODE=0
core_artisan() {
    printf '%s\n' "$*" >>"$W/artisan"
    printf '%s\n' "$ANSWER"
    return "$CODE"
}
echo_warning() { printf 'WARN %s\n' "$*"; }
echo_info() { printf 'INFO %s\n' "$*"; }

echo "ensure_panel_url_certificate"
: >"$W/artisan"
PANEL_DOMAIN=panel.example.test ANSWER='issued panel.example.test' CODE=0
out=$(ensure_panel_url_certificate)
check "the panel's name is asked about by itself" "ssl:project-cert:auto --domain=panel.example.test" "$(cat "$W/artisan")"
check "  and an issued certificate is said" "INFO Panel hostname panel.example.test has a trusted certificate" "$out"

ANSWER='waiting panel.example.test: panel.example.test does not resolve to this server yet'
check "a name not pointing here says why and how to retry" \
    "WARN Panel hostname panel.example.test is on a self-signed certificate for now: panel.example.test does not resolve to this server yet. The engine tries again every few minutes (now: pae ssl:project-cert:request panel.example.test)" \
    "$(ensure_panel_url_certificate)"

ANSWER='could not issue panel.example.test: urn:ietf:params:acme:error:connection' CODE=1
check "a refusal by the authority says why and does not stop the install" \
    "WARN Panel hostname panel.example.test is on a self-signed certificate for now: urn:ietf:params:acme:error:connection. The engine tries again every few minutes (now: pae ssl:project-cert:request panel.example.test)" \
    "$(ensure_panel_url_certificate)"

ANSWER="skipped panel.example.test: it already has a certificate other than the engine's self-signed one" CODE=0
check "a re-run on a name that already has one says nothing" "" "$(ensure_panel_url_certificate)"

ANSWER='Automatic certificates are off (ssl_auto_issuance)'
check "automatic certificates turned off are named" "1" "$(ensure_panel_url_certificate | grep -c '^INFO Panel hostname panel.example.test is on a self-signed certificate: automatic certificates are off')"

: >"$W/artisan"
PANEL_DOMAIN=$TN_DOCUMENTATION_2
ensure_panel_url_certificate >/dev/null
check "an address is not asked about" "" "$(cat "$W/artisan")"
PANEL_DOMAIN=''
ensure_panel_url_certificate >/dev/null
check "no panel name, nothing to ask" "" "$(cat "$W/artisan")"

echo "deploy_panel_image"
check "asks for the certificate once the panel answers on its name, unless the panel 1.x's goes on" \
    "keep_panel_1x_certificate ensure_panel_url_certificate" \
    "$(sed -n '/^deploy_panel_image() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" | grep -A2 '^    ensure_panel_host_routing$' | tail -n 2 | xargs)"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
