#!/bin/bash
#
# A clone of an image made with installer.sh --prepare-image becomes this host's engine on its first boot, once:
# panelalpha-first-boot.service runs this, and this runs installer.sh --first-boot with the whole log readable by root
# alone. Root's SSH logins are held off by seal-image.sh until it ends, whatever the outcome. On every boot after it,
# panelalpha-address.service runs --boot, which follows a changed public address (move-address.sh).
#
# Usage: image-first-boot.sh [--install-units | --boot | --stopped | --open-ssh | --close-ssh]
#
# A provider passes its choices for this server in /etc/panelalpha/first-boot.env, KEY=VALUE lines its user-data
# writes (cloud-init write_files). It is read, never sourced, and removed once the first boot has worked:
#
#   PANELALPHA_PANEL_URL     the panel's URL, so the setup wizard is at <URL>/setup/<token>
#   PANELALPHA_SETUP_TOKEN   the setup wizard's token (16-128 of A-Z a-z 0-9 _ -), so the provider knows the link
#   PANELALPHA_DOMAIN        the name the engine's API is handed out under
#   PANELALPHA_HUB_CODE      connect the panel to PanelAlpha Connect instead of a setup wizard
#   PANELALPHA_LICENSE_KEY   licence key of a paid edition
#   PANELALPHA_EMAIL         contact and Let's Encrypt email
#   PANELALPHA_UPDATE_ENGINE 1: update the engine to its newest release once set up; 0: do not. Without it, what the
#                            image was built with (installer.sh --prepare-image --update-on-first-boot)
#   PANELALPHA_NOTIFY_URL    https URL that gets first-boot.json in a POST when the first boot ends
#   PANELALPHA_NOTIFY_SECRET signs that POST: X-PanelAlpha-Signature: sha256=<HMAC-SHA256 of the body>

set -uo pipefail

SCRIPTS_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)"
PANELALPHA_DIR="${PANELALPHA_DIR:-/opt/panelalpha}"
ENGINE_DIR="${PANELALPHA_DIR}/shared-hosting"
PREPARED_IMAGE_DIR="${PANELALPHA_PREPARED_IMAGE_DIR:-${PANELALPHA_DIR}/image}"
STATE_DIR="${PANELALPHA_STATE_DIR:-/var/lib/panelalpha}"
STATUS_FILE="${STATE_DIR}/first-boot.status"
RESULT_FILE="${STATE_DIR}/first-boot.json"
FIRST_BOOT_ENV="${PANELALPHA_FIRST_BOOT_ENV:-/etc/panelalpha/first-boot.env}"
UPDATE_LOGS_DIR="${PANELALPHA_ENGINE_UPDATE_LOGS:-${PANELALPHA_DIR}/log/engine-updates}"
UPDATE_TIMEOUT="${PANELALPHA_FIRST_BOOT_UPDATE_TIMEOUT:-3600}"
LOG_FILE="${PANELALPHA_FIRST_BOOT_LOG:-/var/log/panelalpha/first-boot.log}"
SETUP_FILE="${PANELALPHA_SETUP_FILE:-/root/panelalpha-setup.txt}"
SSHD_CONFIG="${SSHD_CONFIG:-/etc/ssh/sshd_config}"
SYSTEMD_DIR="${SYSTEMD_DIR:-/etc/systemd/system}"
PROFILE_SCRIPT="${PROFILE_SCRIPT:-/etc/profile.d/panelalpha-setup.sh}"
GATE_BEGIN='# BEGIN panelalpha-first-boot'
GATE_END='# END panelalpha-first-boot'
UNITS=(panelalpha-ssh-host-keys.service panelalpha-first-boot.service panelalpha-address.service)

say() {
    printf 'panelalpha first boot: %s\n' "$*"
}

set_status() { # <running|done|failed> [detail]
    mkdir -p "$STATE_DIR"
    printf '%s %s%s\n' "$1" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "${2:+ $2}" >"$STATUS_FILE"
}

reload_sshd() {
    systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || true
}

close_root_ssh() {
    open_root_ssh_config
    cat >>"$SSHD_CONFIG" <<EOF
${GATE_BEGIN}
Match User root
    ForceCommand printf 'PanelAlpha is still setting up this server. Log in again in a few minutes.\\n'
${GATE_END}
EOF
}

