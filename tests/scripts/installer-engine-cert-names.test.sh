#!/bin/bash
#
# installer.sh's generate_ssl_cert() names --domain on the engine's self-signed certificate: the panel is handed the
# API under that name, and a certificate without it failed every call with "no alternative certificate subject name".
#
#   bash tests/scripts/installer-engine-cert-names.test.sh
#
# Needs bash and coreutils; no root, no docker, no network.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"
ADDRESS=$(tn_host PRIVATE 24)
DASHED=${ADDRESS//./-}
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in generate_ssl_cert is_ip_address resolve_host_ipv4 route_source_ipv4 public_ipv4; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$TMP/funcs.sh"
done
# The function names its certificate directory itself; point it at the test's own.
sed -i "s#/opt/panelalpha/shared-hosting/crt#$TMP/crt#g" "$TMP/funcs.sh"
# shellcheck source=/dev/null
source "$TMP/funcs.sh"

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

ip() { printf 'dev eth0 src %s uid 0\n' "$ADDRESS"; }
ipcalc() { printf 'Address:\t%s\nPrivate Internet\n' "$1"; }
curl() { printf '%s\n' "$ADDRESS"; }
# The subjectAltName the certificate would carry, recorded instead of signing one.
openssl() {
    local arg
    for arg in "$@"; do
        case "$arg" in subjectAltName=*) printf '%s\n' "${arg#subjectAltName=}" >"$TMP/san" ;; esac
    done
}

san_for() { # <PANELALPHA_HOST> <DOMAIN>
    rm -rf "$TMP/crt" "$TMP/san"
    (
        PANELALPHA_HOST="$1" DOMAIN="$2" NO_LOCAL_IP=0
        generate_ssl_cert >/dev/null
    )
    cat "$TMP/san" 2>/dev/null
}

echo "generate_ssl_cert:"
check "--domain is a name on the certificate" \
    "IP:${ADDRESS},IP:${TN_LOOPBACK},DNS:localhost,DNS:${DASHED}.nip.io" \
    "$(san_for "$ADDRESS" "${DASHED}.nip.io")"
check "no --domain, only the address" \
    "IP:${ADDRESS},IP:${TN_LOOPBACK},DNS:localhost" \
    "$(san_for "$ADDRESS" '')"
check "a hostname that is the domain is named once" \
    "IP:${ADDRESS},IP:${TN_LOOPBACK},DNS:localhost,DNS:engine.example.test" \
    "$(san_for engine.example.test engine.example.test)"
check "an address given as --domain is no DNS name" \
    "IP:${ADDRESS},IP:${TN_LOOPBACK},DNS:localhost" \
    "$(san_for "$ADDRESS" "$ADDRESS")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
