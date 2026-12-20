#!/bin/bash
#
# image-first-boot.sh: the root SSH gate seal-image.sh closes and the first boot opens whatever its outcome, the
# units it installs, the installer run with Vultr's setup token or a provider's first-boot.env, the result a provider
# is sent, and the later boots that follow the address.
#
#   bash tests/scripts/image-first-boot.test.sh

set -uo pipefail

SCRIPT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)/image-first-boot.sh"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

export PANELALPHA_DIR="$W/opt"
export PANELALPHA_STATE_DIR="$W/state"
export PANELALPHA_FIRST_BOOT_LOG="$W/log/panelalpha/first-boot.log"
export PANELALPHA_SETUP_FILE="$W/setup.txt"
export SSHD_CONFIG="$W/sshd_config"
export SYSTEMD_DIR="$W/systemd"
export PROFILE_SCRIPT="$W/profile.sh"
export PANELALPHA_CLOUD=none
export PANELALPHA_FIRST_BOOT_ENV="$W/etc/first-boot.env"
export PANELALPHA_ENGINE_UPDATE_LOGS="$W/engine-updates"
mkdir -p "$SYSTEMD_DIR" "$PANELALPHA_DIR/shared-hosting/scripts" "$PANELALPHA_DIR/image"

# shellcheck source=/dev/null
source "$SCRIPT"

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

systemctl() {
    printf '%s\n' "$*" >>"$W/systemctl.log"
}

curl() {
    case "$*" in
    *"Metadata-Token: vultr"*"/v1/internal/app-setup_token") printf 'vultrT0ken\n' ;;
    *"-X POST"*) printf '%s\n' "$*" >"$W/notify.args" ;;
    *) return 22 ;;
    esac
}

cat >"$PANELALPHA_DIR/shared-hosting/scripts/installer.sh" <<EOF
printf '%s\n' "\$*" >"$W/installer.args"
echo "installer output"
[ -z "\${RESULT_JSON:-}" ] || printf '%s\n' "\$RESULT_JSON" >"$PANELALPHA_STATE_DIR/first-boot.json"
[ "\${INSTALLER_EXIT:-0}" != 0 ] || rm -f "$PANELALPHA_DIR/image/prepared.env"
exit "\${INSTALLER_EXIT:-0}"
EOF

# The engine's updater as core starts it: a run under engine-updates/latest that ends with UPDATER_RESULT.
docker() {
    printf '%s\n' "$*" >>"$W/docker.log"
    [ "${UPDATER_START:-0}" = 0 ] || return 1
    local run="$PANELALPHA_ENGINE_UPDATE_LOGS/run1"
    mkdir -p "$run" && ln -sfn "$run" "$PANELALPHA_ENGINE_UPDATE_LOGS/latest"
    printf '2.5.4' >"$run/from_version"
    printf '2.5.5' >"$run/to_version"
    printf '%s' "${UPDATER_RESULT:-updated}" >"$run/result"
    [ "${UPDATER_RESULT:-updated}" = never ] || echo "${UPDATER_EXIT:-0}" >"$run/exit_code"
}
sleep() { :; }
update_runs() { cat "$W/docker.log" 2>/dev/null | grep -c 'system:update --force'; }
reset_update() { rm -rf "$W/docker.log" "$PANELALPHA_ENGINE_UPDATE_LOGS"; }
cat >"$PANELALPHA_DIR/shared-hosting/scripts/move-address.sh" <<EOF
printf '%s\n' "\$*" >"$W/move.args"
EOF

ORIGINAL=$'Port 22\nPermitRootLogin prohibit-password'
reset_sshd() { printf '%s\n' "$ORIGINAL" >"$SSHD_CONFIG"; rm -f "$W/systemctl.log"; }
gates() { grep -c '^# BEGIN panelalpha-first-boot$' "$SSHD_CONFIG"; }

