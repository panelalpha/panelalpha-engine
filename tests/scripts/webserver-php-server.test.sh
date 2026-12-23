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
TENANT_MOVED_FROM=$(tn_add "$TN_TENANT_ACCOUNT" -4)
TENANT_MOVED_TO=$(tn_add "$TN_TENANT_ACCOUNT" -1)
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# shellcheck source=../../scripts/webserver.sh
source "$ROOT/scripts/webserver.sh" >/dev/null 2>&1
BROKER_LIB="$TMP/no-broker"
WAIT_SECONDS=4
STABLE_SECONDS=9
TRIAL_STABLE_SECONDS=30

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
    # The new PHP webserver started on its own before the running one stops: $TMP/old-compose (no override read),
    # $TMP/preflight-never-listens; $TMP/licence-<PHP webserver> applies to it as to the real start.
    *" -p shared-hosting-preflight "*)
        case "$args" in
        *" config -q"*) [ ! -f "$TMP/old-compose" ] ;;
        *" up -d --no-build --pull never sites-backend"*)
            log "preflight:$(php_server_link)"
            [ -f "$TMP/preflight-never-listens" ] || touch "$TMP/preflight-listening"
            ;;
        *" exec -T sites-backend bash -c "*) [ -f "$TMP/preflight-listening" ] ;;
        *" logs "*)
            [[ "$args" == *"--tail"* ]] || echo x >>"$TMP/preflight-checks"
            [ ! -f "$TMP/licence-$(php_server_link)" ] || echo 'sites-backend-1  | [FATAL] license problem: trial key expired'
            ;;
        *" down "*)
            echo x >>"$TMP/preflight-down"
            rm -f "$TMP/preflight-listening"
            ;;
        *) log "preflight-unknown:$args" ;;
        esac
        ;;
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
    *" exec core php artisan users:rebuild --all --wait-for-deploys"*)
        # $TMP/deploying: a project deploys for longer than the wait; $TMP/deploy-ends: it is done within it.
        log "wait-deploys"
        # What was serving PHP sites while it waited.
        cat "$TMP/backend" >"$TMP/served-while-waiting" 2>/dev/null || echo account >"$TMP/served-while-waiting"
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
        log "rebuild:$(php_server_link)"
        if [ -f "$TMP/deploy-starts-late" ]; then
            # A deploy started after the wait: as the fleet command prints it, the project and why it could not be
            # rebuilt. It has finished by the time the rollback switch rebuilds it, so only this attempt is refused.
            rm -f "$TMP/deploy-starts-late"
            echo "Waiting for project 'qa12wp' to finish deploying before rebuilding it for the PHP webserver switch"
            echo "Project 'qa12wp' is still deploying after waiting 120 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch."
            return 1
        fi
        [ ! -f "$TMP/addresses-after" ] || mv "$TMP/addresses-after" "$TMP/addresses"
        [ ! -f "$TMP/fail-rebuild" ]
        ;;
    *" up -d sites-backend"* | *" up -d --force-recreate sites-backend"*)
        log "start:$(php_server_link)"
        # As compose does: its progress goes to stderr, after anything the switch said there before.
        echo " Container shared-hosting-sites-backend-1 Started " >&2
        echo "$(php_server_link)" >"$TMP/backend"
        [ -f "$TMP/never-listens" ] || echo up >"$TMP/listening"
        ;;
    *" rm -sf sites-backend"*)
        # Against the compose file the link names: account's has no sites-backend, so it would stop nothing.
        [ "$(php_server_link)" = account ] && return 1
        log "stop-php-webserver"
        rm -f "$TMP/listening" "$TMP/backend"
        ;;
    "ps -aq "*"service=sites-backend"*) [ -f "$TMP/backend" ] && echo backend-id ;;
    # No internal nginx-proxy is left over here (tests/scripts/webserver-interrupted-switch.test.sh has one).
    "ps -aq "*"service=sites-proxy"*) return 0 ;;
    # The running sites-backend's label: what $TMP/backend says runs.
    "ps --filter "*"service=sites-backend --format "*) [ ! -f "$TMP/backend" ] || cat "$TMP/backend" ;;
    "rm -f backend-id")
        log "stop-php-webserver"
        rm -f "$TMP/listening" "$TMP/backend"
        ;;
    # $TMP/licence-<PHP webserver>: it logs LiteSpeed's licence failure. $TMP/licence-checks: one line per look at its
    # output, the number of rebuilds so far (0: before the projects were rebuilt). $TMP/late-licence-<PHP webserver>:
    # from the 6th look on (past STABLE_SECONDS), its error log has the licence server's refusal of the trial key.
    *" logs "*)
        if [[ "$args" != *"--tail"* ]]; then
            grep -c '^rebuild:' "$TMP/calls" >>"$TMP/licence-checks"
            if [ -f "$TMP/late-licence-$(php_server_link)" ] && [ "$(wc -l <"$TMP/licence-checks")" -ge 6 ]; then
                echo '2026-12-09 22:24:12.104150 [NOTICE] [LICENSE] Failed to communicate with License server: 255' \
                    >>"$ENGINE_DIR/logs/litespeed/error.log"
            fi
        fi
        [ ! -f "$TMP/licence-$(php_server_link)" ] || echo 'sites-backend-1  | [FATAL] license problem: trial key expired'
        ;;
    # sites-backend builds from Dockerfile-<link> (its sources hash is "src-Dockerfile-<link>", engine_image_sources
    # below); the front is an image the tree does not build here.
    *" config --format json"*)
        printf '{"services":{"sites-backend":{"image":"engine-%s:test","build":{"context":"/ctx","dockerfile":"Dockerfile-%s"}},"sites-http":{"image":"engine-front:test"}}}\n' \
            "$(php_server_link)" "$(php_server_link)"
        ;;
    "image inspect --format "*"engine-"*)
        [ ! -f "$TMP/no-image" ] || return 1
        if [ -f "$TMP/stale-image" ]; then echo src-old; else echo "src-Dockerfile-$(php_server_link)"; fi
        ;;
    "image inspect engine-"*) [ ! -f "$TMP/no-image" ] ;;
    "image inspect user-"*) [ ! -f "$TMP/no-account-image" ] ;;
    "images --filter label="*) ;;
    *" pull --policy always --quiet --ignore-pull-failures sites-backend"*)
        log "pull-image:$(php_server_link)"
        rm -f "$TMP/no-image" "$TMP/stale-image"
        ;;
    *" build --build-arg PANELALPHA_SOURCES="*" sites-backend"*)
        log "build-image:$(php_server_link):${args#*PANELALPHA_SOURCES=}"
        rm -f "$TMP/no-image" "$TMP/stale-image"
        ;;
    "pull -q "*) log "pull-account:${args#pull -q }" ;;
    *) log "${args#compose -f "$ENGINE_DIR"/docker-compose.yml }" ;;
    esac
}
# The hash of the image's sources, and what the registry publishes: $TMP/unpublished for an unpublished release.
engine_image_sources() { echo "src-$2"; }
engine_published_sources() { [ -f "$TMP/unpublished" ] || echo "src-Dockerfile-$(php_server_link)"; }
# The real check connects to the loopback port 8098; it is tested on its own below.
php_webserver_listening() { [ -f "$TMP/listening" ]; }
# $TMP/drops-<PHP webserver>: it answers the first request, then only 502.
curl() {
    log "probe"
    if [ -f "$TMP/bad-$(php_server_link)" ]; then
        echo 502
    elif [ -f "$TMP/drops-$(php_server_link)" ]; then
        if [ -f "$TMP/answered" ]; then echo 502; else touch "$TMP/answered"; echo 200; fi
    else
        echo 200
    fi
}
sleep() { :; }
# The tenant network's containers and addresses: $TMP/addresses, replaced by $TMP/addresses-after when the projects
# are rebuilt.
tenant_addresses() { cat "$TMP/addresses" 2>/dev/null || true; }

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
    mkdir -p "$ENGINE_DIR/templates/user/default/project"
    for stack in fpm fpm-apache ls; do
        printf 'services:\n  php:\n    image: user-%s:1\n    pull_policy: missing\n' "$stack" >"$ENGINE_DIR/templates/user/default/project/docker-compose.yml-$stack.blade.php"
    done
    cp "$ENGINE_DIR/docker-compose.yml-$1" "$ENGINE_DIR/docker-compose.yml-webserver"
    ln -s "$ENGINE_DIR/docker-compose.yml-php-server-$2" "$ENGINE_DIR/docker-compose.yml-php-server"
    echo "$1" >"$TMP/front"
    mkdir -p "$ENGINE_DIR/logs/litespeed"
    rm -f "$TMP/calls" "$TMP/answered" "$TMP/fail-render" "$TMP/fail-rebuild" "$TMP/never-listens" "$TMP/listening" "$TMP/backend" "$TMP"/bad-* \
        "$TMP"/licence-* "$TMP"/late-licence-* "$TMP"/drops-* "$TMP/no-image" "$TMP/no-account-image" "$TMP/unpublished" "$TMP/deploying" "$TMP/addresses" "$TMP/addresses-after" \
        "$TMP/deploy-ends" "$TMP/deploy-starts-late" "$TMP/served-while-waiting" "$TMP/licence-checks" \
        "$TMP/old-compose" "$TMP/preflight-never-listens" "$TMP/preflight-listening" "$TMP/preflight-checks" "$TMP/preflight-down"
    [ "$2" = account ] || { echo up >"$TMP/listening"; echo "$2" >"$TMP/backend"; }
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
# The panel reads the last lines of each stream on its own: the deciding line has to be the last one on stderr.
run_split() { out=$( (set_webserver "$1") 2>"$TMP/stderr"); code=$?; }

