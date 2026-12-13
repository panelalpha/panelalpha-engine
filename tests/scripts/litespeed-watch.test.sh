#!/bin/bash
#
# The (Open)LiteSpeed image's entrypoint stops the container the first time `lswsctrl status` does not say "running",
# which a graceful restart (the engine's reload on every vhost change) says for a moment: sites-backend exited 0 and
# restarted 9 times an hour under load, nothing logged. The image's command, panelalpha-lsws-watch, keeps
# the container up through such a moment and stops it only when LiteSpeed stays down, saying why.
#
#   bash tests/scripts/litespeed-watch.test.sh

set -euo pipefail

ROOT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
WATCH="$ROOT/dockerfiles/litespeed/watch"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

PASS=0
FAIL=0
check() {
    if [[ "$3" == "$2" ]]; then
        printf '  ok    %s\n' "$1"
        PASS=$((PASS + 1))
    else
        printf '  FAIL  %s\n        expected: %s\n        actual:   %s\n' "$1" "$2" "$3"
        FAIL=$((FAIL + 1))
    fi
}

# lswsctrl answers the next line of $W/states (up = running, anything else = not), then "down" for ever; sleep only
# counts, so the grace period is the watcher's own arithmetic, not wall time.
mkdir -p "$W/bin"
cat >"$W/bin/lswsctrl" <<FAKE
#!/bin/sh
n=\$(cat "$W/calls" 2>/dev/null || echo 0); n=\$((n + 1)); echo "\$n" >"$W/calls"
state=\$(sed -n "\${n}p" "$W/states"); [ -n "\$state" ] || state=down
if [ "\$state" = up ]; then echo "litespeed is running with PID 4\$n."; else echo "[ERROR] litespeed is not running."; fi
FAKE
printf '#!/bin/sh\necho "$1" >>"%s/slept"\n' "$W" >"$W/bin/sleep"
chmod +x "$W/bin/lswsctrl" "$W/bin/sleep"

run() { # <states...>
    rm -f "$W/calls" "$W/slept"
    printf '%s\n' "$@" >"$W/states"
    set +e
    PATH="$W/bin:$PATH" PANELALPHA_LSWSCTRL="$W/bin/lswsctrl" PANELALPHA_LSWS_WATCH_INTERVAL=10 \
        PANELALPHA_LSWS_WATCH_STEP=2 PANELALPHA_LSWS_WATCH_GRACE=6 timeout 20 sh "$WATCH" >"$W/out" 2>&1
    rc=$?
    set -e
}

[ -f "$WATCH" ] || { echo "  FAIL  $WATCH is missing"; exit 1; }

echo "a graceful restart's moment of 'not running':"
run up down down up up
check "does not end the watch; it ends only when LiteSpeed stays down afterwards" 1 "$rc"
check "the restart is logged as one" "[panelalpha] litespeed was not running for 2s (a restart) and is running again" \
    "$(sed -n 1p "$W/out")"
check "the watch went on sampling after it" "10 2 10 2 2 2" "$(tr '\n' ' ' <"$W/slept" | sed 's/ $//')"

echo "LiteSpeed that stays down:"
run up down down down down down
check "stops the container after the grace period, not at the first sample" 1 "$rc"
check "and says why" "[panelalpha] litespeed has not been running for 6s: [ERROR] litespeed is not running.; stopping the container" \
    "$(tail -n 1 "$W/out")"
check "after three looks two seconds apart" "10 2 2 2" "$(tr '\n' ' ' <"$W/slept" | sed 's/ $//')"

echo "the images:"
for f in Dockerfile-litespeed Dockerfile-openlitespeed; do
    check "$f installs the watch" 1 "$(grep -c '^COPY litespeed/watch /usr/local/bin/panelalpha-lsws-watch$' "$ROOT/dockerfiles/$f")"
    check "$f runs it as the entrypoint's command" 1 "$(grep -c '^CMD \["/usr/local/bin/panelalpha-lsws-watch"\]$' "$ROOT/dockerfiles/$f")"
done
for f in docker-compose.yml-litespeed docker-compose.yml-openlitespeed docker-compose.yml-php-server-litespeed docker-compose.yml-php-server-openlitespeed; do
    check "$f does not replace the command" 0 "$(grep -cE '^ *(command|entrypoint):' "$ROOT/$f" || true)"
done

echo
echo "passed: $PASS, failed: $FAIL"
[ "$FAIL" -eq 0 ]
