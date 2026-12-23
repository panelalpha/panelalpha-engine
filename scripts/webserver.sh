#!/bin/bash
# Choose the request flow's two webservers. A request goes proxy server -> PHP webserver -> PHP (php-fpm or lsphp in
# the account container).
#
#   webserver.sh --proxy-server <nginx-proxy|apache|nginx|litespeed|openlitespeed> [--serial-no=<LiteSpeed serial>]
#   webserver.sh --php-webserver <account|apache|nginx|litespeed|openlitespeed> [--serial-no=<LiteSpeed serial>]
#   webserver.sh --set <...>    the earlier spelling of --php-webserver; nginx-proxy is accepted as account
#
# nginx-proxy (the default) holds 80/443 and does everything: TLS, Docker projects, the panel, and PHP sites through
# the PHP webserver behind it. Any other --proxy-server keeps the customer's webserver at the edge: it holds 80/443 and
# serves the PHP sites itself, and nginx-proxy runs internally (sites-proxy, 127.0.0.1:8099) for Docker projects and the
# panel. Choosing an edge proxy server makes it the PHP webserver too; choosing nginx-proxy again makes the edge server
# the shared PHP webserver behind it.
#
# Used interactively and by the engine API (System::runChangeWebserverScript)
# with --background so the API process does not wait on compose down/up.
#
# When sourced (see tests/scripts/webserver-parse-args.test.sh), only helpers/parse_args/main
# are loaded — flock and the entrypoint are skipped.

ENGINE_DIR=/opt/panelalpha/shared-hosting
BROKER_LIB=/usr/local/lib/panelalpha
SERIAL_NO=""

# ensure_service_image: an image counts only when built from this tree's sources.
# shellcheck source=engine-images.sh
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/engine-images.sh"

# sites-http's label, stopped or not, for the help.
current_webserver() {
    local webserver
    # -r: the labels as text; quoted, the last one kept the closing quote (`nginx-proxy"`).
    webserver=$(docker compose -f $ENGINE_DIR/docker-compose.yml ps -a sites-http --format json 2>/dev/null | jq -r '.Labels' 2>/dev/null | tr ',' '\n' | awk -F= '$1=="com.panelalpha.webserver"{print $2}')
    echo "${webserver:-unknown}"
}

# The label of a running sites-http only: a stopped or missing one is not active, and switching repairs it. One that is
# restarting (it cannot bind its ports, say) is not running either, though `compose ps` lists it, and was taken for a
# working front. The label is the container's own: after an interrupted switch it differs from the link's.
running_webserver() {
    docker compose -f $ENGINE_DIR/docker-compose.yml ps sites-http --format '{{.Labels}}' --status running 2>/dev/null | tr ',' '\n' | awk -F= '$1=="com.panelalpha.webserver"{print $2}'
}

# Every container of a service of the engine's project, whatever its state.
service_containers() { # <service>
    docker ps -aq --filter "label=com.docker.compose.project=$(basename "$ENGINE_DIR")" \
        --filter "label=com.docker.compose.service=$1" 2>/dev/null
}

# An internal nginx-proxy container while the host state is not edge mode: one an interrupted switch left. It is not in
# the compose file any more (the link names `-none`), so nothing removes it, and with its restart policy it comes back
# at every boot and holds 80/443 against the front.
stray_internal_proxy() {
    [ "$(current_internal_proxy)" = none ] && [ -n "$(service_containers sites-proxy)" ]
}

# What does not match the host state the links describe after a proxy-server switch that was interrupted (killed, or
# the host restarted): nothing when it matches. The links are written before the containers are swapped, so they may
# already name nginx-proxy in front while the edge server still holds 80/443, or leave the internal nginx-proxy behind.
interrupted_proxy_switch() {
    local front
    if stray_internal_proxy; then
        echo "an internal nginx-proxy container is left from edge mode"
        return 0
    fi
    # The switch writes the link; an engine without one (or with a plain file from 1.x) is not half-way through it.
    case "$(readlink "$ENGINE_DIR/docker-compose.yml-webserver" 2>/dev/null)" in
    *docker-compose.yml-nginx-proxy) ;;
    *) return 1 ;;
    esac
    [ "$(current_internal_proxy)" = none ] || return 1
    front=$(running_webserver)
    if [ -n "$front" ] && [ "$front" != nginx-proxy ]; then
        echo "'$front' still holds 80/443 where nginx-proxy should"
        return 0
    fi
    return 1
}

# What serves PHP sites behind the front: the label the host-state link docker-compose.yml-php-server names, or
# `account` (Apache in each account container) when there is none.
current_php_server() {
    local server
    server=$(sed -n 's/.*com\.panelalpha\.php-server=\([a-z-]*\).*/\1/p' "$ENGINE_DIR/docker-compose.yml-php-server" 2>/dev/null | head -n1)
    echo "${server:-account}"
}

# Switching to what already serves PHP sites would rebuild every project for nothing. A serial number is a change of
# its own, so it always runs.
already_active() {
    [ -z "$SERIAL_NO" ] && [ "$(running_webserver)" = nginx-proxy ] && [ "$(current_php_server)" = "$1" ] &&
        [ "$(running_php_webserver)" = "$1" ] && ! stray_internal_proxy
}

# What really runs as the shared PHP webserver: the label of the sites-backend container, `account` when none runs.
# It differs from current_php_server after a switch whose rollback failed too: a stray sites-backend left on
# 127.0.0.1:8098 behind `account`, say. Several, or one without a label, print as they are, so they match
# nothing and the switch runs again.
running_php_webserver() {
    local labels
    labels=$(docker ps --filter "label=com.docker.compose.project=shared-hosting" \
        --filter "label=com.docker.compose.service=sites-backend" \
        --format '{{.Label "com.panelalpha.php-server"}}' 2>/dev/null | sort -u | paste -sd, -)
    echo "${labels:-account}"
}

# What holds 80/443, from the host-state link's own label: nginx-proxy, or a customer's edge server.
current_proxy_server() {
    local server
    server=$(sed -n 's/.*com\.panelalpha\.webserver=\([a-z-]*\).*/\1/p' "$ENGINE_DIR/docker-compose.yml-webserver" 2>/dev/null | head -n1)
    echo "${server:-nginx-proxy}"
}

# The internal nginx-proxy behind an edge server: included from docker-compose.yml through this link.
current_internal_proxy() {
    local target
    target=$(readlink "$ENGINE_DIR/docker-compose.yml-proxy-internal" 2>/dev/null)
    case "$target" in
    *nginx-proxy) echo "nginx-proxy" ;;
    *) echo "none" ;;
    esac
}

php_server_link() {
    local server
    server=$(sed -n 's/.*com\.panelalpha\.php-server=\([a-z-]*\).*/\1/p' "$ENGINE_DIR/docker-compose.yml-php-server" 2>/dev/null | head -n1)
    echo "${server:-account}"
}

# php-fpm, or lsphp for the LiteSpeed family: what runs PHP in the account container behind a PHP webserver.
php_runtime() {
    case $1 in
    litespeed | openlitespeed) echo "lsphp" ;;
    *) echo "php-fpm" ;;
    esac
}

print_info() {
    local php_webserver proxy_server
    php_webserver=$(current_php_server)
    proxy_server=$(current_proxy_server)
    echo ""
    echo "Request flow: proxy server -> PHP webserver -> PHP"
    echo "  proxy server:  $proxy_server on 80/443"
    echo "  PHP webserver: $php_webserver"
    echo "  PHP:           $(php_runtime "$php_webserver") in each account container"
    if [ "$proxy_server" != nginx-proxy ]; then
        echo "                 (edge mode: $proxy_server serves the PHP sites itself and sends Docker projects and"
        echo "                  the panel to nginx-proxy on 127.0.0.1:8099, which keeps :8443, extra ports and TCP/UDP)"
    fi
    echo ""
    echo "Usage: webserver.sh --proxy-server <proxy server> [--serial-no=<LiteSpeed serial>]"
    echo "       webserver.sh --php-webserver <PHP webserver> [--serial-no=<LiteSpeed serial>]"
    echo "  nginx-proxy                            nginx-proxy on 80/443 for everything (the default)"
    echo "  apache | nginx | litespeed | openlitespeed"
    echo "                                         that webserver at the edge: it serves the PHP sites itself, nginx-proxy"
    echo "                                         works internally for Docker projects and the panel"
    echo "  account                                PHP webserver: Apache inside each account container (the default)"
    echo "  apache | nginx | litespeed | openlitespeed"
    echo "                                         PHP webserver: one shared webserver behind nginx-proxy"
    echo "  --set <...> is the earlier spelling of --php-webserver; it takes nginx-proxy for account"
    echo ""
}