engine nginx-proxy account
run apache
check "account -> apache: the link names apache" "apache" "$(php_server_link)"
check "apache is rendered and listening before the projects are rebuilt" \
    "render-php-webserver:apache,wait-deploys,start:apache,rebuild:apache" "$(calls)"
check "and it says so" "0 1" "$code $(grep -c "The PHP webserver is now 'apache', behind the nginx-proxy proxy server" <<<"$out")"

engine nginx-proxy apache
run nginx-proxy
check "nginx-proxy means Apache in each account container again" "account" "$(php_server_link)"
check "the shared one keeps serving until every project is back in its container" \
    "wait-deploys,rebuild:account,stop-php-webserver" "$(calls)"

engine nginx-proxy nginx
run account
check "account is the same as nginx-proxy" "account" "$(php_server_link)"

engine nginx-proxy apache
run apache
check "the PHP webserver already running is not switched again" "0 " "$code $(calls)"
check "and says so" "1" "$(grep -c "The PHP webserver is already 'apache'" <<<"$out")"

# A switch whose rollback failed too left a stray nginx sites-backend on the loopback port behind `account`, and
# the switch back to account answered "already active": the API and the CLI could not put it right.
engine nginx-proxy account site
echo nginx >"$TMP/backend"
echo up >"$TMP/listening"
echo x >"$ENGINE_DIR/webserver-config/nginx/vhosts/shop.test.conf"
run account
check "a stray PHP webserver behind account is not 'already active'" "0 0" \
    "$code $(grep -c "The PHP webserver is already 'account'" <<<"$out")"
