#!/bin/bash
#
# webserver.sh --php-webserver (or --set) changes only the PHP webserver behind the nginx-proxy proxy server: it points the host-state link
# docker-compose.yml-php-server at a variant, renders before it starts the PHP server (after it for a first
# (Open)LiteSpeed, which seeds its config), and moves a 1.x front that is not nginx-proxy.
#
#   bash tests/scripts/webserver-php-server.test.sh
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

# Every compose call, shortened to what it does; `ps sites-http` answers with the running front's label.
docker() {
    local args="$*"
    case "$args" in
    *" ps sites-http --format"*) printf 'com.panelalpha.webserver=%s\n' "$(cat "$TMP/front")" ;;
    *" ps -a sites-http"*) return 0 ;;
    *" exec core php artisan users:rebuild"*)
        echo "render" >>"$TMP/calls"
        ;;
    *" up -d sites-backend"*)
        echo "start-php-server" >>"$TMP/calls"
        if [ -f "$TMP/seeds" ]; then cat "$TMP/seeds" >"$(cat "$TMP/seeds-to")"; fi
        ;;
    *)
        echo "${args#compose -f "$ENGINE_DIR"/docker-compose.yml }" >>"$TMP/calls"
        ;;
    esac
}
sleep() { :; }

engine() { # <running front> <php server or account>
    ENGINE_DIR="$TMP/engine-$RANDOM"
    mkdir -p "$ENGINE_DIR/webserver-config"
    for v in apache nginx nginx-proxy litespeed openlitespeed; do
        printf 'services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver=%s\n' "$v" >"$ENGINE_DIR/docker-compose.yml-$v"
    done
    for v in account apache nginx litespeed openlitespeed; do
        printf 'services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server=%s\n' "$v" >"$ENGINE_DIR/docker-compose.yml-php-server-$v"
    done
    cp "$ENGINE_DIR/docker-compose.yml-$1" "$ENGINE_DIR/docker-compose.yml-webserver"
    ln -s "$ENGINE_DIR/docker-compose.yml-php-server-$2" "$ENGINE_DIR/docker-compose.yml-php-server"
    echo "$1" >"$TMP/front"
    rm -f "$TMP/calls" "$TMP/seeds" "$TMP/seeds-to"
    touch "$TMP/calls"
    SERIAL_NO=""
}
calls() { tr '\n' ',' <"$TMP/calls" | sed 's/,$//'; }
php_server_link() { readlink "$ENGINE_DIR/docker-compose.yml-php-server" | sed 's#.*/docker-compose.yml-php-server-##'; }

engine nginx-proxy account
out=$( (set_webserver apache) 2>&1)
check "apache behind the front: the link names it" "apache" "$(php_server_link)"
check "the old PHP server goes, the render runs before apache starts" \
    "rm -sf sites-backend,up -d sites-http,render,start-php-server,restart sites-backend" "$(calls)"
check "the front is left alone" "nginx-proxy" "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver")"
check "and says what serves PHP now" "1" "$(grep -c "The PHP webserver is now 'apache', behind the nginx-proxy proxy server" <<<"$out")"

engine nginx-proxy apache
(set_webserver nginx-proxy) >/dev/null 2>&1
check "nginx-proxy means Apache in each account container again" "account" "$(php_server_link)"
check "with no PHP server to start" "rm -sf sites-backend,up -d sites-http,render" "$(calls)"

engine nginx-proxy nginx
(set_webserver account) >/dev/null 2>&1
check "account is the same as nginx-proxy" "account" "$(php_server_link)"

engine nginx-proxy apache
out=$( (set_webserver apache) 2>&1)
check "the PHP server already running is not switched again" "" "$(calls)"
check "and says so" "1" "$(grep -c "The PHP webserver is already 'apache'" <<<"$out")"

engine nginx-proxy apache
SERIAL_NO=ABC
(set_webserver apache) >/dev/null 2>&1
check "a serial number is a change of its own" "1" "$(grep -c render "$TMP/calls")"

engine nginx-proxy account
echo "listener seeded" >"$TMP/seeds"
echo "$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf" >"$TMP/seeds-to"
(set_webserver openlitespeed) >/dev/null 2>&1
check "a first OpenLiteSpeed starts to seed its config, then is rendered and restarted" \
    "rm -sf sites-backend,up -d sites-http,start-php-server,render,start-php-server,restart sites-backend" "$(calls)"

engine nginx-proxy account
mkdir -p "$ENGINE_DIR/webserver-config/litespeed"
echo "<listener/>" >"$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml"
(set_webserver litespeed) >/dev/null 2>&1
check "a LiteSpeed with a config is rendered before it starts" \
    "rm -sf sites-backend,up -d sites-http,render,start-php-server,restart sites-backend" "$(calls)"

engine apache account
(set_webserver apache) >/dev/null 2>&1
check "a 1.x apache front moves behind nginx-proxy" "nginx-proxy apache" \
    "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver" 2>/dev/null || readlink "$ENGINE_DIR/docker-compose.yml-webserver") $(php_server_link)"
check "its compose copy is kept" "apache" "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver.pre-php-server")"
check "the front is taken down before nginx-proxy comes up" \
    "rm -sf sites-backend,down sites-http,up -d sites-http,render,start-php-server,restart sites-backend" "$(calls)"

engine nginx-proxy account
(main --php-webserver nginx) >/dev/null 2>&1
check "main --php-webserver switches the PHP webserver" "nginx" "$(php_server_link)"

engine nginx-proxy account
(main --php-webserver=litespeed) >/dev/null 2>&1
check "main --php-webserver=<name> too" "litespeed" "$(php_server_link)"

engine nginx-proxy account
(main --set apache) >/dev/null 2>&1
check "main --set stays an alias" "apache" "$(php_server_link)"

engine nginx-proxy account
out=$( (set_webserver caddy) 2>&1)
code=$( (set_webserver caddy) >/dev/null 2>&1; echo $?)
check "an unknown webserver is refused" "1 0" "$code $(grep -c . "$TMP/calls")"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