prepare_litespeed_serial() {
    local config_dir="$ENGINE_DIR/webserver-config/litespeed"

    mkdir -p "$config_dir"
    echo "$SERIAL_NO" >"$config_dir/serial.no"
    chown 994:994 "$config_dir/serial.no"
    rm -f "$config_dir/trial.key"
    echo "LiteSpeed serial number configured before webserver start"
}

# An artisan command in core: through the host's Engine API from the root broker's code where the broker runs this
# script on its own files, else with the docker CLI.
core_artisan() {
    if [ -d "$BROKER_LIB/rootbroker" ]; then
        PYTHONPATH=$BROKER_LIB python3 -m rootbroker.enginecommand core php artisan "$@"
    else
        docker compose -f $ENGINE_DIR/docker-compose.yml exec core php artisan "$@"
    fi
}

# Every PHP hosting project rebuilt for its PHP webserver, before anything else: its container gets the PHP that
# webserver talks to, and its sites' configuration is written for the proxy server and the PHP webserver, each
# reloaded as soon as that project is ready. A container project (the panel, Docker and git projects) has no PHP stack
# and keeps running; the host-wide render that ends the rebuild routes its domains.
#
# What it wrote is kept as it runs through, both streams as they are, because the panel reads only the last lines of
# each and the project that failed has to be named in the last one: REBUILD_FAILED_PROJECT is that suffix.
#
# WEBSERVER_SWITCH_ALLOW_FAILURES=1: a few projects that fail do not undo the switch (scripts/migrate-v1/import-v2.sh).
rebuild_vhosts() {
    if [ "${WEBSERVER_SWITCH_ALLOW_FAILURES:-0}" = 1 ]; then
        switch_rebuild --wipe-vhosts-dir --webserver-switch --allow-failures -v
    else
        switch_rebuild --wipe-vhosts-dir --webserver-switch -v
    fi
}

# Only the wait the rebuild starts with, for the PHP hosting projects that are deploying (up to
# WEBSERVER_SWITCH_DEPLOY_WAIT_SECONDS, two minutes by default). A PHP webserver switch runs it before it stops anything,
# so the sites keep being served while it waits; the rebuild waits again, for a deploy started in between.
wait_for_deploys() {
    switch_rebuild --wait-for-deploys
}

# users:rebuild --all with these options. REBUILD_FAILED_PROJECT is set as rebuild_vhosts describes.
switch_rebuild() {
    local dir status
    REBUILD_FAILED_PROJECT=""
    if ! dir=$(mktemp -d 2>/dev/null); then
        # Nowhere to keep the output: the switch still runs, it just cannot name the project it failed on.
        core_artisan users:rebuild --all "$@"
        return
    fi
    # In a subshell of its own, so `wait` waits for these two tees alone: run_with_logging's own tees are children of
    # the shell this runs in, and they end only after it does.
    (
        core_artisan users:rebuild --all "$@" \
            > >(tee "$dir/stdout") 2> >(tee "$dir/stderr" >&2)
        status=$?
        # The run is over, the tees are not necessarily done writing.
        wait
        exit "$status"
    )
    status=$?
    if [ "$status" -ne 0 ]; then
        REBUILD_FAILED_PROJECT=$(failed_project_suffix "$dir/stdout" "$dir/stderr")
    fi
    rm -rf "$dir"
    return "$status"
}

# The project a failed rebuild named and why, out of the line the fleet command prints for it (Project '<name>' <reason>,
# the deploy lock's wording included), as the tail of the operator's one failing sentence: ": project '<name>' <why>".
failed_project_suffix() { # <stdout file> <stderr file>
    # The fleet command's own line starts at the margin; the pooled members' is indented two spaces.
    sed -n "s#^[[:space:]]*Project '\([^']*\)' \(.*\)\$#: project '\1' \2#p" "$1" "$2" | tail -n1
}

# The account containers' PHP stack follows the PHP webserver: php-fpm for apache and nginx, lsphp for the LiteSpeed
# pair, Apache plus php-fpm for `account`. A switch that changes the PHP webserver changes it, so every project is
# rebuilt; a switch between the two nginx-proxy-only states (a serial number, say) does not.
rebuild_projects_for_stack() {
    rebuild_vhosts
}

# Every webserver's configuration and every site's, written without reloading anything: a switch between the proxy
# servers starts the front on it a moment later. system:php-webserver:render is the PHP webserver's own half, which
# --php-webserver starts before the projects it will serve are rebuilt.
render_vhosts() {
    core_artisan system:webserver:render -v
}

render_php_webserver() {
    core_artisan system:php-webserver:render
}

# The (Open)LiteSpeed config file the engine edits, which the image seeds into an empty config directory at start.

compose() {
    docker compose -f $ENGINE_DIR/docker-compose.yml "$@"
}

# The shared PHP webserver's container, found by its compose labels rather than through the compose file: once the
# link names account, the compose file has no sites-backend, and `compose rm` would leave it running on 8098.
stop_php_webserver() {
    local id
    for id in $(docker ps -aq --filter "label=com.docker.compose.project=shared-hosting" \
        --filter "label=com.docker.compose.service=sites-backend" 2>/dev/null); do
        docker rm -f "$id" >/dev/null 2>&1 || true
    done
}

# The (Open)LiteSpeed config file the engine edits.
litespeed_config_file() {
    case $1 in
    litespeed) echo "$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml" ;;
    openlitespeed) echo "$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf" ;;
    esac
}

# (Open)LiteSpeed's image copies its default configuration only into an empty conf directory, and the engine has
# already written files there (update-cloudflare-ips.sh, serial.no), so a first start would find no httpd_config and
# crash-loop. The defaults are copied from the image while the real config file is missing, keeping those files.
# $2 is the service that runs it: sites-backend behind nginx-proxy, sites-http at the edge.
seed_litespeed_config() { # <server> [service]
    local config service=${2:-sites-backend}
    config=$(litespeed_config_file "$1")
    [ -n "$config" ] || return 0
    [ -f "$config" ] && return 0
    mkdir -p "$(dirname "$config")"
    compose run --rm --no-deps --entrypoint sh "$service" -c 'cp -Rn /usr/local/lsws/.conf/. /usr/local/lsws/conf/' >/dev/null
    if [ ! -f "$config" ]; then
        echo "The default $1 configuration could not be copied from its image ($(basename "$config") is missing)" >&2
        return 1
    fi
    echo "Default $1 configuration copied from its image"
}

# Every Docker project and the panel need nginx-proxy in front; an engine still fronted by another webserver is
# moved, and that webserver's compose copy is kept beside it.
ensure_nginx_proxy_front() {
    local link="$ENGINE_DIR/docker-compose.yml-webserver"
    if stray_internal_proxy; then
        # It holds 80/443 too: the front below would restart forever on "Address already in use".
        echo "Removing the internal nginx-proxy left from edge mode"
        remove_service_container sites-proxy
    fi
    if [ "$(running_webserver)" = nginx-proxy ] && grep -q 'com.panelalpha.webserver=nginx-proxy' "$link" 2>/dev/null; then
        return 0
    fi
    echo "Moving the front on 80/443 to nginx-proxy"
    if [ -f "$link" ] && [ ! -L "$link" ]; then
        cp -p "$link" "$link.pre-php-server"
    fi
    ln -sfn $ENGINE_DIR/docker-compose.yml-nginx-proxy "$link"
    # While the old front still serves.
    ensure_service_image sites-http || return 1
    compose down sites-http
    compose up -d sites-http
}

# How long the PHP webserver and a PHP site get to answer before the switch counts as failed.
WAIT_SECONDS=${WEBSERVER_WAIT_SECONDS:-60}

# Where the proxy server reaches the shared PHP webserver.
PHP_WEBSERVER_HOST=127.0.0.1
PHP_WEBSERVER_PORT=8098

