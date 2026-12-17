#!/bin/bash
#
# A first install brings up only what the API, MCP and a first deploy need: the optional services (mail, metrics, FTP,
# SFTP, phpMyAdmin, Lighthouse) are neither pulled, started nor checked during the run, and start-optional-services.sh
# pulls and starts them in the background once it has finished. An update, an Engine 1.0 move and a re-run over an
# engine tree keep every service in the run.
#
#   bash tests/scripts/installer-optional-services.test.sh
#
# Needs bash and coreutils; no root, no docker.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

: >"$W/funcs.sh"
for fn in engine_tree_on_host defer_optional_services without_deferred_services service_deferred start_deferred_services \
    report_deferred_services start_engine_stack check_engine_stack engine_service_last_log; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
eval "$(grep -E '^(OPTIONAL_SERVICES|DEFERRED_SERVICES)=' "$SCRIPT_DIR/installer.sh")"
# shellcheck source=/dev/null
source "$W/funcs.sh"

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

echo_info() { echo "info:$1"; }
echo_warning() { echo "warning:$1"; }
echo_error() {
    echo "error:$1"
    exit 101
}
restart_services_mounting_changed_files() { :; }
restart_kept_broker() { :; }

ALL="core root-broker mail sites-dns metrics ftp sftp sites-db sites-phpmyadmin cache-registry cache-registry-writer registry-proxy ghcr-proxy lighthouse sites-http sites-backend"
OPTIONAL="mail metrics ftp sftp sites-phpmyadmin lighthouse"

PANELALPHA_DIR="$W/opt/panelalpha"
mkdir -p "$PANELALPHA_DIR"

deferred() {
    ENGINE_OP="$1" MIGRATE_V1="$2"
    defer_optional_services
    echo "${DEFERRED_SERVICES[*]}"
}
check "the optional services are the six an API, MCP and a first deploy do not need" "$OPTIONAL" "${OPTIONAL_SERVICES[*]}"
check "a first install leaves them to the background" "$OPTIONAL" "$(deferred install 0)"
check "an update keeps every service in the run" "" "$(deferred update 0)"
check "so does a move of Engine 1.0's accounts, which needs their FTP and SFTP logins" "" "$(deferred install 1)"
mkdir -p "$PANELALPHA_DIR/shared-hosting" && touch "$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
check "and an install over an engine tree already on the host" "" "$(deferred install 0)"
rm -rf "$PANELALPHA_DIR/shared-hosting"

DEFERRED_SERVICES=(mail metrics ftp sftp sites-phpmyadmin lighthouse)
images=$(printf 'core\tengine-core:v1\t/c\tDockerfile-core\nmail\tengine-exim:v1\t/c\tDockerfile-exim\nsites-phpmyadmin\tengine-pma:v1\t/c\tDockerfile-phpmyadmin-users\nsites-db\tapp-database:v1\t/c\tDockerfile-database')
check "their images are left out of the images the run prepares" "core sites-db" \
    "$(without_deferred_services "$images" | cut -f1 | tr '\n' ' ' | sed 's/ $//')"
check "  each line kept whole" "core	engine-core:v1	/c	Dockerfile-core" "$(without_deferred_services "$images" | head -n1)"

# Stub docker: config --services lists $ALL, every container runs, `up -d` is logged.
docker() {
    case "$*" in
    *" config --services"*) tr ' ' '\n' <<<"$ALL" ;;
    *" ps -q root-broker"*) ;;
    *" up -d "*) echo "${*#*up -d }" >>"$W/up" ;;
    "ps -aq "*) echo "id-${*##*com.docker.compose.service=}" | cut -d' ' -f1 ;;
    inspect*) echo 'running 1' ;;
    esac
}
: >"$W/up"
start_engine_stack
started=$(head -n1 "$W/up")
none_of_them=yes
for service in $OPTIONAL; do
    [[ " $started " == *" $service "* ]] && none_of_them=no
done
check "the stack starts without them" yes "$none_of_them"
check "  and with everything else but the webservers" yes \
    "$([[ " $started " == *" core "* && " $started " == *" sites-dns "* && " $started " == *" ghcr-proxy "* ]] && echo yes || echo no)"

docker() {
    case "$*" in
    *" config --services"*) tr ' ' '\n' <<<"$ALL" ;;
    "ps -aq "*)
        local all="$*" service
        service=${all##*com.docker.compose.service=}
        service=${service%% *}
        [[ " $OPTIONAL " == *" $service "* ]] || echo "id-$service"
        ;;
    inspect*) [ -z "${*: -1}" ] || echo 'running 1' ;;
    logs*) ;;
    esac
}
out=$(check_engine_stack)
check "the stack check passes while they are not there yet" "0|" "$?|$out"
DEFERRED_SERVICES=()
out=$(sleep() { :; }; check_engine_stack)
check "an update's check still requires them" yes "$(grep -q 'mail(missing)' <<<"$out" && echo yes || echo no)"

