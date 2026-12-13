#!/bin/bash
#
# webserver.sh --proxy-server moves the front on 80/443 between nginx-proxy and a customer's edge server. (The PHP
# webserver's own switch, and its refusal in edge mode, is tests/scripts/webserver-php-server.test.sh.) Both sides
# are rendered first, the inner server starts and is checked before the front moves, and a step that fails rolls the
# host state back and exits non-zero without printing success.
#
#   bash tests/scripts/webserver-proxy-server.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
# shellcheck source=./test-network.sh
. "$ROOT/tests/scripts/test-network.sh"
TENANT_MOVED_FROM=$(tn_add "$TN_TENANT_ACCOUNT" -4)
TENANT_KEPT=$(tn_add "$TN_TENANT_ACCOUNT" -3)
TENANT_MOVED_TO=$(tn_add "$TN_TENANT_ACCOUNT" -1)
TENANT_NEW="$TN_TENANT_ACCOUNT"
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
    "ps -aq --filter label=com.docker.compose.project="*) return 0 ;;
    # The containers that run: the internal nginx-proxy while the link includes it, the shared PHP webserver the link
    # names. (The interrupted states are tests/scripts/webserver-interrupted-switch.test.sh.)
    "ps -q --filter "*"service=sites-proxy --filter status=running"*) [ "$(internal_link)" != nginx-proxy ] || echo internal-id ;;
    "ps --filter "*"service=sites-backend --format "*) [ "$(php_server_link)" = account ] || php_server_link ;;
    *" ps sites-http --format"*) printf 'com.panelalpha.webserver=%s\n' "$(current_proxy_server)" ;;
    *" ps -a sites-http"*) return 0 ;;
    *" exec core php artisan system:webserver:render"*) echo "render" >>"$TMP/calls" ;;
    *" exec core php artisan users:rebuild --all --wait-for-deploys"*)
        # $TMP/deploying: a project deploys for longer than the wait; $TMP/deploy-ends: it is done within it.
        echo "wait-deploys" >>"$TMP/calls"
        # Whether the old front still served the sites while it waited.
        if [ -f "$TMP/front-down" ]; then echo down; else echo serving; fi >"$TMP/front-while-waiting"
        if [ -f "$TMP/deploying" ] || [ -f "$TMP/deploy-ends" ]; then
            echo "Waiting for project 'qa12wp' to finish deploying before rebuilding it for the PHP webserver switch"
        fi
        rm -f "$TMP/deploy-ends"
        if [ -f "$TMP/deploying" ]; then
            echo "Project 'qa12wp' is still deploying after waiting 120 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch." >&2
            return 1
        fi
        ;;
    *" exec core php artisan users:rebuild"*)
        echo "rebuild" >>"$TMP/calls"
        [ ! -f "$TMP/addresses-after" ] || mv "$TMP/addresses-after" "$TMP/addresses"
        ;;
    *" up -d --no-deps sites-http"*)
        echo "up-front" >>"$TMP/calls"
        rm -f "$TMP/front-down"
        [ -f "$TMP/fail-front" ] && return 1
        return 0
        ;;
    *" down sites-http"*)
        echo "down-front" >>"$TMP/calls"
        touch "$TMP/front-down"
        ;;
    *" up -d --no-deps sites-proxy"*)
        echo "up-internal" >>"$TMP/calls"
        [ -f "$TMP/fail-internal" ] && return 1
        return 0
        ;;
    *" rm -sf sites-proxy"*) echo "rm-internal" >>"$TMP/calls" ;;
    *" up -d sites-backend"*) echo "up-backend" >>"$TMP/calls" ;;
    *" restart sites-backend"*) echo "restart-backend" >>"$TMP/calls" ;;
    *" rm -sf sites-backend"*) echo "rm-backend" >>"$TMP/calls" ;;
    # The edge server builds from this tree (its sources hash "src-Dockerfile-edge", engine_image_sources below); the
    # internal nginx-proxy is an image the tree does not build. $TMP/no-image: the host has neither yet.
    *" config --format json"*)
        printf '{"services":{"sites-http":{"image":"img-sites-http","build":{"context":"/ctx","dockerfile":"Dockerfile-edge"}},"sites-backend":{"image":"img-sites-backend","build":{"context":"/ctx","dockerfile":"Dockerfile-edge"}},"sites-proxy":{"image":"img-sites-proxy"}}}\n'
        ;;
    "image inspect --format "*"img-"*)
        [ ! -f "$TMP/no-image" ] || [ -f "$TMP/have-${args##* }" ] || return 1
        if [ -f "$TMP/stale-image" ]; then echo src-old; else echo src-Dockerfile-edge; fi
        ;;
    "image inspect img-"*) [ ! -f "$TMP/no-image" ] ;;
    "image inspect "*) return 0 ;;
    "images --filter label="*) ;;
    *" pull --policy always --quiet --ignore-pull-failures "*)
        echo "pull:${args##* }" >>"$TMP/calls"
        touch "$TMP/have-img-${args##* }"
        ;;
    *" pull --quiet "*) echo "pull:${args##* }" >>"$TMP/calls" ;;
    *" run --rm --no-deps --entrypoint sh "*)
        # The image's defaults, copied into the config directory the way the real image would.
        local service=${args#* --entrypoint sh }
        service=${service%% *}
        echo "seed:$service" >>"$TMP/calls"
        mkdir -p "$ENGINE_DIR/webserver-config/litespeed" "$ENGINE_DIR/webserver-config/openlitespeed"
        touch "$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml" "$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf"
        ;;
    *) echo "${args#compose -f "$ENGINE_DIR"/docker-compose.yml }" >>"$TMP/calls" ;;
    esac
}
sleep() { :; }
wait_for() { "$1"; }
engine_image_sources() { echo "src-$2"; }
engine_published_sources() { [ -f "$TMP/unpublished" ] || echo src-Dockerfile-edge; }
# Per front, so a rollback's own check of the previous front is told apart from the new one's.
front_answers() { [ ! -f "$TMP/fail-answer-$(current_proxy_server)" ]; }
php_webserver_listening() { [ ! -f "$TMP/fail-backend" ]; }
internal_proxy_answers() { [ ! -f "$TMP/fail-internal-answer" ]; }
internal_port_usable() { [ ! -f "$TMP/fail-internal-port" ]; }
report_php_sites() { echo "report-php-sites:$1" >>"$TMP/calls"; }
# The tenant network's containers and addresses: $TMP/addresses, replaced by $TMP/addresses-after when the projects
# are rebuilt.
tenant_addresses() { cat "$TMP/addresses" 2>/dev/null || true; }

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
    rm -f "$TMP/calls" "$TMP/fail-front" "$TMP/fail-internal" "$TMP/fail-answer"-* "$TMP/fail-internal-answer" "$TMP/fail-backend" \
        "$TMP/fail-internal-port" "$TMP/addresses" "$TMP/addresses-after" "$TMP/deploying" "$TMP/deploy-ends" "$TMP/front-down" \
        "$TMP/front-while-waiting"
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
check "render, then the internal proxy, then the front, the backend goes, and the PHP sites are asked" \
    "render,wait-deploys,rm-backend,down-front,up-internal,up-front,rebuild,report-php-sites:apache" "$(calls)"
