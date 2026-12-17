#!/bin/bash
#
# installer.sh's stack start and checks against a fake docker: sites-http
# comes up on its own once the rest of the stack runs, an update fails when a
# service is not running or runs without a network, a container left
# Created by a failed start is removed before `up`, a root-broker container
# compose keeps restarts its services onto the new tree, and a service whose
# single-file bind mount changed since its container started is restarted.
#
#   bash tests/scripts/installer-stack.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# installer.sh installs an engine when sourced, so cut out the functions.
sed -n '/^ENGINE_HOST_STATE=(/,/^)$/p' "$SCRIPT_DIR/installer.sh" >"$TMP/funcs.sh"
for fn in engine_host_state remove_unstarted_containers engine_service_last_log check_engine_stack start_engine_stack restart_kept_broker \
    restart_services_mounting_changed_files without_deferred_services; do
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

echo_info() { echo "info:$1"; }
echo_warning() { echo "warning:$1"; }
echo_error() {
    echo "error:$1"
    exit 101
}
# The s6 services of core a restarted container starts again: the update pauses them for the migrations.
core_background() { echo "background $1" >>"$TMP/background"; }
# A wait turns every restarting container into a running one.
sleep() { sed -i 's/ restarting 1$/ running 1/' "$TMP/state"; }

# $TMP/state: one "service id status networks" line per container.
# $TMP/ups: every `compose up`, as `up <arguments>`; $TMP/execs: every `compose exec`.
# $TMP/kept: services whose container `up` leaves running; $TMP/exec-fails: every `compose exec` fails.
# $TMP/mounts/<id>: the bind mount sources of a container, one per line.
# $TMP/started/<id>: when its container started; $TMP/restarts: every `compose restart`.
docker() {
    local a svc='' id args="$*"
    case "$1" in
    compose)
        case " $args " in
        *" up "*) compose_up "${args#* up }" ;;
        *" ps -q "*) awk -v s="${!#}" '$1 == s { print $2 }' "$TMP/state" ;;
        *" restart "*)
            echo "restart ${!#}" >>"$TMP/restarts"
            [ ! -f "$TMP/restart-fails" ]
            ;;
        *" exec "*)
            echo "exec ${args#* exec }" >>"$TMP/execs"
            [ ! -f "$TMP/exec-fails" ]
            ;;
        *) cat "$TMP/services" ;;
        esac
        ;;
    ps)
        for a in "$@"; do
            case "$a" in label=com.docker.compose.service=*) svc="${a#label=com.docker.compose.service=}" ;; esac
        done
        awk -v s="$svc" 's == "" || $1 == s { print $2 }' "$TMP/state"
        ;;
    inspect)
        id="${!#}"
        case "$3" in
        *.Name*) awk -v i="$id" '$2 == i { print "/" $1 }' "$TMP/state" ;;
        *.State.StartedAt*)
            if [ -f "$TMP/started/$id" ]; then cat "$TMP/started/$id"; else echo "1970-01-01T00:00:00.000000000Z"; fi
            ;;
        *.Mounts*) [ ! -f "$TMP/mounts/$id" ] || cat "$TMP/mounts/$id" ;;
        *.Config.Labels*) awk -v i="$id" '$2 == i { print $1 }' "$TMP/state" ;;
        *) awk -v i="$id" '$2 == i { print $3, $4 }' "$TMP/state" ;;
        esac
        ;;
    logs)
        id="${!#}"
        [ ! -f "$TMP/logs/$id" ] || cat "$TMP/logs/$id"
        ;;
    rm)
        id="${!#}"
        echo "$id" >>"$TMP/removed"
        sed -i "/ ${id} /d" "$TMP/state"
        ;;
    esac
}

# An `up` runs a new container for every service it names, or for all of them.
# $TMP/before-<n>: the containers when the n-th one started.
compose_up() { # <up arguments>
    local named svc
    echo "up $1" >>"$TMP/ups"
    containers >"$TMP/before-$(wc -l <"$TMP/ups")"
    named=$(tr ' ' '\n' <<<"$1" | grep -v '^-')
    for svc in ${named:-$(cat "$TMP/services")}; do
        grep -qx "$svc" "$TMP/kept" && continue
        sed -i "/^${svc} /d" "$TMP/state"
        echo "${svc} new-${svc} running 1" >>"$TMP/state"
    done
}

