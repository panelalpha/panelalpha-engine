#!/bin/bash
#
# panel-edition-switch.sh against a stubbed Docker (the panel's project and the
# Docker inside it), ss, curl and installer: a switch that works keeps the new
# image; one whose panel does not come up puts the data snapshot, the previous
# image and the routing settings back; old snapshots are pruned to the last 3.
#
#   bash tests/scripts/panel-edition-switch.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"
ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT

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

RUN_ID=20261214-120000-abcdef
COMMUNITY=ghcr.io/panelalpha/single-server-community:v2.1.0
PRO=ghcr.io/panelalpha/single-server-pro:v2.1.0
PUBLIC_IP=$(tn_host PUBLIC_2 18)
LAN_IP=$(tn_host PRIVATE 5)
URL_IP=$(tn_host PUBLIC 7)
OTHER_IP=$(tn_host PUBLIC 9)

# A fresh host: a Community panel serving its data, a switch that ends with
# <installer exit> and the panel answering <http code>.
setup() { # <running image> <installer exit> <http code after the switch> [rollback installer exit]
    W="$ROOT/case$((++CASES))"
    mkdir -p "$W/engine/scripts" "$W/bin" "$W/state" "$W/data/sub" "$W/runs" "$W/snapshots"
    cp "$SCRIPT_DIR/panel-edition-switch.sh" "$W/engine/scripts/"
    printf '%s\n' "$1" >"$W/state/image"
    echo 1 >"$W/state/running"
    echo cid1 >"$W/state/ids"
    echo 200 >"$W/state/http"
    echo "$2" >"$W/state/switch_exit"
    echo "$3" >"$W/state/switch_http"
    echo "${4:-0}" >"$W/state/rollback_exit"
    echo 'deploy output' >"$W/state/switch_output"
    echo https://panel.test >"$W/state/url"
    # The front's listeners as ss shows them, and the addresses (or "direct" for the URL itself) that answer.
    echo "$TN_ANY:443" >"$W/state/listen"
    echo "$TN_LOOPBACK" >"$W/state/answers"
    echo community >"$W/data/db.sqlite"
    echo wal >"$W/data/.db.sqlite-wal"
    echo kept >"$W/data/sub/file"
    printf 'APP_KEY=x\nAPP_LITE_PROXY_ENABLED=1\nAPP_LITE_AA_PORT=\n' >"$W/engine/.env-core"
    : >"$W/engine/docker-compose.yml"

    cat >"$W/bin/docker" <<DOCKER
#!/bin/bash
echo "\$*" >>"$W/docker.log"
[ "\$1" = exec ] || exit 0
shift
[ "\$1" = -i ] && shift
shift
if [ "\$1" = docker ]; then
    case "\$2" in
    ps)
        if [ "\$3" = -aq ] || [ "\$(cat "$W/state/running")" = 1 ]; then cat "$W/state/ids"; fi ;;
    inspect)
        case "\$4" in
        *Config.Image*) cat "$W/state/image" ;;
        *Mounts*) echo "$W/data" ;;
        *Config.Env*) printf 'APP_URL=%s\r\nAPP_ENV=production\r\n' "\$(cat "$W/state/url")" ;;
        esac ;;
    stop) echo 0 >"$W/state/running" ;;
    start)
        echo 1 >"$W/state/running"
        # A started panel migrates whatever data it finds.
        [ -d "$W/data" ] && cat "$W/state/image" >>"$W/data/.started" ;;
    esac
    exit 0
fi
exec "\$@"
DOCKER

    cat >"$W/bin/ss" <<SS
#!/bin/bash
while IFS= read -r l; do [ -n "\$l" ] && echo "LISTEN 0      511    \$l      $TN_ANY:*"; done <"$W/state/listen"
SS

    cat >"$W/bin/curl" <<CURL
#!/bin/bash
echo "\$*" >>"$W/curl.log"
target=direct
while [ "\$#" -gt 0 ]; do
    if [ "\$1" = --connect-to ]; then target="\${2#::}"; target="\${target%:}"; fi
    shift
done
if grep -qxF -- "\$target" "$W/state/answers"; then cat "$W/state/http"; else echo 000; fi
CURL

    cat >"$W/engine/scripts/installer.sh" <<INSTALLER
#!/bin/bash
echo "\$*" >>"$W/installer.calls"
image='' tag=''
while [ "\$#" -gt 0 ]; do
    case "\$1" in
    --edition) image="ghcr.io/panelalpha/\$2"; shift 2 ;;
    --image) image="\$2"; shift 2 ;;
    --image-tag) tag="\$2"; shift 2 ;;
    *) shift ;;
    esac
