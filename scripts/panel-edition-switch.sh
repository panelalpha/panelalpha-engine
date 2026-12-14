#!/usr/bin/env bash
#
# Switch the engine-hosted panel (the full-privileges self-project) to another
# single-server edition image of the same tag, keeping its data.
#
#   panel-edition-switch.sh --run-id ID --project NAME --edition EDITION --image-tag TAG
#
# Started by the engine (PUT /system/panel-edition) through the root broker and
# `at`, as root on the host, so it outlives the panel container it replaces.
#
# 1. Snapshot the panel's /app/data (the panel stopped for the copy, so its
#    SQLite files are consistent); the last KEEP_SNAPSHOTS are kept.
# 2. installer.sh --edition ... --allow-edition-change --deploy-only: the same
#    deploy, health watch and Admin Area routing (8443) as a manual run.
# 3. Check that the new image runs and the panel answers HTTP 200.
# 4. Otherwise roll back: put the snapshot back, deploy the previous image again
#    and restore the engine's panel routing settings in .env-core.
#
# The run record is a directory of one-line files under RUNS_DIR/<run id>
# (status, edition, image, previous_image, started_at, finished_at, reason),
# with RUNS_DIR/latest pointing at it. The engine reads it back for
# GET /system/panel-edition, also after the panel was swapped.

set -uo pipefail

SCRIPTS_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)"
ENGINE_DIR="${PANELALPHA_ENGINE_DIR:-$(dirname "$SCRIPTS_DIR")}"
INSTALLER="${SCRIPTS_DIR}/installer.sh"
ENV_CORE_FILE="${ENGINE_DIR}/.env-core"
ENGINE_COMPOSE="${ENGINE_DIR}/docker-compose.yml"
RUNS_DIR="${PANEL_EDITION_RUNS_DIR:-/opt/panelalpha/log/panel-edition}"
SNAPSHOTS_DIR="${PANEL_EDITION_SNAPSHOTS_DIR:-/opt/panelalpha/backups/panel-edition}"
KEEP_SNAPSHOTS=3
# How long the panel gets to answer HTTP 200 once the installer is done.
HTTP_WAIT_SECONDS="${PANEL_EDITION_HTTP_WAIT_SECONDS:-120}"
HTTP_STEP_SECONDS="${PANEL_EDITION_HTTP_STEP_SECONDS:-5}"
REPOSITORY='ghcr.io/panelalpha'
EDITIONS='single-server-community single-server-pro single-server-business'
# The installer exits with this when another installation holds its lock: nothing was changed.
INSTALLER_BUSY=101

RUN_ID=''
PROJECT=''
EDITION=''
IMAGE_TAG=''

while [ "$#" -gt 0 ]; do
    case "$1" in
    --run-id) RUN_ID="${2:-}"; shift 2 ;;
    --project) PROJECT="${2:-}"; shift 2 ;;
    --edition) EDITION="${2:-}"; shift 2 ;;
    --image-tag) IMAGE_TAG="${2:-}"; shift 2 ;;
    *)
        echo "panel-edition-switch: unknown argument $1" >&2
        exit 2
        ;;
    esac
done

[[ "$RUN_ID" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$ ]] || { echo "panel-edition-switch: --run-id is not a run id" >&2; exit 2; }
[[ "$PROJECT" =~ ^[a-z_][a-z0-9_-]{0,31}$ ]] || { echo "panel-edition-switch: --project is not a project name" >&2; exit 2; }
[[ " $EDITIONS " == *" $EDITION "* ]] || { echo "panel-edition-switch: --edition must be one of: $EDITIONS" >&2; exit 2; }
[[ "$IMAGE_TAG" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ ]] || { echo "panel-edition-switch: --image-tag is not an image tag" >&2; exit 2; }

IMAGE="${REPOSITORY}/${EDITION}:${IMAGE_TAG}"
RUN="${RUNS_DIR}/${RUN_ID}"
SNAPSHOT="${SNAPSHOTS_DIR}/${RUN_ID}"
INSTALLER_LOG="${RUN}/installer.log"

mkdir -p "$RUN"
umask 077

record() { # <field> <value>
    printf '%s\n' "$2" >"${RUN}/$1.tmp" && mv -f "${RUN}/$1.tmp" "${RUN}/$1"
}

say() {
    printf '[%s] %s\n' "$(date -u +%H:%M:%S)" "$*"
}

