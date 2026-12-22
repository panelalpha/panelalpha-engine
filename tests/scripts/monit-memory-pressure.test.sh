#!/bin/bash
#
# High host memory is recorded, not answered with a restart of the biggest sites:
# configure-monit.sh moves a host still on an old restarting default to the current one and keeps a copy changed on
# the host, and memory-pressure.sh logs by default and, when asked to restart, picks only a tenant container at its
# own memory limit, within a cooldown and an hourly cap.
#
#   bash tests/scripts/monit-memory-pressure.test.sh

set -uo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
SCRIPT_DIR="$ROOT/scripts"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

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
has() { grep -qF -- "$2" "$1" 2>/dev/null && echo yes || echo no; }

BIN="$TMP/bin"
ENGINE="$TMP/engine"
LOG="$TMP/log"
mkdir -p "$BIN" "$ENGINE/scripts" "$TMP/etc/monit/conf.d"
cp "$SCRIPT_DIR/monit.conf.example" "$SCRIPT_DIR/monit-script.sh.example" "$ENGINE/scripts/"
for tool in apt-get systemctl dpkg; do
    printf '#!/bin/bash\nexit 0\n' >"$BIN/$tool"
done
printf '#!/bin/bash\nshift 2\nprintf "%%s\\n" "$*" >>"%s/syslog"\n' "$TMP" >"$BIN/logger"
# docker: containers in $TMP/ps (name<TAB>compose working dir), their memory in $TMP/stats (name<TAB>usage<TAB>percent),
# own limits in $TMP/limits (name bytes); restarts land in $TMP/restarted.
cat >"$BIN/docker" <<EOF
#!/bin/bash
case "\$1" in
ps) cat "$TMP/ps" ;;
stats) shift 3; for n in "\$@"; do grep "^\$n	" "$TMP/stats"; done ;;
inspect) awk -v n="\$4" '\$1 == n { print \$2 }' "$TMP/limits" ;;
restart) echo "\$2" >>"$TMP/restarted" ;;
esac
EOF
chmod +x "$BIN"/*
export PATH="$BIN:$PATH"
export PANELALPHA_ENGINE_DIR="$ENGINE"
export PANELALPHA_MONIT_CONF="$TMP/etc/monit/conf.d/panelalpha.conf"
export PANELALPHA_MONIT_MARKER="$TMP/etc/panelalpha/monit-installed-by-engine"
export PANELALPHA_MEMORY_LOG_DIR="$LOG"

old_script_1x='#!/bin/bash
mkdir -p /opt/panelalpha/log
ps aux --sort=-%mem > /opt/panelalpha/log/monit_psdump_$(date +"%Y-%m-%d_%H-%M-%S").log
docker stats --no-stream --format "table {{.Container}}\t{{.Name}}\t{{.MemUsage}}" | sort -k3 -h -r | head -n 2 | awk '"'"'{print $1}'"'"' | xargs docker restart'
old_conf='check system \$HOST
  if memory usage > 91% for 1 cycle then
    exec "/opt/panelalpha/shared-hosting/scripts/monit-script.sh" repeat every 1 cycle'

configure() { bash "$SCRIPT_DIR/configure-monit.sh" 2>&1; }

echo "configure-monit.sh"
printf '%s\n' "$old_script_1x" >"$ENGINE/scripts/monit-script.sh"
printf '%s\n' "$old_conf" >"$ENGINE/scripts/monit.conf"
out="$(configure)"
check "an unchanged 1.x default script becomes the current default" "yes" \
    "$(cmp -s "$ENGINE/scripts/monit-script.sh" "$ENGINE/scripts/monit-script.sh.example" && echo yes || echo no)"
check "  and the unchanged old monit.conf too" "yes" \
    "$(cmp -s "$ENGINE/scripts/monit.conf" "$ENGINE/scripts/monit.conf.example" && echo yes || echo no)"
check "  with no warning" "no" "$(grep -q warning <<<"$out" && echo yes || echo no)"
check "the file in /etc says where it comes from" "yes" "$(head -n 2 "$PANELALPHA_MONIT_CONF" | grep -c "change $ENGINE/scripts/monit.conf instead" | sed 's/^1$/yes/')"
check "  and carries scripts/monit.conf" "yes" "$(tail -n +3 "$PANELALPHA_MONIT_CONF" | cmp -s - "$ENGINE/scripts/monit.conf" && echo yes || echo no)"
check "the default no longer restarts anything" "no" "$(has "$ENGINE/scripts/monit-script.sh" 'docker restart')"

git -C "$ROOT" show a4385fe7e:scripts/monit-script.sh.example >"$ENGINE/scripts/monit-script.sh" 2>/dev/null &&
    configure >/dev/null &&
    check "the 2.1-2.5 default (tenant containers only) is replaced too" "yes" \
        "$(cmp -s "$ENGINE/scripts/monit-script.sh" "$ENGINE/scripts/monit-script.sh.example" && echo yes || echo no)"

printf '%s\n# mine\n' "$old_script_1x" >"$ENGINE/scripts/monit-script.sh"
printf '%s\n  # mine\n' "$old_conf" >"$ENGINE/scripts/monit.conf"
out="$(configure)"
check "a script changed on the host is kept" "yes" "$(has "$ENGINE/scripts/monit-script.sh" '# mine')"
check "  with a warning that it still restarts containers" "yes" "$(grep -q 'warning: .*restarts containers' <<<"$out" && echo yes || echo no)"
check "a changed monit.conf is kept and installed" "yes yes" \
    "$(has "$ENGINE/scripts/monit.conf" '# mine') $(has "$PANELALPHA_MONIT_CONF" '# mine')"

rm -f "$ENGINE/scripts/monit.conf"
printf '%s\n' "$old_conf" >"$ENGINE/scripts/monit.conf"
out="$(configure)"
check "a changed script beside an unchanged monit.conf: the new conf is taken" "yes" \
    "$(cmp -s "$ENGINE/scripts/monit.conf" "$ENGINE/scripts/monit.conf.example" && echo yes || echo no)"
check "  still runs the script on high memory" "yes" "$(grep -q 'exec ".*/monit-script.sh" repeat' "$PANELALPHA_MONIT_CONF" && echo yes || echo no)"
check "  but never once memory is back, as it would restart containers then too" "no no" \
    "$(grep -v '^#' "$PANELALPHA_MONIT_CONF" | grep -q -- '--recovered' && echo yes || echo no) $(has "$PANELALPHA_MONIT_CONF" 'else if succeeded')"