check "and it says what serves what" "1" "$(grep -c "The proxy server is now 'apache' on 80/443, serving the PHP sites itself" <<<"$out")"

engine apache account
out=$( (switch_proxy_server nginx-proxy) 2>&1)
check "apache back to nginx-proxy: nginx-proxy takes the front" "nginx-proxy" "$(front_link)"
check "and apache becomes the shared PHP server behind it" "apache" "$(php_server_link)"
check "with no internal proxy any more" "none" "$(internal_link)"
check "render, the internal one goes, the front, then the PHP server before the projects are rebuilt" \
    "render,wait-deploys,rm-internal,down-front,up-front,up-backend,rebuild" "$(calls)"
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

engine apache account nginx-proxy
out=$( (set_webserver nginx) 2>&1)
code=$( (set_webserver nginx) >/dev/null 2>&1; echo $?)
check "in edge mode the PHP webserver is the edge server" "1" "$code"
check "and the message says how to get one back" "1" "$(grep -c "in edge mode the PHP webserver is the edge server itself" <<<"$out")"
check "nothing was switched" "0" "$(grep -c . "$TMP/calls")"

engine nginx-proxy account
touch "$TMP/fail-answer-nginx"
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

engine nginx-proxy account
touch "$TMP/fail-internal-answer"
code=$( (switch_proxy_server nginx) >/dev/null 2>&1; echo $?)
check "an internal proxy that does not answer on loopback fails the switch" "1" "$code"