# Without terminal escapes and control characters: the reason is shown to the panel's users as text.
plain_text() { # <text>
    printf '%s' "$1" | LC_ALL=C sed 's|\x1b\[[0-9;?]*[ -/]*[@-~]||g; s|\x1b[()][A-Za-z0-9]||g' | LC_ALL=C tr -d '\000-\010\013-\037\177'
}

# The final state of the run; the exit code tells `at` nothing anyone reads.
finish() { # <status> [reason]
    local reason
    reason=$(plain_text "${2:-}")
    record status "$1"
    [ -n "$reason" ] && record reason "$reason"
    record finished_at "$(date +%s)"
    say "Finished: $1${reason:+ ($reason)}"
    exit 0
}

# --- the panel's container, read from the Docker inside its project ---------

inner() {
    docker exec "$PROJECT" docker "$@" 2>/dev/null | tr -d '\r'
}

panel_container() { # [all]
    local flag=-q
    [ "${1:-}" = all ] && flag=-aq
    inner ps "$flag" --filter label=com.docker.compose.service=panel | head -n 1
}

panel_image_ref() {
    local id
    id=$(panel_container all)
    [ -n "$id" ] && inner inspect --format '{{.Config.Image}}' "$id" | tail -n 1
}

panel_data_dir() { # <container>
    inner inspect --format '{{range .Mounts}}{{if eq .Destination "/app/data"}}{{.Source}}{{end}}{{end}}' "$1" | tail -n 1
}

panel_url() {
    local id
    id=$(panel_container)
    [ -n "$id" ] && inner inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$id" | sed -n 's/^APP_URL=//p' | head -n 1
}

# Every running container of the panel service: during a redeploy the old and the new one run side by side.
running_panels() {
    inner ps -q --filter label=com.docker.compose.service=panel
}

stop_panels() { # <containers>
    local id
    for id in $1; do
        docker exec "$PROJECT" docker stop "$id" >/dev/null 2>&1 || return 1
    done
}

start_panels() { # <containers>
    local id ok=0
    for id in $1; do
        docker exec "$PROJECT" docker start "$id" >/dev/null 2>&1 || ok=1
    done
    return "$ok"
}

edition_of_image() { # <image reference>
    local name="${1##*/}"
    name="${name%%@*}"
    name="${name%%:*}"
    case "$1" in "${REPOSITORY}/panel:"*) name=single-server-community ;; esac
    case " $EDITIONS multi-server-business " in *" $name "*) printf '%s' "$name" ;; esac
}

# --- the data snapshot -------------------------------------------------------

# A tar of /app/data taken while the panel is stopped, so the database files
# and their journals belong together.
take_snapshot() { # <data dir>
    local ids ok=0
    mkdir -p "$SNAPSHOT"
    chmod 700 "$SNAPSHOTS_DIR" "$SNAPSHOT"
    ids=$(running_panels)
    stop_panels "$ids" || ok=1
    [ "$ok" = 0 ] && { docker exec "$PROJECT" tar -C "$1" -cf - . >"${SNAPSHOT}/data.tar" 2>>"$INSTALLER_LOG" || ok=1; }
    start_panels "$ids" || ok=1
    [ "$ok" = 0 ] && [ -s "${SNAPSHOT}/data.tar" ] || return 1
    printf '%s\n' "$1" >"${SNAPSHOT}/data_dir"
    printf '%s\n' "$PREVIOUS_IMAGE" >"${SNAPSHOT}/image"
}