check "  and says so" "yes" "$(grep -q 'does not know --recovered' <<<"$out" && echo yes || echo no)"
printf '#!/bin/bash\n[ "${1:-}" = --recovered ] && exit 0\ndocker restart mine\n' >"$ENGINE/scripts/monit-script.sh"
configure >/dev/null
check "a changed script that knows --recovered is told" "yes" "$(has "$PANELALPHA_MONIT_CONF" 'monit-script.sh --recovered"')"
rm -f "$ENGINE/scripts/monit-script.sh"
configure >/dev/null
check "  as is the default script" "yes" "$(has "$PANELALPHA_MONIT_CONF" 'monit-script.sh --recovered"')"

PRESSURE="$SCRIPT_DIR/memory-pressure.sh"
reset_run() {
    rm -rf "$LOG" "$TMP/syslog" "$TMP/restarted"
    mkdir -p "$LOG"
}
restarted() { [ -f "$TMP/restarted" ] && paste -sd' ' "$TMP/restarted" || echo none; }

printf 'circular\t%s/users/circular\nfrank\t%s/users/frank\nsmall\t%s/users/small\ncore\t%s\nsites-db\t%s\n' \
    "$ENGINE" "$ENGINE" "$ENGINE" "$ENGINE" "$ENGINE" >"$TMP/ps"
printf 'circular\t1.5GiB / 62.8GiB\t2.39%%\nfrank\t900MiB / 62.8GiB\t1.40%%\nsmall\t120MiB / 512MiB\t23.44%%\ncore\t5GiB / 6GiB\t83.33%%\nsites-db\t3GiB / 62.8GiB\t4.78%%\n' >"$TMP/stats"
: >"$TMP/limits"
export PANELALPHA_MEMINFO="$TMP/meminfo"
printf 'MemTotal:       65840000 kB\nMemAvailable:    6291456 kB\nSwapTotal:       4194304 kB\nSwapFree:              0 kB\n' >"$PANELALPHA_MEMINFO"

