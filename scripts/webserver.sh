#!/bin/bash
# Change the engine webserver stack.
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

# Switching to the webserver already running would recreate sites-http and rebuild every project for nothing.
# A serial number is a change of its own, so it always runs.
already_active() {
    [ -z "$SERIAL_NO" ] && [ "$(running_webserver)" = "$1" ]
}

print_info() {
    echo ""
    echo "Current webserver: $(current_webserver)"
    echo ""
    echo "Temporarily only nginx-proxy is supported (required for DinD projects)."
    echo "Switching to apache, nginx, litespeed, or openlitespeed is disabled."
    echo ""
    echo "Allowed:"
    echo "  webserver.sh --set nginx-proxy"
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

# users:rebuild in core: through the host's Engine API from the root broker's code where the broker runs this script
# on its own files, else with the docker CLI.
rebuild_vhosts() {
    if [ -d "$BROKER_LIB/rootbroker" ]; then
        PYTHONPATH=$BROKER_LIB python3 -m rootbroker.enginecommand core php artisan users:rebuild --all --wipe-vhosts-dir -v
    else
        docker compose -f $ENGINE_DIR/docker-compose.yml exec core php artisan users:rebuild --all --wipe-vhosts-dir -v
    fi
}

set_webserver() {
    # Temporary: only nginx-proxy works correctly with DinD projects.
    if [ "$1" != "nginx-proxy" ]; then
        echo ""
        echo "Switching the webserver to '$1' is temporarily disabled."
        echo "Only nginx-proxy is supported right now (required for DinD projects)."
        echo "Allowed: webserver.sh --set nginx-proxy"
        echo ""
        exit 1
    fi

    case $1 in
    apache)
        COMPOSE_FILENAME=docker-compose.yml-apache
        ;;
    nginx)
        COMPOSE_FILENAME=docker-compose.yml-nginx
        ;;
    nginx-proxy)
        COMPOSE_FILENAME=docker-compose.yml-nginx-proxy
        ;;
    litespeed)
        COMPOSE_FILENAME=docker-compose.yml-litespeed
        ;;
    openlitespeed)
        COMPOSE_FILENAME=docker-compose.yml-openlitespeed
        ;;
    *)
        echo ""
        echo "Invalid webserver '$1'"
        print_info
        exit 1
        ;;
    esac

    if already_active "$1"; then
        echo ""
        echo "Webserver '$1' is already active; nothing was changed."
        echo ""
        exit 0
    fi

    if [ "$1" == "litespeed" ] && [ -n "$SERIAL_NO" ]; then
        prepare_litespeed_serial
    fi

    docker compose -f $ENGINE_DIR/docker-compose.yml down sites-http
    ln -sfn $ENGINE_DIR/$COMPOSE_FILENAME $ENGINE_DIR/docker-compose.yml-webserver
    docker compose -f $ENGINE_DIR/docker-compose.yml up -d
    rebuild_vhosts
    echo ""
    echo "Webserver switched to '$1'"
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
    --set)
        set_webserver $2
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
