#!/bin/bash
#
# webserver.sh --proxy-server moves the front on 80/443 between nginx-proxy and a customer's edge server. Both sides
# are rendered first, the inner server starts and is checked before the front moves, and a step that fails rolls the
# host state back and exits non-zero without printing success.
#
#   bash tests/scripts/webserver-proxy-server.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# shellcheck source=../../scripts/webserver.sh
source "$ROOT/scripts/webserver.sh" >/dev/null 2>&1
BROKER_LIB="$TMP/no-broker"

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

# Every compose call, shortened to what it does; `ps sites-http` answers with the label the front link names.
docker() {
    local args="$*"
    case "$args" in
    *" ps sites-http --format"*) printf 'com.panelalpha.webserver=%s\n' "$(current_proxy_server)" ;;
    *" ps -a sites-http"*) return 0 ;;
    *" exec core php artisan users:rebuild-domains --all --no-reload"*) echo "render" >>"$TMP/calls" ;;
    *" exec core php artisan users:rebuild"*) echo "rebuild" >>"$TMP/calls" ;;
    *" up -d sites-http"*)
        echo "up-front" >>"$TMP/calls"
        [ -f "$TMP/fail-front" ] && return 1
        return 0
        ;;
    *" down sites-http"*) echo "down-front" >>"$TMP/calls" ;;
    *" up -d sites-proxy"*)
        echo "up-internal" >>"$TMP/calls"
        [ -f "$TMP/fail-internal" ] && return 1
        return 0
        ;;
    *" rm -sf sites-proxy"*) echo "rm-internal" >>"$TMP/calls" ;;
    *" up -d sites-backend"*) echo "up-backend" >>"$TMP/calls" ;;
    *" restart sites-backend"*) echo "restart-backend" >>"$TMP/calls" ;;
    *" rm -sf sites-backend"*) echo "rm-backend" >>"$TMP/calls" ;;
    *) echo "${args#compose -f "$ENGINE_DIR"/docker-compose.yml }" >>"$TMP/calls" ;;
    esac
}
sleep() { :; }
wait_for() { "$1"; }
front_answers() { [ ! -f "$TMP/fail-answer" ]; }
internal_proxy_answers() { [ ! -f "$TMP/fail-internal-answer" ]; }

engine() { # <front webserver> <php server> [internal proxy]
    ENGINE_DIR="$TMP/engine-$RANDOM"
    mkdir -p "$ENGINE_DIR/webserver-config"
    for v in apache nginx nginx-proxy litespeed openlitespeed; do
        printf 'services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver=%s\n' "$v" >"$ENGINE_DIR/docker-compose.yml-$v"
    done
    for v in account apache nginx litespeed openlitespeed; do
        printf 'services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server=%s\n' "$v" >"$ENGINE_DIR/docker-compose.yml-php-server-$v"
    done
    printf 'services: {}\n' >"$ENGINE_DIR/docker-compose.yml-proxy-internal-none"
    printf 'services:\n  sites-proxy: {}\n' >"$ENGINE_DIR/docker-compose.yml-proxy-internal-nginx-proxy"
    ln -sfn "$ENGINE_DIR/docker-compose.yml-$1" "$ENGINE_DIR/docker-compose.yml-webserver"
    ln -sfn "$ENGINE_DIR/docker-compose.yml-php-server-$2" "$ENGINE_DIR/docker-compose.yml-php-server"
    ln -sfn "$ENGINE_DIR/docker-compose.yml-proxy-internal-${3:-none}" "$ENGINE_DIR/docker-compose.yml-proxy-internal"
    rm -f "$TMP/calls" "$TMP/fail-front" "$TMP/fail-internal" "$TMP/fail-answer" "$TMP/fail-internal-answer"
    touch "$TMP/calls"
    SERIAL_NO=""
}
calls() { tr '\n' ',' <"$TMP/calls" | sed 's/,$//'; }
front_link() { readlink "$ENGINE_DIR/docker-compose.yml-webserver" | sed 's#.*/docker-compose.yml-##'; }
php_server_link() { readlink "$ENGINE_DIR/docker-compose.yml-php-server" | sed 's#.*/docker-compose.yml-php-server-##'; }
internal_link() { readlink "$ENGINE_DIR/docker-compose.yml-proxy-internal" | sed 's#.*/docker-compose.yml-proxy-internal-##'; }

