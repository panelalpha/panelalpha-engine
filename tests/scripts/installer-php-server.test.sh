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

for fn in front_webserver move_front_to_nginx_proxy ensure_php_server_link shared_php_server start_engine_stack; do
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

echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
