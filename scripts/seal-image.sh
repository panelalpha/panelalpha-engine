#!/bin/bash
#
# Leaves a host made with installer.sh --prepare-image ready to snapshot: everything unique to it is removed, so no
# two clones share a secret, a key, an address or a log. The last step of an image build: once it has run, root's SSH
# logins are held off until a clone's first boot, so nothing may log in after it.
#
# Removed: the engine's secrets and generated config (.env, .env-core, certificates, SFTP host keys, rendered
# webserver and mail config), its databases and logs, Let's Encrypt's state, the host's SSH host keys, every
# authorized_keys, passwords, machine-id, random seed, cloud-init's instance state, logs, shell history and /tmp.
# Kept: the engine's release and images, its registry caches, and the host's packages and settings.
#
# Usage: seal-image.sh [--no-zero-fill] [--no-upgrade]
#   --no-zero-fill  leave free space as it is (virt-sparsify or the platform compacts it)
#   --no-upgrade    install no pending updates first

set -uo pipefail

SCRIPTS_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)"
PANELALPHA_DIR="${PANELALPHA_DIR:-/opt/panelalpha}"
ENGINE_DIR="${PANELALPHA_DIR}/shared-hosting"
HOMES_DIR="${HOMES_DIR:-/home}"
COMPOSE_PROJECT=shared-hosting
KEPT_VOLUMES=(cache-registry-data registry-proxy-data ghcr-proxy-data)
ENGINE_HOST_STATE=(.env .env-core .env-core.pae-backup crt config/sftp/ssh_host_ed25519_key
    config/sftp/ssh_host_ed25519_key.pub config/sftp/ssh_host_rsa_key config/sftp/ssh_host_rsa_key.pub
    config/exim config/pure-ftpd pureftpd webserver-config webserver-logs logs data users awstats-data)
ZERO_FILL=1
UPGRADE=1

say() {
    printf '>>> %s\n' "$*"
}

fail() {
    printf '>>> seal-image.sh: %s\n' "$*" >&2
    exit 1
}

