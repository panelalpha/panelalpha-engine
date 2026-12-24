#!/bin/bash
# shellcheck disable=SC2034 # the sourced script reads the globals this file sets
#
# public-address.sh: the cloud metadata's public IPv4 on AWS (IMDSv2), DigitalOcean and Vultr, else the default
# route's source, else with --no-local-ip what icanhazip sees when that one is private.
#
#   bash tests/scripts/public-address.test.sh

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)/public-address.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

# shellcheck source=/dev/null
source "$SCRIPT"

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

CLOUD_IP=$(tn_host PUBLIC 7)
OUTSIDE_IP=$TN_DOCUMENTATION_3
ROUTE_SRC=$TN_PRIVATE_10
ROUTE6_SRC=''
DMI_DIR="$W/dmi"
HYPERVISOR_UUID="$W/hypervisor-uuid"
METADATA_HOST=$TN_METADATA
unset PANELALPHA_CLOUD

ip() {
    case "$*" in
    "route get to 2001:db8::") [ -n "$ROUTE6_SRC" ] && printf '2001:db8:: via fe80::1 dev eth0 src %s metric 1024\n' "$ROUTE6_SRC" ;;
    "route get "*) [ -n "$ROUTE_SRC" ] && printf '%s via %s dev eth0 src %s uid 0\n' "$TN_DOCUMENTATION_1" "$TN_PRIVATE_172" "$ROUTE_SRC" ;;
    esac
    return 0
}

curl() {
    printf '%s\n' "$*" >>"$W/curl.log"
    case "$*" in
    *"-X PUT http://${TN_METADATA}/latest/api/token"*) [ "${IMDS_UP:-1}" = 1 ] && printf 'tok3n' ;;
    *"X-aws-ec2-metadata-token: tok3n http://${TN_METADATA}/latest/meta-data/public-ipv4") printf '%s' "$CLOUD_IP" ;;
    *"Metadata-Token: vultr http://${TN_METADATA}/latest/meta-data/public-ipv4") printf '%s' "$CLOUD_IP" ;;
    *"http://${TN_METADATA}/latest/meta-data/public-ipv4") return 22 ;;
    *"http://${TN_METADATA}/metadata/v1/interfaces/public/0/ipv4/address") printf '%s\n' "$CLOUD_IP" ;;
    *icanhazip*) printf '%s\n' "$OUTSIDE_IP" ;;
    *) return 22 ;;
    esac
}

host() { # <sys_vendor> [hypervisor uuid]
    rm -rf "$DMI_DIR" "$HYPERVISOR_UUID" "$W/curl.log"
    mkdir -p "$DMI_DIR"
    printf '%s\n' "$1" >"$DMI_DIR/sys_vendor"
    [ -z "${2:-}" ] || printf '%s\n' "$2" >"$HYPERVISOR_UUID"
}

asked() { cat "$W/curl.log" 2>/dev/null | grep -c "$1"; }

echo "detect_cloud"
host "Amazon EC2"
check "EC2 (Nitro) by its DMI vendor" "aws" "$(detect_cloud)"
host "Xen" "ec2e1916-9099-7caf-fd21-012345abcdef"
check "EC2 on Xen by its hypervisor UUID" "aws" "$(detect_cloud)"
host "DigitalOcean"
check "DigitalOcean" "digitalocean" "$(detect_cloud)"
host "Vultr"
check "Vultr" "vultr" "$(detect_cloud)"
host "QEMU"
check "anything else, Proxmox included" "none" "$(detect_cloud)"
check "PANELALPHA_CLOUD wins" "vultr" "$(PANELALPHA_CLOUD=vultr detect_cloud)"

echo "IPv4"
host "Amazon EC2"
check "EC2: the metadata's public address, not the interface's private one" "$CLOUD_IP" "$(main)"
check "  read with an IMDSv2 token" "1" "$(asked 'X-aws-ec2-metadata-token: tok3n')"
check "  and nothing asked of icanhazip" "0" "$(asked icanhazip)"
host "Amazon EC2"
check "EC2 with IMDS unreachable: the route's source" "$ROUTE_SRC" "$(IMDS_UP=0 main)"
host "Amazon EC2"
check "  or, with --no-local-ip, what the internet sees" "$OUTSIDE_IP" "$(IMDS_UP=0 main --no-local-ip)"
host "DigitalOcean"
check "DigitalOcean: the public interface's address" "$CLOUD_IP" "$(main)"
host "Vultr"
check "Vultr: the metadata address, with its token header" "$CLOUD_IP" "$(main)"

host "QEMU"
check "off a cloud, a private route source is printed as it is" "$ROUTE_SRC" "$(main)"
check "  and no metadata service is asked" "0" "$(asked "$TN_METADATA")"
check "  --no-local-ip asks icanhazip" "$OUTSIDE_IP" "$(main --no-local-ip)"
ROUTE_SRC=$TN_DOCUMENTATION_1
check "  a public route source is kept even with --no-local-ip" "$TN_DOCUMENTATION_1" "$(main --no-local-ip)"
ROUTE_SRC=''
main >/dev/null
check "  no route and no --no-local-ip: exit 1" "1" "$?"
ROUTE_SRC=$TN_PRIVATE_10

echo "--cloud"
host "QEMU"
main --cloud >/dev/null
check "off a cloud: exit 1" "1" "$?"
host "DigitalOcean"
check "on a cloud: the metadata address" "$CLOUD_IP" "$(main --cloud)"

echo "IPv6"
ROUTE6_SRC='2001:db8::10'
check "the default route's source" "2001:db8::10" "$(main --ipv6)"
for ROUTE6_SRC in fe80::5054:ff:fe12:3456 febf::1; do
    check "never the link-local ${ROUTE6_SRC}" "" "$(main --ipv6)"
done
ROUTE6_SRC='fd00::10'
check "a unique local one is taken" "fd00::10" "$(main --ipv6)"
ROUTE6_SRC=''
main --ipv6 >/dev/null
check "none: exit 1" "1" "$?"

echo "is_private_ipv4"
for a in "$TN_PRIVATE_10" "$TN_PRIVATE_172" "$TN_PRIVATE_192" "$TN_CGNAT" "$TN_LOOPBACK" "$TN_METADATA"; do
    is_private_ipv4 "$a"
    check "$a is private" "0" "$?"
done
is_private_ipv4 "$TN_DOCUMENTATION_1"
check "$TN_DOCUMENTATION_1 is not" "1" "$?"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
