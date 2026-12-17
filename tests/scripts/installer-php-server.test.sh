#!/bin/bash
#
# installer.sh keeps nginx-proxy in front of every engine: an update moves a 1.x front (apache, nginx, litespeed,
# openlitespeed) behind it as the shared PHP server, every engine gets the docker-compose.yml-php-server link
# docker-compose.yml includes, and the PHP server starts only once its configuration is rendered.
#
#   bash tests/scripts/installer-php-server.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

for fn in front_webserver internal_proxy_server move_front_to_nginx_proxy record_front_move restore_moved_front ensure_php_server_link \
    requested_php_server shared_php_server start_engine_stack check_engine_stack seed_litespeed_config without_deferred_services; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$TMP/funcs.sh"
done
# shellcheck source=/dev/null
source "$TMP/funcs.sh"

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

echo_info() { printf 'info:%s\n' "$1"; }
echo_warning() { printf 'warning:%s\n' "$1"; }
echo_error() { printf 'error:%s\n' "$1"; return 1; }
sleep() { :; }
# An update without --php-webserver, unless a check says otherwise.
ENGINE_OP=update
PHP_WEBSERVER=''

engine() { # <front>
    DIR="$TMP/engine-$RANDOM"
    mkdir -p "$DIR"
    for v in apache nginx nginx-proxy litespeed openlitespeed; do
        printf 'services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver=%s\n' "$v" >"$DIR/docker-compose.yml-$v"
    done
    for v in account apache nginx litespeed openlitespeed; do
        printf 'services:\n  sites-backend:\n    labels:\n      - com.panelalpha.php-server=%s\n' "$v" >"$DIR/docker-compose.yml-php-server-$v"
    done
    # A cp -n copy, with an operator's edit, as the installer leaves it.
    sed 's/labels:/labels: # edited/' "$DIR/docker-compose.yml-$1" >"$DIR/docker-compose.yml-webserver"
}

for front in apache nginx litespeed openlitespeed; do
    engine "$front"
    out=$(move_front_to_nginx_proxy "$DIR")
    ensure_php_server_link "$DIR"
    check "a 1.x $front front: nginx-proxy in front, $front serves PHP" "nginx-proxy $front" \
        "$(front_webserver "$DIR") $(shared_php_server "$DIR")"
    check "  its edited copy is kept" "1" "$(grep -c '# edited' "$DIR/docker-compose.yml-webserver.pre-php-server")"
    check "  and the move is announced" "1" "$(grep -c "^info:The $front webserver keeps serving PHP sites" <<<"$out")"
    out=$(move_front_to_nginx_proxy "$DIR")
    check "  a second update changes nothing" " nginx-proxy $front" "$out $(front_webserver "$DIR") $(shared_php_server "$DIR")"
done

# Edge mode: the customer's webserver holds 80/443 on purpose and nginx-proxy runs behind it. An update leaves it.
for front in apache nginx litespeed openlitespeed; do
    engine "$front"
    printf 'services: {}\n' >"$DIR/docker-compose.yml-proxy-internal-nginx-proxy"
    ln -s "$DIR/docker-compose.yml-proxy-internal-nginx-proxy" "$DIR/docker-compose.yml-proxy-internal"
    ln -s "$DIR/docker-compose.yml-php-server-account" "$DIR/docker-compose.yml-php-server"
    out=$(move_front_to_nginx_proxy "$DIR")
    check "an edge-mode $front engine keeps $front on 80/443 and no shared PHP server" "$front  0" \
        "$(front_webserver "$DIR") $(shared_php_server "$DIR") ${FRONT_MOVED:-0}"
    check "  says nothing about moving it, keeps no pre-php-server copy" " no" \
        "$out $([ -e "$DIR/docker-compose.yml-webserver.pre-php-server" ] && echo yes || echo no)"
done

engine nginx-proxy
move_front_to_nginx_proxy "$DIR" >/dev/null
ensure_php_server_link "$DIR"
check "an nginx-proxy engine keeps its front and gets no PHP server" "nginx-proxy  account" \
    "$(front_webserver "$DIR") $(shared_php_server "$DIR") $(readlink "$DIR/docker-compose.yml-php-server" | sed 's#.*-php-server-##')"