stack() { # stack <state lines...>
    printf '%s\n' "$@" >"$TMP/state"
    awk '{ print $1 }' "$TMP/state" >"$TMP/services"
    : >"$TMP/removed"
    : >"$TMP/ups"
    : >"$TMP/execs"
    : >"$TMP/kept"
    : >"$TMP/restarts"
    rm -rf "$TMP/mounts" "$TMP/started" "$TMP/restart-fails"
    mkdir -p "$TMP/mounts" "$TMP/started"
    rm -f "$TMP"/before-* "$TMP/exec-fails"
}

fresh() { # fresh <enabled services...>
    printf '%s\n' "$@" >"$TMP/services"
    : >"$TMP/state"
    : >"$TMP/ups"
    : >"$TMP/execs"
    : >"$TMP/kept"
    : >"$TMP/restarts"
    rm -rf "$TMP/mounts" "$TMP/started" "$TMP/restart-fails"
    mkdir -p "$TMP/mounts" "$TMP/started"
    rm -f "$TMP"/before-* "$TMP/exec-fails"
}

ups() { paste -sd'|' "$TMP/ups"; }
execs() { paste -sd'|' "$TMP/execs"; }
restarts() { paste -sd'|' "$TMP/restarts"; }
containers() { awk '{ print $2 }' "$TMP/state" | LC_ALL=C sort | tr '\n' ' ' | sed 's/ $//'; }
# mounted <container id> <bind source...>: what the container has mounted.
mounted() { local id="$1"; shift; printf '%s\n' "$@" >"$TMP/mounts/$id"; }
# started <container id> <StartedAt>: when its container started.
started() { printf '%s\n' "$2" >"$TMP/started/$1"; }

stack "core c1 running 1" "cache-registry c2 running 1" "mail c3 running 1"
out=$(check_engine_stack)
check "a running stack passes" "0" "$?"
check "a running stack says nothing" "" "$out"

stack "core c1 running 1" "cache-registry c2 running 0" "mail c3 running 1"
out=$(check_engine_stack)
check "a service without a network fails the update" "101" "$?"
check "it is named" "error:These engine services are not running: cache-registry(no network)" "$out"

stack "core c1 running 1" "cache-registry c2 created 0" "mail c3 exited 1"
out=$(check_engine_stack)
check "a service that never started fails the update" "101" "$?"
check "each one is named with its state" "error:These engine services are not running: cache-registry(created) mail(exited)" "$out"

stack "core c1 running 1" "cache-registry c2 running 1"
echo "lighthouse" >>"$TMP/services"
out=$(check_engine_stack)
check "an enabled service with no container fails" "error:These engine services are not running: lighthouse(missing)" "$out"

stack "core c1 running 1" "sites-http c2 restarting 1"
out=$(check_engine_stack)
check "a restarting service gets time to come up" "0" "$?"

# A service that stays down is named with the last line it logged, so the report says why.
stack "core c1 running 1" "sites-http c2 restarting 1" "mail c3 exited 1"
mkdir -p "$TMP/logs"
printf '%s\n' '2026/12/16 06:00:01 [notice] 1#1: using the "epoll" event method' \
    "2026/12/16 06:00:01 [emerg] 1#1: bind() to $TN_ANY:80 failed (98: Address already in use)" '' >"$TMP/logs/c2"
printf 'line one\r\nmail: fatal: no hostname\r\n' >"$TMP/logs/c3"
saved_sleep=$(declare -f sleep); sleep() { :; }
out=$(check_engine_stack)
eval "$saved_sleep"
check "a service that stays down fails with its last log line" \
    "error:These engine services are not running: sites-http(restarting: 2026/12/16 06:00:01 [emerg] 1#1: bind() to $TN_ANY:80 failed (98: Address already in use)) mail(exited: mail: fatal: no hostname)" "$out"