echo "SSH gate"
reset_sshd
close_root_ssh
check "closing adds one Match User root block" "1" "$(gates)"
check "  with a ForceCommand that says why" "1" "$(grep -c 'ForceCommand printf .PanelAlpha is still setting up this server. Log in again in a few minutes.\\n.' "$SSHD_CONFIG")"
close_root_ssh
check "closing twice still leaves one" "1" "$(gates)"
open_root_ssh
check "opening removes it and keeps the rest" "$ORIGINAL" "$(cat "$SSHD_CONFIG")"
check "  and reloads sshd" "reload ssh" "$(cat "$W/systemctl.log")"
rm -f "$W/systemctl.log"
open_root_ssh
check "opening an open config reloads nothing" "" "$(cat "$W/systemctl.log" 2>/dev/null)"

echo "units"
install_units
for unit in "${UNITS[@]}"; do
    check "$unit written" "yes" "$([ -s "$SYSTEMD_DIR/$unit" ] && echo yes)"
done
check "all three enabled" "enable ${UNITS[*]}" "$(grep '^enable' "$W/systemctl.log")"
check "first boot runs only while the image's marker exists" \
    "ConditionPathExists=$PANELALPHA_DIR/image/prepared.env" \
    "$(grep '^ConditionPathExists' "$SYSTEMD_DIR/panelalpha-first-boot.service")"
check "  and opens SSH however it stops" \
    "ExecStopPost=/bin/bash $PANELALPHA_DIR/shared-hosting/scripts/image-first-boot.sh --stopped" \
    "$(grep '^ExecStopPost' "$SYSTEMD_DIR/panelalpha-first-boot.service")"
check "  after cloud-config, not cloud-init.target (cloud-final runs after multi-user)" "0" \
    "$(grep -c 'cloud-init.target\|cloud-final' "$SYSTEMD_DIR/panelalpha-first-boot.service")"
check "the address unit runs only once the marker is gone" "ConditionPathExists=!$PANELALPHA_DIR/image/prepared.env" \
    "$(grep '^ConditionPathExists=!' "$SYSTEMD_DIR/panelalpha-address.service")"
check "host keys made only when there are none" 'ConditionPathExistsGlob=!/etc/ssh/ssh_host_*_key' \
    "$(grep '^ConditionPathExistsGlob' "$SYSTEMD_DIR/panelalpha-ssh-host-keys.service")"

echo "login note"
printf 'Finish setup: https://panel/setup/s3cret\n' >"$PANELALPHA_SETUP_FILE"
set_status running
interactive_note() { bash --norc -ic "id() { echo $1; }; . '$PROFILE_SCRIPT'" 2>/dev/null; }
check "root, interactive: the status and the setup file" \
    "PanelAlpha is still setting up this server: tail -f $PANELALPHA_FIRST_BOOT_LOG
Finish setup: https://panel/setup/s3cret" "$(interactive_note 0)"
check "anyone else: nothing" "" "$(interactive_note 1000)"
check "root, not interactive (scp, ssh host cmd): nothing" "" "$(bash -c "id() { echo 0; }; . '$PROFILE_SCRIPT'")"
rm -f "$PANELALPHA_SETUP_FILE"

echo "first boot"
reset_sshd
close_root_ssh
run_first_boot >/dev/null
check "runs the installer with --first-boot" "--first-boot" "$(cat "$W/installer.args")"
check "status done" "done" "$(cut -d' ' -f1 "$PANELALPHA_STATE_DIR/first-boot.status")"
check "SSH open again" "0" "$(gates)"
check "the log is root's alone" "600" "$(stat -c %a "$PANELALPHA_FIRST_BOOT_LOG")"
check "  in a directory only root reads" "700" "$(stat -c %a "$(dirname "$PANELALPHA_FIRST_BOOT_LOG")")"
check "  and holds the installer's output" "installer output" "$(tail -n 1 "$PANELALPHA_FIRST_BOOT_LOG")"