check "and keeps its own copy" "1" "$(grep -c '# edited' "$DIR/docker-compose.yml-webserver")"

engine nginx-proxy
ln -s "$DIR/docker-compose.yml-php-server-litespeed" "$DIR/docker-compose.yml-php-server"
ensure_php_server_link "$DIR"
check "a PHP server chosen with webserver.sh survives an update" "litespeed" "$(shared_php_server "$DIR")"

engine apache
rm "$DIR/docker-compose.yml-php-server-apache"
move_front_to_nginx_proxy "$DIR" >/dev/null
check "a release without the variant leaves the 1.x front as it is" "apache" "$(front_webserver "$DIR")"

# --php-webserver: a fresh install starts on the chosen PHP webserver, with no project to switch yet.
for choice in apache nginx litespeed openlitespeed; do
    engine nginx-proxy
    ENGINE_OP=install PHP_WEBSERVER=$choice ensure_php_server_link "$DIR"
    check "a fresh install with --php-webserver $choice links $choice" "$choice" "$(shared_php_server "$DIR")"
done
engine nginx-proxy
ENGINE_OP=install PHP_WEBSERVER=account ensure_php_server_link "$DIR"
check "a fresh install with --php-webserver account links account" "docker-compose.yml-php-server-account" \
    "$(basename "$(readlink "$DIR/docker-compose.yml-php-server")")"
engine nginx-proxy
ln -s "$DIR/docker-compose.yml-php-server-nginx" "$DIR/docker-compose.yml-php-server"
out=$(ENGINE_OP=update PHP_WEBSERVER=openlitespeed ensure_php_server_link "$DIR")
check "an update keeps the engine's PHP webserver over --php-webserver" "nginx" "$(shared_php_server "$DIR")"
check "  and says how to switch" "1" "$(grep -c "^warning:.*keeps 'nginx'. Switch with: bash $DIR/webserver.sh --php-webserver openlitespeed" <<<"$out")"
out=$(ENGINE_OP=update PHP_WEBSERVER=nginx ensure_php_server_link "$DIR")
check "  but says nothing when they are the same" "" "$out"
check "an update asks for no PHP webserver of its own" "" "$(ENGINE_OP=update PHP_WEBSERVER=nginx requested_php_server)"

check "no PHP server is not a failure under set -e" "0" "$(set -e; engine nginx-proxy; ensure_php_server_link "$DIR"; x=$(shared_php_server "$DIR"); echo $?)"

# start_engine_stack leaves sites-backend to start_php_server, after the render.
docker() {
    case "$*" in
    *" ps -q root-broker"*) ;;
    *" config --services"*) printf 'core\nsites-http\nsites-backend\nroot-broker\n' ;;
    *) echo "$*" | sed 's#.*docker-compose.yml ##' >>"$TMP/stack" ;;
    esac
}
restart_kept_broker() { :; }
: >"$TMP/stack"
start_engine_stack
check "the stack starts without the PHP server" "up -d --remove-orphans core root-broker|up -d sites-http" \
    "$(tr '\n' '|' <"$TMP/stack" | sed 's/|$//')"

# An update that fails after moving the front puts it back with the release: the old front's compose file, the PHP
# webserver link it had, and no PHP webserver the update started.
docker() { :; }
for front in apache litespeed; do
    engine "$front"
    ln -s "$DIR/docker-compose.yml-php-server-account" "$DIR/docker-compose.yml-php-server"
    ENGINE_SNAPSHOT_ARMED=1 ENGINE_SNAPSHOT_DIR="$TMP/snapshot-$front"
    mkdir -p "$ENGINE_SNAPSHOT_DIR"
    FRONT_MOVED=0
    move_front_to_nginx_proxy "$DIR" >/dev/null
    check "a $front front moved in this run is marked for the early render" "1" "$FRONT_MOVED"
    restore_moved_front "$DIR" "$ENGINE_SNAPSHOT_DIR" >/dev/null
    check "  a rollback puts the $front front back on 80/443" "$front" "$(front_webserver "$DIR")"
    check "  with its edit" "1" "$(grep -c '# edited' "$DIR/docker-compose.yml-webserver")"
    check "  and the PHP webserver link it had" "account" "$(readlink "$DIR/docker-compose.yml-php-server" | sed 's#.*-php-server-##')"
    check "  and no .pre-php-server copy" "no" "$([ -e "$DIR/docker-compose.yml-webserver.pre-php-server" ] && echo yes || echo no)"