# sites-backend accepts a connection on 127.0.0.1:8098, as the proxy server makes one. Bash's own /dev/tcp, not ss:
# the root broker runs this script in the host's network namespace but in its own mount namespace, which has no ss.
php_webserver_listening() {
    (exec 3<>"/dev/tcp/$PHP_WEBSERVER_HOST/$PHP_WEBSERVER_PORT") 2>/dev/null
}

wait_php_webserver_listening() {
    local waited=0
    until php_webserver_listening; do
        if [ "$waited" -ge "$WAIT_SECONDS" ]; then
            echo "The $1 PHP webserver did not start listening on 127.0.0.1:8098 within ${WAIT_SECONDS}s" >&2
            compose logs --tail 20 sites-backend >&2 2>&1 || true
            return 1
        fi
        sleep 2
        waited=$((waited + 2))
    done
}

# One PHP site, as the proxy server routes it to the chosen PHP webserver: the name of its vhost and the address the
# proxy server listens on for it. Nothing when there is no PHP site.
php_site_probe() {
    local server=$1 vhost upstream
    [ "$server" = account ] && upstream='proxy_pass http://$userhost:80;' || upstream='proxy_pass http://127.0.0.1:8098;'
    for vhost in "$ENGINE_DIR"/webserver-config/nginx-proxy/vhosts/*.conf; do
        [ -f "$vhost" ] || continue
        grep -qF "$upstream" "$vhost" || continue
        # A suspended account's page, and a site in maintenance mode, answer 503 on purpose.
        grep -q 'account-suspended' "$vhost" && continue
        grep -qF 'set $pa_maintenance_block 1;' "$vhost" && continue
        printf '%s %s\n' "$(basename "$vhost" .conf)" \
            "$(sed -n 's/^[[:space:]]*listen[[:space:]]\{1,\}\([0-9.]\{7,\}\):80[;[:space:]].*/\1/p' "$vhost" | head -n1)"
        return 0
    done
}

# A request through the proxy server to one PHP site, retried while PHP warms up: anything but a gateway error means
# the PHP webserver and PHP answered. With no PHP site there is nothing to ask.
check_php_site() {
    local probe domain address code waited=0
    probe=$(php_site_probe "$1")
    [ -n "$probe" ] || return 0
    read -r domain address <<<"$probe"
    while :; do
        code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: $domain" "http://${address:-127.0.0.1}/" 2>/dev/null)
        case "$code" in
        '' | 000 | 502 | 503 | 504) ;;
        *) return 0 ;;
        esac
        if [ "$waited" -ge "$WAIT_SECONDS" ]; then
            echo "$domain still answers ${code:-nothing} through nginx-proxy after ${WAIT_SECONDS}s" >&2
            return 1
        fi
        sleep 2
        waited=$((waited + 2))
    done
}

# LiteSpeed answers its first requests before its licence check is done, then stops on a licence problem and is
# restarted by its watchdog. So it has to stay up for STABLE_SECONDS after the first answer: no licence error, the
# loopback port open, and no gateway error twice in a row. A trial key can be refused at a later check (it stops ~3 min
# after starting), so without a serial number it is watched for TRIAL_STABLE_SECONDS.
STABLE_SECONDS=${WEBSERVER_STABLE_SECONDS:-75}
TRIAL_STABLE_SECONDS=${WEBSERVER_TRIAL_STABLE_SECONDS:-240}

litespeed_error_log() { echo "$ENGINE_DIR/logs/litespeed/error.log"; }

# Where the error log ends now: what is written after it is this start's.
litespeed_error_log_size() {
    { wc -c <"$(litespeed_error_log)"; } 2>/dev/null || echo 0
}

litespeed_on_trial_key() {
    [ ! -s "$ENGINE_DIR/webserver-config/litespeed/serial.no" ]
}

# The first line in which LiteSpeed says its licence failed: in its output since <started at>, or in what its error
# log got after <size>. A log that has since been rotated is read from its start.
litespeed_licence_problem() { # <started at, RFC 3339> <error log size at start> [compose command]
    local since=$1 offset=${2:-0} compose_command=${3:-compose} log pattern='license problem|license key will expire in 0 days'
    log=$(litespeed_error_log)
    litespeed_on_trial_key && pattern="$pattern|\[LICENSE\] Failed"
    [ "$(litespeed_error_log_size)" -ge "$offset" ] 2>/dev/null || offset=0
    {
        "$compose_command" logs --no-color --since "$since" sites-backend 2>&1 | sed 's/^[^|]*| *//'
        [ ! -f "$log" ] || tail -c +"$((offset + 1))" "$log" 2>/dev/null
    } | grep -Ei -m1 -e "$pattern"
}

# [before-rebuild]: no PHP site is on it yet (they are still in their account containers), so only its licence and its
# loopback port are watched. [watched]: it was watched so before the rebuild, so the sites now on it get STABLE_SECONDS.
php_webserver_stays_up() { # <PHP webserver> <started at, RFC 3339> <error log size at start> [before-rebuild|watched]
    local server=$1 since=$2 log_size=${3:-0} stage=${4:-} probe='' domain='' address='' code bad=0 waited=0 window=$STABLE_SECONDS problem
    [ "$server" = litespeed ] || return 0
    if [ "$stage" != watched ] && litespeed_on_trial_key && [ "$TRIAL_STABLE_SECONDS" -gt "$window" ]; then
        window=$TRIAL_STABLE_SECONDS
    fi
    [ "$stage" = before-rebuild ] || probe=$(php_site_probe "$server")
    [ -n "$probe" ] && read -r domain address <<<"$probe"
    while :; do
        problem=$(litespeed_licence_problem "$since" "$log_size")
        if [ -n "$problem" ]; then
            SWITCH_FAILURE="The litespeed PHP webserver stopped on a licence problem (\"$problem\"): give it a valid serial number (--serial-no) or choose another PHP webserver"
            echo "$SWITCH_FAILURE" >&2
            return 1
        fi
        if ! php_webserver_listening; then
            bad=$((bad + 1))
        elif [ -n "$domain" ]; then
            code=$(curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: $domain" "http://${address:-127.0.0.1}/" 2>/dev/null)
            case "$code" in
            '' | 000 | 502 | 503 | 504) bad=$((bad + 1)) ;;
            *) bad=0 ;;
            esac
        else
            bad=0
        fi
        if [ "$bad" -ge 2 ]; then
            SWITCH_FAILURE="The litespeed PHP webserver stopped answering ${waited}s after it started${domain:+ ($domain answers ${code:-nothing} through nginx-proxy)}"
            echo "$SWITCH_FAILURE" >&2
            compose logs --tail 20 sites-backend >&2 2>&1 || true
            return 1
        fi
        [ "$waited" -ge "$window" ] && return 0
        sleep 3
        waited=$((waited + 3))
    done
}

# A shared PHP webserver holds 127.0.0.1:8098 and serves every PHP site until it stops, so the one replacing it is
# first started on its own, in a network namespace of its own where that port is free. Only once it listens there (and
# LiteSpeed keeps its licence for its whole window) is the running one stopped: a LiteSpeed whose trial the licence
# server refuses fails the switch while every site is still served.
PREFLIGHT_PROJECT=shared-hosting-preflight
PREFLIGHT_OVERRIDE=""
PREFLIGHT=1

preflight_compose() {
    docker compose --project-directory "$ENGINE_DIR" -p "$PREFLIGHT_PROJECT" \
        -f "$ENGINE_DIR/docker-compose.yml-php-server" -f "$PREFLIGHT_OVERRIDE" --profile hosting "$@"
}

# Off the host's network, with Docker's resolvers instead of the host's loopback stub, waiting for nothing, and without
# the label the engine reads the running PHP webserver from.
write_preflight_override() { # <PHP webserver> <file>
    cat >"$2" <<EOF
services:
  sites-backend:
    network_mode: bridge
    dns: !reset []
    depends_on: !reset {}
    restart: "no"
    labels: !override
      - com.panelalpha.php-webserver-preflight=$1
EOF
}

preflight_listening() {
    preflight_compose exec -T sites-backend bash -c "exec 3<>/dev/tcp/$PHP_WEBSERVER_HOST/$PHP_WEBSERVER_PORT" >/dev/null 2>&1
}

preflight_failed() { # <message>
    SWITCH_FAILURE=$1
    echo "$SWITCH_FAILURE" >&2
    preflight_compose logs --no-color --tail 20 sites-backend >&2 2>&1 || true
    return 1
}