# Its port is tried before anything moves: one that cannot be used fails the switch with the front where it was.
engine nginx-proxy account
touch "$TMP/fail-internal-port"
out=$( (switch_proxy_server apache) 2>&1)
code=$( (switch_proxy_server apache) >/dev/null 2>&1; echo $?)
check "a loopback port the internal proxy cannot use fails the switch" "1" "$code"
check "  before anything moves: no render, no container touched, the links as they were" "|nginx-proxy none account" \
    "$(calls)|$(front_link) $(internal_link) $(php_server_link)"
check "  and it says the front still serves" "1" "$(grep -c "nothing was changed, and 'nginx-proxy' still serves 80/443" <<<"$out")"

engine nginx-proxy account
(main --proxy-server openlitespeed) >/dev/null 2>&1
check "main --proxy-server takes a name" "openlitespeed nginx-proxy" "$(front_link) $(internal_link)"

engine nginx-proxy account
(main --proxy-server=nginx-proxy) >/dev/null 2>&1
check "main --proxy-server=<name> too" "nginx-proxy none" "$(front_link) $(internal_link)"

# A first (Open)LiteSpeed at the edge has no httpd_config: its image's defaults are copied in, through the front's own
# service, before anything is rendered into it.
engine nginx-proxy account
(switch_proxy_server openlitespeed) >/dev/null 2>&1
check "a first OpenLiteSpeed edge is seeded from its image before the render" "seed:sites-http,render" \
    "$(grep -E '^(seed:|render)' "$TMP/calls" | head -n2 | paste -sd,)"
(switch_proxy_server openlitespeed) >/dev/null 2>&1
check "and only while its config is missing" "1" "$(grep -c '^seed:' "$TMP/calls")"

# A failed edge switch from nginx-proxy with a shared PHP webserver puts that webserver back: the switch removed it.
engine nginx-proxy apache
touch "$TMP/fail-answer-nginx"
out=$( (switch_proxy_server nginx) 2>&1)
check "the rollback restores the shared PHP webserver it removed" "apache 1" \
    "$(php_server_link) $(grep -c -- 'up -d --force-recreate sites-backend' "$TMP/calls")"

# Back to nginx-proxy with a shared PHP webserver that never listens on 8098: not a success.
engine apache account nginx-proxy
touch "$TMP/fail-backend"
out=$( (switch_proxy_server nginx-proxy) 2>&1)
code=$?
check "a shared PHP webserver that never listens fails the switch" "1 0" \
    "$code $(grep -c "The proxy server is now" <<<"$out")"
check "  and apache is the edge again" "apache nginx-proxy account" "$(front_link) $(internal_link) $(php_server_link)"
check "  with the shared PHP webserver's container gone" "1" "$(grep -c '^rm-backend$' "$TMP/calls")"

# A rollback whose own front does not answer does not claim it serves.
engine nginx-proxy account
touch "$TMP/fail-answer-nginx" "$TMP/fail-answer-nginx-proxy"
out=$( (switch_proxy_server nginx) 2>&1)
check "a rollback that does not bring the front back says so" "0 1" \
    "$(grep -c "serving 80/443 again" <<<"$out") $(grep -c "does not answer on 80/443 either" <<<"$out")"

# Coming back from an edge to nginx-proxy with no shared PHP webserver, the message names what serves PHP sites.
engine nginx-proxy account nginx-proxy
out=$( (switch_proxy_server nginx-proxy) 2>&1)
check "nginx-proxy in front again with account PHP says so" "1" \
    "$(grep -c "The proxy server is now 'nginx-proxy' on 80/443; Apache in each account container serves PHP sites behind it" <<<"$out")"

# A host that never ran the edge server: its image, and the internal nginx-proxy's, arrive before the front comes down.
engine nginx-proxy account
touch "$TMP/no-image"
out=$( (switch_proxy_server openlitespeed) 2>&1)
check "the images the swap starts are fetched while the old front still serves" \
    "seed:sites-http,render,pull:sites-http,pull:sites-proxy,wait-deploys,rm-backend,down-front,up-internal,up-front,rebuild,report-php-sites:openlitespeed" "$(calls)"
rm -f "$TMP/no-image" "$TMP"/have-*

