#!/bin/bash
#
# webserver.sh --php-webserver (or --set) changes only the PHP webserver behind the nginx-proxy proxy server. It
# points the host-state link docker-compose.yml-php-server at a variant, seeds a first (Open)LiteSpeed's config,
# renders and starts the new PHP webserver before the projects are rebuilt, checks that a PHP site answers through
# the proxy server, puts the previous PHP webserver back when it does not, and removes what the previous one left.
#
#   bash tests/scripts/webserver-php-server.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
# shellcheck source=./test-network.sh
. "$ROOT/tests/scripts/test-network.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# shellcheck source=../../scripts/webserver.sh
source "$ROOT/scripts/webserver.sh" >/dev/null 2>&1
BROKER_LIB="$TMP/no-broker"
WAIT_SECONDS=4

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

# What the host does, from files the test sets: $TMP/front (sites-http's label), $TMP/fail-render, $TMP/fail-rebuild,
# $TMP/never-listens, and $TMP/bad-<PHP webserver> for a PHP site answering 502 through that one.
php_server_link() { readlink "$ENGINE_DIR/docker-compose.yml-php-server" | sed 's#.*/docker-compose.yml-php-server-##'; }
log() { echo "$1" >>"$TMP/calls"; }
docker() {
    local args="$*"
    case "$args" in
    *" ps sites-http --format"*) printf 'com.panelalpha.webserver=%s\n' "$(cat "$TMP/front")" ;;
    *" ps -a sites-http"*) return 0 ;;
    *" run --rm --no-deps --entrypoint sh sites-backend"*)
        log "seed:$(php_server_link)"
        case "$(php_server_link)" in
        litespeed) echo '<httpServerConfig/>' >"$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml" ;;
        openlitespeed) echo 'serverName engine' >"$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf" ;;
        esac
        ;;
    *" exec core php artisan system:php-webserver:render"*)
        log "render-php-webserver:$(php_server_link)"
        [ ! -f "$TMP/fail-render" ]
        ;;
    *" exec core php artisan users:rebuild"*)
        log "rebuild:$(php_server_link)"
        [ ! -f "$TMP/fail-rebuild" ]
        ;;
    *" up -d sites-backend"* | *" up -d --force-recreate sites-backend"*)
        log "start:$(php_server_link)"
        [ -f "$TMP/never-listens" ] || echo up >"$TMP/listening"
        ;;
    *" rm -sf sites-backend"*)
        log "stop-php-webserver"
        rm -f "$TMP/listening"
        ;;
    *" logs "*) ;;
    *) log "${args#compose -f "$ENGINE_DIR"/docker-compose.yml }" ;;
    esac
}
ss() { [ -f "$TMP/listening" ] && echo "LISTEN 0 511 $TN_LOOPBACK:8098 $TN_ANY:*"; return 0; }
curl() {
    log "probe"
    if [ -f "$TMP/bad-$(php_server_link)" ]; then echo 502; else echo 200; fi
}
sleep() { :; }

engine() { # <running front> <php webserver> [a PHP site routed to it]
    ENGINE_DIR="$TMP/engine-$RANDOM"
    mkdir -p "$ENGINE_DIR/webserver-config/nginx-proxy/vhosts"
    for v in apache nginx litespeed openlitespeed; do mkdir -p "$ENGINE_DIR/webserver-config/$v/vhosts"; done
    # update-cloudflare-ips.sh writes here at install: the directories are never empty.
    echo x >"$ENGINE_DIR/webserver-config/litespeed/cloudflare-realip.xml"
    echo x >"$ENGINE_DIR/webserver-config/openlitespeed/cloudflare-realip.conf"
    for v in apache nginx nginx-proxy litespeed openlitespeed; do
        printf 'services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver=%s\n' "$v" >"$ENGINE_DIR/docker-compose.yml-$v"
    done
    for v in account apache nginx litespeed openlitespeed; do
        printf 'services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server=%s\n' "$v" >"$ENGINE_DIR/docker-compose.yml-php-server-$v"
    done
    cp "$ENGINE_DIR/docker-compose.yml-$1" "$ENGINE_DIR/docker-compose.yml-webserver"
    ln -s "$ENGINE_DIR/docker-compose.yml-php-server-$2" "$ENGINE_DIR/docker-compose.yml-php-server"
    echo "$1" >"$TMP/front"
    rm -f "$TMP/calls" "$TMP/fail-render" "$TMP/fail-rebuild" "$TMP/never-listens" "$TMP/listening" "$TMP"/bad-*
    [ "$2" = account ] || echo up >"$TMP/listening"
    touch "$TMP/calls"
    SERIAL_NO=""
    if [ "${3:-}" = site ]; then site_vhost; fi
}
# A PHP site as nginx-proxy renders it, routed to whatever the link names when the test asks for the probe.
site_vhost() {
    printf 'server {\n    listen %s:80;\n    location / {\n        proxy_pass http://%s:8098;\n    }\n}\n' "$TN_DOCUMENTATION_3" "$TN_LOOPBACK" \
        >"$ENGINE_DIR/webserver-config/nginx-proxy/vhosts/shop.test.conf"
    printf 'server {\n    listen %s:80;\n    location / {\n        proxy_pass http://$userhost:80;\n    }\n}\n' "$TN_DOCUMENTATION_3" \
        >"$ENGINE_DIR/webserver-config/nginx-proxy/vhosts/blog.test.conf"
}
calls() { tr '\n' ',' <"$TMP/calls" | sed 's/,$//'; }
run() { out=$( (set_webserver "$1") 2>&1); code=$?; }