preflight_php_webserver() { # <PHP webserver> <running PHP webserver>
    local server=$1 status=0
    PREFLIGHT_OVERRIDE=$(mktemp 2>/dev/null) || return 0
    write_preflight_override "$server" "$PREFLIGHT_OVERRIDE"
    if ! preflight_compose config -q >/dev/null 2>&1; then
        echo "The $server PHP webserver cannot be tried on its own here (Docker Compose does not read the override); switching without that check" >&2
        rm -f "$PREFLIGHT_OVERRIDE"
        return 0
    fi
    echo "Starting the $server PHP webserver on its own first; '$2' keeps serving PHP sites meanwhile"
    preflight_run "$server" || status=1
    preflight_compose down -t 10 >/dev/null 2>&1 || true
    rm -f "$PREFLIGHT_OVERRIDE"
    return "$status"
}

preflight_run() { # <PHP webserver>
    local server=$1 since log_size=0 waited=0 bad=0 window=$STABLE_SECONDS problem
    # A container an interrupted switch left.
    preflight_compose down -t 10 >/dev/null 2>&1 || true
    since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    [ "$server" != litespeed ] || log_size=$(litespeed_error_log_size)
    preflight_compose up -d --no-build --pull never sites-backend >/dev/null 2>&1 ||
        { preflight_failed "The $server PHP webserver could not be started"; return 1; }
    until preflight_listening; do
        if [ "$server" = litespeed ] && problem=$(litespeed_licence_problem "$since" "$log_size" preflight_compose) && [ -n "$problem" ]; then
            preflight_failed "The litespeed PHP webserver stopped on a licence problem (\"$problem\"): give it a valid serial number (--serial-no) or choose another PHP webserver"
            return 1
        fi
        if [ "$waited" -ge "$WAIT_SECONDS" ]; then
            preflight_failed "The $server PHP webserver did not start listening within ${WAIT_SECONDS}s"
            return 1
        fi
        sleep 2
        waited=$((waited + 2))
    done
    [ "$server" = litespeed ] || return 0
    if litespeed_on_trial_key && [ "$TRIAL_STABLE_SECONDS" -gt "$window" ]; then
        window=$TRIAL_STABLE_SECONDS
    fi
    waited=0
    while :; do
        problem=$(litespeed_licence_problem "$since" "$log_size" preflight_compose)
        if [ -n "$problem" ]; then
            preflight_failed "The litespeed PHP webserver stopped on a licence problem (\"$problem\"): give it a valid serial number (--serial-no) or choose another PHP webserver"
            return 1
        fi
        if preflight_listening; then bad=0; else bad=$((bad + 1)); fi
        if [ "$bad" -ge 2 ]; then
            preflight_failed "The litespeed PHP webserver stopped listening ${waited}s after it started"
            return 1
        fi
        [ "$waited" -ge "$window" ] && return 0
        sleep 3
        waited=$((waited + 3))
    done
}

# Points PHP sites at $1 and waits until they answer through it. The new PHP webserver is rendered and started before
# the projects are rebuilt, so each site is down only while its own project is rebuilt; the one it replaces stops
# just before (a shared one holds 127.0.0.1:8098), or once every project is back in its container (account).
# From account, nothing serves PHP sites on 127.0.0.1:8098 yet: LiteSpeed is watched there before any project moves
# onto it, so a licence it loses fails the switch with every site still in its account container. Watched only after
# the rebuild, the sites answered 502 from its stop until the watch saw it, and then while every project was rebuilt
# back.
switch_php_webserver() {
    local server=$1 addresses_at_start='' moved started_at='' log_size=0 from_account=0 stage='' running

    if [ "$server" = litespeed ] && [ -n "$SERIAL_NO" ]; then
        prepare_litespeed_serial
    fi

    ln -sfn $ENGINE_DIR/docker-compose.yml-php-server-$server $ENGINE_DIR/docker-compose.yml-php-server
    ensure_nginx_proxy_front || return 1
    pull_account_image "$server"

    if [ "$server" != account ]; then
        # First: the default configuration is copied out of this image.
        prepare_php_webserver_image || { echo "The $server image could not be pulled or built" >&2; return 1; }
        seed_litespeed_config "$server" || return 1
        render_php_webserver || { echo "The $server configuration could not be rendered" >&2; return 1; }
        running=$(running_php_webserver)
        [ "$running" = account ] && from_account=1
        if [ "$from_account" = 0 ] && [ "$PREFLIGHT" = 1 ]; then
            preflight_php_webserver "$server" "$running" || { SWITCH_REFUSED=1; return 1; }
        fi
        refuse_while_deploying "$server" || return 1
        stop_php_webserver
        resolves_once "$server" && addresses_at_start=$(tenant_addresses)
        started_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)
        [ "$server" != litespeed ] || log_size=$(litespeed_error_log_size)
        compose up -d sites-backend || return 1
        wait_php_webserver_listening "$server" || return 1
        if [ "$from_account" = 1 ]; then
            php_webserver_stays_up "$server" "$started_at" "$log_size" before-rebuild || return 1
            stage=watched
        fi
    else
        refuse_while_deploying "$server" || return 1
    fi

    PROJECTS_REBUILT=1
    rebuild_vhosts || {
        SWITCH_FAILURE="Rebuilding the projects for the $server PHP webserver failed${REBUILD_FAILED_PROJECT}"
        echo "$SWITCH_FAILURE" >&2
        return 1
    }

    if [ -n "$addresses_at_start" ]; then
        moved=$(moved_tenant_addresses "$addresses_at_start")
        if [ -n "$moved" ]; then
            echo "Restarting '$server': it keeps the addresses it resolved at its start, and the rebuild moved $moved"
            # A new start, whose licence is checked again: the whole window.
            stage=''
            compose restart sites-backend || return 1
            wait_php_webserver_listening "$server" || return 1
        fi
    fi

    if [ "$server" = account ]; then
        stop_php_webserver
    fi
    check_php_site "$server" || return 1
    php_webserver_stays_up "$server" "$started_at" "$log_size" "$stage"
}

# A project that is deploying is waited for while the PHP webserver it is on still serves its sites: the rebuild would
# wait for it too, but by then the previous PHP webserver has stopped and every PHP site answered 502 for the whole
# wait. When the wait runs out, the switch is refused with nothing stopped (SWITCH_REFUSED).
refuse_while_deploying() { # <PHP webserver>
    wait_for_deploys && return 0
    SWITCH_REFUSED=1
    SWITCH_REFUSED_HINT="Switch again once the deploy is over."
    SWITCH_FAILURE="The PHP webserver was not switched to $1${REBUILD_FAILED_PROJECT:-: waiting for the projects that are deploying failed}"
    echo "$SWITCH_FAILURE" >&2
    return 1
}

# The shared PHP webserver's image, pulled or built while the one it replaces still serves: `compose up` after the
# stop would otherwise fetch it with every PHP site down, which is minutes on a host that never ran that webserver. A
# copy the host has counts only when built from this engine's sources; an older build is rebuilt here.
prepare_php_webserver_image() {
    ensure_service_image sites-backend
}

# The account image the projects are rebuilt onto (php-fpm, lsphp, or php-fpm with Apache for account), pulled before
# anything stops: the first project rebuilt would otherwise wait for it with its sites down. Best effort; the rebuild
# pulls or builds it anyway.
pull_account_image() { # <PHP webserver>
    local stack image
    case $1 in
    account) stack=fpm-apache ;;
    litespeed | openlitespeed) stack=ls ;;
    *) stack=fpm ;;
    esac
    image=$(sed -n 's/^ *image: *\([^ ]*\).*/\1/p' "$ENGINE_DIR/templates/user/default/project/docker-compose.yml-$stack.blade.php" 2>/dev/null | head -n1)
    [ -n "$image" ] || return 0
    docker image inspect "$image" >/dev/null 2>&1 || docker pull -q "$image" >/dev/null 2>&1 || true
}

# A switch that failed before any project was rebuilt re-pointed no site: the link and the PHP webserver it stopped
# come back, without rebuilding every project again.
restore_php_webserver() { # <previous>
    ln -sfn $ENGINE_DIR/docker-compose.yml-php-server-$1 $ENGINE_DIR/docker-compose.yml-php-server
    if [ "$1" = account ]; then
        stop_php_webserver
        return 0
    fi
    compose up -d --force-recreate sites-backend || return 1
    wait_php_webserver_listening "$1"
}