rm -rf "$TMP/logs"

stack "core c1 running 1" "cache-registry c2 created 0" "metrics c3 running 0" "mail c4 exited 1" "sites-db c5 running 1"
out=$(remove_unstarted_containers)
check "Created and networkless containers are removed" "c2 c3" "$(tr '\n' ' ' <"$TMP/removed" | sed 's/ $//')"
check "stopped and healthy ones stay" "core mail sites-db" "$(awk '{ print $1 }' "$TMP/state" | tr '\n' ' ' | sed 's/ $//')"
check "the removal is reported" "info:Removing /cache-registry: its last start failed, so it would run without a network" "$(head -n1 <<<"$out")"

stack "core c1 running 1" "root-broker c2 running 1" "sites-http c3 running 1" "metrics c4 running 1"
start_engine_stack
check "an update brings up everything but sites-http, then sites-http on its own" \
    "up -d --remove-orphans core root-broker metrics|up -d sites-http" "$(ups)"
check "every service ends up on a new container" "new-core new-metrics new-root-broker new-sites-http" "$(containers)"

stack "core c1 running 1" "sites-http c3 running 1"
start_engine_stack
check "the rest of the stack is up before sites-http is touched" "c3 new-core" "$(cat "$TMP/before-2" 2>/dev/null)"

fresh core root-broker metrics sites-http
start_engine_stack
check "a fresh install starts sites-http after the rest too" "up -d --remove-orphans core root-broker metrics|up -d sites-http" "$(ups)"
out=$(check_engine_stack)
check "and every service runs" "0" "$?"

fresh core root-broker metrics
start_engine_stack
check "a stack without sites-http's profile never names it, which would enable it" \
    "up -d --remove-orphans core root-broker metrics" "$(ups)"
check "so it gets no container" "new-core new-metrics new-root-broker" "$(containers)"

stack "core c1 running 1" "root-broker c2 running 1" "metrics c4 running 1"
start_engine_stack >/dev/null
check "a root-broker compose recreates starts on the new tree by itself" "" "$(execs)"

stack "core c1 running 1" "root-broker c2 running 1" "metrics c4 running 1"
echo root-broker >"$TMP/kept"
out=$(start_engine_stack)
check "a root-broker compose keeps restarts its services, one after the other" \
    "exec -T root-broker s6-svc -T 10000 -wr -r /run/service/root-broker|exec -T root-broker s6-svc -T 10000 -wr -r /run/service/tenant-network" \
    "$(execs)"
check "it keeps its container" "c2 new-core new-metrics" "$(containers)"
check "and says the broker runs the new code" "info:The root broker runs this tree's code" "$out"

stack "core c1 running 1" "root-broker c2 running 1"
echo root-broker >"$TMP/kept"
touch "$TMP/exec-fails"
out=$(start_engine_stack)
check "a restart that fails does not fail the update" "0" "$?"
check "the next service is not tried" "exec -T root-broker s6-svc -T 10000 -wr -r /run/service/root-broker" "$(execs)"
check "and the operator is told how to finish it" \
    "warning:The root broker's root-broker did not restart and still runs the previous code; 'docker compose restart root-broker' starts it on this one" \
    "$out"

fresh core root-broker
start_engine_stack >/dev/null
check "a fresh install has no broker to restart" "" "$(execs)"

# --- single-file bind mounts -------------------------------------------------
# A container keeps the inode it started with, so a service that mounts a single
# file this or an earlier update replaced has to be restarted onto it.
ENGINE="$TMP/engine"
engine_file() { # engine_file <relative path> <mtime>
    mkdir -p "$ENGINE/$(dirname "$1")"
    printf 'release copy\n' >"$ENGINE/$1"
    touch -d "$2" "$ENGINE/$1"
}