check "  it says what runs" "1" \
    "$(grep -c "The PHP webserver is 'account', but 'nginx' runs on ${TN_LOOPBACK}:8098 (a switch that failed)" <<<"$out")"
check "  the projects are rebuilt for account and the stray one is stopped" "rebuild:account,stop-php-webserver" \
    "$(grep -E '^(rebuild:|stop-php-webserver)' "$TMP/calls" | paste -sd,)"
check "  and nothing runs on the loopback port any more" "account no" \
    "$(php_server_link) $([ -f "$TMP/backend" ] && echo yes || echo no)"
check "  its vhosts are removed" "0" "$(find "$ENGINE_DIR/webserver-config/nginx/vhosts" -type f | wc -l)"
run account
check "  after which account is already active" "0 1" "$code $(grep -c "The PHP webserver is already 'account'" <<<"$out")"

engine nginx-proxy nginx site
rm -f "$TMP/backend" "$TMP/listening"
run nginx
check "a shared PHP webserver whose container is gone is started again, not 'already active'" "0 nginx nginx" \
    "$code $(php_server_link) $(cat "$TMP/backend" 2>/dev/null)"
check "  it says nothing runs" "1" "$(grep -c "but nothing runs on ${TN_LOOPBACK}:8098" <<<"$out")"

engine nginx-proxy nginx site
echo litespeed >"$TMP/backend"
run nginx
check "another shared one than the link names is replaced" "0 nginx" "$code $(cat "$TMP/backend")"

engine nginx-proxy apache
SERIAL_NO=ABC
(set_webserver apache) >/dev/null 2>&1
check "a serial number is a change of its own" "1" "$(grep -c rebuild "$TMP/calls")"

for ls in litespeed openlitespeed; do
    engine nginx-proxy account
    run "$ls"
    check "a first $ls is seeded from its image although its directory is not empty" \
        "seed:$ls,render-php-webserver:$ls,wait-deploys,start:$ls,rebuild:$ls" "$(calls)"
done

