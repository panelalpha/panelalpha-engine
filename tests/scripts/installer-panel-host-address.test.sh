#!/bin/bash
#
# installer.sh's panel address with no --panel-url: this host's own address, the source of its default route, as
# default_ipv4 records it. The address the internet sees only with --no-local-ip. On a host behind NAT the latter
# named a router that never reached the host, and the panel, with that address as APP_URL, logged no one in.
#
#   bash tests/scripts/installer-panel-host-address.test.sh

set -euo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in panel_host_address panel_private_address_hint; do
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

# The host: its default route's source address, and what icanhazip answers.
ROUTE_SRC=''
SEEN_FROM_OUTSIDE=$TN_DOCUMENTATION_3
ip() { [ -n "$ROUTE_SRC" ] && printf '%s via %s dev eth0 src %s uid 0\n' "$TN_DOCUMENTATION_1" "$TN_PRIVATE_10" "$ROUTE_SRC"; }
curl() {
    echo curl >>"$W/asked"
    printf '%s\n' "$SEEN_FROM_OUTSIDE"
}
ipcalc() { case "$1" in 10.* | 192.168.* | 172.1[6-9].* | 172.2?.* | 172.3[01].*) echo 'Private Internet' ;; *) echo 'Public' ;; esac; }
echo_info() { printf '%s\n' "$*"; }

echo "panel_host_address"

: >"$W/asked"
ROUTE_SRC=$TN_PRIVATE_10 NO_LOCAL_IP=0
check "behind NAT: this host's own address" "$TN_PRIVATE_10" "$(panel_host_address)"
check "  and nothing asked of the internet" "0" "$(grep -c curl "$W/asked" || true)"

ROUTE_SRC=$TN_PRIVATE_10 NO_LOCAL_IP=1
check "behind NAT with --no-local-ip: the address the internet sees" "$TN_DOCUMENTATION_3" "$(panel_host_address)"

ROUTE_SRC=$TN_DOCUMENTATION_2 NO_LOCAL_IP=1
check "a public route source is used as it is, flag or not" "$TN_DOCUMENTATION_2" "$(panel_host_address)"

ROUTE_SRC='' NO_LOCAL_IP=0
check "no default route and no flag: no address (the engine-allocated domain is used)" "" "$(panel_host_address)"

echo "panel_private_address_hint"
check "a private address points at --panel-url" "1" "$(panel_private_address_hint "$TN_PRIVATE_10" | grep -c -- '--panel-url https://<name>')"
check "a public address needs no hint" "" "$(panel_private_address_hint "$TN_DOCUMENTATION_2")"
check "no address, no hint" "" "$(panel_private_address_hint '')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