refuse_a_host_with_projects() {
    local dir
    for dir in "${HOMES_DIR}"/*/project; do
        [ -e "$dir" ] || continue
        fail "${dir} is a project: an image holds no projects. Seal a host made with --prepare-image"
    done
}

stop_engine() {
    if [ -f "${ENGINE_DIR}/docker-compose.yml" ]; then
        docker compose -f "${ENGINE_DIR}/docker-compose.yml" down --remove-orphans >/dev/null 2>&1 || true
    fi
    local ids
    ids=$(docker ps -aq 2>/dev/null)
    [ -z "$ids" ] || docker rm -f $ids >/dev/null 2>&1 || fail "could not remove every container"
}

volume_kept() { # <compose volume name>
    local kept
    for kept in "${KEPT_VOLUMES[@]}"; do
        [ "$1" = "$kept" ] && return 0
    done
    return 1
}

remove_engine_volumes() {
    local volume name
    while IFS= read -r volume; do
        [ -n "$volume" ] || continue
        name=$(docker volume inspect --format '{{index .Labels "com.docker.compose.volume"}}' "$volume" 2>/dev/null)
        volume_kept "$name" && continue
        docker volume rm "$volume" >/dev/null || fail "could not remove the volume ${volume}"
    done < <(docker volume ls -q --filter "label=com.docker.compose.project=${COMPOSE_PROJECT}")
}

remove_engine_host_state() {
    local path
    for path in "${ENGINE_HOST_STATE[@]}"; do
        path="${ENGINE_DIR:?}/${path}"
        if [ -d "$path" ]; then
            find "$path" -mindepth 1 -maxdepth 1 ! -name .gitkeep -exec rm -rf {} +
        else
            rm -f "$path"
        fi
    done
    rm -rf /etc/letsencrypt /var/lib/letsencrypt /etc/cron.d/panelalpha-letsencrypt
    rm -rf "${PANELALPHA_DIR}/log" "${PANELALPHA_DIR}/tmp" "${PANELALPHA_DIR}/installer.lock" \
        /var/tmp/panelalpha-backup /run/panelalpha/installer /var/lib/panelalpha /var/log/panelalpha
    rm -f /root/panelalpha-setup.txt /etc/panelalpha/first-boot.env /var/lib/docker/engine-id /var/lib/fail2ban/fail2ban.sqlite3
}

upgrade_packages() {
    [ "$UPGRADE" = 1 ] || return 0
    say "Installing pending updates"
    export DEBIAN_FRONTEND=noninteractive
    apt-get -y update >/dev/null || fail "apt-get update failed"
    apt-get -y -o Dpkg::Options::=--force-confold upgrade >/dev/null || fail "apt-get upgrade failed"
    apt-get -y autoremove >/dev/null || true
    apt-get -y clean
    if [ "$(apt-get --just-print upgrade 2>/dev/null | grep -ci security)" != 0 ]; then
        fail "security updates are still pending after the upgrade"
    fi
}

remove_platform_agents() {
    if dpkg -s droplet-agent >/dev/null 2>&1; then
        apt-get -y purge droplet-agent >/dev/null || fail "could not purge droplet-agent"
    fi
    rm -rf /opt/digitalocean
}

check_firewall() {
    command -v ufw >/dev/null 2>&1 || return 0
    grep -q '^Status: active' <<<"$(ufw status 2>/dev/null)" ||
        fail "ufw is not active; the image would ship without a firewall"
}

remove_logins() {
    local home user
    rm -f /etc/ssh/ssh_host_*
    for home in /root "${HOMES_DIR}"/*; do
        [ -d "$home" ] || continue
        rm -f "${home}/.ssh/authorized_keys" "${home}/.bash_history" "${home}/.lesshst" "${home}/.viminfo"
    done
    touch /etc/ssh/revoked_keys
    chmod 600 /etc/ssh/revoked_keys
    while IFS=: read -r user _ uid _; do
        [ "$user" = root ] || [ "$uid" -ge 1000 ] 2>/dev/null || continue
        [ "$user" != nobody ] || continue
        usermod -p '*' "$user" 2>/dev/null || true
    done </etc/passwd
}

remove_identity() {
    : >/etc/machine-id
    rm -f /var/lib/dbus/machine-id /var/lib/systemd/random-seed
    rm -rf /var/lib/cloud/instances/* /var/lib/cloud/instance /var/lib/cloud/data/*
}

remove_logs() {
    journalctl --rotate >/dev/null 2>&1 || true
    journalctl --vacuum-time=1s >/dev/null 2>&1 || true
    find /var/log -type f \( -name '*.gz' -o -name '*.[0-9]' -o -name '*-[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]' \) -delete
    find /var/log -type f -exec truncate -s 0 {} +
    rm -rf /tmp/* /tmp/.[!.]* /var/tmp/* 2>/dev/null || true
    chmod 1777 /tmp
}

zero_free_space() {
    [ "$ZERO_FILL" = 1 ] || return 0
    say "Zeroing free space so the image compresses"
    dd if=/dev/zero of=/zerofile bs=4M status=none 2>/dev/null || true
    sync
    rm -f /zerofile
    sync
    fstrim / >/dev/null 2>&1 || true
}

main() {
    while [ $# -gt 0 ]; do
        case "$1" in
        --no-zero-fill) ZERO_FILL=0 ;;
        --no-upgrade) UPGRADE=0 ;;
        *) fail "unknown option $1" ;;
        esac
        shift
    done
    [ "$(id -u)" = 0 ] || fail "run as root"
    refuse_a_host_with_projects
    say "Stopping every container"
    stop_engine
    say "Removing the engine's secrets, databases, certificates and logs"
    remove_engine_volumes
    remove_engine_host_state
    upgrade_packages
    remove_platform_agents
    check_firewall
    say "Removing SSH host keys, authorized_keys, passwords, machine-id, logs and history"
    remove_logins
    remove_identity
    remove_logs
    bash "${SCRIPTS_DIR}/image-first-boot.sh" --close-ssh
    zero_free_space
    say "Sealed: snapshot this host now, without logging in again"
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    main "$@"
fi
