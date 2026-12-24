#!/bin/bash
#
# installer.sh's set_default_ip() and the host's IPv6: a link-local source address is never recorded, one an earlier
# release recorded is replaced, and any other recorded address stays. drop_link_local_listeners() takes the listeners
# an earlier run rendered for it out of nginx's configuration, which nginx would not start on.
#
#   bash tests/scripts/installer-default-ipv6.test.sh

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

INSTALLER="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)/installer.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in route_source_ipv6 default_ipv6_is_link_local drop_link_local_listeners set_default_ip; do
    sed -n "/^${fn}() {/,/^}\$/p" "$INSTALLER" >>"$W/funcs.sh"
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

LINK_LOCAL=fe80::5054:ff:fe12:3456
ROUTE6_SRC=''

wait_for_database() { :; }
resolve_host_ipv4() { HOST_IPV4=$(tn_host PUBLIC 7); }
ip() {
    [ -n "$ROUTE6_SRC" ] || return 2
    printf '2001:db8:: from :: via fe80::1 dev eth0 src %s metric 1024 pref medium\n' "$ROUTE6_SRC"
}
docker() { # compose -f <file> exec -T core php artisan settings:<verb> <name> [value]
    local name=${10}
    case "$9" in
    settings:exists) [ -f "$W/$name" ] ;;
    settings:get) printf '%s\r\n' "$(cat "$W/$name")" ;;
    settings:set) printf '%s' "${11}" >"$W/$name" ;;
    esac
}

recorded() { # <route's source> [recorded before]: default_ipv6 after set_default_ip
    ROUTE6_SRC=$1
    rm -f "$W/default_ipv4" "$W/default_ipv6"
    [ $# -lt 2 ] || printf '%s' "$2" >"$W/default_ipv6"
    set_default_ip >/dev/null
    cat "$W/default_ipv6"
}

check "the route's source is recorded" "2001:db8::10" "$(recorded 2001:db8::10)"
check "a host with no IPv6 route records none" "" "$(recorded '')"
check "a link-local source records none" "" "$(recorded "$LINK_LOCAL")"
check "a recorded link-local one is cleared" "" "$(recorded "$LINK_LOCAL" "$LINK_LOCAL")"
check "a recorded link-local one gives way to the host's address" "2001:db8::10" "$(recorded 2001:db8::10 "$LINK_LOCAL")"
check "any other recorded address stays" "2001:db8::5" "$(recorded 2001:db8::10 2001:db8::5)"
check "none recorded stays none" "" "$(recorded 2001:db8::10 '')"

echo_info() { :; }
CONF="$W/webserver-config/nginx-proxy/nginx.conf"
mkdir -p "$(dirname "$CONF")" "$W/webserver-config/nginx/vhosts"
cat >"$CONF" <<N
server {
    listen $(tn_host PUBLIC 7):443 ssl default_server;
    listen [$LINK_LOCAL]:443 ssl default_server;
    listen [2001:db8::10]:443 ssl default_server;
    allow $LINK_LOCAL;
}
N
printf 'server { }\n' >"$W/webserver-config/nginx/vhosts/site.conf"
grep -v "listen \[$LINK_LOCAL\]" "$CONF" >"$W/expected"
INODE=$(stat -c %i "$CONF")
touch -d '2020-01-01' "$W/webserver-config/nginx/vhosts/site.conf"
drop_link_local_listeners "$W/webserver-config"
check "only the link-local listener goes" "$(cat "$W/expected")" "$(cat "$CONF")"
check "the file keeps its inode" "$INODE" "$(stat -c %i "$CONF")"
check "a file without one is not written" "2020" "$(date -r "$W/webserver-config/nginx/vhosts/site.conf" +%Y)"
check "no webserver configuration yet is fine" "0" "$(drop_link_local_listeners "$W/none"; echo $?)"

printf '\n%s passed, %s failed\n' "$PASS" "$FAIL"
[ "$FAIL" -eq 0 ]