engine nginx-proxy account
echo '<httpServerConfig/>' >"$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml"
run litespeed
check "a LiteSpeed that has its config is not seeded again" \
    "render-php-webserver:litespeed,wait-deploys,start:litespeed,rebuild:litespeed" "$(calls)"

# (Open)LiteSpeed resolves a PHP site's handler address once, at its start, and keeps it through a graceful restart: a
# project the rebuild put on another address is 503 until the server restarts.
for ls in litespeed openlitespeed; do
    engine nginx-proxy account
    echo '<httpServerConfig/>' >"$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml"
    echo 'serverName engine' >"$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf"
    printf 'fresh7wp %s/16\n' "$TENANT_MOVED_FROM" >"$TMP/addresses"
    printf 'fresh7wp %s/16\n' "$TENANT_MOVED_TO" >"$TMP/addresses-after"
    out=$(run "$ls" 2>&1)
    check "$ls behind nginx-proxy: a project the rebuild moved restarts it" \
        "render-php-webserver:$ls,wait-deploys,start:$ls,rebuild:$ls,restart sites-backend" "$(calls | sed 's/,probe//g')"
done

engine nginx-proxy account
printf 'fresh7wp %s/16\n' "$TENANT_MOVED_FROM" >"$TMP/addresses"
printf 'fresh7wp %s/16\n' "$TENANT_MOVED_TO" >"$TMP/addresses-after"
run nginx >/dev/null 2>&1
check "nginx resolves per request: a moved project does not restart it" "0" "$(grep -c 'restart sites-backend' "$TMP/calls")"

engine apache account
run apache
check "a 1.x apache front moves behind nginx-proxy" "nginx-proxy apache" \
    "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver" 2>/dev/null || readlink "$ENGINE_DIR/docker-compose.yml-webserver") $(php_server_link)"
check "its compose copy is kept" "apache" "$(sed -n 's/.*webserver=//p' "$ENGINE_DIR/docker-compose.yml-webserver.pre-php-server")"
check "the front is taken down and nginx-proxy started before the PHP webserver" \
    "down sites-http,up -d sites-http,render-php-webserver:apache,wait-deploys,start:apache,rebuild:apache" "$(calls)"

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

# LiteSpeed answers first and stops on its licence check later: the switch reported success while every
# PHP site answered 502 in bursts.
engine nginx-proxy account site
touch "$TMP/licence-litespeed"
run_split litespeed
check "a LiteSpeed that stops on its licence fails the switch and account is put back" "1 account" "$code $(php_server_link)"
check "  the reason is the last line on stderr" "1" \
    "$(tail -n1 "$TMP/stderr" | grep -c "The litespeed PHP webserver stopped on a licence problem (\"\[FATAL\] license problem: trial key expired\")")"
check "  and it does not say it is done" "0" "$(grep -c "The PHP webserver is now 'litespeed'" <<<"$out")"

engine nginx-proxy account site
touch "$TMP/drops-litespeed"
run_split litespeed
check "a LiteSpeed that answers once and then 502 fails the switch" "1 account" "$code $(php_server_link)"
# It is said twice on purpose (when it is found, and again last): the panel reads the last line.
check "  and says so last" "1" \
    "$(tail -n1 "$TMP/stderr" | grep -c "The litespeed PHP webserver stopped answering .* (shop.test answers 502 through nginx-proxy)")"

# On a host with internet and no serial number LiteSpeed runs on a trial key that the licence server refuses
# at a later check: its error log says so each minute from then on, and it stops ~3 min after it started.
engine nginx-proxy account site
touch "$TMP/late-licence-litespeed"
run_split litespeed
check "a LiteSpeed on a trial key the licence server refuses after STABLE_SECONDS fails the switch" "1 account" \
    "$code $(php_server_link)"
check "  the reason is the last line on stderr" "1" \
    "$(tail -n1 "$TMP/stderr" | grep -c "The litespeed PHP webserver stopped on a licence problem (\"2026-12-09 22:24:12.104150 \[NOTICE\] \[LICENSE\] Failed to communicate with License server: 255\")")"
# From account it is watched before any project moves onto it, so the sites never leave their account
# containers: no 502 while the watch catches up, no rebuild back to account.
check "  from account, before any project is rebuilt onto it" "0 0" \
    "$(grep -c '^rebuild:' "$TMP/calls") $(grep -c probe "$TMP/calls")"
check "  and account comes back by stopping it alone" "stop-php-webserver" "$(tail -n1 "$TMP/calls")"

