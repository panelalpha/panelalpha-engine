#!/bin/bash
#
# The mail queue on the host: the mail service mounts it, install and update copy it out of a container from before the
# mount, stopped first, and a container that has the mount is left alone.
#
#   bash tests/scripts/keep-mail-queue.test.sh

set -euo pipefail

REPO_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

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

mkdir -p "$W/bin" "$W/queue/input"
echo MARK-1 >"$W/queue/input/1aaaaa-000001-AA-H"
cat >"$W/bin/docker" <<EOF
#!/bin/bash
echo "\$1" >>"$W/calls"
case "\$1" in
ps) cat "$W/container" ;;
inspect) cat "$W/mounts" ;;
cp) [ ! -e "$W/cp-fails" ] && cp -a "$W/queue/." "\${*: -1}" ;;
esac
EOF
chmod +x "$W/bin/docker"

run() { # <engine dir>
    : >"$W/calls"
    PATH="$W/bin:$PATH" bash "$REPO_DIR/scripts/keep-mail-queue.sh" "$1" 2>&1
}
calls() { paste -sd' ' "$W/calls"; }

mail_service=$(awk '/^  mail:$/ { on = 1; next } on && /^  [a-z][a-z-]*:$/ { exit } on' "$REPO_DIR/docker-compose.yml")
check "the mail service mounts the queue" 1 "$(grep -cxF '      - ./data/exim-spool:/var/spool/exim4' <<<"$mail_service")"

: >"$W/container"
: >"$W/mounts"
run "$W/fresh" >/dev/null
check "a fresh install gets the folder" yes "$([ -d "$W/fresh/data/exim-spool" ] && echo yes)"
check "a fresh install has no container to copy from" ps "$(calls)"

echo abc123 >"$W/container"
printf '/var/log/exim4\n' >"$W/mounts"
mkdir -p "$W/old/data/exim-spool/input"
echo delivered >"$W/old/data/exim-spool/input/1bbbbb-000001-BB-H"
out=$(run "$W/old")
check "an older container is stopped before its queue is copied" "ps inspect stop cp" "$(calls)"
check "the waiting message is on the host" MARK-1 "$(cat "$W/old/data/exim-spool/input/1aaaaa-000001-AA-H")"
check "a message an interrupted run left is not sent again" no "$([ -e "$W/old/data/exim-spool/input/1bbbbb-000001-BB-H" ] && echo yes || echo no)"
check "it says how many it kept" "Kept the mail queue: 1 waiting message(s)" "$out"

printf '/var/log/exim4\n/var/spool/exim4\n' >"$W/mounts"
run "$W/old" >/dev/null
check "a container with the mount keeps running" "ps inspect" "$(calls)"
check "its queue is left alone" MARK-1 "$(cat "$W/old/data/exim-spool/input/1aaaaa-000001-AA-H")"

printf '/var/log/exim4\n' >"$W/mounts"
touch "$W/cp-fails"
check "a failed copy is reported" failed "$(run "$W/broken" >/dev/null || echo failed)"
check "and mail runs again" "ps inspect stop cp start" "$(calls)"

install=$(sed -n '/^install_panelalpha_engine() {/,/^}$/p' "$REPO_DIR/scripts/installer.sh")
check "install and update keep the queue right before they start the services" "keep start" \
    "$(grep -oE 'keep-mail-queue\.sh|^    start_engine_stack$' <<<"$install" | sed 's/keep-mail-queue.sh/keep/; s/ *start_engine_stack/start/' | paste -sd' ')"
start=$(sed -n '/^start_stack() {/,/^}$/p' "$REPO_DIR/scripts/bootstrap-from-source.sh")
check "a source bootstrap does too" "keep up" \
    "$(grep -oE 'keep-mail-queue\.sh|docker compose up' <<<"$start" | sed 's/keep-mail-queue.sh/keep/; s/docker compose //' | paste -sd' ')"

echo
echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