echo "memory-pressure.sh, default"
reset_run
touch -d '10 days ago' "$LOG/monit_psdump_old.log"
touch "$LOG/monit_psdump_new.log"
bash "$PRESSURE"
line="$(cat "$LOG/memory-pressure.log")"
check "restarts nothing" "none" "$(restarted)"
check "logs the host's memory and swap" "yes" "$(grep -q 'host memory 90% used (6.0 of 62.8 GB available), swap 4.0 of 4.0 GB used' <<<"$line" && echo yes || echo no)"
check "  the biggest tenant containers, biggest first" "yes" "$(grep -q 'most memory: circular 1.5GiB/62.8GiB, frank 900MiB/62.8GiB, small 120MiB/512MiB;' <<<"$line" && echo yes || echo no)"
check "  never the engine's own" "no no" "$(grep -q core <<<"$line" && echo yes || echo no) $(grep -q sites-db <<<"$line" && echo yes || echo no)"
check "  and that nothing was restarted" "yes" "$(grep -q 'no container restarted (MEMORY_PRESSURE_ACTION=alert)' <<<"$line" && echo yes || echo no)"
check "the same line goes to syslog" "yes" "$(grep -qF "${line#* * }" "$TMP/syslog" && echo yes || echo no)"
check "a process list is written, old ones go" "1 no yes" \
    "$(find "$LOG" -name 'monit_psdump_2*.log' | wc -l) $([ -e "$LOG/monit_psdump_old.log" ] && echo yes || echo no) $([ -e "$LOG/monit_psdump_new.log" ] && echo yes || echo no)"

reset_run
MEMORY_PRESSURE_ACTION=reboot bash "$PRESSURE"
check "an unknown action only records" "none yes" "$(restarted) $(has "$LOG/memory-pressure.log" 'MEMORY_PRESSURE_ACTION=reboot is not alert or restart')"

reset_run
bash "$PRESSURE" --recovered
check "--recovered logs that memory is back, with no process list" "yes 0" \
    "$(has "$LOG/memory-pressure.log" 'memory back under the limit: host memory 90% used') $(find "$LOG" -name 'monit_psdump_*' | wc -l)"

echo "memory-pressure.sh, MEMORY_PRESSURE_ACTION=restart"
export MEMORY_PRESSURE_ACTION=restart
reset_run
bash "$PRESSURE"
check "no tenant container at its own limit: nothing restarted" "none" "$(restarted)"
check "  and the log says why" "yes" "$(has "$LOG/memory-pressure.log" 'no restart: no tenant container is at 95% of its own memory limit')"

printf 'circular\t1.5GiB / 62.8GiB\t2.39%%\nfrank\t900MiB / 62.8GiB\t1.40%%\nsmall\t500MiB / 512MiB\t97.66%%\nother\t1GiB / 1GiB\t100%%\ncore\t6GiB / 6GiB\t100%%\n' >"$TMP/stats"
printf 'small 536870912\nother 1073741824\ncore 6442450944\n' >"$TMP/limits"
printf 'other\t%s/users/other\n' "$ENGINE" >>"$TMP/ps"
reset_run
bash "$PRESSURE"
check "restarts one tenant container at its own limit, the biggest" "other" "$(restarted)"
check "  logged with the reason" "yes" "$(has "$LOG/memory-pressure.log" 'restarted other: it used 1GiB, 100% of its own 1GiB memory limit')"
bash "$PRESSURE"
check "the next run takes the next one, not the same one again" "other small" "$(restarted)"
check "  and says why the first was skipped" "yes" "$(has "$LOG/memory-pressure.log" 'other not restarted: at 100% of its own 1GiB memory limit, but restarted 0 min ago')"
reset_run
printf '%s other\n' "$(date +%s)" >"$LOG/memory-pressure-restarts"
printf 'other\t1GiB / 1GiB\t100%%\n' >"$TMP/stats.only"
mv "$TMP/stats" "$TMP/stats.all" && mv "$TMP/stats.only" "$TMP/stats"
bash "$PRESSURE"
check "one waiting out its cooldown is not called short of a limit" "none no" \
    "$(restarted) $(has "$LOG/memory-pressure.log" 'no tenant container is at 95%')"
mv "$TMP/stats.all" "$TMP/stats"
reset_run
bash "$PRESSURE"
bash "$PRESSURE"
bash "$PRESSURE"
check "no more than 2 restarts an hour" "other small" "$(restarted)"
check "  logged" "yes" "$(has "$LOG/memory-pressure.log" 'no restart: 2 tenant containers restarted in the last hour')"

old="$(($(date +%s) - 7200))"
printf '%s other\n%s small\n' "$old" "$old" >"$LOG/memory-pressure-restarts"
rm -f "$TMP/restarted"
bash "$PRESSURE"
check "restarts from over an hour ago no longer count" "other" "$(restarted)"

printf 'circular\t60GiB / 62.8GiB\t95.54%%\n' >"$TMP/stats"
reset_run
bash "$PRESSURE"
check "a container with no limit of its own is never restarted" "none" "$(restarted)"
check "  logged" "yes" "$(has "$LOG/memory-pressure.log" 'circular not restarted: it uses 60GiB, 95.54% of the host, but has no memory limit of its own')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