open_root_ssh_config() {
    [ -f "$SSHD_CONFIG" ] || return 0
    grep -qxF "$GATE_BEGIN" "$SSHD_CONFIG" || return 1
    sed -i "/^${GATE_BEGIN}\$/,/^${GATE_END}\$/d" "$SSHD_CONFIG"
}

open_root_ssh() {
    open_root_ssh_config && reload_sshd
    return 0
}

# Vultr generates the App Variable setup_token per deploy and shows it on the instance's App Instructions page.
vultr_setup_token() {
    # shellcheck source=/dev/null
    . "${SCRIPTS_DIR}/public-address.sh"
    [ "$(detect_cloud)" = vultr ] || return 0
    curl -sf --connect-timeout 2 --max-time 5 -H 'Metadata-Token: vultr' \
        "http://${METADATA_HOST}/v1/internal/app-setup_token" 2>/dev/null | tr -d '[:space:]'
}

provider_value() { # <key>
    [ -r "$FIRST_BOOT_ENV" ] || return 0
    sed -n "s/^[[:space:]]*\(export[[:space:]]\{1,\}\)\{0,1\}$1=//p" "$FIRST_BOOT_ENV" | tail -n 1 | tr -d '\r' |
        sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}

valid_setup_token() {
    [[ "$1" =~ ^[A-Za-z0-9_-]{16,128}$ ]]
}