done
echo "installer \$image:\$tag" >>"$W/docker.log"
if [ "\$(wc -l <"$W/installer.calls")" = 1 ]; then
    ec=\$(cat "$W/state/switch_exit")
    [ "\$ec" = 101 ] && exit 101
    echo paid >"$W/data/db.sqlite"
    echo new >"$W/data/migrated"
    sed -i 's/^APP_LITE_AA_PORT=.*/APP_LITE_AA_PORT=8443/' "$W/engine/.env-core"
    [ -e "$W/state/deploy_put_back" ] || echo "\$image:\$tag" >"$W/state/image"
    cat "$W/state/switch_http" >"$W/state/http"
    cat "$W/state/switch_output"
    exit "\$ec"
fi
echo "\$image:\$tag" >"$W/state/image"
echo 200 >"$W/state/http"
exit "\$(cat "$W/state/rollback_exit")"
INSTALLER
    chmod +x "$W/bin/docker" "$W/bin/ss" "$W/bin/curl" "$W/engine/scripts/installer.sh"
}

switch() { # [args...]
    PATH="$W/bin:$PATH" PANEL_EDITION_RUNS_DIR="$W/runs" PANEL_EDITION_SNAPSHOTS_DIR="$W/snapshots" \
        PANEL_EDITION_HTTP_WAIT_SECONDS=0 PANEL_EDITION_HTTP_STEP_SECONDS=0 \
        bash "$W/engine/scripts/panel-edition-switch.sh" "$@" >"$W/out" 2>&1
}

field() { # <name>
    cat "$W/runs/$RUN_ID/$1" 2>/dev/null
}

CASES=0

echo "a switch that works"
setup "$COMMUNITY" 0 200
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "exits 0" "0" "$?"
check "status" "succeeded" "$(field status)"
check "edition" "single-server-pro" "$(field edition)"
check "image" "$PRO" "$(field image)"
check "run id" "$RUN_ID" "$(field run_id)"
check "previous image" "$COMMUNITY" "$(field previous_image)"
check "started and finished" "yes" "$([[ $(field started_at) =~ ^[0-9]+$ && $(field finished_at) =~ ^[0-9]+$ ]] && echo yes || echo no)"
check "no reason" "" "$(field reason)"
check "latest points at the run" "$W/runs/$RUN_ID" "$(readlink "$W/runs/latest")"
check "the installer deploys the edition with the same tag, non-interactive" \
    "--edition single-server-pro --image-tag v2.1.0 --allow-edition-change --deploy-only --panel-project panel --no-tui" \
    "$(cat "$W/installer.calls")"
check "the panel runs the new image" "$PRO" "$(cat "$W/state/image")"
check "the data stays migrated" "paid" "$(cat "$W/data/db.sqlite")"
check "the snapshot holds the data from before" "community" "$(tar -xOf "$W/snapshots/$RUN_ID/data.tar" ./db.sqlite)"
check "  with its journal" "wal" "$(tar -xOf "$W/snapshots/$RUN_ID/data.tar" ./.db.sqlite-wal)"
check "the snapshot is taken with the panel stopped" "stop cid1|tar -C $W/data -cf - .|start cid1" \
    "$(sed -n 's/^exec panel \(docker \)\{0,1\}\(stop cid1\|tar .*\|start cid1\)$/\2/p' "$W/docker.log" | paste -sd'|')"
check "the panel is checked at its own address on this host" "1" "$(grep -c -- "--connect-to ::$TN_LOOPBACK: https://panel.test/" "$W/curl.log")"
check "the routing settings are left to the installer" "APP_LITE_AA_PORT=8443" "$(grep '^APP_LITE_AA_PORT=' "$W/engine/.env-core")"

echo "a panel that does not answer after the switch is rolled back"
setup "$COMMUNITY" 0 500
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "rolled_back" "$(field status)"
check "the reason names the answer" "the panel at https://panel.test answers HTTP 500, not 200" "$(field reason)"
check "the previous edition is deployed again" \
    "--edition single-server-community --image-tag v2.1.0 --reinstall --allow-edition-change --deploy-only --panel-project panel --no-tui" \
    "$(sed -n 2p "$W/installer.calls")"
