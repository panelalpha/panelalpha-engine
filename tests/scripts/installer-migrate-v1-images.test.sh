#!/bin/bash
# installer.sh --migrate-v1: the release's images are prepared before the freeze, for the flow the move ends in
# (1.0's webserver at the edge with nginx-proxy behind it, or nginx-proxy alone), plus that stack's account image.
# prepare_engine_images and docker are stubs that log what they were given.
set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../scripts" && pwd)"
WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT

sed -n '/^migrate_v1_prepare_images() {/,/^}$/p' "${SCRIPT_DIR}/installer.sh" >"${WORK_DIR}/funcs.sh"
# shellcheck source=/dev/null
source "${WORK_DIR}/funcs.sh"

failures=0
pass() { echo "PASS: $1"; }
fail() {
    echo "FAIL: $1 -- expected '$2', got '$3'"
    failures=$((failures + 1))
}
expect_in() { if grep -qF -- "$2" "$3"; then pass "$1"; else fail "$1" "$2" "$(tr '\n' '|' <"$3")"; fi; }
expect_not_in() { if grep -qF -- "$2" "$3"; then fail "$1" "no $2" "$(tr '\n' '|' <"$3")"; else pass "$1"; fi; }

LOG="$WORK_DIR/calls.log"
echo_info() { echo "info:$1" >>"$LOG"; }
echo_warning() { echo "warn:$1" >>"$LOG"; }
prepare_engine_images() {
    echo "prepare:host=$1 webserver=$(sed -n 's/.*webserver=\([a-z-]*\).*/\1/p' "$1/docker-compose.yml-webserver" 2>/dev/null) internal=$(readlink "$1/docker-compose.yml-proxy-internal" 2>/dev/null)" >>"$LOG"
}
docker() {
    case "$1 $2" in
    "image inspect") return 1 ;;
    pull*) echo "docker:pull $3" >>"$LOG" ;;
    esac
}

PANELALPHA_DIR="$WORK_DIR/pa"
MIGRATION_DIR="$WORK_DIR/migration"
INSTALL_DIR="$WORK_DIR/install"
mkdir -p "$PANELALPHA_DIR/shared-hosting" "$MIGRATION_DIR" "$INSTALL_DIR/src/templates/user/default/project"
for ws in apache nginx litespeed openlitespeed nginx-proxy; do
    printf 'services:\n  sites-http:\n    labels:\n      - com.panelalpha.webserver=%s\n' "$ws" >"$INSTALL_DIR/src/docker-compose.yml-$ws"
    printf 'services: {}\n' >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml-$ws"
done
for stack in fpm fpm-apache ls; do
    printf 'services:\n  php:\n    image: ghcr.io/panelalpha/engine-user-%s:test\n' "$stack" >"$INSTALL_DIR/src/templates/user/default/project/docker-compose.yml-$stack.blade.php"
done

run_for() { # <1.0 webserver>
    : >"$LOG"
    ln -sfn "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-$1" "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver"
    migrate_v1_prepare_images
}

run_for apache
expect_in 'apache: prepared at the edge' 'webserver=apache internal=docker-compose.yml-proxy-internal-nginx-proxy' "$LOG"
expect_in 'apache: php-fpm account image' 'docker:pull ghcr.io/panelalpha/engine-user-fpm:test' "$LOG"
expect_in 'apache: said before the export' 'while Engine 1.0 still serves' "$LOG"
[ ! -e "$MIGRATION_DIR/prepare-host" ] && pass 'apache: scratch host state removed' || fail 'apache: scratch host state removed' 'gone' 'still there'
[ -L "$PANELALPHA_DIR/shared-hosting/docker-compose.yml-webserver" ] && pass "apache: 1.0's own link untouched" || fail "apache: 1.0's own link untouched" link missing

run_for openlitespeed
expect_in 'openlitespeed: prepared at the edge' 'webserver=openlitespeed internal=docker-compose.yml-proxy-internal-nginx-proxy' "$LOG"
expect_in 'openlitespeed: lsphp account image' 'docker:pull ghcr.io/panelalpha/engine-user-ls:test' "$LOG"

run_for nginx-proxy
expect_in 'nginx-proxy: the default flow' 'webserver= internal=' "$LOG"
expect_in 'nginx-proxy: apache account image' 'docker:pull ghcr.io/panelalpha/engine-user-fpm-apache:test' "$LOG"
expect_not_in 'nginx-proxy: no edge' 'proxy-internal-nginx-proxy' "$LOG"

# The image pulled ahead is the one the rebuild uses: the real templates, not the stubs above.
rm -rf "$INSTALL_DIR/src/templates"
ln -s "$SCRIPT_DIR/../templates" "$INSTALL_DIR/src/templates"
run_for openlitespeed
expect_in 'the image the accounts are rebuilt on' "docker:pull $(sed -n 's/^ *image: *//p' "$SCRIPT_DIR/../templates/user/default/project/docker-compose.yml-ls.blade.php")" "$LOG"

echo
if [ "$failures" -gt 0 ]; then
    echo "$failures failure(s)"
    exit 1
fi
echo "All tests passed"
