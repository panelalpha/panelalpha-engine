#!/bin/bash
#
# A proxy-server switch interrupted by a reboot or a kill: the links already name the target while the containers
# still run the side it left, or the internal nginx-proxy of edge mode is left holding 80/443. webserver.sh must not
# answer "already active, nothing was changed" for such a host, must not start a PHP webserver switch on it, and must
# take the stray internal proxy away before it starts the front. (Clean switches are webserver-proxy-server.test.sh
# and webserver-php-server.test.sh.)
#
#   bash tests/scripts/webserver-interrupted-switch.test.sh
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

# What runs, from files the test sets: $TMP/front (the label of a *running* sites-http, empty while it restarts;
# $TMP/front-any is what `compose ps` lists without --status, a restarting one included),
# $TMP/internal (an internal nginx-proxy container exists), $TMP/internal-running (and it runs), $TMP/backend (the
# label of the running sites-backend). Every other call is recorded in $TMP/calls.
docker() {
    local args="$*"
    case "$args" in
    *" ps sites-http --format"*"--status running"*) [ ! -s "$TMP/front" ] || printf 'com.panelalpha.webserver=%s\n' "$(cat "$TMP/front")" ;;
    *" ps sites-http --format"*) printf 'com.panelalpha.webserver=%s\n' "$(cat "$TMP/front-any" 2>/dev/null || cat "$TMP/front")" ;;
    "ps -aq "*"service=sites-proxy"*) [ ! -f "$TMP/internal" ] || echo internal-id ;;
    "ps -q "*"service=sites-proxy --filter status=running"*) [ ! -f "$TMP/internal-running" ] || echo internal-id ;;
    "ps -aq "*"service=sites-backend"*) [ ! -s "$TMP/backend" ] || echo backend-id ;;
    "ps --filter "*"service=sites-backend --format "*) cat "$TMP/backend" 2>/dev/null || true ;;
    "rm -f internal-id")
        echo "remove-internal" >>"$TMP/calls"
        rm -f "$TMP/internal" "$TMP/internal-running"
        ;;
    *) echo "${args#compose -f "$ENGINE_DIR"/docker-compose.yml }" >>"$TMP/calls" ;;
    esac
}
ensure_service_image() { echo "image:$1" >>"$TMP/calls"; }

engine() { # <front link> <php server link> <internal link> <running front label> [internal: stray|running]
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
    ln -sfn "$ENGINE_DIR/docker-compose.yml-proxy-internal-$3" "$ENGINE_DIR/docker-compose.yml-proxy-internal"
    rm -f "$TMP/calls" "$TMP/internal" "$TMP/internal-running" "$TMP/backend" "$TMP/front-any"
    printf '%s' "$4" >"$TMP/front"
    [ "$2" = account ] || printf '%s' "$2" >"$TMP/backend"
    case "${5:-}" in
    stray) touch "$TMP/internal" ;;
    running) touch "$TMP/internal" "$TMP/internal-running" ;;
    esac
    touch "$TMP/calls"
    SERIAL_NO=""
}
calls() { tr '\n' ',' <"$TMP/calls" | sed 's/,$//'; }

# --- the "already active" decision of --proxy-server

engine nginx-proxy apache none nginx-proxy
proxy_server_running_as nginx-proxy none apache
check "a clean nginx-proxy front with apache behind it is already active" "0" "$?"

engine apache account nginx-proxy apache running
proxy_server_running_as apache nginx-proxy account
check "a clean apache edge with its internal nginx-proxy is already active" "0" "$?"

# The reboot 23 s into apache -> nginx-proxy: links at the target, apache still in front, the internal proxy left.
engine nginx-proxy apache none apache stray
proxy_server_running_as nginx-proxy none apache
check "links at nginx-proxy while apache holds 80/443 is not already active" "1" "$?"

engine nginx-proxy apache none nginx-proxy stray
proxy_server_running_as nginx-proxy none apache
check "an internal nginx-proxy left beside the front is not already active" "1" "$?"

engine nginx-proxy apache none ""
echo nginx-proxy >"$TMP/front-any"
proxy_server_running_as nginx-proxy none apache
check "a front that restarts (it cannot bind 80/443) is not already active" "1" "$?"

engine nginx-proxy apache none nginx-proxy
: >"$TMP/backend"
proxy_server_running_as nginx-proxy none apache
check "nginx-proxy without the apache it should send PHP sites to is not already active" "1" "$?"

engine apache account nginx-proxy apache stray
proxy_server_running_as apache nginx-proxy account
check "an apache edge whose internal nginx-proxy is not running is not already active" "1" "$?"

engine apache account nginx-proxy nginx-proxy running
proxy_server_running_as apache nginx-proxy account
check "links at the apache edge while nginx-proxy still holds 80/443 is not already active" "1" "$?"

engine nginx-proxy apache none apache stray
out=$( (
    wait_for() { return 0; }
    sleep() { :; }
    wait_php_webserver_listening() { return 0; }
    check_php_site() { return 0; }
    rebuild_projects_for_stack() { :; }
    switch_proxy_server nginx-proxy
) 2>&1)
check "so the repair the operator asks for is not answered 'nothing was changed'" "0" "$(grep -c "already 'nginx-proxy'; nothing was changed" <<<"$out")"

# --- the PHP webserver switch on such a host

engine nginx-proxy apache none apache stray
out=$( (set_webserver account) 2>&1)
code=$?
check "a PHP webserver switch half-way through a proxy-server switch is refused" "1" "$code"
check "  and says how to finish it" "1" "$(grep -c "Switch the proxy server again first (webserver.sh --proxy-server nginx-proxy)" <<<"$out")"
check "  touching nothing" "" "$(calls)"

engine nginx-proxy apache none apache
out=$( (set_webserver account) 2>&1)
check "the edge server still in front without the stray proxy is refused too" "1 1" "$? $(grep -c "'apache' still holds 80/443" <<<"$out")"

# The front restarting on "Address already in use" was read as running nginx-proxy: the remedy the failed rollback
# printed (switch the PHP webserver to apache again) answered "already active".
engine nginx-proxy apache none ""
echo nginx-proxy >"$TMP/front-any"
already_active apache
check "a front that restarts does not make the PHP webserver already active" "1" "$?"

engine nginx-proxy apache none nginx-proxy stray
already_active apache
check "nor does an internal nginx-proxy left holding the front's ports" "1" "$?"

engine nginx-proxy apache none nginx-proxy
already_active apache
check "a clean host still is already active" "0" "$?"

# --- the front is started only once the stray internal proxy is gone

engine nginx-proxy account none nginx-proxy stray
ensure_nginx_proxy_front >/dev/null 2>&1
check "the internal nginx-proxy left from edge mode is removed before the front is checked" "remove-internal,rm -sf sites-proxy" "$(calls)"
check "  and nothing of it is left" "" "$(service_containers sites-proxy)"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