engine nginx-proxy account site
echo '2026-12-08 10:00:00.000000 [ERROR] [LICENSE] Failed to communicate with License server: 255' \
    >"$ENGINE_DIR/logs/litespeed/error.log"
run litespeed
check "a licence line an earlier start left in the error log is not read again" "0 litespeed" "$code $(php_server_link)"

engine nginx-proxy account site
run litespeed
check "a LiteSpeed on a trial key that keeps answering is watched for TRIAL_STABLE_SECONDS and kept" "0 litespeed" \
    "$code $(php_server_link)"
check "  from account: TRIAL_STABLE_SECONDS before the rebuild, then STABLE_SECONDS with the sites on it" "11 4 5" \
    "$(grep -c '^0$' "$TMP/licence-checks") $(grep -c '^1$' "$TMP/licence-checks") $(grep -c probe "$TMP/calls")"

# From another shared PHP webserver, which holds the loopback port until it stops, LiteSpeed is watched on its own for
# TRIAL_STABLE_SECONDS first, and again once the projects are on it.
engine nginx-proxy apache site
run litespeed
check "from a shared PHP webserver it is watched for TRIAL_STABLE_SECONDS once the projects are on it" "0 litespeed 0 11 12" \
    "$code $(php_server_link) $(grep -c '^0$' "$TMP/licence-checks") $(grep -c '^1$' "$TMP/licence-checks") $(grep -c probe "$TMP/calls")"
check "  and for TRIAL_STABLE_SECONDS on its own before apache stops" "11 render-php-webserver:litespeed,preflight:litespeed,wait-deploys,stop-php-webserver" \
    "$(grep -c x "$TMP/preflight-checks" 2>/dev/null) $(calls | sed "s/^seed:litespeed,//" | cut -d, -f1-4)"

# Switching between two shared PHP webservers: the new one starts on its own first, and one that cannot start leaves
# the running one serving every PHP site, with nothing stopped, started on the loopback port or rebuilt.
engine nginx-proxy nginx site
touch "$TMP/licence-litespeed"
run_split litespeed
check "a LiteSpeed refused its licence on its own fails the switch with nginx still serving" "1 nginx nginx 0 0 0" \
    "$code $(php_server_link) $(cat "$TMP/backend") $(grep -c 'stop-php-webserver' "$TMP/calls") $(grep -c '^start:' "$TMP/calls") $(grep -c '^rebuild:' "$TMP/calls")"
check "  the reason is the last line on stderr" "1" \
    "$(tail -n1 "$TMP/stderr" | grep -c "The litespeed PHP webserver stopped on a licence problem (\"\[FATAL\] license problem: trial key expired\")")"
check "  it says nginx still serves, with no word of a deploy" "1 0" \
    "$(grep -c "The PHP webserver is still 'nginx'; nothing was stopped." <<<"$out") $(grep -c 'once the deploy is over' <<<"$out")"
check "  and the container it was tried in is removed" "0 no" \
    "$([ -s "$TMP/preflight-down" ]; echo $?) $([ -f "$TMP/preflight-listening" ] && echo yes || echo no)"

engine nginx-proxy nginx site
echo 'serverName engine' >"$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf"
run openlitespeed
check "nginx -> openlitespeed: it listens on its own before nginx stops" \
    "0 render-php-webserver:openlitespeed,preflight:openlitespeed,wait-deploys,stop-php-webserver,start:openlitespeed,rebuild:openlitespeed" \
    "$code $(calls | sed 's/,probe//g')"
check "  and the container it was tried in is removed" "0 no" \
    "$([ -s "$TMP/preflight-down" ]; echo $?) $([ -f "$TMP/preflight-listening" ] && echo yes || echo no)"

engine nginx-proxy nginx site
echo 'serverName engine' >"$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf"
touch "$TMP/preflight-never-listens"
run_split openlitespeed
check "one that never listens on its own fails the switch with nginx still serving" "1 nginx nginx 0 0 0" \
    "$code $(php_server_link) $(cat "$TMP/backend") $(grep -c 'stop-php-webserver' "$TMP/calls") $(grep -c '^start:' "$TMP/calls") $(grep -c '^rebuild:' "$TMP/calls")"
check "  and says so last" "1" "$(tail -n1 "$TMP/stderr" | grep -c 'The openlitespeed PHP webserver did not start listening within')"

engine nginx-proxy account site
run litespeed
check "from account it is not started on its own: it is watched in place before any project moves" "0 0" \
    "$code $(grep -c '^preflight:' "$TMP/calls")"