# The vhosts a PHP webserver no longer in use keeps, and the backups OpenLiteSpeed writes beside its configuration
# (*.conf0, *.conf.txt, *.properties0) in its config and admin directories.
clean_php_webserver_vhosts() { # <previous> <current>
    case $1 in
    apache | nginx | litespeed | openlitespeed)
        [ "$1" = "$2" ] || rm -rf "$ENGINE_DIR/webserver-config/$1/vhosts/"*
        ;;
    esac
    clean_openlitespeed_backups
}

clean_openlitespeed_backups() {
    local dir
    for dir in "$ENGINE_DIR/webserver-config/openlitespeed" "$ENGINE_DIR/webserver-config/openlitespeed-admin"; do
        [ -d "$dir" ] || continue
        find "$dir" -type f \( -name '*.conf0' -o -name '*.conf.txt' -o -name '*.properties0' \) -delete 2>/dev/null || true
    done
}

# In edge mode the edge server is the PHP webserver: there is no separate one to choose. Edge mode is the internal
# nginx-proxy's link, not the front's name: a 1.x engine fronted by apache has no internal proxy yet, and its switch
# moves the front to nginx-proxy.
refuse_php_webserver_in_edge_mode() {
    local proxy_server
    proxy_server=$(current_proxy_server)
    [ "$(current_internal_proxy)" = nginx-proxy ] || return 1
    echo ""
    echo "The proxy server is '$proxy_server': in edge mode the PHP webserver is the edge server itself."
    echo "Switch the proxy server back to nginx-proxy first (webserver.sh --proxy-server nginx-proxy), which makes"
    echo "'$proxy_server' the shared PHP webserver behind it."
    echo ""
    exit 1
}

# Half-way through a proxy-server switch the links say nginx-proxy is in front while the edge server still is, so the
# edge-mode refusal above does not apply, and a PHP webserver switch started there failed and so did its rollback. The
# proxy-server switch is what puts the host right.
refuse_php_webserver_mid_proxy_switch() {
    local problem
    problem=$(interrupted_proxy_switch) || return 0
    echo ""
    echo "A proxy server switch did not finish: $problem."
    echo "Switch the proxy server again first (webserver.sh --proxy-server $(current_proxy_server)), which completes it."
    echo ""
    exit 1
}

set_webserver() {
    local server=$1 previous running
    refuse_php_webserver_in_edge_mode
    refuse_php_webserver_mid_proxy_switch
    case $server in
    nginx-proxy | account)
        server=account
        ;;
    apache | nginx | litespeed | openlitespeed) ;;
    *)
        echo ""
        echo "Invalid PHP webserver '$1'"
        print_info
        exit 1
        ;;
    esac

    if already_active "$server"; then
        echo ""
        echo "The PHP webserver is already '$server'; nothing was changed."
        echo ""
        exit 0
    fi

    previous=$(current_php_server)
    running=$(running_php_webserver)
    if [ "$running" != "$previous" ]; then
        # The switch below stops it, and its vhosts go once the switch is done.
        if [ "$running" = account ]; then
            echo "The PHP webserver is '$previous', but nothing runs on $PHP_WEBSERVER_HOST:$PHP_WEBSERVER_PORT (a switch that failed); switching to '$server' puts that right."
        else
            echo "The PHP webserver is '$previous', but '$running' runs on $PHP_WEBSERVER_HOST:$PHP_WEBSERVER_PORT (a switch that failed); switching to '$server' puts that right."
        fi
    fi
    PROJECTS_REBUILT=0
    SWITCH_FAILURE=""
    SWITCH_REFUSED=0
    SWITCH_REFUSED_HINT=""
    PREFLIGHT=1
    if ! switch_php_webserver "$server"; then
        # Why it failed, kept for the end: putting the previous one back writes compose's progress to stderr too.
        local failure=$SWITCH_FAILURE
        if [ "$SWITCH_REFUSED" = 1 ]; then
            # Nothing was stopped or rebuilt: the previous PHP webserver still serves, only its link goes back.
            ln -sfn $ENGINE_DIR/docker-compose.yml-php-server-$previous $ENGINE_DIR/docker-compose.yml-php-server
            echo ""
            echo "The PHP webserver is still '$previous'; nothing was stopped.${SWITCH_REFUSED_HINT:+ $SWITCH_REFUSED_HINT}"
            echo ""
            echo "$failure" >&2
            exit 1
        fi
        echo ""
        echo "Switching the PHP webserver to '$server' failed; PHP sites did not answer through it."
        if [ "$previous" != "$server" ]; then
            echo "Putting the '$previous' PHP webserver back"
            SERIAL_NO=""
            # It served until this switch; whatever runs now is down anyway, so it is not kept waiting.
            PREFLIGHT=0
            if { [ "$PROJECTS_REBUILT" = 0 ] && restore_php_webserver "$previous"; } || switch_php_webserver "$previous"; then
                clean_php_webserver_vhosts "$server" "$previous"
                echo "The PHP webserver is '$previous' again."
            else
                echo "Putting '$previous' back failed too; run webserver.sh --php-webserver $previous again." >&2
            fi
        fi
        echo ""
        # The panel shows the last lines of each stream: the reason is the last one on stderr, as the switch said it.
        [ -n "$failure" ] && echo "$failure" >&2
        exit 1
    fi
    clean_php_webserver_vhosts "$previous" "$server"
    [ "$running" = "$previous" ] || clean_php_webserver_vhosts "$running" "$server"
    echo ""
    echo "The PHP webserver is now '$server', behind the nginx-proxy proxy server"
    echo ""
    exit 0
}

# Proxy server (edge mode)

# Which link `docker-compose.yml-proxy-internal` points at: the internal nginx-proxy, or nothing.
link_internal_proxy() {
    ln -sfn "$ENGINE_DIR/docker-compose.yml-proxy-internal-$1" "$ENGINE_DIR/docker-compose.yml-proxy-internal"
}

# The addresses the front may listen on: nginx-proxy and the edge servers bind the host's own addresses, not loopback,
# so a probe of 127.0.0.1 alone would call a serving front dead. `ip` is not on every host this runs on: the panel's
# switch runs inside the root broker's container (the host's network, the broker's files), which has no iproute2, so
# the kernel's own table of local addresses is read too. Loopback comes last, for a front bound to every address.
front_probe_addresses() {
    {
        ip -o -4 addr show scope global 2>/dev/null | awk '{print $4}' | cut -d/ -f1
        awk '/\/32 host LOCAL/ { print last } { last = $2 }' "${FIB_TRIE_FILE:-/proc/net/fib_trie}" 2>/dev/null
    } | grep -E '^[0-9]+(\.[0-9]+){3}$' | grep -v '^127\.' | awk '!seen[$0]++' || true
    echo 127.0.0.1
}

# A container of the engine project by service name. The host-state link that includes it may already name the other
# variant, and then the service is not in the compose model and `docker compose rm` refuses it, while the container
# still holds the ports the next server needs.
# Seconds since the switch started, with what was reached: where a switch's downtime goes, in its log.
switch_mark() {
    echo "  [+$((SECONDS - ${SWITCH_STARTED:-$SECONDS}))s] $1"
}

remove_service_container() {
    local service=$1 project ids
    project=$(basename "$ENGINE_DIR")
    ids=$(docker ps -aq --filter "label=com.docker.compose.project=$project" \
        --filter "label=com.docker.compose.service=$service" 2>/dev/null)
    if [ -n "$ids" ]; then
        # shellcheck disable=SC2086
        docker rm -f $ids >/dev/null 2>&1 || true
    fi
    docker compose -f $ENGINE_DIR/docker-compose.yml rm -sf "$service" >/dev/null 2>&1 || true
}

# The front on 80/443 answers on one of the host's addresses: the port accepts a connection and, when curl is there,
# gives an HTTP status at all. 000 means nothing answered; any status (401, 404, 503) means a webserver is serving.
front_answers() {
    local address status
    for address in $(front_probe_addresses); do
        if command -v curl >/dev/null 2>&1; then
            status=$(curl -sk --noproxy '*' -o /dev/null -m 10 -w '%{http_code}' "https://$address/" 2>/dev/null)
            [ -n "$status" ] && [ "$status" != 000 ] && return 0
        elif timeout 10 bash -c "exec 3<>/dev/tcp/$address/443" >/dev/null 2>&1; then
            return 0
        fi
    done
    return 1
}

