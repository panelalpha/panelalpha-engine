#!/bin/bash
#
# Pulls and starts the engine services the API, MCP and a first deploy do not need: mail, metrics, FTP, SFTP,
# phpMyAdmin and Lighthouse. A first install comes up without them and starts this in the background once it has
# finished, so their images (about 3.8 GB unpacked) are not on its critical path. Each image is made current the way
# the installer makes it (engine-images.sh); a service the compose profiles leave out, or that already runs, is left
# alone, so running it again is harmless.
#
#   bash scripts/start-optional-services.sh [--foreground] [service...]
#
# In the background (the default) it logs to /opt/panelalpha/log/optional-services/latest.

set -uo pipefail

ENGINE_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/.." && pwd)"
LOG_DIR="${PANELALPHA_LOG_DIR:-/opt/panelalpha/log}/optional-services"
OPTIONAL_SERVICES=(mail metrics ftp sftp sites-phpmyadmin lighthouse)
ATTEMPTS="${OPTIONAL_SERVICES_ATTEMPTS:-3}"
RETRY_DELAY="${OPTIONAL_SERVICES_RETRY_DELAY:-30}"

# shellcheck source=engine-images.sh
. "$ENGINE_DIR/scripts/engine-images.sh"

compose() {
    docker compose -f "$ENGINE_DIR/docker-compose.yml" "$@"
}

say() { printf '%s %s\n' "$(date -u +%FT%TZ)" "$1"; }

service_running() { # <service>
    [ -n "$(docker ps -q --filter "label=com.docker.compose.project=shared-hosting" \
        --filter "label=com.docker.compose.service=$1" --filter "label=com.docker.compose.oneoff=False" \
        --filter status=running 2>/dev/null)" ]
}

# The services asked for that the compose profiles enable and no container runs yet.
services_to_start() { # <service...>
    local active service
    active=$(compose config --services 2>/dev/null) || return 1
    for service in "$@"; do
        grep -qx -- "$service" <<<"$active" || continue
        service_running "$service" && continue
        printf '%s\n' "$service"
    done
}

# Every image made current at once, as the installer pulls them at once; prints the services whose image is not.
prepare_images() { # <service...>
    local service failed
    local -a jobs=()
    failed=$(mktemp) || return 1
    for service in "$@"; do
        { ensure_service_image "$service" >/dev/null 2>&1 || echo "$service" >>"$failed"; } &
        jobs+=($!)
    done
    [ ${#jobs[@]} -eq 0 ] || wait "${jobs[@]}"
    cat "$failed"
    rm -f "$failed"
}

# What the install did for a service that was not there yet, done now that it is.
after_start() { # <service>
    case "$1" in
    mail)
        compose exec -T core php artisan system:exim:rebuild --networks >/dev/null 2>&1 ||
            say "Could not rebuild the mail config; 'pae system:exim:rebuild --networks' retries"
        ;;
    esac
}

start_services() { # <service...>
    local attempt=1 service
    local -a pending=() ready=() missing=()
    local list
    list=$(services_to_start "$@") || {
        say "The compose configuration could not be read; nothing was started"
        return 1
    }
    [ -z "$list" ] || mapfile -t pending <<<"$list"
    if [ "${#pending[@]}" = 0 ]; then
        say "Nothing to start: ${*} already run or are not enabled"
        return 0
    fi
    while :; do
        say "Preparing the images of: ${pending[*]} (attempt ${attempt} of ${ATTEMPTS})"
        mapfile -t missing < <(prepare_images "${pending[@]}")
        ready=()
        for service in "${pending[@]}"; do
            [[ " ${missing[*]} " == *" $service "* ]] || ready+=("$service")
        done
        if [ "${#ready[@]}" -gt 0 ]; then
            if compose up -d --no-deps "${ready[@]}"; then
                say "Started: ${ready[*]}"
                for service in "${ready[@]}"; do after_start "$service"; done
            else
                missing+=("${ready[@]}")
            fi
        fi
        pending=("${missing[@]}")
        [ "${#pending[@]}" -gt 0 ] || break
        if [ "$attempt" -ge "$ATTEMPTS" ]; then
            say "Not started: ${pending[*]}; run 'bash ${ENGINE_DIR}/scripts/start-optional-services.sh --foreground' to try again"
            return 1
        fi
        attempt=$((attempt + 1))
        sleep "$RETRY_DELAY"
    done
    say "Every optional service runs"
}

# In the background, every descriptor past stderr is closed in the child: one the caller holds (the installer lock, its
# log tee) would otherwise stay held until the services run.
main() {
    local foreground=0 log_file
    local -a services=()
    for arg in "$@"; do
        case "$arg" in
        --foreground) foreground=1 ;;
        *) services+=("$arg") ;;
        esac
    done
    [ "${#services[@]}" -gt 0 ] || services=("${OPTIONAL_SERVICES[@]}")
    if [ "$foreground" = 1 ]; then
        start_services "${services[@]}"
        return
    fi
    mkdir -p "$LOG_DIR"
    log_file="$LOG_DIR/$(date +%Y%m%d-%H%M%S).log"
    ln -sfn "$log_file" "$LOG_DIR/latest"
    nohup bash -c 'for fd in /proc/self/fd/*; do n=${fd##*/}; [[ $n -gt 2 ]] && eval "exec $n>&-" 2>/dev/null; done
        exec bash "$0" --foreground "$@"' "${BASH_SOURCE[0]}" "${services[@]}" </dev/null >"$log_file" 2>&1 &
    echo "[INFO] Starting ${services[*]} in the background, log: $LOG_DIR/latest"
}

[ "${BASH_SOURCE[0]}" != "$0" ] || main "$@"