# A host that ran the edge server before an update changed its image: the copy it keeps is rebuilt from this engine.
engine nginx-proxy account
touch "$TMP/stale-image" "$TMP/unpublished"
out=$( (switch_proxy_server openlitespeed) 2>&1)
check "an edge image built from other sources is rebuilt before the front comes down" \
    "seed:sites-http,render,build --build-arg PANELALPHA_SOURCES=src-Dockerfile-edge sites-http,wait-deploys,rm-backend" \
    "$(calls | cut -d, -f1-5)"
check "and says why" "1" "$(grep -c "The sites-http image img-sites-http was built from other sources; building it from this engine" <<<"$out")"
rm -f "$TMP/stale-image" "$TMP/unpublished"

# (Open)LiteSpeed resolves a PHP site's handler address once, at its start, and keeps it through a graceful restart: a
# project the rebuild put on another address is 503 until the server restarts.
printf 'fresh7dck %s/16\nfresh7wp %s/16\n' "$TENANT_KEPT" "$TENANT_MOVED_FROM" >"$TMP/tenants-before"
for ls in litespeed openlitespeed; do
    engine nginx-proxy account
    cp "$TMP/tenants-before" "$TMP/addresses"
    printf 'fresh7dck %s/16\nfresh7wp %s/16\nnewproject %s/16\n' "$TENANT_KEPT" "$TENANT_MOVED_TO" "$TENANT_NEW" >"$TMP/addresses-after"
    out=$( (switch_proxy_server "$ls") 2>&1)
    check "$ls at the edge: a project the rebuild moved restarts it, before the sites are asked" \
        "seed:sites-http,render,wait-deploys,rm-backend,down-front,up-internal,up-front,rebuild,restart sites-http,report-php-sites:$ls" "$(calls)"
    check "  and says which" "1" "$(grep -c "Restarting '$ls': it keeps the addresses it resolved at its start, and the rebuild moved fresh7wp" <<<"$out")"
done

engine nginx-proxy account
cp "$TMP/tenants-before" "$TMP/addresses"
printf 'fresh7dck %s/16\nfresh7wp %s/16\nnewproject %s/16\n' "$TENANT_KEPT" "$TENANT_MOVED_FROM" "$TENANT_NEW" >"$TMP/addresses-after"
(switch_proxy_server litespeed) >/dev/null 2>&1
check "projects on the addresses it resolved, and a new one it never did, leave it running" \
    "seed:sites-http,render,wait-deploys,rm-backend,down-front,up-internal,up-front,rebuild,report-php-sites:litespeed" "$(calls)"

engine nginx-proxy account
cp "$TMP/tenants-before" "$TMP/addresses"
printf 'fresh7wp %s/16\n' "$TENANT_MOVED_TO" >"$TMP/addresses-after"
(switch_proxy_server apache) >/dev/null 2>&1
check "apache resolves a handler per request: a moved project does not restart it" \
    "render,wait-deploys,rm-backend,down-front,up-internal,up-front,rebuild,report-php-sites:apache" "$(calls)"

# Back from an (Open)LiteSpeed edge it becomes the shared PHP webserver: it listens on 8098 before the rebuild, so a PHP
# site is down only while its own project is rebuilt, not for the whole rebuild.
# It resolves the handlers' addresses once, so a project the rebuild moved restarts it afterwards.
for ls in litespeed openlitespeed; do
    engine "$ls" account nginx-proxy
    cp "$TMP/tenants-before" "$TMP/addresses"
    # fresh7wp on another address after the rebuild, fresh7dck where it was.
    sed 's#^\(fresh7wp\) .*#\1 another-address#' "$TMP/tenants-before" >"$TMP/addresses-after"
    out=$( (switch_proxy_server nginx-proxy) 2>&1)
    check "$ls back to nginx-proxy: the PHP webserver starts before the rebuild, a moved project restarts it" \
        "seed:sites-backend,render,wait-deploys,rm-internal,down-front,up-front,up-backend,rebuild,restart-backend" "$(calls)"
    check "  and says which" "1" "$(grep -c "Restarting '$ls': it keeps the addresses it resolved at its start, and the rebuild moved fresh7wp" <<<"$out")"
    check "  and logs when it listens" "1" "$(grep -c "\] the '$ls' PHP webserver listens on $PHP_WEBSERVER_HOST:$PHP_WEBSERVER_PORT" <<<"$out")"
