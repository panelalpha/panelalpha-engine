#!/bin/bash
#
# The address the internet reaches this host on.
#
# On AWS, DigitalOcean and Vultr the cloud's metadata service says; an EC2
# interface carries only the private address. Elsewhere the default route's
# source address, or with --no-local-ip what icanhazip sees when that one is
# private. Prints nothing and exits 1 when no address is found.
#
# Usage: public-address.sh [--ipv6] [--no-local-ip] [--cloud]
#
#   --ipv6         the IPv6 address (the default route's source; clouds put it on the interface)
#   --no-local-ip  ask icanhazip when the address found is private
#   --cloud        print the metadata service's address only; exit 1 off a known cloud
#   PANELALPHA_CLOUD=aws|digitalocean|vultr|none overrides the detection

METADATA_HOST="${METADATA_HOST:-169.254.169.254}"
DMI_DIR="${DMI_DIR:-/sys/class/dmi/id}"
HYPERVISOR_UUID="${HYPERVISOR_UUID:-/sys/hypervisor/uuid}"

is_ipv4() {
    [[ "$1" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})$ ]] || return 1
    local octet
    for octet in "${BASH_REMATCH[@]:1}"; do
        [ "$octet" -le 255 ] || return 1
    done
}

is_private_ipv4() {
    local a b
    IFS=. read -r a b _ <<<"$1"
    [ "$a" = 10 ] || [ "$a" = 127 ] || { [ "$a" = 169 ] && [ "$b" = 254 ]; } ||
        { [ "$a" = 172 ] && [ "$b" -ge 16 ] && [ "$b" -le 31 ]; } ||
        { [ "$a" = 192 ] && [ "$b" = 168 ]; } ||
        { [ "$a" = 100 ] && [ "$b" -ge 64 ] && [ "$b" -le 127 ]; }
}

dmi_value() { # <field>
    cat "$DMI_DIR/$1" 2>/dev/null || true
}

detect_cloud() {
    if [ -n "${PANELALPHA_CLOUD:-}" ]; then
        printf '%s\n' "$PANELALPHA_CLOUD"
        return
    fi
    local vendor
    vendor="$(dmi_value sys_vendor) $(dmi_value board_vendor) $(dmi_value bios_vendor)"
    case "$vendor" in
    *"Amazon EC2"*) echo aws ;;
    *DigitalOcean*) echo digitalocean ;;
    *Vultr*) echo vultr ;;
    *)
        if grep -qi '^ec2' "$HYPERVISOR_UUID" 2>/dev/null; then
            echo aws
        else
            echo none
        fi
        ;;
    esac
}

metadata_get() { # <path> [curl header args...]
    local path=$1
    shift
    curl -sf --connect-timeout 2 --max-time 5 "$@" "http://${METADATA_HOST}/${path}" 2>/dev/null
}

aws_metadata_ipv4() {
    local token
    token=$(curl -sf --connect-timeout 2 --max-time 5 -X PUT "http://${METADATA_HOST}/latest/api/token" \
        -H 'X-aws-ec2-metadata-token-ttl-seconds: 60' 2>/dev/null) || return 1
    metadata_get latest/meta-data/public-ipv4 -H "X-aws-ec2-metadata-token: ${token}"
}

cloud_ipv4() {
    local address
    case "$(detect_cloud)" in
    aws) address=$(aws_metadata_ipv4) ;;
    digitalocean) address=$(metadata_get metadata/v1/interfaces/public/0/ipv4/address) ;;
    vultr) address=$(metadata_get latest/meta-data/public-ipv4 -H 'Metadata-Token: vultr') ;;
    *) return 1 ;;
    esac
    address=$(printf '%s' "$address" | tr -d '[:space:]')
    is_ipv4 "$address" || return 1
    printf '%s\n' "$address"
}

route_ipv4() {
    ip route get 8.8.8.8 2>/dev/null | sed -n '/src/{s/.*src *\([^ ]*\).*/\1/p;q}'
}

# Never a link-local one: no webserver can listen on it.
route_ipv6() {
    ip route get to 2001:db8:: 2>/dev/null | sed -nE 's/.* src ([0-9a-f:]+).*/\1/p' | sed -E '1!d; /^fe[89ab]/d'
}

seen_from_outside_ipv4() {
    curl --proto '=https' -s4 --max-time 10 https://icanhazip.com 2>/dev/null | tr -d '[:space:]'
}

public_ipv4() { # <no local ip: 0|1>
    local address
    address=$(cloud_ipv4) && {
        printf '%s\n' "$address"
        return 0
    }
    address=$(route_ipv4)
    if [ "$1" = 1 ] && { [ -z "$address" ] || is_private_ipv4 "$address"; }; then
        local outside
        outside=$(seen_from_outside_ipv4)
        is_ipv4 "$outside" && address=$outside
    fi
    [ -n "$address" ] || return 1
    printf '%s\n' "$address"
}

main() {
    local family=4 no_local_ip=0 cloud_only=0
    while [ $# -gt 0 ]; do
        case "$1" in
        --ipv6) family=6 ;;
        --no-local-ip) no_local_ip=1 ;;
        --cloud) cloud_only=1 ;;
        -h | --help)
            sed -n '/^# Usage/,/^$/{s/^# \{0,1\}//p}' "${BASH_SOURCE[0]}"
            return 0
            ;;
        *)
            echo "public-address.sh: unknown option $1" >&2
            return 2
            ;;
        esac
        shift
    done
    if [ "$cloud_only" = 1 ]; then
        cloud_ipv4
    elif [ "$family" = 6 ]; then
        local address
        address=$(route_ipv6)
        [ -n "$address" ] && printf '%s\n' "$address"
    else
        public_ipv4 "$no_local_ip"
    fi
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    main "$@"
fi