engine_file scripts/server_metrics.py '2026-12-06T10:00:00Z'
stack "metrics c4 running 1"
mounted c4 "$ENGINE/scripts/server_metrics.py"
started c4 '2026-12-06T09:00:00Z'
out=$(restart_services_mounting_changed_files "$ENGINE")
check "a single file replaced after its container started restarts the service" "restart metrics" "$(restarts)"
check "and says why" \
    "info:Restarted metrics: it mounts scripts/server_metrics.py, which changed after its container started" "$out"

# No replaced-files list is needed: the file is newer than the container, as an
# earlier update can leave it.
stack "metrics c4 running 1"
mounted c4 "$ENGINE/scripts/server_metrics.py"
started c4 '2026-12-06T09:30:00Z'
restart_services_mounting_changed_files "$ENGINE" >/dev/null
check "a file an earlier update replaced restarts it too" "restart metrics" "$(restarts)"

stack "metrics c4 running 1"
mounted c4 "$ENGINE/scripts/server_metrics.py"
started c4 '2026-12-06T11:00:00Z'
restart_services_mounting_changed_files "$ENGINE" >/dev/null
check "a container that started after the file changed is left alone" "" "$(restarts)"

# A folder mount sees the new files already, and a file outside the tree is not
# the engine's to restart for.
# A rendered webserver config is host state: rewritten on an update whether or not it changed, and
# render_webserver_config decides on its own whether sites-http restarts.
engine_file webserver-config/nginx/nginx.conf '2026-12-06T10:00:00Z'
stack "sites-http c5 running 1"
mounted c5 "$ENGINE/webserver-config/nginx/nginx.conf"
started c5 '2026-12-06T09:00:00Z'
restart_services_mounting_changed_files "$ENGINE" >/dev/null
check "a rewritten host-state file restarts nothing" "" "$(restarts)"

stack "core c1 running 1" "metrics c4 running 1"
mounted c1 "$ENGINE/core"
mounted c4 "$TMP/outside.py"
started c1 '2026-12-06T09:00:00Z'
started c4 '2026-12-06T09:00:00Z'
printf 'outside\n' >"$TMP/outside.py"
touch -d '2026-12-06T10:00:00Z' "$TMP/outside.py"
restart_services_mounting_changed_files "$ENGINE" >/dev/null
check "a folder mount and a file outside the tree restart nothing" "" "$(restarts)"

engine_file config/core/php.ini '2026-12-06T10:00:00Z'
engine_file config/core/nginx.conf '2026-12-06T10:00:00Z'
stack "core c1 running 1"
mounted c1 "$ENGINE/config/core/php.ini" "$ENGINE/config/core/php.ini" "$ENGINE/config/core/nginx.conf"
started c1 '2026-12-06T09:00:00Z'
restart_services_mounting_changed_files "$ENGINE" >/dev/null
check "a service with two changed mounts restarts once" "restart core" "$(restarts)"

CORE_BACKGROUND_PAUSED=1
: >"$TMP/background"
restart_services_mounting_changed_files "$ENGINE" >/dev/null
check "a restarted core pauses its background services for the migrations again" "background -d" "$(cat "$TMP/background")"
CORE_BACKGROUND_PAUSED=0

touch "$TMP/restart-fails"
out=$(restart_services_mounting_changed_files "$ENGINE")
check "a restart that fails does not fail the update" "0" "$?"
check "and the operator is told how to finish it" \
    "warning:Could not restart core, which mounts config/core/php.ini: 'docker compose restart core' starts it on this release's copy" \
    "$out"

# The update's own stack start restarts the service `up` keeps: same image, same
# configuration, the container goes on running the script it read at its start.
PANELALPHA_DIR="$TMP/pa"
mkdir -p "$PANELALPHA_DIR/shared-hosting/scripts"
printf 'release copy\n' >"$PANELALPHA_DIR/shared-hosting/scripts/server_metrics.py"
touch -d '2026-12-06T10:00:00Z' "$PANELALPHA_DIR/shared-hosting/scripts/server_metrics.py"
stack "core c1 running 1" "root-broker c2 running 1" "metrics c4 running 1"
echo metrics >"$TMP/kept"
mounted c4 "$PANELALPHA_DIR/shared-hosting/scripts/server_metrics.py"
started c4 '2026-12-06T09:00:00Z'
out=$(start_engine_stack)
check "an update restarts the kept container of a changed single-file mount" "restart metrics" "$(restarts)"
check "while the rest of the stack is up" "up -d --remove-orphans core root-broker metrics" "$(ups)"
check "and says so" \
    "info:Restarted metrics: it mounts scripts/server_metrics.py, which changed after its container started" "$out"