engine nginx-proxy account
run apache
check "account -> apache: the link names apache" "apache" "$(php_server_link)"
check "apache is rendered and listening before the projects are rebuilt" \
    "render-php-webserver:apache,stop-php-webserver,start:apache,rebuild:apache" "$(calls)"
check "and it says so" "0 1" "$code $(grep -c "The PHP webserver is now 'apache', behind the nginx-proxy proxy server" <<<"$out")"

engine nginx-proxy apache
run nginx-proxy
check "nginx-proxy means Apache in each account container again" "account" "$(php_server_link)"
check "the shared one keeps serving until every project is back in its container" \
    "rebuild:account,stop-php-webserver" "$(calls)"

engine nginx-proxy nginx
run account
check "account is the same as nginx-proxy" "account" "$(php_server_link)"

engine nginx-proxy apache
run apache
check "the PHP webserver already running is not switched again" "0 " "$code $(calls)"
check "and says so" "1" "$(grep -c "The PHP webserver is already 'apache'" <<<"$out")"

engine nginx-proxy apache
SERIAL_NO=ABC
(set_webserver apache) >/dev/null 2>&1
check "a serial number is a change of its own" "1" "$(grep -c rebuild "$TMP/calls")"

for ls in litespeed openlitespeed; do
    engine nginx-proxy account
    run "$ls"
    check "a first $ls is seeded from its image although its directory is not empty" \
        "seed:$ls,render-php-webserver:$ls,stop-php-webserver,start:$ls,rebuild:$ls" "$(calls)"
done

engine nginx-proxy account
echo '<httpServerConfig/>' >"$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml"
run litespeed
check "a LiteSpeed that has its config is not seeded again" \
    "render-php-webserver:litespeed,stop-php-webserver,start:litespeed,rebuild:litespeed" "$(calls)"

engine apache account
run apache
check "a 1.x apache front moves behind nginx-proxy" "nginx-proxy apache" \
    "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver" 2>/dev/null || readlink "$ENGINE_DIR/docker-compose.yml-webserver") $(php_server_link)"
check "its compose copy is kept" "apache" "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver.pre-php-server")"
check "the front is taken down and nginx-proxy started before the PHP webserver" \
    "down sites-http,up -d sites-http,render-php-webserver:apache,stop-php-webserver,start:apache,rebuild:apache" "$(calls)"

# A PHP site is asked through the proxy server once the switch is done.
engine nginx-proxy account site
run apache
check "a PHP site answers through the proxy server: the switch is done" "0 apache" "$code $(php_server_link)"
check "and it was asked" "1" "$(grep -c probe "$TMP/calls")"

# Failures: exit 1, a clear message, and the previous PHP webserver back.
engine nginx-proxy account site
touch "$TMP/bad-apache"
run apache
check "a site that answers 502 through apache fails the switch" "1" "$code"
check "with a message naming it" "1" "$(grep -c "shop.test still answers 502 through nginx-proxy" <<<"$out")"
check "and account is put back" "account" "$(php_server_link)"
check "which says so" "1" "$(grep -c "The PHP webserver is 'account' again" <<<"$out")"

engine nginx-proxy account site
touch "$TMP/never-listens"
run nginx
check "a PHP webserver that never listens on the loopback port fails before any project is rebuilt" \
    "1 0 account" "$code $(grep -c 'rebuild:nginx' "$TMP/calls") $(php_server_link)"
check "and says so" "1" "$(grep -c "The nginx PHP webserver did not start listening on $TN_LOOPBACK:8098" <<<"$out")"
check "account comes back without rebuilding every project" "0" "$(grep -c 'rebuild:' "$TMP/calls")"

engine nginx-proxy apache site
touch "$TMP/fail-render"
run litespeed
check "a shared one that fails before the rebuild has the previous shared one started again" \
    "1 apache 0" "$code $(php_server_link) $(grep -c 'rebuild:' "$TMP/calls")"
check "  as its last step" "start:apache" "$(tail -n1 "$TMP/calls")"

engine nginx-proxy apache site
touch "$TMP/fail-rebuild"
run nginx
check "a failed project rebuild fails the switch and puts apache back" "1 apache" "$code $(php_server_link)"
check "with a message" "1" "$(grep -c "Rebuilding the projects for the nginx PHP webserver failed" <<<"$out")"

engine nginx-proxy account site
touch "$TMP/fail-render"
run litespeed
check "a configuration that cannot be rendered fails the switch" "1 account" "$code $(php_server_link)"

# What the previous PHP webserver leaves behind goes.
engine nginx-proxy apache
echo x >"$ENGINE_DIR/webserver-config/apache/vhosts/shop.test.conf"
echo x >"$ENGINE_DIR/webserver-config/openlitespeed/vhosts/shop.test.conf.txt"
echo x >"$ENGINE_DIR/webserver-config/openlitespeed/vhosts/shop.test.conf0"
echo x >"$ENGINE_DIR/webserver-config/openlitespeed/vhosts/shop.test.conf"
run nginx
check "the previous PHP webserver's vhosts are removed" "0" "$(find "$ENGINE_DIR/webserver-config/apache/vhosts" -type f | wc -l)"
check "and OpenLiteSpeed's console copies, but not its vhosts" "shop.test.conf" "$(ls "$ENGINE_DIR/webserver-config/openlitespeed/vhosts")"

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
run caddy
check "an unknown webserver is refused" "1 0" "$code $(grep -c . "$TMP/calls")"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