close_root_ssh
INSTALLER_EXIT=3 run_first_boot >/dev/null
check "a failed installer is returned" "3" "$?"
check "  status failed with its exit code" "failed exit 3" \
    "$(awk '{print $1, $3, $4}' "$PANELALPHA_STATE_DIR/first-boot.status")"
check "  and SSH opens anyway" "0" "$(gates)"

PANELALPHA_CLOUD=vultr run_first_boot >/dev/null
check "on Vultr the App Variable's setup token is passed" \
    "--first-boot --env-var=PANELALPHA_SETUP_TOKEN=vultrT0ken" "$(cat "$W/installer.args")"

echo "a provider's first-boot.env"
mkdir -p "$(dirname "$PANELALPHA_FIRST_BOOT_ENV")"
provider_env() { printf '%s\n' "$@" >"$PANELALPHA_FIRST_BOOT_ENV"; }
provider_env 'PANELALPHA_PANEL_URL=https://panel.example.com' \
    "export PANELALPHA_SETUP_TOKEN='abcdefghijklmnop0123'" \
    'PANELALPHA_DOMAIN="engine.example.com"' $'PANELALPHA_EMAIL=ops@example.com\r' \
    '# PANELALPHA_HUB_CODE=commented-out' 'PANELALPHA_LICENSE_KEY=lic-1'
rm -f "$W/notify.args"
run_first_boot >/dev/null
check "its choices become installer flags, quotes, export and CR taken off" \
    "--first-boot --panel-url https://panel.example.com --env-var=PANELALPHA_SETUP_TOKEN=abcdefghijklmnop0123 --domain engine.example.com --key lic-1 --email ops@example.com --cert-email ops@example.com" \
    "$(cat "$W/installer.args")"
check "  and the file goes once the first boot worked" "no" "$([ -e "$PANELALPHA_FIRST_BOOT_ENV" ] && echo yes || echo no)"
check "  with no PANELALPHA_NOTIFY_URL nothing is sent" "no" "$([ -e "$W/notify.args" ] && echo yes || echo no)"

provider_env 'PANELALPHA_SETUP_TOKEN=short' 'PANELALPHA_PANEL_URL=https://x.example/$(reboot)'
PANELALPHA_CLOUD=vultr run_first_boot >/dev/null 2>&1
check "a token that is not one and a URL that is not one are left out (Vultr's token instead)" \
    "--first-boot --env-var=PANELALPHA_SETUP_TOKEN=vultrT0ken" "$(cat "$W/installer.args")"

provider_env 'PANELALPHA_HUB_CODE=HUB-123' 'PANELALPHA_NOTIFY_URL=https://provider.example/ready?id=7' \
    'PANELALPHA_NOTIFY_SECRET=s3cret'
INSTALLER_EXIT=4 run_first_boot >/dev/null
check "a Connect code becomes --hub-code" "--first-boot --hub-code HUB-123" "$(cat "$W/installer.args")"
check "a failed first boot keeps the file for the next try" "yes" "$([ -e "$PANELALPHA_FIRST_BOOT_ENV" ] && echo yes)"
check "  writes a result that says so" '{"status":"failed","exit_code":4,"log":"'"$PANELALPHA_FIRST_BOOT_LOG"'"}' \
    "$(cat "$PANELALPHA_STATE_DIR/first-boot.json")"
expected_signature=$(openssl dgst -sha256 -hmac s3cret -r <"$PANELALPHA_STATE_DIR/first-boot.json" | cut -d' ' -f1)
check "  and POSTs it to the notify URL, signed" "yes" \
    "$(grep -q -- "X-PanelAlpha-Signature: sha256=${expected_signature} --data-binary @$PANELALPHA_STATE_DIR/first-boot.json https://provider.example/ready?id=7" "$W/notify.args" && echo yes)"
check "  the result is root's alone" "600" "$(stat -c %a "$PANELALPHA_STATE_DIR/first-boot.json")"

