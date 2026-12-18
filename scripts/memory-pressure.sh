#!/bin/bash
#
# What the engine does when the host runs low on memory. monit runs it through
# scripts/monit-script.sh, the host's own copy (see scripts/monit.conf).
#
# By default it only records the event, so the operator can see it:
#   - one line in /var/log/panelalpha/memory-pressure.log and in syslog (tag
#     panelalpha-memory) with the host's memory and swap and the tenant
#     containers that use the most memory;
#   - a process list, /var/log/panelalpha/monit_psdump_<time>.log, kept 7 days.
# No container is restarted. When the host as a whole is short of memory (many
# sites, PHP opcache in each), restarting the biggest site frees little for a
# few minutes and takes that site down, so a restart every cycle only moves the
# outage from one site to the next (panelalpha/engine#3624).
#
# The log is under /var/log because monit.service on Ubuntu 24.04 runs it with ProtectSystem=strict: of the host it may
# write only /run, /var/lib/monit and /var/log, so an older default writing to /opt/panelalpha/log wrote nothing.
#
# MEMORY_PRESSURE_ACTION=restart (set in scripts/monit-script.sh) also restarts
# a tenant container, and only one that is at its own memory limit:
#   - at most one container per run, never one of the engine's own containers;
#   - only at MEMORY_PRESSURE_LIMIT_PERCENT (95) of its own limit; a container
#     without a limit of its own is never picked;
#   - the same container at most once per MEMORY_PRESSURE_COOLDOWN seconds (3600);
#   - at most MEMORY_PRESSURE_MAX_PER_HOUR restarts in all (2).
# Each restart, and each one skipped, is logged with the container and why.
#
#   memory-pressure.sh               host memory is over monit's limit
#   memory-pressure.sh --recovered   host memory is back under it

set -uo pipefail

engine_dir="${PANELALPHA_ENGINE_DIR:-/opt/panelalpha/shared-hosting}"
log_dir="${PANELALPHA_MEMORY_LOG_DIR:-/var/log/panelalpha}"
meminfo="${PANELALPHA_MEMINFO:-/proc/meminfo}"
action="${MEMORY_PRESSURE_ACTION:-alert}"
limit_percent="${MEMORY_PRESSURE_LIMIT_PERCENT:-95}"
cooldown="${MEMORY_PRESSURE_COOLDOWN:-3600}"
max_per_hour="${MEMORY_PRESSURE_MAX_PER_HOUR:-2}"
top="${MEMORY_PRESSURE_TOP:-5}"
keep_days="${MEMORY_PRESSURE_KEEP_DAYS:-7}"

log_file="$log_dir/memory-pressure.log"
restarts_file="$log_dir/memory-pressure-restarts"
now="$(date +%s)"

mkdir -p "$log_dir"

say() { # <message>
    printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$1" >>"$log_file"
    logger -t panelalpha-memory -- "$1" >/dev/null 2>&1 || true
}

host_memory() {
    awk '
        /^MemTotal:/ { total = $2 }
        /^MemAvailable:/ { available = $2 }
        /^SwapTotal:/ { swap = $2 }
        /^SwapFree:/ { swap_free = $2 }
        END {
            if (total <= 0) { print "host memory unknown"; exit }
            printf "host memory %d%% used (%.1f of %.1f GB available), swap %.1f of %.1f GB used",
                (total - available) * 100 / total, available / 1048576, total / 1048576,
                (swap - swap_free) / 1048576, swap / 1048576
        }' "$meminfo" 2>/dev/null || echo "host memory unknown"
}

# Names of the tenant containers: compose projects under the engine's users/, never the engine's own stack.
tenant_containers() {
    docker ps --filter label=com.docker.compose.project.working_dir \
        --format '{{.Names}}\t{{.Label "com.docker.compose.project.working_dir"}}' 2>/dev/null |
        awk -F'\t' -v users="$engine_dir/users/" 'index($2, users) == 1 { print $1 }'
}