engine nginx-proxy apache site
touch "$TMP/fail-rebuild"
run nginx
check "putting the previous one back does not start it on its own first" "1 apache 1" \
    "$code $(php_server_link) $(grep -c '^preflight:' "$TMP/calls")"

engine nginx-proxy nginx site
touch "$TMP/old-compose"
run_split apache
check "a Docker Compose that cannot read the override switches without the check and says so" "0 apache 0 1" \
    "$code $(php_server_link) $(grep -c '^preflight:' "$TMP/calls") $(grep -c 'cannot be tried on its own here' "$TMP/stderr")"

engine nginx-proxy account site
SERIAL_NO=serial-under-test
run litespeed
check "with a serial number it is watched for STABLE_SECONDS" "0 litespeed 5" \
    "$code $(php_server_link) $(grep -c probe "$TMP/calls")"

engine nginx-proxy account site
touch "$TMP/drops-nginx"
run nginx
check "the other PHP webservers are not watched" "0 nginx 1" "$code $(php_server_link) $(grep -c probe "$TMP/calls")"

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
check "with a message, said when it fails and again as the run's last line" "2" \
    "$(grep -c "Rebuilding the projects for the nginx PHP webserver failed" <<<"$out")"
check "  which is the last line of all" "Rebuilding the projects for the nginx PHP webserver failed" "$(tail -n1 <<<"$out")"

# A project that is deploying is waited for while the previous PHP webserver still serves its sites; waiting in the
# rebuild, after the previous one stopped, would answer 502 on every PHP site for the whole wait.
engine nginx-proxy litespeed site
touch "$TMP/deploy-ends"
run nginx
check "a deploy is waited for before the previous PHP webserver stops, while it still serves" \
    "render-php-webserver:nginx,preflight:nginx,wait-deploys,stop-php-webserver,start:nginx,rebuild:nginx litespeed" \
    "$(calls | sed 's/,probe$//') $(cat "$TMP/served-while-waiting")"
check "  and the switch goes on once the deploy is over" "0 nginx 1" \
    "$code $(php_server_link) $(grep -c "Waiting for project 'qa12wp' to finish deploying" <<<"$out")"

engine nginx-proxy litespeed site
touch "$TMP/deploying"
run_split nginx
check "a deploy that outlasts the wait refuses the switch with nothing stopped, started or rebuilt" \
    "1 litespeed litespeed 0 0 0" \
    "$code $(php_server_link) $(cat "$TMP/backend") $(grep -c 'stop-php-webserver' "$TMP/calls") $(grep -c 'start:' "$TMP/calls") $(grep -c 'rebuild:' "$TMP/calls")"
check "  its last stderr line names the project and the reason" \
    "The PHP webserver was not switched to nginx: project 'qa12wp' is still deploying after waiting 120 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch." \
    "$(tail -n1 "$TMP/stderr")"
check "  and it says the previous one still serves" "1" "$(grep -c "The PHP webserver is still 'litespeed'; nothing was stopped" <<<"$out")"

engine nginx-proxy litespeed site
touch "$TMP/deploying"
run account
check "going back to account waits too, with the shared one still running" "1 litespeed litespeed litespeed 0 0" \
    "$code $(cat "$TMP/served-while-waiting") $(php_server_link) $(cat "$TMP/backend") $(grep -c 'stop-php-webserver' "$TMP/calls") $(grep -c 'rebuild:' "$TMP/calls")"

engine nginx-proxy account site
touch "$TMP/deploying"
run apache
check "account to a shared one starts nothing while it waits" "1 account 0 0" \
    "$code $(php_server_link) $(grep -c 'start:' "$TMP/calls") $(grep -c 'rebuild:' "$TMP/calls")"

# The rebuild failed on a project that started deploying after the wait. The panel and the operator see only the
# last lines of each stream, so the last one on stderr has to name the project and say why, after the rollback's own
# compose output too (not " Container shared-hosting-sites-backend-1 Started ").
engine nginx-proxy apache site
touch "$TMP/deploy-starts-late"
run_split nginx
check "a project that is deploying fails the switch" "1 apache" "$code $(php_server_link)"
check "and its last stderr line names the project and the reason" \
    "Rebuilding the projects for the nginx PHP webserver failed: project 'qa12wp' is still deploying after waiting 120 s (A deployment is already running for this user); not rebuilding any project for the PHP webserver switch." \
    "$(tail -n1 "$TMP/stderr")"
check "the fleet command's own lines are not swallowed" "1 1" \
    "$(grep -c "Waiting for project 'qa12wp' to finish deploying" <<<"$out") $(grep -c "Project 'qa12wp' is still deploying" <<<"$out")"