provider_env 'PANELALPHA_NOTIFY_URL=http://provider.example/ready'
rm -f "$W/notify.args"
run_first_boot >/dev/null
check "a notify URL that is not https gets nothing" "no" "$([ -e "$W/notify.args" ] && echo yes || echo no)"
rm -f "$PANELALPHA_FIRST_BOOT_ENV"

echo "the cloud-init examples in the docs"
EXAMPLES="$(dirname "$SCRIPT")/../docs/02-getting-started/cloud-init"
example_env() { # <example>: the first-boot.env its write_files writes
    awk '/^ *content: \|$/ { body = 1; next } body && /^      / { print substr($0, 7); next } { body = 0 }' "$EXAMPLES/$1"
}
read_keys=$(grep -o 'provider_value PANELALPHA_[A-Z_]*' "$SCRIPT" | cut -d' ' -f2 | sort -u)
unknown=''
for example in "$EXAMPLES"/*.yaml; do
    [ "$(head -n 1 "$example")" = '#cloud-config' ] || unknown+=" $(basename "$example"):not-cloud-config"
    for key in $(example_env "$(basename "$example")" | cut -d= -f1); do
        grep -qxF -- "$key" <<<"$read_keys" || unknown+=" $(basename "$example"):$key"
    done
done
check "every example is a #cloud-config and names only keys the first boot reads" "" "$unknown"
check "  there are examples to check" "yes" "$([ "$(find "$EXAMPLES" -name '*.yaml' | wc -l)" -ge 8 ] && echo yes)"

example_env provisioning.yaml >"$PANELALPHA_FIRST_BOOT_ENV"
rm -f "$W/notify.args"
run_first_boot >/dev/null 2>&1
check "placeholders left in an example are ignored: own address, own token, nothing sent" \
    "--first-boot no" "$(cat "$W/installer.args") $([ -e "$W/notify.args" ] && echo yes || echo no)"

token=$(printf 'a%.0s' {1..48})
example_env provisioning.yaml | sed -e "s|<PANEL_HOST>|panel.customer1.com|" -e "s|<SETUP_TOKEN>|$token|" \
    -e "s|<NOTIFY_URL>|https://billing.example.com/panelalpha/ready?server=1234|" \
    -e "s|<NOTIFY_SECRET>|s3cret|" >"$PANELALPHA_FIRST_BOOT_ENV"
rm -f "$W/notify.args"
RESULT_JSON='{"status":"ready"}' run_first_boot >/dev/null 2>&1
check "provisioning.yaml filled as the docs show: its panel URL and token" \
    "--first-boot --panel-url https://panel.customer1.com --env-var=PANELALPHA_SETUP_TOKEN=$token" "$(cat "$W/installer.args")"
check "  and its notify URL is told" "yes" \
    "$(grep -q -- "https://billing.example.com/panelalpha/ready?server=1234" "$W/notify.args" 2>/dev/null && echo yes)"

example_env update-engine.yaml >"$PANELALPHA_FIRST_BOOT_ENV"
check "update-engine.yaml asks for the update" "yes" "$(update_wanted && echo yes || echo no)"
rm -f "$PANELALPHA_FIRST_BOOT_ENV"

echo "engine update on first boot"
if ! command -v jq >/dev/null; then
    echo "  skip  no jq here (every engine host has it)"
else
    export RESULT_JSON='{"status":"ready","engine_version":"2.5.4"}'
    prepared_with() { printf 'EDITION=x\nUPDATE_ON_FIRST_BOOT=%s\n' "$1" >"$PANELALPHA_DIR/image/prepared.env"; }
    result() { jq -c "$1" "$PANELALPHA_STATE_DIR/first-boot.json"; }

    reset_update; prepared_with 0; rm -f "$PANELALPHA_FIRST_BOOT_ENV"
    run_first_boot >/dev/null
    check "an image built without it, no PANELALPHA_UPDATE_ENGINE: no update" "0" "$(update_runs)"
    check "  and the result says nothing of one" "null" "$(result .engine_update)"

    reset_update; prepared_with 1
    run_first_boot >/dev/null
    check "an image built with --update-on-first-boot: the engine's updater runs once" "1" "$(update_runs)"
    check "  through core, as the panel's Update button runs it" \
        "compose -f $PANELALPHA_DIR/shared-hosting/docker-compose.yml exec -T core php artisan system:update --force" \
        "$(cat "$W/docker.log")"
    check "  the result says what it did, and the version now running" \
        '{"result":"updated","from_version":"2.5.4","to_version":"2.5.5","exit_code":0} "2.5.5"' \
        "$(result .engine_update) $(result .engine_version)"
    check "  and the first boot is done" "done" "$(cut -d' ' -f1 "$PANELALPHA_STATE_DIR/first-boot.status")"

    reset_update; prepared_with 1; provider_env 'PANELALPHA_UPDATE_ENGINE=0'
    run_first_boot >/dev/null
    check "PANELALPHA_UPDATE_ENGINE=0 overrides the image" "0" "$(update_runs)"

    reset_update; prepared_with 0; provider_env 'PANELALPHA_UPDATE_ENGINE=1'
    UPDATER_RESULT=up_to_date run_first_boot >/dev/null
    check "PANELALPHA_UPDATE_ENGINE=1 on an image built without it: the updater runs" "1" "$(update_runs)"
    check "  an engine already newest keeps its version" '"up_to_date" "2.5.4"' \
        "$(result .engine_update.result) $(result .engine_version)"

    reset_update; prepared_with 1; rm -f "$PANELALPHA_FIRST_BOOT_ENV"
    UPDATER_RESULT=failed UPDATER_EXIT=1 run_first_boot >/dev/null
    check "a failed update: the first boot still worked, the result says the update failed" '0 done "failed" 1' \
        "$? $(cut -d' ' -f1 "$PANELALPHA_STATE_DIR/first-boot.status") $(result .engine_update.result) $(result .engine_update.exit_code)"

    reset_update; prepared_with 1
    UPDATER_START=1 run_first_boot >/dev/null
    check "an updater that does not start is reported, not waited for" '"failed" "the updater did not start"' \
        "$(result .engine_update.result) $(result .engine_update.reason)"

    reset_update; prepared_with 1
    UPDATER_RESULT=never UPDATE_TIMEOUT=30 run_first_boot >/dev/null
    check "an update still running at the timeout is reported as running" '"running"' "$(result .engine_update.result)"

    reset_update; prepared_with 1
    INSTALLER_EXIT=5 run_first_boot >/dev/null
    check "a first boot that failed starts no update" "0" "$(update_runs)"
    unset RESULT_JSON
    rm -f "$PANELALPHA_FIRST_BOOT_ENV" "$PANELALPHA_DIR/image/prepared.env"
fi

echo "a run that is stopped"
close_root_ssh
set_status running
stopped
check "a run killed while running is recorded as failed" "failed stopped before it finished" \
    "$(awk '{print $1, $3, $4, $5, $6}' "$PANELALPHA_STATE_DIR/first-boot.status")"
check "  and SSH opens" "0" "$(gates)"
set_status 'done'
stopped
check "a finished run keeps its status" "done" "$(cut -d' ' -f1 "$PANELALPHA_STATE_DIR/first-boot.status")"

echo "later boots"
touch "$PANELALPHA_DIR/image/prepared.env"
boot
check "while the marker exists, no address move" "no" "$([ -f "$W/move.args" ] && echo yes || echo no)"
rm -f "$PANELALPHA_DIR/image/prepared.env"
close_root_ssh
boot
check "after it, the address is followed" "--if-changed" "$(cat "$W/move.args")"
check "  and a gate left by an interrupted first boot is opened" "0" "$(gates)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
