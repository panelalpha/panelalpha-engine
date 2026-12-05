#!/bin/bash
# Choose the PHP webserver: what serves PHP sites behind the proxy server (nginx-proxy on 80/443, which never
# changes). A request goes proxy server -> PHP webserver -> PHP (php-fpm or lsphp in the account container).
#
#   webserver.sh --php-webserver <account|apache|nginx|litespeed|openlitespeed> [--serial-no=<LiteSpeed serial>]
#   webserver.sh --set <...>    the earlier spelling, kept as an alias; nginx-proxy is accepted as account
#
# Used interactively and by the engine API (System::runChangeWebserverScript)
# with --background so the API process does not wait on compose down/up.
#
# When sourced (see tests/scripts/webserver-parse-args.test.sh), only helpers/parse_args/main
# are loaded — flock and the entrypoint are skipped.

ENGINE_DIR=/opt/panelalpha/shared-hosting
BROKER_LIB=/usr/local/lib/panelalpha
SERIAL_NO=""

# sites-http's label, stopped or not, for the help.
current_webserver() {
    local webserver
    webserver=$(docker compose -f $ENGINE_DIR/docker-compose.yml ps -a sites-http --format json 2>/dev/null | jq '.Labels' 2>/dev/null | tr ',' '\n' | awk -F= '$1=="com.panelalpha.webserver"{print $2}')
    echo "${webserver:-unknown}"
}

# The label of a running sites-http only: a stopped or missing one is not active, and switching repairs it.
running_webserver() {
    docker compose -f $ENGINE_DIR/docker-compose.yml ps sites-http --format '{{.Labels}}' 2>/dev/null | tr ',' '\n' | awk -F= '$1=="com.panelalpha.webserver"{print $2}'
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
    [ -z "$SERIAL_NO" ] && [ "$(running_webserver)" = nginx-proxy ] && [ "$(current_php_server)" = "$1" ]
}

# php-fpm, or lsphp for the LiteSpeed family: what runs PHP in the account container behind a PHP webserver.
php_runtime() {
    case $1 in
    litespeed | openlitespeed) echo "lsphp" ;;
    *) echo "php-fpm" ;;
    esac
}

print_info() {
    local php_webserver
    php_webserver=$(current_php_server)
    echo ""
    echo "Request flow: proxy server -> PHP webserver -> PHP"
    echo "  proxy server:  $(current_webserver) on 80/443 (always nginx-proxy: TLS, Docker projects and the panel)"
    echo "  PHP webserver: $php_webserver"
    echo "  PHP:           $(php_runtime "$php_webserver") in each account container"
    echo ""
    echo "Usage: webserver.sh --php-webserver <PHP webserver> [--serial-no=<LiteSpeed serial>]"
    echo "  account                                Apache inside each account container (the default)"
    echo "  apache | nginx | litespeed | openlitespeed"
    echo "                                         one shared webserver behind nginx-proxy, serving every PHP site"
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

# project:rebuild in core: through the host's Engine API from the root broker's code where the broker runs this script
# on its own files, else with the docker CLI.
rebuild_vhosts() {
    if [ -d "$BROKER_LIB/rootbroker" ]; then
        PYTHONPATH=$BROKER_LIB python3 -m rootbroker.enginecommand core php artisan users:rebuild --all --wipe-vhosts-dir -v
    else
        docker compose -f $ENGINE_DIR/docker-compose.yml exec core php artisan users:rebuild --all --wipe-vhosts-dir -v
    fi
}

# The (Open)LiteSpeed config file the engine edits, which the image seeds into an empty config directory at start.
litespeed_config_file() {
    case $1 in
    litespeed) echo "$ENGINE_DIR/webserver-config/litespeed/httpd_config.xml" ;;
    openlitespeed) echo "$ENGINE_DIR/webserver-config/openlitespeed/httpd_config.conf" ;;
    esac
}

# Every Docker project and the panel need nginx-proxy in front; an engine still fronted by another webserver (1.x) is
# moved, and that webserver's compose copy is kept beside it.
ensure_nginx_proxy_front() {
    local link="$ENGINE_DIR/docker-compose.yml-webserver"
    if [ "$(running_webserver)" = nginx-proxy ] && grep -q 'com.panelalpha.webserver=nginx-proxy' "$link" 2>/dev/null; then
        return 0
    fi
    echo "Moving the front on 80/443 to nginx-proxy"
    docker compose -f $ENGINE_DIR/docker-compose.yml down sites-http
    if [ -f "$link" ] && [ ! -L "$link" ]; then
        cp -p "$link" "$link.pre-php-server"
    fi
    ln -sfn $ENGINE_DIR/docker-compose.yml-nginx-proxy "$link"
}

set_webserver() {
    local server=$1 config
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

    if [ "$server" == "litespeed" ] && [ -n "$SERIAL_NO" ]; then
        prepare_litespeed_serial
    fi

    # The PHP server being replaced stops first: its configuration is rewritten for the next one.
    docker compose -f $ENGINE_DIR/docker-compose.yml rm -sf sites-backend >/dev/null 2>&1 || true
    ensure_nginx_proxy_front
    ln -sfn $ENGINE_DIR/docker-compose.yml-php-server-$server $ENGINE_DIR/docker-compose.yml-php-server
    docker compose -f $ENGINE_DIR/docker-compose.yml up -d sites-http

    # (Open)LiteSpeed seeds an empty config directory from its image when it starts, and the engine edits that file,
    # so a first (Open)LiteSpeed starts before the render; every other PHP server starts after it, on loopback only,
    # so a config left from a front on 80/443 never competes with nginx-proxy.
    config=$(litespeed_config_file "$server")
    if [ -n "$config" ] && [ ! -f "$config" ]; then
        mkdir -p "$(dirname "$config")"
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d sites-backend
        for _ in $(seq 1 60); do
            [ -f "$config" ] && break
            sleep 1
        done
    fi
    rebuild_vhosts
    if [ "$server" != account ]; then
        docker compose -f $ENGINE_DIR/docker-compose.yml up -d sites-backend
        docker compose -f $ENGINE_DIR/docker-compose.yml restart sites-backend
    fi
    echo ""
    echo "The PHP webserver is now '$server', behind the nginx-proxy proxy server"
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

run_with_logging() {
    local background=$1
    shift

    local LOGS_DIR="/opt/panelalpha/log/change-webserver"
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

    if [[ "$background" -eq 1 ]]; then
        (
            local exit_code=0
            trap 'cleanup $exit_code' EXIT INT TERM
            parse_args "$@" >"$STDOUT_FILE" 2>"$STDERR_FILE" || exit_code=$?
            strip_colors <"$STDOUT_FILE" >"$RUN_DIR/stdout.clean" || true
            strip_colors <"$STDERR_FILE" >"$RUN_DIR/stderr.clean" || true
        ) &
        echo $! >"$PID_FILE"
        disown
        echo "[INFO] Change webserver script started in background with PID $!" >>"$STDOUT_FILE"
        return 0
    fi

    local exit_code=0
    trap 'cleanup $exit_code' EXIT INT TERM
    echo $$ >"$PID_FILE"
    parse_args "$@" \
        > >(tee "$STDOUT_FILE") \
        2> >(tee "$STDERR_FILE" >&2) || exit_code=$?
    strip_colors <"$STDOUT_FILE" >"$RUN_DIR/stdout.clean" || true
    strip_colors <"$STDERR_FILE" >"$RUN_DIR/stderr.clean" || true
    return "$exit_code"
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