done

engine apache
ENGINE_SNAPSHOT_ARMED=1 ENGINE_SNAPSHOT_DIR="$TMP/snapshot-nolink"
mkdir -p "$ENGINE_SNAPSHOT_DIR"
move_front_to_nginx_proxy "$DIR" >/dev/null
restore_moved_front "$DIR" "$ENGINE_SNAPSHOT_DIR" >/dev/null
check "a front moved on an engine with no PHP webserver link leaves none after the rollback" "no" \
    "$({ [ -e "$DIR/docker-compose.yml-php-server" ] || [ -L "$DIR/docker-compose.yml-php-server" ]; } && echo yes || echo no)"

engine nginx-proxy
ENGINE_SNAPSHOT_ARMED=1 ENGINE_SNAPSHOT_DIR="$TMP/snapshot-none"
mkdir -p "$ENGINE_SNAPSHOT_DIR"
move_front_to_nginx_proxy "$DIR" >/dev/null
restore_moved_front "$DIR" "$ENGINE_SNAPSHOT_DIR" >/dev/null
check "an update that moved nothing restores nothing" "nginx-proxy" "$(front_webserver "$DIR")"
ENGINE_SNAPSHOT_ARMED=0

# The first check of the stack leaves out sites-backend, which starts only once its configuration is rendered; the
# last one, after start_php_server, requires it.
stack_services='core
sites-http
sites-backend'
docker() {
    case "$*" in
    *" config --services") echo "$stack_services" ;;
    *"com.docker.compose.service=sites-backend"*) ;;
    "ps -aq "*) echo id-of-a-running-service ;;
    "inspect "*) [ -z "${!#}" ] || echo 'running 1' ;;
    esac
}
check "the first check of the stack leaves sites-backend out" "0" "$( (check_engine_stack sites-backend) >/dev/null 2>&1; echo $?)"
check "the last one does not" "error:These engine services are not running: sites-backend(missing)" \
    "$( (check_engine_stack) 2>&1)"

# A first (Open)LiteSpeed is seeded from its image although its directory holds files, as start_php_server does.
engine nginx-proxy
mkdir -p "$DIR/webserver-config/litespeed"
echo x >"$DIR/webserver-config/litespeed/cloudflare-realip.xml"
docker() {
    case "$*" in
    *" run --rm --no-deps --entrypoint sh sites-backend"*) echo '<httpServerConfig/>' >"$DIR/webserver-config/litespeed/httpd_config.xml" ;;
    esac
}
seed_litespeed_config "$DIR" litespeed
check "a first LiteSpeed's config is seeded although its directory holds files" "yes" \
    "$([ -f "$DIR/webserver-config/litespeed/httpd_config.xml" ] && echo yes || echo no)"
docker() { echo called >>"$TMP/seeded-twice"; }
seed_litespeed_config "$DIR" litespeed
check "and not seeded again once it has it" "no" "$([ -f "$TMP/seeded-twice" ] && echo yes || echo no)"
check "apache needs no seed" "0" "$(seed_litespeed_config "$DIR" apache; echo $?)"
docker() { :; }
check "a seed that copies nothing fails" "1" "$(seed_litespeed_config "$DIR" openlitespeed; echo $?)"

# The order in the update: the first check before the PHP webserver starts, a moved front rendered right after the
# database migration, and the rollback putting the front back before the release.
main_flow=$(sed -n '/^install_panelalpha_engine() {/,/^}$/p' "$SCRIPT_DIR/installer.sh")
check "the update's first stack check leaves sites-backend out" "1" "$(grep -c '^    check_engine_stack sites-backend$' <<<"$main_flow")"
check "a moved front is rendered right after the migration" "1" \
    "$(grep -A4 'artisan migrate --force' <<<"$main_flow" | grep -c 'render_webserver_config')"
check "the rollback restores a moved front before the release" "1" \
    "$(sed -n '/^restore_previous_release() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" | grep -B1 'restore_engine_tree' | grep -c restore_moved_front)"

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