DEFERRED_SERVICES=(mail ftp)
check "a deferred service is known as one" "yes|no" \
    "$(service_deferred mail && echo yes || echo no)|$(service_deferred sites-db && echo yes || echo no)"
check "the run leaves the mail config to the background when mail waits there" 2 \
    "$(grep -c 'service_deferred mail ||' "$SCRIPT_DIR/installer.sh")"
check "  and rebuilds it there once mail runs" 1 \
    "$(grep -c 'compose exec -T core php artisan system:exim:rebuild --networks' "$SCRIPT_DIR/start-optional-services.sh")"

bash() { printf '%s\n' "$*" >"$W/bash"; }
start_deferred_services >/dev/null
check "they are handed to start-optional-services.sh" "/opt/panelalpha/shared-hosting/scripts/start-optional-services.sh mail ftp" "$(cat "$W/bash")"
check "the run's last lines say they are starting, and where the log is" \
    "info:Starting in the background: mail ftp (log: /opt/panelalpha/log/optional-services/latest)" "$(report_deferred_services)"
DEFERRED_SERVICES=()
rm -f "$W/bash"
start_deferred_services
check "nothing is started when nothing was deferred" "no|" "$([ -e "$W/bash" ] && echo yes || echo no)|$(report_deferred_services)"
unset -f bash

main=$(sed -n '/^resolve_engine_version$/,$p' "$SCRIPT_DIR/installer.sh")
check "the run decides before it prepares the images, and starts them once the engine is committed" \
    "defer_optional_services prepare_engine_images commit_engine_version start_deferred_services finish_installation" \
    "$(grep -oxE ' *(defer_optional_services|prepare_engine_images|commit_engine_version|start_deferred_services|finish_installation)' <<<"$main" | tr -d ' ' | tr '\n' ' ' | sed 's/ $//')"

# start-optional-services.sh
# shellcheck source=/dev/null
source "$SCRIPT_DIR/start-optional-services.sh"
check "the script starts the installer's optional services by default" "$OPTIONAL" "${OPTIONAL_SERVICES[*]}"

RUNNING=" core "
ACTIVE="core mail metrics ftp sftp sites-phpmyadmin lighthouse"
compose() {
    case "$*" in
    "config --services") tr ' ' '\n' <<<"$ACTIVE" ;;
    "up -d --no-deps "*)
        local all="$*"
        echo "up ${all#up -d --no-deps }" >>"$W/script"
        RUNNING+="${all#up -d --no-deps } "
        ;;
    "exec -T core php artisan system:exim:rebuild --networks") echo exim-rebuild >>"$W/script" ;;
    esac
}
service_running() { [[ "$RUNNING" == *" $1 "* ]]; }
ensure_service_image() {
    echo "image $1" >>"$W/images"
    ! grep -qx "$1" "$W/broken" 2>/dev/null
}
sleep() { echo "sleep $1" >>"$W/script"; }
RETRY_DELAY=7 ATTEMPTS=3

: >"$W/script" && : >"$W/images" && : >"$W/broken"
ACTIVE="core mail ftp sftp"
RUNNING=" core sftp "
out=$(start_services mail metrics ftp sftp sites-phpmyadmin lighthouse)
check "only the services the profiles enable and that do not run are started, at once" "up mail ftp|exim-rebuild" \
    "$(tr '\n' '|' <"$W/script" | sed 's/|$//')"
check "  each image made current first" "image ftp image mail" "$(sort "$W/images" | tr '\n' ' ' | sed 's/ $//')"
check "  and the log says so" yes "$(grep -q 'Every optional service runs' <<<"$out" && echo yes || echo no)"

: >"$W/script" && : >"$W/images"
ACTIVE="core mail ftp"
RUNNING=" core "
echo ftp >"$W/broken"
out=$(start_services mail ftp)
check "an image that cannot be had is retried, the others start at once" "up mail|exim-rebuild|sleep 7|sleep 7" \
    "$(tr '\n' '|' <"$W/script" | sed 's/|$//')"
check "  three times, then it says what is not started and how to retry" yes \
    "$([ "$(grep -c 'image ftp' "$W/images")" = 3 ] && grep -q 'Not started: ftp; run .*start-optional-services.sh --foreground' <<<"$out" && echo yes || echo no)"
start_services mail ftp >/dev/null
check "  and fails" 1 "$?"

: >"$W/script" && : >"$W/broken"
ACTIVE="core mail"
RUNNING=" core mail "
out=$(start_services mail)
check "running it again starts nothing" "" "$(cat "$W/script")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