prune_snapshots() {
    local old
    # shellcheck disable=SC2012 # run ids are digits and dashes
    ls -1d "$SNAPSHOTS_DIR"/*/ 2>/dev/null | sed 's#/$##' | sort -r | tail -n +$((KEEP_SNAPSHOTS + 1)) |
        while IFS= read -r old; do
            rm -rf -- "$old"
        done
}

# Empties the data directory and unpacks the snapshot into it with no panel running, and leaves it so: a container
# of the new image started on the restored data would migrate it again. The installer starts the previous image.
# Containers of any other image are removed, so no restart policy or later deploy brings them back.
restore_snapshot() {
    local ids id dir
    dir=$(cat "${SNAPSHOT}/data_dir" 2>/dev/null)
    [ -n "$dir" ] && [ -s "${SNAPSHOT}/data.tar" ] || return 1
    ids=$(running_panels)
    stop_panels "$ids" || return 1
    for id in $(inner ps -aq --filter label=com.docker.compose.service=panel); do
        [ "$(inner inspect --format '{{.Config.Image}}' "$id" | tail -n 1)" = "$PREVIOUS_IMAGE" ] && continue
        docker exec "$PROJECT" docker rm -f "$id" >/dev/null 2>&1 || return 1
    done
    docker exec -i "$PROJECT" sh -c 'cd "$1" && rm -rf -- ./* ./.[!.]* ./..?* && tar -xpf -' sh "$dir" \
        <"${SNAPSHOT}/data.tar" >>"$INSTALLER_LOG" 2>&1
}

# --- the engine's routing of the panel (APP_LITE_* in .env-core) ------------

routing_settings() {
    grep '^APP_LITE_' "$ENV_CORE_FILE" 2>/dev/null | sort
}

# Puts back the routing lines saved before the switch when the rollback left
# them changed (the paid edition's Admin Area port), then lets core read them.
restore_routing() {
    [ -s "${RUN}/routing.before" ] || return 0
    [ "$(routing_settings)" = "$(cat "${RUN}/routing.before")" ] && return 0
    local tmp
    tmp=$(mktemp)
    grep -v '^APP_LITE_' "$ENV_CORE_FILE" >"$tmp"
    cat "${RUN}/routing.before" >>"$tmp"
    cat "$tmp" >"$ENV_CORE_FILE"
    rm -f "$tmp"
    say "Restored the panel's routing settings in .env-core"
    docker compose -f "$ENGINE_COMPOSE" restart core >>"$INSTALLER_LOG" 2>&1 || return 1
    for _ in $(seq 1 30); do
        docker compose -f "$ENGINE_COMPOSE" exec -T core php artisan --version >/dev/null 2>&1 && break
        sleep 2
    done
    docker compose -f "$ENGINE_COMPOSE" exec -T core php artisan system:domain:rebuild >>"$INSTALLER_LOG" 2>&1
}

# --- checks -----------------------------------------------------------------

# The addresses this host's front webserver accepts <port> on: 127.0.0.1 for a wildcard listener, otherwise the
# addresses it is bound to (a front bound to the public IP only, or to the local IP under NAT, refuses 127.0.0.1).
front_addresses() { # <port>
    local addr
    ss -Hltn 2>/dev/null | awk '{print $4}' | while IFS= read -r addr; do
        [ "${addr##*:}" = "$1" ] || continue
        addr="${addr%:*}"
        case "$addr" in
        *%*) ;;
        0.0.0.0 | '*') echo 127.0.0.1 ;;
        '[::]') echo '[::1]' ;;
        *) echo "$addr" ;;
        esac
    done | awk '!seen[$0]++'
}

# The status the panel's own address answers with on this host's front, 000 when none. Asked at each address the
# front listens on, then by the URL itself (an edge webserver in front of the engine's proxy answers it there).
http_status() { # <url>
    local url="$1" scheme hostport port addr code best=000
    scheme="${url%%://*}"
    hostport="${url#*://}"
    hostport="${hostport%%/*}"
    if [[ "$hostport" =~ :([0-9]+)$ ]]; then
        port="${BASH_REMATCH[1]}"
    elif [ "$scheme" = https ]; then
        port=443
    else
        port=80
    fi
    while IFS= read -r addr; do
        if [ -n "$addr" ]; then
            code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 10 --connect-to "::${addr}:" "$url/" 2>/dev/null)
        else
            code=$(curl -sk -o /dev/null -w '%{http_code}' --max-time 10 "$url/" 2>/dev/null)
        fi
        [ "$code" = 200 ] && { echo 200; return 0; }
        [ -n "$code" ] && [ "$code" != 000 ] && best="$code"
    done < <({ front_addresses "$port" | grep . || echo 127.0.0.1; } && echo '')
    echo "$best"
}

# Nothing when <image> runs and the panel answers 200; otherwise what is wrong.
health_problem() { # <image>
    local running url code waited=0
    running=$(panel_image_ref)
    if [ "$running" != "$1" ]; then
        printf '%s' "the panel runs ${running:-no image}, not $1"
        return 0
    fi
    url=$(panel_url)
    [ -n "$url" ] || return 0
    while :; do
        code=$(http_status "$url")
        [ "$code" = 200 ] && return 0
        [ "$waited" -ge "$HTTP_WAIT_SECONDS" ] && break
        sleep "$HTTP_STEP_SECONDS"
        waited=$((waited + HTTP_STEP_SECONDS))
    done
    printf '%s' "the panel at ${url} answers HTTP ${code:-000}, not 200"
}

run_installer() { # <args...>
    say "installer.sh $*" >>"$INSTALLER_LOG"
    bash "$INSTALLER" "$@" --allow-edition-change --deploy-only --panel-project "$PROJECT" --no-tui >>"$INSTALLER_LOG" 2>&1
}

# The previous image deployed again over the restored data.
roll_back() { # <why>
    local why="$1" repository tag edition args=() problem
    say "Rolling back to ${PREVIOUS_IMAGE}: $(plain_text "$why")"
    record status rolling_back
    if ! restore_snapshot; then
        restore_routing
        finish failed "${why}; restoring the data snapshot failed, it is kept in ${SNAPSHOT}"
    fi
    repository="${PREVIOUS_IMAGE%:*}"
    tag="${PREVIOUS_IMAGE##*:}"
    edition=$(edition_of_image "$PREVIOUS_IMAGE")
    if [ "$repository" = "${REPOSITORY}/${edition}" ]; then
        args=(--edition "$edition" --image-tag "$tag")
    else
        args=(--image "$repository" --image-tag "$tag")
    fi
    # Deployed even when the engine already put that image back after a failed deploy: the project's compose file
    # still names the new one.
    args+=(--reinstall)
    run_installer "${args[@]}"
    local ec=$?
    restore_routing
    [ "$ec" -eq 0 ] || finish failed "${why}; deploying ${PREVIOUS_IMAGE} again failed too (installer exit ${ec}); the data snapshot is in ${SNAPSHOT}"
    problem=$(health_problem "$PREVIOUS_IMAGE")
    [ -z "$problem" ] || finish failed "${why}; after the rollback ${problem}; the data snapshot is in ${SNAPSHOT}"
    finish rolled_back "$why"
}

# --- the run ----------------------------------------------------------------

exec 9>>"${RUNS_DIR}/.lock"
if ! flock -n 9; then
    finish failed 'another panel edition switch is running'
fi

record status running
record run_id "$RUN_ID"
record pid "$$"
record started_at "$(date +%s)"
record project "$PROJECT"
record edition "$EDITION"
record image "$IMAGE"
ln -sfn "$RUN" "${RUNS_DIR}/latest"
say "Switching ${PROJECT} to ${IMAGE}"

CONTAINER=$(panel_container)
[ -n "$CONTAINER" ] || finish failed "the panel's container in ${PROJECT} is not running"
PREVIOUS_IMAGE=$(panel_image_ref)
case "$PREVIOUS_IMAGE" in
'' | *@*) finish failed "the image the panel runs (${PREVIOUS_IMAGE:-none}) has no tag to roll back to" ;;
esac
record previous_image "$PREVIOUS_IMAGE"
[ "$PREVIOUS_IMAGE" != "$IMAGE" ] || finish failed "the panel already runs ${IMAGE}"

DATA_DIR=$(panel_data_dir "$CONTAINER")
[ -n "$DATA_DIR" ] || finish failed "the panel's container mounts no /app/data"
routing_settings >"${RUN}/routing.before"

say "Saving the panel's data to ${SNAPSHOT}"
if ! take_snapshot "$DATA_DIR"; then
    start_panels "$CONTAINER"
    rm -rf -- "$SNAPSHOT"
    finish failed 'could not save a snapshot of the panel data; nothing was changed'
fi
prune_snapshots

say "Deploying ${IMAGE}"
run_installer --edition "$EDITION" --image-tag "$IMAGE_TAG"
EC=$?
if [ "$EC" -eq "$INSTALLER_BUSY" ]; then
    finish failed 'another PanelAlpha installation is running on this host; nothing was changed'
fi
[ "$EC" -eq 0 ] || roll_back "the installer could not deploy ${IMAGE} (exit ${EC}: $(plain_text "$(grep -v '^[[:space:]]*$' "$INSTALLER_LOG" | tail -n 1)" | cut -c1-200))"

PROBLEM=$(health_problem "$IMAGE")
[ -z "$PROBLEM" ] || roll_back "$PROBLEM"

finish succeeded
