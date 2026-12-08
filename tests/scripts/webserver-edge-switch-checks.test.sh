#!/bin/bash
#
# webserver.sh --proxy-server's checks around an edge switch: the loopback port of the internal nginx-proxy is tried
# before anything moves, so a port that cannot be used fails the switch while the current front still serves; and the
# PHP sites the edge serves are asked through it once the projects are rebuilt, the ones that still do not answer named.
#
#   bash tests/scripts/webserver-edge-switch-checks.test.sh
#
# Needs bash, python3 and coreutils; no root, no docker, no network.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"; [ -n "${listener:-}" ] && kill "$listener" 2>/dev/null' EXIT
# shellcheck source=test-network.sh
. "$ROOT/tests/scripts/test-network.sh"
# shellcheck source=../../scripts/webserver.sh
. "$ROOT/scripts/webserver.sh" >/dev/null 2>&1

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

ENGINE_DIR="$TMP/engine"
mkdir -p "$ENGINE_DIR/webserver-config/nginx/vhosts" "$ENGINE_DIR/webserver-config/litespeed/vhosts"
printf 'server {\n    location ~ \\.php$ { fastcgi_pass $userhost:9082; }\n}\n' >"$ENGINE_DIR/webserver-config/nginx/vhosts/wp.test.conf"
printf 'server {\n    location ~ \\.php$ { fastcgi_pass $userhost:9082; }\n}\n' >"$ENGINE_DIR/webserver-config/nginx/vhosts/blog.test.conf"
printf 'server {\n    location / { proxy_pass http://edge-internal; }\n}\n' >"$ENGINE_DIR/webserver-config/nginx/vhosts/echo.test.conf"
printf 'server {\n    root /x/account-suspended;\n    fastcgi_pass $userhost:9082;\n}\n' >"$ENGINE_DIR/webserver-config/nginx/vhosts/gone.test.conf"
printf '<virtualHostConfig><type>lsapi</type></virtualHostConfig>\n' >"$ENGINE_DIR/webserver-config/litespeed/vhosts/ls.test.xml"

echo "edge_php_sites"
check "the PHP sites an nginx edge serves, without Docker or suspended ones" "blog.test wp.test" "$(edge_php_sites nginx 20 | sort | tr '\n' ' ' | sed 's/ $//')"
check "a LiteSpeed edge's XML vhosts too" "ls.test" "$(edge_php_sites litespeed 20)"
check "no more than asked for" "1" "$(edge_php_sites nginx 1 | grep -c .)"

echo "report_php_sites"
front_probe_addresses() { echo "$TN_DOCUMENTATION_3"; }
# curl: the front answers; wp.test is a 502 for its first two requests, blog.test never answers.
curl() {
    local resolve='' arg
    for arg in "$@"; do case $arg in *:443:*) resolve=$arg ;; esac; done
    case "$resolve" in
    '') printf 200 ;;
    wp.test:*)
        echo x >>"$TMP/wp-asked"
        [ "$(grep -c . "$TMP/wp-asked")" -gt 2 ] && printf 200 || printf 502
        ;;
    *) printf 502 ;;
    esac
}
sleep() { :; }
WAIT_SECONDS=10
out=$(report_php_sites nginx)
check "a site that comes up within the wait is not named" "0" "$(grep -c 'wp.test' <<<"$out")"
check "one that never does is" "1" "$(grep -c 'Still not answering after 10s: blog.test' <<<"$out")"
check "  asked through the edge's own address" "$TN_DOCUMENTATION_3" "$(front_address)"
rm -f "$ENGINE_DIR/webserver-config/nginx/vhosts/blog.test.conf"
: >"$TMP/wp-asked"
check "every site answering says so" "The PHP sites answer through 'nginx'." "$(report_php_sites nginx)"
unset -f curl sleep

echo "internal_port_usable"
internal_proxy_answers() { return 1; }
INTERNAL_PROXY_PORT=$(python3 -c 'import socket,sys; s=socket.socket(); s.bind((sys.argv[1], 0)); print(s.getsockname()[1]); s.close()' "$TN_LOOPBACK")
check "a free loopback port can be used" "0" "$(internal_port_usable; echo $?)"
python3 -c 'import socket,sys,time; s=socket.socket(); s.bind((sys.argv[1], int(sys.argv[2]))); s.listen(4); time.sleep(10)' "$TN_LOOPBACK" "$INTERNAL_PROXY_PORT" &
listener=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do (exec 3<>"/dev/tcp/$TN_LOOPBACK/$INTERNAL_PROXY_PORT") 2>/dev/null && break; command sleep 0.2; done
check "one another listener holds cannot" "1" "$(internal_port_usable; echo $?)"
internal_proxy_answers() { return 0; }
check "  unless it is our own internal nginx-proxy" "0" "$(internal_port_usable; echo $?)"
kill "$listener" 2>/dev/null
listener=''

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