check "and apache is put back" "1" "$(grep -c "The PHP webserver is 'apache' again" <<<"$out")"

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

# Going to account stops the shared PHP webserver by its container, although account's compose file has none.
engine nginx-proxy apache
run account
check "account stops the shared PHP webserver" "0 no no" \
    "$code $([ -f "$TMP/backend" ] && echo yes || echo no) $([ -f "$TMP/listening" ] && echo yes || echo no)"
engine nginx-proxy apache
run nginx
check "a shared one replacing another stops it first" "stop-php-webserver,start:nginx" \
    "$(grep -E '^(stop-php-webserver|start:)' "$TMP/calls" | paste -sd,)"

# OpenLiteSpeed's config backups go, in its config and admin directories; the config itself stays.
engine nginx-proxy openlitespeed
ols="$ENGINE_DIR/webserver-config/openlitespeed"
mkdir -p "$ols/templates" "$ENGINE_DIR/webserver-config/openlitespeed-admin"
for f in httpd_config.conf0 httpd_config.conf.txt mime.properties0 templates/ccl.conf0 templates/rails.conf.txt; do echo x >"$ols/$f"; done
echo x >"$ENGINE_DIR/webserver-config/openlitespeed-admin/admin_config.conf0"
echo keep >"$ols/httpd_config.conf"
run litespeed
check "OpenLiteSpeed's backups are removed after a switch" "httpd_config.conf" \
    "$( (cd "$ENGINE_DIR/webserver-config" && find openlitespeed openlitespeed-admin -type f ! -name 'cloudflare-realip.conf' | sed 's#^openlitespeed/##' | sort | paste -sd,) )"

engine nginx-proxy account
run caddy
check "an unknown webserver is refused" "1 0" "$code $(grep -c . "$TMP/calls")"

# The listen check is bash's /dev/tcp, so it works where the root broker runs the script: no ss on PATH there.
unset -f php_webserver_listening
eval "$(sed -n '/^php_webserver_listening() {/,/^}$/p' "$ROOT/scripts/webserver.sh")"
port=$(python3 -c 'import socket,sys; s=socket.socket(); s.bind((sys.argv[1], 0)); print(s.getsockname()[1]); s.close()' "$TN_LOOPBACK")
PHP_WEBSERVER_HOST=$TN_LOOPBACK PHP_WEBSERVER_PORT=$port
check "nothing on the port: not listening, with no ss on PATH" "1" "$( (PATH=/nonexistent; php_webserver_listening); echo $?)"
python3 -c 'import socket,sys,time; s=socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind((sys.argv[1], int(sys.argv[2]))); s.listen(4); time.sleep(5)' "$TN_LOOPBACK" "$port" &
listener=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do (exec 3<>"/dev/tcp/$TN_LOOPBACK/$port") 2>/dev/null && break; command sleep 0.2; done
check "a listener on the port: listening, with no ss on PATH" "0" "$( (PATH=/nonexistent; php_webserver_listening); echo $?)"
kill "$listener" 2>/dev/null; wait "$listener" 2>/dev/null

# The run log records the switch's own exit code, foreground and background, so the API sees a failed switch.
export CHANGE_WEBSERVER_LOGS_DIR="$TMP/change-webserver"
parse_args() { echo "switching"; [ "$1" = ok ] && exit 0; exit 1; }
( run_with_logging 0 fail ) >/dev/null 2>&1
check "a failed switch in the foreground records exit code 1" "1" "$(cat "$CHANGE_WEBSERVER_LOGS_DIR/latest/exit_code")"
( run_with_logging 0 ok ) >/dev/null 2>&1
check "a done one records 0" "0" "$(cat "$CHANGE_WEBSERVER_LOGS_DIR/latest/exit_code")"
command sleep 1.1
( run_with_logging 1 fail ) >/dev/null 2>&1
for _ in $(seq 1 50); do [ -s "$CHANGE_WEBSERVER_LOGS_DIR/latest/exit_code" ] && break; command sleep 0.1; done
check "a failed switch in the background, as the API runs it, records 1" "1" "$(cat "$CHANGE_WEBSERVER_LOGS_DIR/latest/exit_code")"
check "  and says so in its log" "1" "$(grep -c 'exited with code 1' "$CHANGE_WEBSERVER_LOGS_DIR/latest/stdout")"
last_run=$(readlink "$CHANGE_WEBSERVER_LOGS_DIR/latest")
command sleep 1.1
( run_with_logging 0 ) >/dev/null 2>&1
( run_with_logging 0 --help ) >/dev/null 2>&1
check "the status print leaves the last switch's record as it was" "$last_run 1" \
    "$(readlink "$CHANGE_WEBSERVER_LOGS_DIR/latest") $(cat "$CHANGE_WEBSERVER_LOGS_DIR/latest/exit_code")"