check "the panel runs the previous image" "$COMMUNITY" "$(cat "$W/state/image")"
check "the data is the snapshot's" "community" "$(cat "$W/data/db.sqlite")"
check "  with its journal" "wal" "$(cat "$W/data/.db.sqlite-wal")"
check "  and its folders" "kept" "$(cat "$W/data/sub/file")"
check "  and nothing the new image wrote" "no" "$([ -e "$W/data/migrated" ] && echo yes || echo no)"
check "the data is put back with the panel stopped" "1" "$(grep -n '' "$W/docker.log" | awk -F: '/docker stop cid1$/ {s=$1} /exec -i panel sh -c/ {if (s && s < $1) print 1; exit}')"
check "the Admin Area port setting is put back" "APP_LITE_AA_PORT=" "$(grep '^APP_LITE_AA_PORT=' "$W/engine/.env-core")"
check "  and the rest of .env-core kept" "APP_KEY=x" "$(grep '^APP_KEY=' "$W/engine/.env-core")"
check "  core restarted to read it" "1" "$(grep -c "^compose -f $W/engine/docker-compose.yml restart core$" "$W/docker.log")"
check "  and the domains rebuilt" "1" "$(grep -c 'exec -T core php artisan system:domain:rebuild$' "$W/docker.log")"
check "the snapshot is kept" "yes" "$([ -s "$W/snapshots/$RUN_ID/data.tar" ] && echo yes || echo no)"
check "no panel is started on the restored data before the previous image is deployed" "no" \
    "$([ -e "$W/data/.started" ] && echo yes || echo no)"
check "  nothing is started between the restore and the redeploy" "" \
    "$(sed -n "/^exec -i panel sh -c/,/^installer /p" "$W/docker.log" | grep -E '^exec panel docker start ')"
check "  the new edition's container is removed" "1" "$(grep -c '^exec panel docker rm -f cid1$' "$W/docker.log")"

echo "a deploy that fails is rolled back to the image it replaced"
setup ghcr.io/panelalpha/panel:v2.1.0 1 200
switch --run-id "$RUN_ID" --project panel --edition single-server-business --image-tag v2.1.0
check "status" "rolled_back" "$(field status)"
check "the reason names the installer" "the installer could not deploy ghcr.io/panelalpha/single-server-business:v2.1.0 (exit 1: deploy output)" "$(field reason)"
check "an image of no edition is deployed again by its reference" \
    "--image ghcr.io/panelalpha/panel --image-tag v2.1.0 --reinstall --allow-edition-change --deploy-only --panel-project panel --no-tui" \
    "$(sed -n 2p "$W/installer.calls")"
check "the data is the snapshot's" "community" "$(cat "$W/data/db.sqlite")"
check "no panel is started on the restored data" "no" "$([ -e "$W/data/.started" ] && echo yes || echo no)"

echo "a failed deploy the engine already put back on the previous image"
setup "$COMMUNITY" 1 200
touch "$W/state/deploy_put_back"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "rolled_back" "$(field status)"
check "its container is stopped for the restore" "1" "$(sed -n '/^installer /,$p' "$W/docker.log" | grep -c '^exec panel docker stop cid1$')"
check "  not removed" "0" "$(grep -c 'docker rm' "$W/docker.log")"
check "  and not started again before the redeploy" "no" "$([ -e "$W/data/.started" ] && echo yes || echo no)"

echo "the reason is plain text"
setup "$COMMUNITY" 1 200
printf '>>> \033[31mDeploy of the panel failed (exit code 1)\033[39m\r\n' >"$W/state/switch_output"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "no terminal escapes or control characters" \
    "the installer could not deploy $PRO (exit 1: >>> Deploy of the panel failed (exit code 1))" "$(field reason)"
check "  none at all in the record" "0" "$(LC_ALL=C grep -c $'[\x01-\x08\x0b-\x1f\x7f]' "$W/runs/$RUN_ID/reason")"

echo "a front bound to the public address only"
setup "$COMMUNITY" 0 200
printf '%s\n' "$PUBLIC_IP:443" "$PUBLIC_IP:80" "$TN_RESOLVED_STUB%lo:53" "$TN_ANY:22" >"$W/state/listen"
echo "$PUBLIC_IP" >"$W/state/answers"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "succeeded" "$(field status)"
check "the panel is asked where the front listens" "1" "$(grep -c -- "--connect-to ::$PUBLIC_IP: https://panel.test/" "$W/curl.log")"
check "  not at an address it does not listen on" "0" "$(grep -c -- "--connect-to ::$TN_LOOPBACK:\|--connect-to ::$TN_RESOLVED_STUB" "$W/curl.log")"

echo "a rollback on a front bound to the public address only"
setup "$COMMUNITY" 0 500
echo "$PUBLIC_IP:443" >"$W/state/listen"
echo "$PUBLIC_IP" >"$W/state/answers"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "rolled_back" "$(field status)"
check "the reason is the new image's answer" "the panel at https://panel.test answers HTTP 500, not 200" "$(field reason)"

echo "an edge webserver that answers the panel's URL only"
setup "$COMMUNITY" 0 200
echo "$LAN_IP:443" >"$W/state/listen"
echo direct >"$W/state/answers"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "succeeded" "$(field status)"
check "the listener is asked first, then the URL itself" \
    "-sk -o /dev/null -w %{http_code} --max-time 10 --connect-to ::$LAN_IP: https://panel.test/|-sk -o /dev/null -w %{http_code} --max-time 10 https://panel.test/" \
    "$(paste -sd'|' "$W/curl.log")"