valid_panel_url() {
    [[ "$1" =~ ^(https?://)?[A-Za-z0-9.-]+(:[0-9]+)?/?$ ]]
}

setup_token() {
    local token
    token=$(provider_value PANELALPHA_SETUP_TOKEN)
    if [ -n "$token" ] && ! valid_setup_token "$token"; then
        say "PANELALPHA_SETUP_TOKEN in ${FIRST_BOOT_ENV} is not 16-128 of A-Z a-z 0-9 _ -: a token is made here instead" >&2
        token=''
    fi
    [ -n "$token" ] || token=$(vultr_setup_token)
    printf '%s' "$token"
}

provider_args() {
    local token url value
    url=$(provider_value PANELALPHA_PANEL_URL)
    if [ -n "$url" ] && valid_panel_url "$url"; then
        FIRST_BOOT_ARGS+=(--panel-url "$url")
    elif [ -n "$url" ]; then
        say "PANELALPHA_PANEL_URL in ${FIRST_BOOT_ENV} is not a URL of a host: the panel takes this server's address" >&2
    fi
    token=$(setup_token)
    [ -z "$token" ] || FIRST_BOOT_ARGS+=("--env-var=PANELALPHA_SETUP_TOKEN=${token}")
    value=$(provider_value PANELALPHA_DOMAIN)
    [ -z "$value" ] || FIRST_BOOT_ARGS+=(--domain "$value")
    value=$(provider_value PANELALPHA_HUB_CODE)
    [ -z "$value" ] || FIRST_BOOT_ARGS+=(--hub-code "$value")
    value=$(provider_value PANELALPHA_LICENSE_KEY)
    [ -z "$value" ] || FIRST_BOOT_ARGS+=(--key "$value")
    value=$(provider_value PANELALPHA_EMAIL)
    [ -z "$value" ] || FIRST_BOOT_ARGS+=(--email "$value" --cert-email "$value")
    return 0
}

# Read before the installer runs: a first boot that worked removes the image's marker.
update_wanted() {
    case "$(provider_value PANELALPHA_UPDATE_ENGINE)" in
    1 | yes | true) return 0 ;;
    0 | no | false) return 1 ;;
    esac
    [ "$(sed -n 's/^UPDATE_ON_FIRST_BOOT=//p' "${PREPARED_IMAGE_DIR}/prepared.env" 2>/dev/null | tail -n 1)" = 1 ]
}

update_value() { # <file under the latest run>
    tr -d '\r\n' <"${UPDATE_LOGS_DIR}/latest/$1" 2>/dev/null
}

# The update, in the result a provider is sent: what it did, and the engine version it left running.
record_update() { # <result> <reason>
    [ -s "$RESULT_FILE" ] || return 0
    local merged
    merged=$(jq --arg result "$1" --arg reason "$2" --arg from "$(update_value from_version)" \
        --arg to "$(update_value to_version)" --arg exit_code "$(update_value exit_code)" \
        '.engine_update = {result: $result, from_version: $from, to_version: $to,
            exit_code: ($exit_code | tonumber? // null)} + (if $reason != "" then {reason: $reason} else {} end)
         | if $result == "updated" and $to != "" then .engine_version = $to else . end' "$RESULT_FILE") &&
        (umask 077 && printf '%s\n' "$merged" >"$RESULT_FILE")
}

# The engine's own updater, as the panel's Update button starts it: detached, its outcome in engine-updates/latest.
# The first boot waits for it, so root logs in and the provider hears once the engine has settled.
update_engine() {
    local waited=0 result
    say "updating the engine to its newest release"
    if ! docker compose -f "${ENGINE_DIR}/docker-compose.yml" exec -T core php artisan system:update --force \
        </dev/null >>"$LOG_FILE" 2>&1; then
        say "could not start the engine update; ${LOG_FILE} says why"
        record_update failed "the updater did not start"
        return 0
    fi
    while [ ! -s "${UPDATE_LOGS_DIR}/latest/exit_code" ]; do
        if [ "$waited" -ge "$UPDATE_TIMEOUT" ]; then
            say "the engine update still runs after ${UPDATE_TIMEOUT}s; pae system:update --status says how it ends"
            record_update running "still running after ${UPDATE_TIMEOUT}s"
            return 0
        fi
        sleep 10
        waited=$((waited + 10))
    done
    result=$(update_value result)
    [ -n "$result" ] || { [ "$(update_value exit_code)" = 0 ] && result=updated || result=failed; }
    say "engine update: ${result} ($(update_value from_version) -> $(update_value to_version))"
    record_update "$result" "$(update_value reason)"
}

write_failed_result() { # <exit code>
    (umask 077 && printf '{"status":"failed","exit_code":%s,"log":"%s"}\n' "$1" "$LOG_FILE" >"$RESULT_FILE")
}

# The provider learns the server is ready, and its links, without logging in.
notify_provider() {
    local url secret signature=()
    url=$(provider_value PANELALPHA_NOTIFY_URL)
    [ -n "$url" ] && [ -r "$RESULT_FILE" ] || return 0
    case "$url" in
    https://*) ;;
    *)
        say "PANELALPHA_NOTIFY_URL must be https: not sent"
        return 0
        ;;
    esac
    secret=$(provider_value PANELALPHA_NOTIFY_SECRET)
    if [ -n "$secret" ]; then
        signature=(-H "X-PanelAlpha-Signature: sha256=$(openssl dgst -sha256 -hmac "$secret" -r <"$RESULT_FILE" | cut -d' ' -f1)")
    fi
    if curl --proto '=https' -sf --retry 5 --retry-all-errors --max-time 20 -X POST \
        -H 'Content-Type: application/json' "${signature[@]}" --data-binary "@${RESULT_FILE}" "$url" >/dev/null 2>&1; then
        say "told ${url%%\?*} the first boot ended"
    else
        say "could not reach ${url%%\?*}; ${RESULT_FILE} holds what it would have got"
    fi
}

run_first_boot() {
    local ec=0
    local update=0
    FIRST_BOOT_ARGS=(--first-boot)
    ! update_wanted || update=1
    set_status running
    say "setting up this server; root's SSH logins wait until it is done. Log: ${LOG_FILE}"
    rm -f "$RESULT_FILE"
    provider_args
    mkdir -p "$(dirname "$LOG_FILE")"
    chmod 700 "$(dirname "$LOG_FILE")"
    (umask 077 && : >>"$LOG_FILE")
    bash "${ENGINE_DIR}/scripts/installer.sh" "${FIRST_BOOT_ARGS[@]}" </dev/null >>"$LOG_FILE" 2>&1 || ec=$?
    if [ "$ec" = 0 ]; then
        [ "$update" = 0 ] || update_engine
        set_status 'done'
        say "done: ${SETUP_FILE} says where the panel is and how to finish its setup"
    else
        set_status failed "exit ${ec}"
        [ -s "$RESULT_FILE" ] || write_failed_result "$ec"
        say "failed (exit ${ec}); ${LOG_FILE} says why"
    fi
    notify_provider
    [ "$ec" != 0 ] || rm -f "$FIRST_BOOT_ENV"
    open_root_ssh
    return "$ec"
}

# However the unit ends: a run killed by its timeout or a stop says so, and root's SSH opens.
stopped() {
    [ "$(cut -d' ' -f1 "$STATUS_FILE" 2>/dev/null)" != running ] || set_status failed "stopped before it finished"
    open_root_ssh
}

# Every boot after the first: the address may have changed (EC2 with no Elastic IP).
boot() {
    [ ! -f "${PREPARED_IMAGE_DIR}/prepared.env" ] || return 0
    open_root_ssh
    bash "${ENGINE_DIR}/scripts/move-address.sh" --if-changed
}

write_units() {
    cat >"${SYSTEMD_DIR}/panelalpha-ssh-host-keys.service" <<'EOF'
[Unit]
Description=PanelAlpha: SSH host keys for a clone of a prepared image
Before=ssh.service sshd.service
ConditionPathExistsGlob=!/etc/ssh/ssh_host_*_key

[Service]
Type=oneshot
ExecStart=/usr/bin/ssh-keygen -A

[Install]
WantedBy=multi-user.target
EOF
    cat >"${SYSTEMD_DIR}/panelalpha-first-boot.service" <<EOF
[Unit]
Description=PanelAlpha: set up this clone of a prepared image
Wants=network-online.target
Requires=docker.service
After=network-online.target docker.service cloud-config.service panelalpha-ssh-host-keys.service
ConditionPathExists=${PREPARED_IMAGE_DIR}/prepared.env

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=/bin/bash ${ENGINE_DIR}/scripts/image-first-boot.sh
ExecStopPost=/bin/bash ${ENGINE_DIR}/scripts/image-first-boot.sh --stopped
TimeoutStartSec=120min
StandardOutput=journal+console

[Install]
WantedBy=multi-user.target
EOF
    cat >"${SYSTEMD_DIR}/panelalpha-address.service" <<EOF
[Unit]
Description=PanelAlpha: follow a changed public address
Wants=network-online.target
After=network-online.target docker.service panelalpha-first-boot.service
ConditionPathExists=!${PREPARED_IMAGE_DIR}/prepared.env
ConditionPathExists=${ENGINE_DIR}/docker-compose.yml

[Service]
Type=oneshot
ExecStart=/bin/bash ${ENGINE_DIR}/scripts/image-first-boot.sh --boot
TimeoutStartSec=20min

[Install]
WantedBy=multi-user.target
EOF
}

# Shown to root at login only: the setup link is a secret until the first admin exists.
write_profile_script() {
    cat >"$PROFILE_SCRIPT" <<EOF
[ "\$(id -u)" = 0 ] || return 0
case \$- in *i*) ;; *) return 0 ;; esac
case "\$(cut -d' ' -f1 ${STATUS_FILE} 2>/dev/null)" in
running) echo "PanelAlpha is still setting up this server: tail -f ${LOG_FILE}" ;;
failed) echo "PanelAlpha's setup of this server failed: ${LOG_FILE} says why" ;;
esac
[ -r ${SETUP_FILE} ] && cat ${SETUP_FILE} && echo
EOF
    chmod 644 "$PROFILE_SCRIPT"
}

install_units() {
    write_units
    write_profile_script
    systemctl daemon-reload
    systemctl enable "${UNITS[@]}" >/dev/null 2>&1
}

main() {
    [ "$(id -u)" = 0 ] || {
        echo "image-first-boot.sh: run as root" >&2
        return 1
    }
    case "${1:-}" in
    '') run_first_boot ;;
    --install-units) install_units ;;
    --boot) boot ;;
    --stopped) stopped ;;
    --open-ssh) open_root_ssh ;;
    --close-ssh) close_root_ssh ;;
    *)
        echo "image-first-boot.sh: unknown option $1" >&2
        return 2
        ;;
    esac
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    main "$@"
fi