# The internal nginx-proxy listens on loopback: any answer, including an error page, means the hop works.
internal_proxy_answers() {
    if command -v curl >/dev/null 2>&1; then
        local status
        status=$(curl -s --noproxy '*' -o /dev/null -m 10 -w '%{http_code}' "http://127.0.0.1:8099/" 2>/dev/null)
        [ -n "$status" ] && [ "$status" != 000 ] && return 0
        return 1
    fi
    timeout 10 bash -c 'exec 3<>/dev/tcp/127.0.0.1/8099' >/dev/null 2>&1
}

# The address the front answers HTTPS on, the first of front_probe_addresses that does; nothing when none does.
front_address() {
    local address status
    command -v curl >/dev/null 2>&1 || return 0
    for address in $(front_probe_addresses); do
        status=$(curl -sk --noproxy '*' -o /dev/null -m 10 -w '%{http_code}' "https://$address/" 2>/dev/null)
        if [ -n "$status" ] && [ "$status" != 000 ]; then
            echo "$address"
            return 0
        fi
    done
}

# The PHP sites the proxy server serves itself, by the vhosts it was given (a PHP handler, no suspension page): their
# names, one per line, at most $1 of them.
edge_php_sites() { # <proxy server> <limit>
    local file
    for file in "$ENGINE_DIR"/webserver-config/"$1"/vhosts/*.conf "$ENGINE_DIR"/webserver-config/"$1"/vhosts/*.xml; do
        [ -f "$file" ] || continue
        grep -qE 'fastcgi_pass|proxy:fcgi|lsapi' "$file" || continue
        grep -q 'account-suspended' "$file" && continue
        basename "$file" | sed -E 's/\.(conf|xml)$//'
    done | head -n "$2"
}

# After the projects are rebuilt, the PHP sites the edge serves are asked over HTTPS through it until each answers
# with anything but a gateway error, within $WAIT_SECONDS in all. One that still does not is named; the switch itself
# stands, as the front and every other site serve.
report_php_sites() { # <proxy server>
    local address sites site code waited=0 pending=()
    address=$(front_address)
    [ -n "$address" ] || return 0
    sites=$(edge_php_sites "$1" "${PHP_SITES_PROBED:-20}")
    [ -n "$sites" ] || return 0
    mapfile -t pending <<<"$sites"
    while [ "${#pending[@]}" -gt 0 ]; do
        local still=()
        for site in "${pending[@]}"; do
            code=$(curl -sk --noproxy '*' -o /dev/null -m 10 -w '%{http_code}' --resolve "$site:443:$address" "https://$site/" 2>/dev/null)
            case "$code" in
            '' | 000 | 502 | 503 | 504) still+=("$site") ;;
            esac
        done
        pending=("${still[@]+"${still[@]}"}")
        [ "${#pending[@]}" -gt 0 ] || break
        if [ "$waited" -ge "$WAIT_SECONDS" ]; then
            echo "Still not answering after ${WAIT_SECONDS}s: ${pending[*]} (see each project's logs; 'project:rebuild --project=<name>' redoes one)"
            return 0
        fi
        sleep 2
        waited=$((waited + 2))
    done
    echo "The PHP sites answer through '$1'."
}

# The loopback port the internal nginx-proxy will hold, tried before anything moves: a port something else holds, or a
# firewall that rejects loopback connections to it, fails the switch while the current front still serves, where the
# check after the swap had already taken 80/443 down. Our own internal nginx-proxy holding it already is fine.
internal_port_usable() {
    internal_proxy_answers && return 0
    command -v python3 >/dev/null 2>&1 || return 0
    python3 - "${INTERNAL_PROXY_PORT:-8099}" <<'PY' >/dev/null 2>&1
import socket, sys
port = int(sys.argv[1])
server = socket.socket()
server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
server.bind(("127.0.0.1", port))
server.listen(1)
socket.create_connection(("127.0.0.1", port), timeout=5).close()
server.close()
PY
}

# (Open)LiteSpeed resolves the host name of a PHP site's handler (`<account>:<port>`, the account container on the
# tenant network) once, when the server starts, and keeps that address through every graceful restart: `lswsctrl
# restart` re-reads the configuration, not the name. A switch starts the server before it rebuilds the projects, and
# Docker may give a rebuilt container another address; that site then answers 503 ("No route to host" to the old
# address) until the server itself restarts. These name every container on
# the tenant network with its address when the server starts, and the ones that moved once the projects are rebuilt.
tenant_addresses() {
    docker network inspect "${TENANT_NETWORK:-pash-tenants}" \
        -f '{{range .Containers}}{{.Name}} {{.IPv4Address}}{{println}}{{end}}' 2>/dev/null | awk 'NF == 2' | LC_ALL=C sort
}

moved_tenant_addresses() { # <tenant_addresses when the server started>
    local now
    now=$(tenant_addresses)
    awk 'NR == FNR { if (NF == 2) before[$1] = $2; next } ($1 in before) && before[$1] != $2 { print $1 }' \
        <(printf '%s\n' "$1") <(printf '%s\n' "$now") | paste -sd' ' -
}

resolves_once() { # <webserver>
    case $1 in litespeed | openlitespeed) return 0 ;; esac
    return 1
}

wait_for() { # <function> <seconds>
    local check=$1 seconds=$2 i
    for ((i = 0; i < seconds; i++)); do
        "$check" && return 0
        sleep 1
    done
    "$check"
}

# The rebuild after the swap waits for a deploying project too, but by then the old front is gone and every PHP site
# answers 503 until the deploy ends. Waiting here keeps the current front serving them. Only the links and the
# rendered configuration have changed so far, so a wait that runs out puts those back and the switch stops there.
refuse_proxy_switch_while_deploying() { # <server> <previous> <previous PHP webserver> <previous internal proxy>
    wait_for_deploys && return 0
    local failure="The proxy server was not switched to $1${REBUILD_FAILED_PROJECT:-: waiting for the projects that are deploying failed}"
    ln -sfn "$ENGINE_DIR/docker-compose.yml-$2" "$ENGINE_DIR/docker-compose.yml-webserver"
    ln -sfn "$ENGINE_DIR/docker-compose.yml-php-server-$3" "$ENGINE_DIR/docker-compose.yml-php-server"
    link_internal_proxy "$4"
    render_vhosts >/dev/null || echo "The vhosts could not be rendered for '$2' again; its running configuration is unchanged."
    echo ""
    echo "The proxy server is still '$2'; nothing was stopped. Switch again once the deploy is over."
    echo ""
    # The panel shows the last lines of each stream: the reason is the last one on stderr.
    echo "$failure" >&2
    exit 1
}

# Whether the host already runs <server> as the links say: the links name it with the internal proxy and PHP webserver
# it implies, and the containers do too. The links alone were taken for it, and after an interrupted switch they named
# the target while the edge server still held 80/443: "already active, nothing was changed" for a host with no
# working front, and the repair an operator reaches for did nothing.
proxy_server_running_as() { # <server> <internal proxy link> <PHP webserver link>
    local server=$1 internal=$2 php=$3
    if [ "$server" = nginx-proxy ]; then
        [ "$internal" = none ] || return 1
        [ -z "$(service_containers sites-proxy)" ] || return 1
        [ "$(running_php_webserver)" = "$php" ] || return 1
    else
        [ "$internal" = nginx-proxy ] && [ "$php" = account ] || return 1
        [ -n "$(docker ps -q --filter "label=com.docker.compose.project=$(basename "$ENGINE_DIR")" \
            --filter "label=com.docker.compose.service=sites-proxy" --filter status=running 2>/dev/null)" ] || return 1
        [ "$(running_php_webserver)" = account ] || return 1
    fi
    [ "$(running_webserver)" = "$server" ]
}

# Both servers are rendered before either is started, the internal one first, and the front is the last thing to
# move: a broken template or a container that refuses to start leaves the old front where it was.
switch_proxy_server() {
    local server=$1

    case $server in
    nginx-proxy | apache | nginx | litespeed | openlitespeed) ;;
    *)
        echo ""
        echo "Invalid proxy server '$1'"
        print_info
        exit 1
        ;;
    esac

    local previous php_previous internal_previous addresses_at_start='' moved
    previous=$(current_proxy_server)
    php_previous=$(php_server_link)
    internal_previous=$(current_internal_proxy)

    if [ "$previous" = "$server" ] && [ -z "$SERIAL_NO" ] && proxy_server_running_as "$server" "$internal_previous" "$php_previous"; then
        echo ""
        echo "The proxy server is already '$server'; nothing was changed."
        echo ""
        exit 0
    fi

    if [ "$server" != nginx-proxy ] && ! internal_port_usable; then
        echo ""
        echo "The internal nginx-proxy could not listen on and be reached at 127.0.0.1:8099 (another listener, or a firewall"
        echo "rule on loopback); nothing was changed, and '$previous' still serves 80/443."
        echo ""
        exit 1
    fi

    if [ "$server" = litespeed ] && [ -n "$SERIAL_NO" ]; then
        prepare_litespeed_serial
    fi

    rollback() {
        echo "Rolling back to the '$previous' proxy server on 80/443"
        ln -sfn "$ENGINE_DIR/docker-compose.yml-$previous" "$ENGINE_DIR/docker-compose.yml-webserver"
        ln -sfn "$ENGINE_DIR/docker-compose.yml-php-server-$php_previous" "$ENGINE_DIR/docker-compose.yml-php-server"
        link_internal_proxy "$internal_previous"
        render_vhosts || echo "The vhosts could not be rendered for the previous proxy server; its running configuration is unchanged."
        docker compose -f $ENGINE_DIR/docker-compose.yml down sites-http >/dev/null 2>&1 || true
        remove_service_container sites-proxy
        local rollback_addresses=''
        resolves_once "$previous" && rollback_addresses=$(tenant_addresses)
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d sites-http >/dev/null 2>&1 || true
        if [ "$internal_previous" = nginx-proxy ]; then
            docker compose -f $ENGINE_DIR/docker-compose.yml up -d sites-proxy >/dev/null 2>&1 || true
        fi
        # The shared PHP webserver the switch removed, or started, is put back as it was.
        if [ "$php_previous" = account ]; then
            remove_service_container sites-backend
        else
            docker compose -f $ENGINE_DIR/docker-compose.yml up -d --force-recreate sites-backend >/dev/null 2>&1 || true
        fi
        # The projects were rebuilt on the new PHP stack before the failure; put them back on the previous one.
        rebuild_projects_for_stack ||
            echo "The projects keep the PHP stack of the failed switch; run users:rebuild --all to put them back."
        if [ -n "$rollback_addresses" ] && [ -n "$(moved_tenant_addresses "$rollback_addresses")" ]; then
            docker compose -f $ENGINE_DIR/docker-compose.yml restart sites-http >/dev/null 2>&1 || true
        fi

        echo ""
        if wait_for front_answers 60; then
            echo "The switch to '$server' failed; the '$previous' proxy server is serving 80/443 again."
        else
            echo "The switch to '$server' failed, and the '$previous' proxy server does not answer on 80/443 either."
            echo "See 'docker compose ps' and the sites-http logs in $ENGINE_DIR."
        fi
        echo ""
        exit 1
    }

    # Host state first: the renderers read these links, so they must name the flow being switched to.
    echo "Switching the proxy server on 80/443 from '$previous' to '$server'"
    SWITCH_STARTED=$SECONDS
    ln -sfn "$ENGINE_DIR/docker-compose.yml-$server" "$ENGINE_DIR/docker-compose.yml-webserver"
    if [ "$server" = nginx-proxy ]; then
        # The edge server that held 80/443 becomes the shared PHP webserver behind nginx-proxy; a switch that
        # started from nginx-proxy keeps whichever PHP webserver it had.
        if [ "$previous" != nginx-proxy ]; then
            ln -sfn "$ENGINE_DIR/docker-compose.yml-php-server-$previous" "$ENGINE_DIR/docker-compose.yml-php-server"
        else
            ln -sfn "$ENGINE_DIR/docker-compose.yml-php-server-$php_previous" "$ENGINE_DIR/docker-compose.yml-php-server"
        fi
        link_internal_proxy none
    else
        # The edge server serves the PHP sites itself: no shared PHP server runs.
        ln -sfn "$ENGINE_DIR/docker-compose.yml-php-server-account" "$ENGINE_DIR/docker-compose.yml-php-server"
        link_internal_proxy nginx-proxy
    fi

    # A first (Open)LiteSpeed has no httpd_config yet; the render below edits it, and the server would crash-loop. Behind
    # nginx-proxy that is the shared PHP webserver's.
    case $server in
    litespeed | openlitespeed) seed_litespeed_config "$server" sites-http || rollback ;;
    nginx-proxy) seed_litespeed_config "$(php_server_link)" || rollback ;;
    esac

    render_vhosts || rollback

    # Every image the swap starts, and the account image the projects move to, while the current front still serves:
    # `up` after the front came down would fetch them with every site, Docker projects and the panel included, down.
    ensure_service_image sites-http || rollback
    if [ "$server" = nginx-proxy ]; then
        if [ "$(php_server_link)" != account ]; then
            ensure_service_image sites-backend || rollback
        fi
        pull_account_image "$(php_server_link)"
    else
        ensure_service_image sites-proxy || rollback
        pull_account_image "$server"
    fi

    refuse_proxy_switch_while_deploying "$server" "$previous" "$php_previous" "$internal_previous"

    # The two servers never share a host port, so exactly one of them is up while they swap. Nothing is discovered in
    # that window that the render above did not already produce: the configuration is written, and the only steps left
    # are starting the container that reads it and checking that it answers.
    # --no-deps: core and the other services run already, and compose would otherwise check and may recreate them
    # (and wait for them) inside the window with nothing on 80/443.
    switch_mark "images ready; ${previous} goes down"
    if [ "$server" = nginx-proxy ]; then
        # The internal nginx-proxy goes first: it holds the Admin Area's port, projects' extra ports and every raw
        # TCP/UDP rule, which the front is about to take back.
        remove_service_container sites-proxy
        docker compose -f $ENGINE_DIR/docker-compose.yml down sites-http >/dev/null 2>&1 || true
        switch_mark "${previous} is down"
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d --no-deps sites-http || rollback
    else
        # The edge server takes 80/443 from the front first; only then can the internal nginx-proxy start, because it
        # keeps every other port the front held.
        remove_service_container sites-backend
        docker compose -f $ENGINE_DIR/docker-compose.yml down sites-http >/dev/null 2>&1 || true
        switch_mark "${previous} is down"
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d --no-deps sites-proxy || rollback
        if ! wait_for internal_proxy_answers 60; then
            echo "The internal nginx-proxy did not answer on 127.0.0.1:8099"
            rollback
        fi
        switch_mark "the internal nginx-proxy answers"
        resolves_once "$server" && addresses_at_start=$(tenant_addresses)
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d --no-deps sites-http || rollback
    fi

    if ! wait_for front_answers 60; then
        echo "The new '$server' proxy server did not answer on 80/443"
        rollback
    fi
    switch_mark "${server} answers on 80/443"

    # Behind nginx-proxy the PHP sites are proxied to the shared PHP webserver on 127.0.0.1:8098. It starts now, before
    # the rebuild: started after it, every PHP site answered 502 for the whole rebuild (40 s with 8 PHP projects, more
    # with each one), and the rebuild's reloads of it failed. Now each site is down only while its own project is
    # rebuilt, as in --php-webserver. Its configuration was rendered above; 8098 is not a port the front holds.
    local backend='' backend_addresses=''
    [ "$server" = nginx-proxy ] && backend=$(php_server_link)
    if [ -n "$backend" ] && [ "$backend" != account ]; then
        resolves_once "$backend" && backend_addresses=$(tenant_addresses)
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d sites-backend || rollback
        # One that already ran (nginx-proxy in front before, a new serial number) reads the new configuration.
        if [ "$previous" = nginx-proxy ]; then
            docker compose -f $ENGINE_DIR/docker-compose.yml restart sites-backend >/dev/null 2>&1 || rollback
        fi
        wait_php_webserver_listening "$backend" || rollback
        switch_mark "the '${backend}' PHP webserver listens on 127.0.0.1:8098"
    fi

    # Every project is rebuilt on the PHP stack its webserver talks to: php-fpm for apache and nginx at the edge, lsphp
    # for the LiteSpeed pair, Apache plus php-fpm when nginx-proxy serves PHP sites through the account containers. The
    # front is up by now, so this rebuild also reloads it onto the configuration written above.
    rebuild_projects_for_stack || rollback
    switch_mark "the projects are rebuilt for '${server}'"

    if [ -n "$addresses_at_start" ]; then
        moved=$(moved_tenant_addresses "$addresses_at_start")
        if [ -n "$moved" ]; then
            echo "Restarting '$server': it keeps the addresses it resolved at its start, and the rebuild moved $moved"
            docker compose -f $ENGINE_DIR/docker-compose.yml restart sites-http || rollback
            switch_mark "${server} restarted onto the projects' new addresses"
        fi
    fi

    # The shared PHP webserver started before the rebuild keeps the addresses it resolved then, as the edge does above.
    if [ -n "$backend_addresses" ]; then
        moved=$(moved_tenant_addresses "$backend_addresses")
        if [ -n "$moved" ]; then
            echo "Restarting '$backend': it keeps the addresses it resolved at its start, and the rebuild moved $moved"
            docker compose -f $ENGINE_DIR/docker-compose.yml restart sites-backend || rollback
            wait_php_webserver_listening "$backend" || rollback
            switch_mark "${backend} restarted onto the projects' new addresses"
        fi
    fi

    if ! wait_for front_answers 60; then
        echo "The new '$server' proxy server did not answer on 80/443 after the rebuild"
        rollback
    fi
    if [ "$(running_webserver)" != "$server" ]; then
        echo "sites-http is not running '$server'"
        rollback
    fi
    # Behind nginx-proxy a PHP site is asked through it, as --php-webserver does: a shared PHP webserver that listens
    # but cannot serve (502/503/504) is a failed switch too.
    if [ "$server" = nginx-proxy ] && ! check_php_site "$(php_server_link)"; then
        rollback
    fi

    if [ "$server" = nginx-proxy ]; then
        local serving
        serving="'$(php_server_link)'"
        [ "$serving" = "'account'" ] && serving="Apache in each account container"
        echo ""
        echo "The proxy server is now 'nginx-proxy' on 80/443; $serving serves PHP sites behind it."
    else
        echo ""
        echo "The proxy server is now '$server' on 80/443, serving the PHP sites itself."
        echo "Docker projects and the panel are routed by nginx-proxy on 127.0.0.1:8099."
        report_php_sites "$server"
    fi
    echo ""
    exit 0
}

parse_args() {
    local args=()

    while [[ $# -gt 0 ]]; do
        case "$1" in
        --serial-no=*)
            SERIAL_NO="${1#*=}"
            shift
            ;;
        --serial-no)
            SERIAL_NO="${2:-}"
            shift 2
            ;;
        --background)
            shift
            ;;
        *)
            args+=("$1")
            shift
            ;;
        esac
    done

    main "${args[@]}"
}

main() {
    case $1 in
    "" | help | --help)
        print_info
        exit 0
        ;;
    --php-webserver | --set)
        set_webserver "${2:-}"
        exit 0
        ;;
    --php-webserver=*)
        set_webserver "${1#*=}"
        exit 0
        ;;
    --proxy-server)
        switch_proxy_server "${2:-}"
        exit 0
        ;;
    --proxy-server=*)
        switch_proxy_server "${1#*=}"
        exit 0
        ;;
    *)
        echo ""
        echo "Invalid option '$1'"
        print_info
        exit 1
        ;;
    esac
}

strip_colors() {
    sed -r 's/\x1B\[[0-9;]*[mK]//g'
}

# Keeps the newest <keep> run directories (named by their start time), the one `latest` names among them; each switch
# leaves about 200 KB of logs, and nothing else removed them. Under run_with_logging's lock.
prune_change_runs() { # <logs_dir> <keep>
    local dir=$1 keep=$2 run runs count
    [ -n "$dir" ] && [ -d "$dir" ] || return 0
    case "$keep" in '' | *[!0-9]* | 0) return 0 ;; esac
    runs=$(
        for run in "$dir"/*/; do
            run=${run%/}
            run=${run##*/}
            case "$run" in '' | *[!0-9]*) continue ;; esac
            printf '%s\n' "$run"
        done | sort -n
    )
    [ -n "$runs" ] || return 0
    count=$(printf '%s\n' "$runs" | wc -l)
    [ "$count" -gt "$keep" ] || return 0
    printf '%s\n' "$runs" | head -n "$((count - keep))" |
        while IFS= read -r run; do
            rm -rf -- "${dir:?}/${run:?}"
        done
}