engine nginx-proxy account
out=$( (switch_proxy_server apache) 2>&1)
check "nginx-proxy to apache: apache takes the front" "apache" "$(front_link)"
check "nginx-proxy works internally for Docker projects" "nginx-proxy" "$(internal_link)"
check "the edge serves the PHP sites itself: no shared PHP server" "account" "$(php_server_link)"
check "render, then the internal proxy, then the front, and the backend goes" \
    "render,rm-backend,up-internal,down-front,up-front" "$(calls)"
check "and it says what serves what" "1" "$(grep -c "The proxy server is now 'apache' on 80/443, serving the PHP sites itself" <<<"$out")"

engine apache account
out=$( (switch_proxy_server nginx-proxy) 2>&1)
check "apache back to nginx-proxy: nginx-proxy takes the front" "nginx-proxy" "$(front_link)"
check "and apache becomes the shared PHP server behind it" "apache" "$(php_server_link)"
check "with no internal proxy any more" "none" "$(internal_link)"
check "render, then the PHP server, then the front, and the internal one goes" \
    "render,rm-internal,up-backend,restart-backend,down-front,up-front" "$(calls)"
check "and it says what serves what" "1" "$(grep -c "The proxy server is now 'nginx-proxy' on 80/443; 'apache' serves PHP sites behind it" <<<"$out")"

engine nginx-proxy account
out=$( (switch_proxy_server nginx-proxy) 2>&1)
check "nginx-proxy already in front changes nothing" "" "$(calls)"
check "and says so" "1" "$(grep -c "The proxy server is already 'nginx-proxy'" <<<"$out")"

engine apache account nginx-proxy
out=$( (switch_proxy_server apache) 2>&1)
check "apache already at the edge changes nothing" "" "$(calls)"

engine nginx-proxy account
code=$( (switch_proxy_server caddy) >/dev/null 2>&1; echo $?)
check "an unknown proxy server is refused" "1 0" "$code $(grep -c . "$TMP/calls")"

engine nginx-proxy nginx
code=$( (set_webserver apache) >/dev/null 2>&1; echo $?)
check "nginx-proxy in front still lets the PHP webserver change" "0" "$code"

engine apache account nginx-proxy
out=$( (set_webserver nginx) 2>&1)
code=$( (set_webserver nginx) >/dev/null 2>&1; echo $?)
check "in edge mode the PHP webserver is the edge server" "1" "$code"
check "and the message says how to get one back" "1" "$(grep -c "in edge mode the PHP webserver is the edge server itself" <<<"$out")"
check "nothing was switched" "0" "$(grep -c . "$TMP/calls")"

engine nginx-proxy account
touch "$TMP/fail-answer"
out=$( (switch_proxy_server nginx) 2>&1)
code=$?
check "a front that does not answer fails the switch" "1" "$code"
check "the old front, PHP server and internal link come back" \
    "nginx-proxy account none" "$(front_link) $(php_server_link) $(internal_link)"
check "and no success is printed" "0" "$(grep -c "The proxy server is now" <<<"$out")"
check "the rollback is announced" "1" "$(grep -c "the 'nginx-proxy' proxy server is serving 80/443 again" <<<"$out")"

engine nginx-proxy account
touch "$TMP/fail-internal"
code=$( (switch_proxy_server nginx) >/dev/null 2>&1; echo $?)
check "an internal proxy that will not start fails the switch" "1" "$code"
check "and the front was never moved" "render,rm-backend,up-internal" "$(cut -d, -f1-3 <<<"$(calls)")"

engine nginx-proxy account
touch "$TMP/fail-internal-answer"
code=$( (switch_proxy_server nginx) >/dev/null 2>&1; echo $?)
check "an internal proxy that does not answer on loopback fails the switch" "1" "$code"
check "and the front was never moved" "render,rm-backend,up-internal" "$(cut -d, -f1-3 <<<"$(calls)")"

engine nginx-proxy account
(main --proxy-server openlitespeed) >/dev/null 2>&1
check "main --proxy-server takes a name" "openlitespeed nginx-proxy" "$(front_link) $(internal_link)"

engine nginx-proxy account
(main --proxy-server=nginx-proxy) >/dev/null 2>&1
check "main --proxy-server=<name> too" "nginx-proxy none" "$(front_link) $(internal_link)"

engine nginx-proxy account
SERIAL_NO=ABC
(set_webserver apache) >/dev/null 2>&1
check "a serial number is a change of its own" "1" "$(grep -c rebuild "$TMP/calls")"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