# Every single-file mount of a release file the compose files declare gets this: a
# change to it restarts the service that mounts it. Folder mounts and host state are
# not in this set.
compose_file_mounts() {
    local f rel
    for f in "$SCRIPT_DIR"/../docker-compose*.yml*; do
        sed -n 's#^      - "\./\([^":]*\):.*#\1#p; s#^      - \./\([^":]*\):.*#\1#p' "$f"
    done | LC_ALL=C sort -u | while IFS= read -r rel; do
        [ -f "$SCRIPT_DIR/../$rel" ] && printf '%s\n' "$rel"
    done
}
mounts=$(compose_file_mounts)
release_mounts=''
for rel in $mounts; do
    engine_host_state "$rel" || release_mounts+=" $rel"
done
check "the compose files declare release single-file mounts to restart for" "yes" \
    "$([ "$(wc -w <<<"$release_mounts")" -ge 10 ] && echo yes || echo no)"
check "and host-state ones, which their own refresh path handles" "yes|yes" \
    "$(grep -qx 'config/sftp/entrypoint.sh' <<<"$mounts" && echo yes || echo no)|$(engine_host_state config/sftp/entrypoint.sh && echo yes || echo no)"
n=0
for rel in $release_mounts; do
    mkdir -p "$ENGINE/$(dirname "$rel")"
    cp "$SCRIPT_DIR/../$rel" "$ENGINE/$rel"
    touch -d '2026-12-06T10:00:00Z' "$ENGINE/$rel"
    stack "svc$n c$n running 1"
    mounted "c$n" "$ENGINE/$rel"
    started "c$n" '2026-12-06T09:00:00Z'
    restart_services_mounting_changed_files "$ENGINE" >/dev/null
    check "./$rel restarts its service" "restart svc$n" "$(restarts)"
    n=$((n + 1))
done

# A rollback puts the previous release back, whose files are older than the
# container the failed release started, so they are touched for the restart.
ENGINE_MOUNTED_FILES_REPLACED=("$ENGINE/scripts/server_metrics.py")
cat >"$TMP/rollback-funcs.sh" <<'STUB'
restore_moved_front() { :; }
restore_engine_tree() { return 0; }
touched_files() { local p; for p in "${ENGINE_MOUNTED_FILES_REPLACED[@]}"; do printf '%s\n' "$p"; done; }
STUB
sed -n '/^restore_previous_release() {/,/^}$/p' "$SCRIPT_DIR/installer.sh" >>"$TMP/rollback-funcs.sh"
(
    # shellcheck source=/dev/null
    source "$TMP/rollback-funcs.sh"
    ENGINE_SNAPSHOT_DIR="$TMP/snapshot"
    mkdir -p "$ENGINE_SNAPSHOT_DIR" && touch "$ENGINE_SNAPSHOT_DIR/stack-touched"
    touch -d '2026-11-01T00:00:00Z' "$ENGINE/scripts/server_metrics.py"
    start_engine_stack() { printf 'started\n' >>"$TMP/rollback"; }
    : >"$TMP/rollback"
    restore_previous_release
    printf '%s\n' "$(touched_files)" >"$TMP/rollback-touched"
)
check "a rollback restarts the stack" "started" "$(cat "$TMP/rollback" 2>/dev/null)"
check "and touches the files it put back so their services restart" "$ENGINE/scripts/server_metrics.py" \
    "$(cat "$TMP/rollback-touched" 2>/dev/null)"
check "the restored file is newer again" "yes" \
    "$([ "$(stat -c %Y "$ENGINE/scripts/server_metrics.py")" -gt "$(date -d '2026-11-15T00:00:00Z' +%s)" ] && echo yes || echo no)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