# The status print (no arguments, help) switches nothing.
prints_status_only() {
    local arg
    for arg in "$@"; do
        case $arg in
        --background | help | --help) ;;
        *) return 1 ;;
        esac
    done
}

run_with_logging() {
    local background=$1
    shift

    # Not a run: its record would replace the last switch's, and "how did the last switch end" would read "exit 0".
    if prints_status_only "$@"; then
        (parse_args "$@")
        exit $?
    fi

    local LOGS_DIR="${CHANGE_WEBSERVER_LOGS_DIR:-/opt/panelalpha/log/change-webserver}"
    mkdir -p "$LOGS_DIR"
    local LOCK_FILE="$LOGS_DIR/lock"

    exec 200>"$LOCK_FILE" || {
        echo "Cannot open lock file $LOCK_FILE for writing." >&2
        exit 1
    }
    flock -n 200 || {
        echo "Another instance is already running."
        exit 1
    }

    local RUN_ID RUN_DIR STDOUT_FILE STDERR_FILE EXIT_CODE_FILE PID_FILE
    RUN_ID=$(date +%s)
    RUN_DIR="$LOGS_DIR/$RUN_ID"
    mkdir -p "$RUN_DIR"
    ln -sfn "$RUN_DIR" "$LOGS_DIR/latest"
    prune_change_runs "$LOGS_DIR" "${CHANGE_WEBSERVER_RUNS_KEPT:-20}"

    STDOUT_FILE="$RUN_DIR/stdout"
    STDERR_FILE="$RUN_DIR/stderr"
    EXIT_CODE_FILE="$RUN_DIR/exit_code"
    PID_FILE="$RUN_DIR/pid"

    cleanup() {
        echo "$1" >"$EXIT_CODE_FILE"
        echo "[INFO] Change webserver script exited with code $1" >>"$STDOUT_FILE"
    }

    # parse_args ends a switch with `exit`, so it runs in a subshell of its own: its exit code is the run's, and the
    # API reads it from exit_code (a failed switch must not read as done).
    if [[ "$background" -eq 1 ]]; then
        (
            local exit_code=0
            trap 'cleanup $exit_code' EXIT
            trap 'exit_code=130; exit 130' INT
            trap 'exit_code=143; exit 143' TERM
            (parse_args "$@") >"$STDOUT_FILE" 2>"$STDERR_FILE" || exit_code=$?
            strip_colors <"$STDOUT_FILE" >"$RUN_DIR/stdout.clean" || true
            strip_colors <"$STDERR_FILE" >"$RUN_DIR/stderr.clean" || true
        ) &
        echo $! >"$PID_FILE"
        disown
        echo "[INFO] Change webserver script started in background with PID $!" >>"$STDOUT_FILE"
        return 0
    fi

    local exit_code=0
    trap 'cleanup $exit_code' EXIT
    trap 'exit_code=130; exit 130' INT
    trap 'exit_code=143; exit 143' TERM
    echo $$ >"$PID_FILE"
    (parse_args "$@") \
        > >(tee "$STDOUT_FILE") \
        2> >(tee "$STDERR_FILE" >&2) || exit_code=$?
    strip_colors <"$STDOUT_FILE" >"$RUN_DIR/stdout.clean" || true
    strip_colors <"$STDERR_FILE" >"$RUN_DIR/stderr.clean" || true
    # exit, not return: the EXIT trap must run while this function's locals (the run's files) are still in scope.
    exit "$exit_code"
}

# Only when run, not when sourced, so the argument parser can be tested
# without switching anybody's webserver. See tests/scripts/webserver-parse-args.test.sh.
if [ "${BASH_SOURCE[0]}" = "${0}" ]; then
    BACKGROUND=0
    for arg in "$@"; do
        if [[ "$arg" == "--background" ]]; then
            BACKGROUND=1
            break
        fi
    done
    run_with_logging "$BACKGROUND" "$@"
fi