echo "a front on every IPv6 address"
setup "$COMMUNITY" 0 200
echo '[::]:443' >"$W/state/listen"
echo '[::1]' >"$W/state/answers"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "succeeded" "$(field status)"

echo "no listener to read"
setup "$COMMUNITY" 0 200
: >"$W/state/listen"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "succeeded" "$(field status)"
check "the panel is asked at the loopback address" "1" "$(grep -c -- "--connect-to ::$TN_LOOPBACK: https://panel.test/" "$W/curl.log")"

echo "a panel URL with its own port"
setup "$COMMUNITY" 0 200
echo "https://$URL_IP:2443" >"$W/state/url"
printf '%s\n' "$OTHER_IP:443" "$URL_IP:2443" >"$W/state/listen"
echo "$URL_IP" >"$W/state/answers"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "succeeded" "$(field status)"
check "only the listener of that port is asked" "0" "$(grep -cF -- "$OTHER_IP" "$W/curl.log")"

echo "a rollback that fails too"
setup "$COMMUNITY" 0 500 1
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "failed" "$(field status)"
check "the reason says both, and where the snapshot is" \
    "the panel at https://panel.test answers HTTP 500, not 200; deploying $COMMUNITY again failed too (installer exit 1); the data snapshot is in $W/snapshots/$RUN_ID" \
    "$(field reason)"
check "the routing settings are still put back" "APP_LITE_AA_PORT=" "$(grep '^APP_LITE_AA_PORT=' "$W/engine/.env-core")"

echo "another installation running"
setup "$COMMUNITY" 101 200
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "failed" "$(field status)"
check "reason" "another PanelAlpha installation is running on this host; nothing was changed" "$(field reason)"
check "no rollback" "1" "$(wc -l <"$W/installer.calls" | tr -d ' ')"
check "the panel keeps running its image" "$COMMUNITY" "$(cat "$W/state/image")"

echo "two containers of a redeploy"
setup "$COMMUNITY" 0 200
printf 'cid1\ncid2\n' >"$W/state/ids"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "both are stopped for the snapshot and started again" "stop cid1|stop cid2|tar -C $W/data -cf - .|start cid1|start cid2" \
    "$(sed -n 's/^exec panel \(docker \)\{0,1\}\(stop cid[12]\|tar .*\|start cid[12]\)$/\2/p' "$W/docker.log" | paste -sd'|')"

echo "snapshots"
setup "$COMMUNITY" 0 200
for old in 20261201-000000-000001 20261202-000000-000002 20261203-000000-000003 20261204-000000-000004; do
    mkdir -p "$W/snapshots/$old"
    echo x >"$W/snapshots/$old/data.tar"
done
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "only the last 3 are kept, this run's among them" \
    "20261203-000000-000003 20261204-000000-000004 $RUN_ID" \
    "$(cd "$W/snapshots" && ls -1d -- */ | tr -d / | sort | paste -sd' ')"
check "readable by root only" "700" "$(stat -c %a "$W/snapshots/$RUN_ID")"

echo "a snapshot that cannot be taken changes nothing"
setup "$COMMUNITY" 0 200
rm -rf "$W/data"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "failed" "$(field status)"
check "reason" "could not save a snapshot of the panel data; nothing was changed" "$(field reason)"
check "the installer is not run" "no" "$([ -e "$W/installer.calls" ] && echo yes || echo no)"
check "the panel is started again" "1" "$(cat "$W/state/running")"

echo "the same image"
setup "$PRO" 0 200
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
check "status" "failed" "$(field status)"
check "reason" "the panel already runs $PRO" "$(field reason)"
check "nothing is stopped" "0" "$(grep -c 'stop' "$W/docker.log")"

echo "one switch at a time"
setup "$COMMUNITY" 0 200
exec 8>>"$W/runs/.lock"
flock -n 8
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag v2.1.0
exec 8>&-
check "status" "failed" "$(field status)"
check "reason" "another panel edition switch is running" "$(field reason)"
check "the panel is not touched" "no" "$([ -e "$W/docker.log" ] && echo yes || echo no)"

echo "arguments"
setup "$COMMUNITY" 0 200
switch --run-id "$RUN_ID" --project panel --edition multi-server-business --image-tag v2.1.0
check "a Multi Server edition is refused" "2" "$?"
switch --run-id "$RUN_ID" --project panel --edition single-server-pro --image-tag 'v1;id'
check "a tag that is no tag is refused" "2" "$?"
switch --run-id ../x --project panel --edition single-server-pro --image-tag v2.1.0
check "a run id that is a path is refused" "2" "$?"
check "  and nothing runs" "no" "$([ -e "$W/docker.log" ] && echo yes || echo no)"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]]