# A host that never ran the new PHP webserver: its image arrives while the previous one still serves, not after the stop.
php_webserver_listening() { [ -f "$TMP/listening" ]; }
engine nginx-proxy nginx
touch "$TMP/no-image"
run openlitespeed
check "a missing PHP webserver image is pulled before the running one stops (and before its config is seeded from it)" \
    "pull-image:openlitespeed,seed:openlitespeed,render-php-webserver:openlitespeed,preflight:openlitespeed,wait-deploys,stop-php-webserver,start:openlitespeed,rebuild:openlitespeed" "$(calls)"
engine nginx-proxy nginx
touch "$TMP/no-image" "$TMP/unpublished"
run openlitespeed
check "  and built there, labelled with its sources, when the registry has no such build" \
    "build-image:openlitespeed:src-Dockerfile-openlitespeed sites-backend,seed:openlitespeed,render-php-webserver:openlitespeed,preflight:openlitespeed,wait-deploys,stop-php-webserver,start:openlitespeed,rebuild:openlitespeed" "$(calls)"
# An image the host built from older sources is rebuilt, or an engine update's fixes to it never arrive.
engine nginx-proxy nginx
touch "$TMP/stale-image" "$TMP/unpublished"
run openlitespeed
check "a copy the host built from older sources is rebuilt before the running one stops" \
    "build-image:openlitespeed:src-Dockerfile-openlitespeed sites-backend,seed:openlitespeed,render-php-webserver:openlitespeed,preflight:openlitespeed,wait-deploys,stop-php-webserver,start:openlitespeed,rebuild:openlitespeed" "$(calls)"
check "  and it says why" "1" "$(grep -c 'was built from other sources; building it from this engine' <<<"$out")"
engine nginx-proxy nginx
touch "$TMP/stale-image"
run openlitespeed >/dev/null 2>&1
check "  or pulled, when the registry publishes a build of these sources" "pull-image:openlitespeed" "$(head -n1 "$TMP/calls")"
engine nginx-proxy nginx
run openlitespeed >/dev/null 2>&1
check "a copy built from these sources is used as it is" "0" "$(grep -c 'pull-image\|build-image' "$TMP/calls")"
engine nginx-proxy nginx
touch "$TMP/no-account-image"
run openlitespeed
check "the lsphp account image is pulled before anything stops" "pull-account:user-ls:1" "$(head -n1 "$TMP/calls")"
engine nginx-proxy apache
touch "$TMP/no-account-image"
run account
check "  and Apache's for account" "pull-account:user-fpm-apache:1" "$(head -n1 "$TMP/calls")"

# run_with_logging runs a switch as `(parse_args) > >(tee stdout) 2> >(tee stderr)`, so those tees are
# children of the subshell the rebuild runs in. A bare `wait` there waits for them too, and they for the subshell's
# end: a switch from a shell hangs after "the projects are rebuilt".
engine nginx-proxy nginx
rm -f "$TMP/rebuilt"
( (
    rebuild_vhosts >/dev/null 2>&1
    echo "returned:$?" >"$TMP/rebuilt"
) > >(cat >/dev/null) 2> >(cat >/dev/null) ) &
logged_run=$!
for _ in $(seq 1 100); do
    [ -f "$TMP/rebuilt" ] && break
    command sleep 0.1
done
pkill -P "$logged_run" >/dev/null 2>&1
kill "$logged_run" >/dev/null 2>&1
wait "$logged_run" 2>/dev/null
check "the rebuild returns inside a logged run, whose output goes through tees of its own" "returned:0" "$(cat "$TMP/rebuilt" 2>/dev/null)"

# The header names the proxy server from sites-http's labels, as `compose ps --format json` gives them: no quote kept.
docker() { printf '%s\n' '{"Name":"engine-sites-http-1","Labels":"com.docker.compose.service=sites-http,com.panelalpha.webserver=nginx-proxy"}'; }
check "the proxy server's name is read without the label's quote" "nginx-proxy" "$(current_webserver)"
check "  and the header prints it so" "1" "$(print_info | grep -c '^  proxy server:  nginx-proxy on 80/443')"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