done

engine openlitespeed account nginx-proxy
cp "$TMP/tenants-before" "$TMP/addresses"
(switch_proxy_server nginx-proxy) >/dev/null 2>&1
check "  no project moved: no restart after the rebuild" \
    "seed:sites-backend,render,wait-deploys,rm-internal,down-front,up-front,up-backend,rebuild" "$(calls)"

# nginx-proxy in front already (a new LiteSpeed serial number): the running PHP webserver is restarted onto its new
# configuration, still before the rebuild.
engine nginx-proxy litespeed
mkdir -p "$ENGINE_DIR/webserver-config/litespeed" && touch "$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml"
prepare_litespeed_serial() { :; }
SERIAL_NO=TEST-SERIAL
(switch_proxy_server nginx-proxy) >/dev/null 2>&1
check "nginx-proxy again with a new serial: the PHP webserver restarts before the rebuild" \
    "render,wait-deploys,rm-internal,down-front,up-front,up-backend,restart-backend,rebuild" "$(calls)"
SERIAL_NO=""

check "the moved containers are those on another address now" "b c" \
    "$(tenant_addresses() { printf 'a 1\nb 5\nc 6\nd 4\n'; }; moved_tenant_addresses "$(printf 'a 1\nb 2\nc 3\ne 9\n')")"
check "  none moved: nothing" "" \
    "$(tenant_addresses() { printf 'a 1\n'; }; moved_tenant_addresses "$(printf 'a 1\n')")"
# A project that is deploying is waited for while the current front still serves its sites: the rebuild after the
# swap waits for it too, but by then every PHP site would answer 503 for the whole wait.
engine nginx-proxy account
touch "$TMP/deploy-ends"
out=$( (switch_proxy_server apache) 2>&1)
code=$?
check "a deploy that ends within the wait is waited for before the front goes down" \
    "0 serving render,wait-deploys,rm-backend,down-front,up-internal,up-front,rebuild,report-php-sites:apache" \
    "$code $(cat "$TMP/front-while-waiting") $(calls)"
check "  and says which project it waits for" "1" "$(grep -c "Waiting for project 'qa12wp' to finish deploying" <<<"$out")"

engine nginx-proxy account
touch "$TMP/deploying"
(switch_proxy_server apache) >"$TMP/out" 2>"$TMP/err"
code=$?
out=$(cat "$TMP/out")
err=$(tail -n1 "$TMP/err")
check "a deploy that outlasts the wait refuses the switch before anything stops" \
    "1 render,wait-deploys,render" "$code $(calls)"
check "  the front, PHP webserver and internal links are as they were" "nginx-proxy account none" \
    "$(front_link) $(php_server_link) $(internal_link)"
check "  it says the front still serves, and no success" "1 0" \
    "$(grep -c "The proxy server is still 'nginx-proxy'; nothing was stopped" <<<"$out") $(grep -c "The proxy server is now" <<<"$out")"
check "  the last stderr line names the project" \
    "The proxy server was not switched to apache: project 'qa12wp' is still deploying after waiting 120 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch." \
    "$err"

# From an edge back to nginx-proxy the refusal keeps the edge, its internal nginx-proxy and the account PHP stack.
engine apache account nginx-proxy
touch "$TMP/deploying"
code=$( (switch_proxy_server nginx-proxy) >/dev/null 2>&1; echo $?)
check "a refused switch back to nginx-proxy leaves the edge as it was" "1 apache account nginx-proxy render,wait-deploys,render" \
    "$code $(front_link) $(php_server_link) $(internal_link) $(calls)"

# In the window with nothing on 80/443 compose starts only the servers swapped in: core and the rest already run, and a
# check or recreation of a dependency would be downtime. (The stub records an `up` without --no-deps as itself.)
body=$(sed -n '/^switch_proxy_server() {/,/^}$/p' "$ROOT/scripts/webserver.sh")
check "the swap starts the new servers without their dependencies" \
    "0" "$(grep -A0 'docker-compose.yml up -d sites-\(http\|proxy\) || rollback$' <<<"$body" | grep -vc 'rollback()' || true)"
check "and logs where the switch's time goes" "1" "$(grep -c 'switch_mark "${server} answers on 80/443"' <<<"$body")"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
