#!/bin/bash
#
# installer.sh's host address: route_source_ipv4() reads the default route's source, public_ipv4() asks
# icanhazip.com with a 10-second limit and fails when it does not answer, and resolve_host_ipv4() takes the public
# address only for --no-local-ip behind a private one, stopping the install with a reason when it cannot be read,
# or with 'warn' (an update, or an engine whose .env-core holds APP_URL) keeping the route's source and warning.
# Every lookup in the installer goes through these, so none waits on icanhazip.com without a limit.
#
#   bash tests/scripts/installer-public-ipv4.test.sh
#
# Needs bash and coreutils.

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
INSTALLER="$SCRIPT_DIR/installer.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in route_source_ipv4 public_ipv4 resolve_host_ipv4 engine_has_address; do
    sed -n "/^${fn}() {/,/^}\$/p" "$INSTALLER" >>"$W/funcs.sh"
done
sed -i "s#/opt/panelalpha/shared-hosting/.env-core#$W/.env-core#" "$W/funcs.sh"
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

PRIVATE_ADDRESS=$(tn_host PRIVATE 24)
PUBLIC_ADDRESS=$(tn_host PUBLIC 7)
SEEN_ADDRESS=$(tn_host PUBLIC 9)
ROUTE_SRC=''
CURL_RC=0

ip() { [ -n "$ROUTE_SRC" ] && printf '%s via %s dev eth0 src %s uid 0\n' "$TN_DOCUMENTATION_1" "$TN_PRIVATE_10" "$ROUTE_SRC"; return 0; }
ipcalc() { [ "$1" = "$PRIVATE_ADDRESS" ] && printf 'Address:\t%s\nPrivate Internet\n' "$1"; return 0; }
curl() {
    printf '%s\n' "$*" >>"$W/curl"
    [ "$CURL_RC" = 0 ] || return "$CURL_RC"
    printf '%s\n' "${CURL_BODY-$SEEN_ADDRESS}"
}
echo_error() {
    printf 'error:%s\n' "$1"
    exit 101
}
echo_warning() { printf 'warning:%s\n' "$1"; }

echo "route_source_ipv4:"
ROUTE_SRC=$PUBLIC_ADDRESS
check "the default route's source address" "$PUBLIC_ADDRESS" "$(route_source_ipv4)"
ROUTE_SRC=''
check "nothing when there is no default route" "" "$(route_source_ipv4)"

echo "public_ipv4:"
rm -f "$W/curl"
check "what icanhazip.com answers, without its newline" "$SEEN_ADDRESS" "$(public_ipv4)"
check "  asked over IPv4 with a 10-second limit" "yes" "$(grep -q -- '-s4 --max-time 10 https://icanhazip.com' "$W/curl" && echo yes || echo no)"
CURL_RC=28
check "fails when icanhazip.com does not answer in time" "1|" "$(
    out=$(public_ipv4)
    echo "$?|$out"
)"
CURL_RC=0
check "fails when icanhazip.com answers an empty body" "1|" "$(
    CURL_BODY=$'\n'
    out=$(public_ipv4)
    echo "$?|$out"
)"

echo "resolve_host_ipv4:"
host_ipv4() { # <route source> <NO_LOCAL_IP> [warn]
    rm -f "$W/curl"
    ROUTE_SRC=$1 NO_LOCAL_IP=$2 HOST_IPV4=''
    resolve_host_ipv4 "${3:-}"
    printf '%s|%s\n' "$HOST_IPV4" "$([ -f "$W/curl" ] && echo asked || echo not-asked)"
}
check "a public route source is the address, icanhazip.com not asked" "$PUBLIC_ADDRESS|not-asked" "$(host_ipv4 "$PUBLIC_ADDRESS" 1)"
check "a private one without --no-local-ip is kept" "$PRIVATE_ADDRESS|not-asked" "$(host_ipv4 "$PRIVATE_ADDRESS" 0)"
check "a private one with --no-local-ip: the address the internet sees" "$SEEN_ADDRESS|asked" "$(host_ipv4 "$PRIVATE_ADDRESS" 1)"
CURL_RC=28
check "  and when it cannot be read, the install stops saying why" \
    "101|error:Could not read this host's public address from icanhazip.com, which --no-local-ip needs" \
    "$(
        out=$(host_ipv4 "$PRIVATE_ADDRESS" 1)
        echo "$?|$out"
    )"
check "  with 'warn' it keeps the route's source and only warns" \
    "0|warning:Could not read this host's public address from icanhazip.com; using $PRIVATE_ADDRESS for this run
$PRIVATE_ADDRESS|asked" \
    "$(
        out=$(host_ipv4 "$PRIVATE_ADDRESS" 1 warn)
        echo "$?|$out"
    )"
CURL_RC=0

echo "engine_has_address:"
has_address() { engine_has_address && echo yes || echo no; }
rm -f "$W/.env-core"
check "a fresh install has none" "no" "$(ENGINE_OP=install has_address)"
check "an update has one" "yes" "$(ENGINE_OP=update has_address)"
printf 'APP_KEY=x\nAPP_URL=\n' >"$W/.env-core"
check "an empty APP_URL is none" "no" "$(ENGINE_OP=install has_address)"
printf 'APP_KEY=x\nAPP_URL=https://%s:2011\n' "$PUBLIC_ADDRESS" >"$W/.env-core"
check "an APP_URL in .env-core is one" "yes" "$(ENGINE_OP=install has_address)"

echo "installer.sh:"
check "icanhazip.com is asked in one place" "1" "$(grep -c 'https://icanhazip.com' "$INSTALLER")"
check "install_panelalpha_engine stops on the lookup only without an address" "1" "$(grep -c 'if engine_has_address; then resolve_host_ipv4 warn; else resolve_host_ipv4; fi' "$INSTALLER")"
check "the default route is read in one place" "1" "$(grep -c 'ip route get [0-9]' "$INSTALLER")"
check "every curl to icanhazip.com has a time limit" "0" "$(grep 'icanhazip.com' "$INSTALLER" | grep 'curl' | grep -vc -- '--max-time')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