# <name> <bytes used> <used> <limit> <percent of limit>, the biggest first.
tenant_memory() {
    local names
    mapfile -t names < <(tenant_containers)
    [ "${#names[@]}" -gt 0 ] || return 0
    docker stats --no-stream --format '{{.Name}}\t{{.MemUsage}}\t{{.MemPerc}}' "${names[@]}" 2>/dev/null |
        awk -F'\t' '
            function bytes(s,   n, unit) {
                n = s + 0
                unit = s
                sub(/^[0-9.]+ */, "", unit)
                if (unit == "KiB" || unit == "kB") n *= 1024
                else if (unit == "MiB" || unit == "MB") n *= 1048576
                else if (unit == "GiB" || unit == "GB") n *= 1073741824
                else if (unit == "TiB" || unit == "TB") n *= 1099511627776
                return n
            }
            {
                split($2, usage, " / ")
                percent = $3
                sub(/%$/, "", percent)
                printf "%s\t%d\t%s\t%s\t%s\n", $1, bytes(usage[1]), usage[1], usage[2], percent + 0
            }' |
        sort -t "$(printf '\t')" -k2,2nr
}

prune_ps_dumps() {
    find "$log_dir" -maxdepth 1 -name 'monit_psdump_*.log' -mtime +"$keep_days" -delete 2>/dev/null || true
}

# Restarts one tenant container at its own memory limit, within the cooldown and the hourly cap.
restart_one() { # <tenant_memory lines>
    local stats="$1" recent name used limit percent own last waiting=0
    touch "$restarts_file"
    # Forget restarts older than both windows.
    awk -v keep="$((now - (cooldown > 3600 ? cooldown : 3600)))" '$1 >= keep' "$restarts_file" >"$restarts_file.new" &&
        mv "$restarts_file.new" "$restarts_file"

    recent="$(awk -v since="$((now - 3600))" '$1 >= since' "$restarts_file" | wc -l)"
    if [ "$recent" -ge "$max_per_hour" ]; then
        say "no restart: $recent tenant containers restarted in the last hour (MEMORY_PRESSURE_MAX_PER_HOUR=$max_per_hour)"
        return 0
    fi

    while IFS=$'\t' read -r name _ used limit percent; do
        [ -n "$name" ] || continue
        awk -v p="$percent" -v l="$limit_percent" 'BEGIN { exit !(p >= l) }' || continue
        own="$(docker inspect -f '{{.HostConfig.Memory}}' "$name" 2>/dev/null)"
        if [ -z "$own" ] || [ "$own" = 0 ]; then
            say "$name not restarted: it uses $used, $percent% of the host, but has no memory limit of its own"
            continue
        fi
        last="$(awk -v n="$name" '$2 == n { t = $1 } END { print t + 0 }' "$restarts_file")"
        if [ "$((now - last))" -lt "$cooldown" ]; then
            say "$name not restarted: at $percent% of its own $limit memory limit, but restarted $(((now - last) / 60)) min ago (MEMORY_PRESSURE_COOLDOWN=$cooldown)"
            waiting=1
            continue
        fi
        if docker restart "$name" >/dev/null 2>&1; then
            printf '%s %s\n' "$now" "$name" >>"$restarts_file"
            say "restarted $name: it used $used, $percent% of its own $limit memory limit (MEMORY_PRESSURE_ACTION=restart)"
        else
            say "could not restart $name (at $percent% of its own $limit memory limit)"
        fi
        return 0
    done <<<"$stats"

    [ "$waiting" = 1 ] ||
        say "no restart: no tenant container is at ${limit_percent}% of its own memory limit; the host as a whole is short of memory"
}

if [ "${1:-}" = --recovered ]; then
    say "memory back under the limit: $(host_memory)"
    exit 0
fi

dump="monit_psdump_$(date +%Y-%m-%d_%H-%M-%S).log"
ps aux --sort=-%mem >"$log_dir/$dump" 2>/dev/null
prune_ps_dumps

stats="$(tenant_memory)"
biggest="$(printf '%s\n' "$stats" | head -n "$top" | awk -F'\t' 'NF { printf "%s%s %s/%s", sep, $1, $3, $4; sep = ", " }')"

case "$action" in
restart) note="" ;;
alert) note="; no container restarted (MEMORY_PRESSURE_ACTION=alert)" ;;
*)
    note="; no container restarted (MEMORY_PRESSURE_ACTION=$action is not alert or restart)"
    action=alert
    ;;
esac
say "memory over the limit: $(host_memory); most memory: ${biggest:-no tenant containers}; processes in $dump$note"

[ "$action" = restart ] && restart_one "$stats"
exit 0
