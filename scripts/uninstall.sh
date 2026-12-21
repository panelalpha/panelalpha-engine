#!/usr/bin/env bash
#
# Remove the PanelAlpha engine from this host (not the panel).
#
# Hosting accounts are removed first through the engine's own deletion path
# when core is running; otherwise a manual fallback cleans compose stacks,
# /home/$user and the OS account. --keep-projects leaves those behind on
# purpose (and warns that a later install may reuse the same UIDs). The runtime
# goes only after them, so nothing stops core before it has deleted an account.
# Files, networks and settings the installer wrote go as well; images only with
# --purge-images, and without it they are listed.
#
#   bash uninstall.sh                  # remove the engine and every project
#   bash uninstall.sh --keep-projects  # leave the accounts and their data
#   bash uninstall.sh --yes            # do not ask
#
set -e

export DEBIAN_FRONTEND=noninteractive

default_color='\e[39m'
red_color='\e[31m'
green_color='\e[32m'
yellow_color='\e[33m'
reset_color='\e[0m'
b_green_color='\e[1;32m'

echo_info() { echo -e ">>> $green_color$1$default_color"; }
echo_warning() { echo -e ">>> $yellow_color$1$default_color"; }
echo_error() {
    echo -e ">>> $red_color$1$default_color"
    exit "${2:-199}"
}

PANELALPHA_DIR="${PANELALPHA_DIR:-/opt/panelalpha}"
ENGINE_DIR="$PANELALPHA_DIR/shared-hosting"
APP_LITE_DIR="$PANELALPHA_DIR/app-lite"
APP_DIR="$PANELALPHA_DIR/app"
ENGINE_TMP_DIR="$PANELALPHA_DIR/tmp/engine"
HOME_DIR="${HOME_DIR:-/home}"
CACHE_ROOT="${CACHE_ROOT:-/var/cache/panelalpha}"
COMPOSER_CACHE_ROOT="${COMPOSER_CACHE_ROOT:-/var/cache/pa-composer}"
DOCKER_DAEMON_JSON="${DOCKER_DAEMON_JSON:-/etc/docker/daemon.json}"
SYSTEMD_UNIT_DIR="${SYSTEMD_UNIT_DIR:-/etc/systemd/system}"
CRON_DIR="${CRON_DIR:-/etc/cron.d}"
LOCAL_BIN_DIR="${LOCAL_BIN_DIR:-/usr/local/bin}"
ENGINE_CONF_DIR="${ENGINE_CONF_DIR:-/etc/panelalpha}"
FAIL2BAN_DIR="${FAIL2BAN_DIR:-/etc/fail2ban}"
LETSENCRYPT_DIR="${LETSENCRYPT_DIR:-/etc/letsencrypt}"
# The engine's certificate for the server's address (scripts/letsencrypt-lib.sh).
LE_IP_CERT_NAME="panelalpha-engine-ip-cert"
# When the engine directory was made: anonymous volumes left dangling since then are the engine's.
ENGINE_SINCE=''
DOCKER_NETWORK_NAME="pash-default-network"
TENANT_NETWORK_NAME="pash-tenants"
BUILD_NETWORK_NAME="panelalpha-build"
REGISTRY_MIRROR_URL="http://127.0.0.1:5001"
# Images the engine builds, caches or pulls for itself, beside the ones its
# compose files name: every copy tagged for its own registry on 127.0.0.1:5000,
# and Railpack's, which only its deploys run. Anything else on the host is left alone.
ENGINE_IMAGE_PATTERN='^(ghcr\.io/panelalpha/|panelalpha/|127\.0\.0\.1:5000/|moby/buildkit:|ghcr\.io/regclient/regctl:|certbot/certbot:|ghcr\.io/railwayapp/railpack-)'
ENGINE_IMAGES=()
ENGINE_VOLUMES=()

DEBUG_MODE=0
ASSUME_YES=0
KEEP_PROJECTS=0
REMOVE_DOCKER=0
REMOVE_SYSBOX=0
REMOVE_FIREWALL=0
RESTORE_SYSTEMD_RESOLVED=0
PURGE_IMAGES=0

usage() {
    cat <<EOF
PanelAlpha engine uninstaller (dev/test oriented).

Always removes:
  - $ENGINE_DIR (containers, volumes, directory)
  - engine users / projects (unless --keep-projects)
  - pae / pae-artisan / pae-broker registration, sysctl/monit deconfigure
  - engine-installer.sh, log/engine-*, tmp/engine, letsencrypt cron
  - the installer's files, staging trees and build caches (see below)
  - Docker networks $TENANT_NETWORK_NAME, $DOCKER_NETWORK_NAME and $BUILD_NETWORK_NAME (when unused)
  - the Docker Hub mirror entry the installer added to $DOCKER_DAEMON_JSON, and the
    $DOCKER_DAEMON_JSON.bak.* copies the Sysbox setup made
  - the engine's ufw rules (ports 2011, 21, 30000:30009, 2222, 80, 443, the Admin
    Area's and proxy rules') and its fail2ban bans, jail, filters and trusted lists;
    the SSH allow and the operator's own rules stay

Does NOT remove (listed at the end with how to remove each):
  - $APP_LITE_DIR or $APP_DIR (panel)
  - $LETSENCRYPT_DIR (reuse on reinstall; rate limits)
  - engine backups in $PANELALPHA_DIR/backups (listed when they are there)
  - Sysbox and the Docker settings it needs (unless --remove-sysbox), ufw itself
    (unless --remove-firewall), and the packages the installer added

Optional flags (off by default):
  --keep-projects              Leave hosting accounts and /home data
  --remove-docker              Purge Docker Engine packages
  --remove-sysbox              Uninstall Sysbox runtime (removes its containers)
  --remove-firewall            Turn ufw off and drop the engine's fail2ban jail
                               (without it ufw stays on, minus the engine's hooks)
  --restore-systemd-resolved   Restore /etc/resolv.conf and systemd-resolved
  --purge-images               Remove the engine's Docker images (without it they
                               are listed and left in place); the public images
                               project builds pulled (node, golang, ...) stay
  -y, --yes                    Skip confirmation prompt
  --debug                      Enable bash trace mode
  --help                       Show this help

Examples:
  bash $0 -y
  bash $0 --remove-sysbox --purge-images -y
  bash $0 --keep-projects -y
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
    --debug)
        DEBUG_MODE=1
        shift
        ;;
    -y | --yes)
        ASSUME_YES=1
        shift
        ;;
    --keep-projects)
        KEEP_PROJECTS=1
        shift
        ;;
    --remove-docker)
        REMOVE_DOCKER=1
        shift
        ;;
    --remove-sysbox)
        REMOVE_SYSBOX=1
        shift
        ;;
    --remove-firewall)
        REMOVE_FIREWALL=1
        shift
        ;;
    --restore-systemd-resolved)
        RESTORE_SYSTEMD_RESOLVED=1
        shift
        ;;
    --purge-images)
        PURGE_IMAGES=1
        shift
        ;;
    --help | -h)
        usage
        exit 0
        ;;
    *)
        echo_error "Unknown option: $1 (use --help)"
        ;;
    esac
done

if [ "$DEBUG_MODE" = 1 ]; then
    set -x
fi

has_panel() {
    [[ -f "$APP_LITE_DIR/docker-compose.yml" || -f "$APP_DIR/docker-compose.yml" ]]
}

check_root() {
    if [ "$EUID" -ne 0 ]; then
        echo_error "Please run as root!"
    fi
}

confirm_uninstall() {
    if [ "$ASSUME_YES" = 1 ]; then
        if has_panel; then
            echo_warning "Panel directories detected under $PANELALPHA_DIR — they will NOT be removed."
            echo_warning "Removing the engine will break a panel that depends on this host."
        fi
        return 0
    fi

    echo ""
    echo_warning "This will remove the PanelAlpha engine from this host:"
    echo "  - $ENGINE_DIR"
    if [ "$KEEP_PROJECTS" = 1 ]; then
        echo "  - hosting accounts KEPT (--keep-projects)"
    else
        echo "  - engine users / projects (containers, /home, OS accounts)"
    fi
    echo "  - pae command, sysctl/monit config written by the engine"
    echo "  - engine-installer.sh, log/engine-*, tmp/engine, letsencrypt cron"
    echo "  - the installer's files, the staging trees and the build caches"
    echo "  - Docker networks $TENANT_NETWORK_NAME, $DOCKER_NETWORK_NAME and $BUILD_NETWORK_NAME (if unused)"
    echo "  - the Docker Hub mirror entry the installer added to $DOCKER_DAEMON_JSON, and its .bak.* copies"
    echo "  - the engine's ufw rules and its fail2ban bans, jail and filters (the SSH allow stays)"
    if has_panel; then
        echo ""
        echo_warning "Panel detected (app-lite and/or app). It will be LEFT in place."
        echo_warning "Continuing removes the engine underneath that panel."
    fi
    if [ "$REMOVE_SYSBOX" = 1 ]; then
        echo "  - Sysbox runtime"
    fi
    if [ "$REMOVE_FIREWALL" = 1 ]; then
        echo "  - the firewall (ufw off, fail2ban jail removed)"
    fi
    if [ "$REMOVE_DOCKER" = 1 ]; then
        echo "  - Docker Engine packages"
    fi
    if [ "$RESTORE_SYSTEMD_RESOLVED" = 1 ]; then
        echo "  - restore systemd-resolved configuration"
    fi
    if [ "$PURGE_IMAGES" = 1 ]; then
        echo "  - the engine's Docker images"
    fi
    echo ""
    read -rp "Continue? [y/N] " answer
    case "${answer,,}" in
    y | yes) ;;
    *)
        echo_info "Uninstall cancelled."
        exit 0
        ;;
    esac
}

# With KEEP_VOLUMES=1 the stack goes down without -v and its volumes stay.
compose_down() { # <compose file> [compose options...]
    local compose_file="$1" volumes=(-v)
    shift
    [ "${KEEP_VOLUMES:-0}" != 1 ] || volumes=()
    if [ ! -f "$compose_file" ]; then
        echo_warning "Compose file not found: $compose_file"
        return 0
    fi
    if ! command -v docker >/dev/null 2>&1; then
        echo_warning "Docker is not installed, skipping compose down for $compose_file"
        return 0
    fi
    docker compose -f "$compose_file" "$@" down "${volumes[@]+"${volumes[@]}"}" --remove-orphans || true
}

# The firewall's hooks call scripts under $ENGINE_DIR, and while its Docker hook
# is in place ufw cannot reload, so they go whatever the flags. ufw itself and
# its rules stay on unless --remove-firewall.
uninstall_firewall() {
    [ -f "$ENGINE_DIR/scripts/firewall.sh" ] || return 0
    if [ "$REMOVE_FIREWALL" = 1 ]; then
        echo_info "Turning the firewall off..."
        bash "$ENGINE_DIR/scripts/firewall.sh" --uninstall || true
    else
        bash "$ENGINE_DIR/scripts/firewall.sh" --unhook || true
        remove_fail2ban_jail
    fi
}

# The engine's login bans watch logs and run an action that go with it, so its
# jail goes even when ufw and fail2ban stay.
remove_fail2ban_jail() {
    local files=("$FAIL2BAN_DIR/jail.d/panelalpha.local" "$FAIL2BAN_DIR/action.d/panelalpha-ufw.conf"
        "$FAIL2BAN_DIR/action.d/panelalpha-ufw-port.conf"
        "$FAIL2BAN_DIR/action.d/panelalpha-ufw-sites.conf"
        "$FAIL2BAN_DIR"/filter.d/panelalpha-*.conf "$FAIL2BAN_DIR/panelalpha-ignoreip" "$FAIL2BAN_DIR/panelalpha-api-ignoreip")
    local f found=0
    for f in "${files[@]}"; do
        [ -e "$f" ] && found=1
    done
    [ "$found" = 1 ] || return 0
    rm -f "${files[@]}"
    systemctl restart fail2ban >/dev/null 2>&1 || true
    echo_info "Removed the engine's fail2ban jail, its filters and trusted lists"
}

uninstall_sysbox_if_requested() {
    if [ "$REMOVE_SYSBOX" != 1 ]; then
        return 0
    fi
    if [ -f "$ENGINE_DIR/scripts/install-sysbox.sh" ]; then
        echo_info "Uninstalling Sysbox runtime..."
        bash "$ENGINE_DIR/scripts/install-sysbox.sh" --uninstall || true
    elif command -v sysbox-runc >/dev/null 2>&1; then
        echo_warning "Sysbox is installed but engine scripts are missing; skipping Sysbox removal."
    else
        echo_warning "Sysbox is not installed, skipping."
    fi
}

engine_core_running() {
    if [ ! -f "$ENGINE_DIR/docker-compose.yml" ]; then
        return 1
    fi
    if ! command -v docker >/dev/null 2>&1; then
        return 1
    fi
    docker compose -f "$ENGINE_DIR/docker-compose.yml" ps --status running --services 2>/dev/null | grep -qx core
}

collect_engine_usernames() {
    local users_dir="$ENGINE_DIR/users"
    local user_dir username

    if [ ! -d "$users_dir" ]; then
        return 0
    fi

    for user_dir in "$users_dir"/*; do
        [ -d "$user_dir" ] || continue
        username=$(basename "$user_dir")
        [ -n "$username" ] || continue
        echo "$username"
    done
}

delete_engine_user_via_artisan() {
    local username="$1"

    echo_info "Deleting engine user: $username"
    docker compose -f "$ENGINE_DIR/docker-compose.yml" exec -T core \
        php artisan project:delete "$username" --force ||
        echo_warning "Failed to delete engine user via artisan: $username"
}

delete_engine_user_manually() {
    local username="$1"
    local compose_file="$ENGINE_DIR/users/$username/docker-compose.yml"

    echo_info "Manually cleaning engine user: $username"
    compose_down "$compose_file"
    rm -rf "${HOME_DIR:?}/$username"
    if id "$username" >/dev/null 2>&1; then
        userdel "$username" || echo_warning "Failed to delete OS user: $username"
    fi
}

uninstall_engine_users() {
    local username

    if [ "$KEEP_PROJECTS" = 1 ]; then
        echo_warning "Keeping project accounts. Their home directories stay in /home under the UIDs they hold now,"
        echo_warning "and a later install will reuse those UIDs for new accounts — remove them by hand first."
        return 0
    fi

    if [ ! -d "$ENGINE_DIR/users" ]; then
        # Still try bulk delete if core is up (DB may list projects without users/ dirs).
        if engine_core_running; then
            echo_info "Removing hosting accounts via project:delete --all..."
            docker compose -f "$ENGINE_DIR/docker-compose.yml" exec -T core \
                php artisan project:delete --all --force ||
                echo_warning "Some accounts could not be removed via artisan."
        fi
        return 0
    fi

    mapfile -t engine_usernames < <(collect_engine_usernames)
    if [ ${#engine_usernames[@]} -eq 0 ]; then
        if engine_core_running; then
            echo_info "Removing hosting accounts via project:delete --all..."
            docker compose -f "$ENGINE_DIR/docker-compose.yml" exec -T core \
                php artisan project:delete --all --force ||
                echo_warning "Some accounts could not be removed via artisan."
        fi
        return 0
    fi

    echo_info "Removing ${#engine_usernames[@]} engine user(s)..."
    if engine_core_running; then
        # Prefer one bulk call when possible; fall back per-user.
        if ! docker compose -f "$ENGINE_DIR/docker-compose.yml" exec -T core \
            php artisan project:delete --all --force; then
            echo_warning "Bulk project:delete failed; trying per-user..."
            for username in "${engine_usernames[@]}"; do
                delete_engine_user_via_artisan "$username"
            done
        fi
    else
        echo_warning "Engine core is not running, falling back to manual user cleanup."
        for username in "${engine_usernames[@]}"; do
            delete_engine_user_manually "$username"
        done
    fi
}

deconfigure_engine() {
    if [ ! -d "$ENGINE_DIR" ]; then
        return 0
    fi

    if [ -f "$ENGINE_DIR/scripts/pae-command.sh" ]; then
        echo_info "Unregistering pae command..."
        bash "$ENGINE_DIR/scripts/pae-command.sh" unregister || true
    fi

    if [ -f "$ENGINE_DIR/scripts/deconfigure-sysctl.sh" ]; then
        echo_info "Removing sysctl configuration..."
        bash "$ENGINE_DIR/scripts/deconfigure-sysctl.sh" || true
    fi

    if [ -f "$ENGINE_DIR/scripts/deconfigure-monit.sh" ]; then
        echo_info "Removing monit configuration..."
        bash "$ENGINE_DIR/scripts/deconfigure-monit.sh" || true
    fi
}

# Removing Sysbox stops and removes every sysbox-runc container, so it comes last.
uninstall_engine_stack() {
    if [ ! -d "$ENGINE_DIR" ]; then
        echo_warning "Engine directory not found: $ENGINE_DIR"
        return 0
    fi

    ENGINE_SINCE=$(engine_dir_since)
    # Firewall/Sysbox scripts live under shared-hosting — run before rm -rf.
    uninstall_firewall
    uninstall_engine_users
    deconfigure_engine
    mapfile -t ENGINE_IMAGES < <(collect_engine_images | sort -u)
    mapfile -t ENGINE_VOLUMES < <(collect_engine_volumes | sort -u)

    echo_info "Stopping and removing PanelAlpha engine stack..."
    KEEP_VOLUMES=$KEEP_PROJECTS compose_down "$ENGINE_DIR/docker-compose.yml" --profile '*'
    remove_engine_volumes
    if [ -f "$ENGINE_DIR/scripts/retire-dockerhub-mirror.sh" ]; then
        bash "$ENGINE_DIR/scripts/retire-dockerhub-mirror.sh" || true
    fi
    uninstall_sysbox_if_requested
    rm -rf "$ENGINE_DIR"
    echo_info "Removed $ENGINE_DIR"
}

# Epoch seconds the engine directory was made (its birth time, else its oldest
# file's change time); empty when it cannot be told.
engine_dir_since() {
    local born
    born=$(stat -c %W "$ENGINE_DIR" 2>/dev/null || echo 0)
    if [ -z "$born" ] || [ "$born" = 0 ] || [ "$born" = - ]; then
        born=$(find "$ENGINE_DIR" -maxdepth 1 -printf '%C@\n' 2>/dev/null | cut -d. -f1 | sort -n | head -n 1)
    fi
    printf '%s' "$born"
}

# Anonymous volumes nothing uses that appeared since the engine was installed:
# its containers' (`compose run`, recreated services). A named volume, or one
# from before the engine, is somebody else's and stays (warn_leftovers names it).
remove_engine_anonymous_volumes() {
    command -v docker >/dev/null 2>&1 || return 0
    [ -n "$ENGINE_SINCE" ] || return 0
    local volume created removed=0
    while IFS= read -r volume; do
        [ -n "$volume" ] || continue
        created=$(docker volume inspect --format '{{.CreatedAt}}' "$volume" 2>/dev/null) || continue
        created=$(date -d "$created" +%s 2>/dev/null) || continue
        [ "$created" -ge "$ENGINE_SINCE" ] || continue
        docker volume rm "$volume" >/dev/null 2>&1 && removed=$((removed + 1))
    done < <(docker volume ls -q --filter dangling=true --filter label=com.docker.volume.anonymous 2>/dev/null || true)
    [ "$removed" = 0 ] || echo_info "Removed ${removed} anonymous Docker volumes the engine left"
}

# The Docker names of the volumes the engine's compose file declares, read while the tree is still there.
# An external one belongs to whoever made it; with --keep-projects so do the projects' databases.
collect_engine_volumes() {
    local compose_file="$ENGINE_DIR/docker-compose.yml"
    [ -f "$compose_file" ] || return 0
    command -v docker >/dev/null 2>&1 || return 0
    if ! command -v jq >/dev/null 2>&1; then
        echo_warning "jq is missing; volumes the engine's databases leave are only listed." >&2
        return 0
    fi
    docker compose -f "$compose_file" --profile '*' config --format json 2>/dev/null |
        jq -r --argjson kept "$(project_data_volumes)" \
            '(.volumes // {}) | to_entries[] | select(.value.external != true) | select(.key | IN($kept[]) | not) | .value.name // empty' \
            2>/dev/null || true
}

# The compose keys of the volumes that hold the projects' databases, as a JSON array; empty unless --keep-projects.
project_data_volumes() {
    if [ "$KEEP_PROJECTS" = 1 ]; then
        echo '["database-users-data","database-pgsql-data"]'
    else
        echo '[]'
    fi
}

# `down -v` removes only the volumes Compose labelled, and one an older install made has no labels. The
# reinstall writes new database passwords to a new .env, and a database started on the old data rejects them.
remove_engine_volumes() {
    local volume removed=()
    command -v docker >/dev/null 2>&1 || return 0
    for volume in "${ENGINE_VOLUMES[@]+"${ENGINE_VOLUMES[@]}"}"; do
        docker volume inspect "$volume" >/dev/null 2>&1 || continue
        if docker volume rm "$volume" >/dev/null 2>&1; then
            removed+=("$volume")
        else
            echo_warning "Could not remove Docker volume $volume (it may still be in use)."
        fi
    done
    [ ${#removed[@]} -eq 0 ] || echo_info "Removed the engine's Docker volumes compose left: ${removed[*]}"
}

# The images the engine's compose files name, read while the tree is still there.
collect_engine_images() {
    local compose_file
    for compose_file in "$ENGINE_DIR"/docker-compose.yml "$ENGINE_DIR"/docker-compose.yml-*; do
        [ -f "$compose_file" ] || continue
        sed -n 's/^[[:space:]]*image:[[:space:]]*//p' "$compose_file"
    done | grep -v '^$' | grep -v -e '^\$' | tr -d '"' | tr -d "'" || true
}

clean_engine_sidecars() {
    echo_info "Cleaning engine sidecars under $PANELALPHA_DIR..."
    rm -f "$PANELALPHA_DIR/engine-installer.sh"
    remove_shared_installer_files
    rm -rf "$PANELALPHA_DIR"/log/engine-* "$PANELALPHA_DIR/log/letsencrypt" \
        "$PANELALPHA_DIR/log/change-webserver" "$PANELALPHA_DIR/log/prewarm"
    rm -rf "$ENGINE_TMP_DIR"
    remove_engine_state
    if [ -d "$PANELALPHA_DIR/tmp" ] && [ -z "$(ls -A "$PANELALPHA_DIR/tmp" 2>/dev/null)" ]; then
        rmdir "$PANELALPHA_DIR/tmp" 2>/dev/null || true
    fi
    if [ -d "$PANELALPHA_DIR/log" ] && [ -z "$(ls -A "$PANELALPHA_DIR/log" 2>/dev/null)" ]; then
        rmdir "$PANELALPHA_DIR/log" 2>/dev/null || true
    fi
    remove_empty_backup_stores

    # Written by the installer; leave /etc/letsencrypt (rate limits).
    rm -f "$CRON_DIR/panelalpha-letsencrypt"

    # Orphan binaries if unregister did not run (tree already gone).
    rm -f "$LOCAL_BIN_DIR/paengine" "$LOCAL_BIN_DIR/pae" "$LOCAL_BIN_DIR/pae-artisan" "$LOCAL_BIN_DIR/pae-broker"
    rm -f "$ENGINE_CONF_DIR/paengine.yaml"
    rmdir "$ENGINE_CONF_DIR" 2>/dev/null || true

    if [ -d "$PANELALPHA_DIR" ] && [ -z "$(ls -A "$PANELALPHA_DIR" 2>/dev/null)" ]; then
        rmdir "$PANELALPHA_DIR" 2>/dev/null || true
    fi
}

# The panel's installer reads these too, so they stay while a panel is installed.
remove_shared_installer_files() {
    if has_panel; then
        return 0
    fi
    rm -f "$PANELALPHA_DIR/panelalpha-installer.sh" "$PANELALPHA_DIR/installer-origin" \
        "$PANELALPHA_DIR/lock" "$PANELALPHA_DIR/.panelalpha-install-id"
}

# A store the install made and never wrote into is empty; one holding backups stays.
remove_empty_backup_stores() {
    local backups_dir="$PANELALPHA_DIR/backups"
    [ -d "$backups_dir" ] || return 0
    find "$backups_dir" -depth -type d -empty -delete 2>/dev/null || true
    if [ -d "$backups_dir" ]; then
        echo_warning "Engine backups in $backups_dir are left for you to remove."
    fi
}

# Staging trees and build caches the engine keeps outside its own directory.
remove_engine_state() {
    echo_info "Removing engine staging trees and build caches..."
    rm -rf "$HOME_DIR/.panelalpha-unzip-stage" "$HOME_DIR/.panelalpha-write-stage" \
        "$HOME_DIR/.panelalpha-restore-stage"
    rm -rf "$CACHE_ROOT" "$COMPOSER_CACHE_ROOT"
}

# Also the nft tables and the boot units tenant-network-firewall.sh and tenant-egress-limits.sh install.
remove_docker_network() {
    local name
    if ! command -v docker >/dev/null 2>&1; then
        return 0
    fi
    for name in "$TENANT_NETWORK_NAME" "$DOCKER_NETWORK_NAME" "$BUILD_NETWORK_NAME"; do
        docker network inspect "$name" >/dev/null 2>&1 || continue
        echo_info "Removing Docker network $name..."
        docker network rm "$name" >/dev/null 2>&1 ||
            echo_warning "Could not remove Docker network $name (it may still be in use)."
    done
    command -v nft >/dev/null 2>&1 && nft delete table bridge pa_tenants 2>/dev/null || true
    command -v nft >/dev/null 2>&1 && nft delete table inet pa_egress 2>/dev/null || true
    rm -f /opt/panelalpha/log/tenant-egress.json /opt/panelalpha/log/tenant-egress.json.lock
    # Stopped too: removed while active, they stayed listed as "not-found active".
    # A oneshot with no ExecStop: stopping it undoes nothing it did.
    remove_units panelalpha-tenant-guard.service panelalpha-tenant-bind.service
}

# Each unit on its own: systemctl given several refuses the whole call when one of them does not exist (the quota unit
# on a kernel without quota_v2), and the others then stay enabled, or listed as "not-found active".
remove_units() { # <unit...>
    local unit
    for unit in "$@"; do
        systemctl disable --now "$unit" >/dev/null 2>&1 || true
    done
    for unit in "$@"; do
        rm -f "$SYSTEMD_UNIT_DIR/$unit"
    done
    systemctl daemon-reload >/dev/null 2>&1 || true
    # One whose file was already gone stays "not-found active": disable cannot reach it, stop still does.
    for unit in "$@"; do
        systemctl stop "$unit" >/dev/null 2>&1 || true
        systemctl reset-failed "$unit" >/dev/null 2>&1 || true
    done
}

# The homes' nosuid,nodev mount (harden-home-mounts.sh) and their quota
# (configure-quota.sh) are gone from the next boot on; the live ones are left to it.
# The units are stopped as well, or they stay listed as "not-found active": both
# are oneshots with no ExecStop, so stopping one unmounts and turns off nothing.
remove_boot_units() {
    remove_units panelalpha-home-mounts.service panelalpha-quota.service
    remove_units panelalpha-first-boot.service panelalpha-address.service panelalpha-ssh-host-keys.service
    rm -f /etc/profile.d/panelalpha-setup.sh
}

restore_systemd_resolved_if_requested() {
    if [ "$RESTORE_SYSTEMD_RESOLVED" != 1 ]; then
        return 0
    fi
    if ! systemctl list-unit-files systemd-resolved.service >/dev/null 2>&1; then
        echo_warning "systemd-resolved service not found, skipping."
        return 0
    fi

    echo_info "Restoring systemd-resolved..."
    if [ -f /etc/resolv.conf.backup ]; then
        cp -a /etc/resolv.conf.backup /etc/resolv.conf
    fi
    systemctl unmask systemd-resolved >/dev/null 2>&1 || true
    systemctl enable systemd-resolved >/dev/null 2>&1 || true
    systemctl start systemd-resolved >/dev/null 2>&1 || true
}

# Everything the engine pulls to run itself, beside the images it builds and caches.
engine_image_refs() {
    local image
    for image in "${ENGINE_IMAGES[@]+"${ENGINE_IMAGES[@]}"}"; do
        printf '%s\n' "$image"
    done
    docker images --format '{{.Repository}}:{{.Tag}}' | grep -E "$ENGINE_IMAGE_PATTERN" || true
}

purge_engine_images_if_requested() {
    local images=()
    if ! command -v docker >/dev/null 2>&1; then
        if [ "$PURGE_IMAGES" = 1 ]; then
            echo_warning "Docker is not installed, skipping image purge."
        fi
        return 0
    fi

    mapfile -t images < <(engine_image_refs | sort -u)
    if [ ${#images[@]} -eq 0 ]; then
        return 0
    fi

    if [ "$PURGE_IMAGES" != 1 ]; then
        echo_warning "The engine's images stay on this host (--purge-images removes them):"
        printf '  %s\n' "${images[@]}" >&2
        return 0
    fi

    echo_info "Removing the engine's Docker images..."
    docker rmi -f "${images[@]}" >/dev/null 2>&1 ||
        echo_warning "Some engine images could not be removed (they may still be referenced)."
}

# Only the mirror the installer added, and only that entry: the proxy it points
# at is gone once the stack is, so Docker would keep retrying it.
remove_engine_daemon_json() {
    local tmp
    if [ ! -f "$DOCKER_DAEMON_JSON" ]; then
        return 0
    fi
    if ! command -v jq >/dev/null 2>&1; then
        echo_warning "jq is missing; $DOCKER_DAEMON_JSON may still list $REGISTRY_MIRROR_URL."
        return 0
    fi
    if ! jq -e --arg mirror "$REGISTRY_MIRROR_URL" '
        ((.["registry-mirrors"] | type) == "array") and ((.["registry-mirrors"] | index($mirror)) != null)
    ' "$DOCKER_DAEMON_JSON" >/dev/null 2>&1; then
        return 0
    fi

    tmp="$(mktemp)"
    if ! jq --arg mirror "$REGISTRY_MIRROR_URL" '
        if ((.["registry-mirrors"] | type) == "array") then
            .["registry-mirrors"] |= map(select(. != $mirror))
            | if ((.["registry-mirrors"] | length) == 0) then del(.["registry-mirrors"]) else . end
        else . end
    ' "$DOCKER_DAEMON_JSON" >"$tmp" 2>/dev/null; then
        rm -f "$tmp"
        echo_warning "Could not edit $DOCKER_DAEMON_JSON; remove $REGISTRY_MIRROR_URL by hand."
        return 0
    fi
    if cmp -s "$tmp" "$DOCKER_DAEMON_JSON"; then
        rm -f "$tmp"
        return 0
    fi
    cat "$tmp" >"$DOCKER_DAEMON_JSON"
    rm -f "$tmp"
    echo_info "Docker no longer mirrors Docker Hub through $REGISTRY_MIRROR_URL; the running daemon takes it from its next start."
    systemctl reload docker >/dev/null 2>&1 || true
}

# The Sysbox setup copies daemon.json aside before each change it makes, one
# file per install or update.
remove_daemon_json_backups() {
    local backups=("$DOCKER_DAEMON_JSON".bak.*)
    [ -e "${backups[0]}" ] || return 0
    rm -f "${backups[@]}"
    echo_info "Removed ${#backups[@]} copies of $DOCKER_DAEMON_JSON the Sysbox setup kept"
}

# What stays on the host on purpose, each with how to remove it, so the owner
# knows what is left before reusing the box.
report_kept() {
    local kept=()
    if [ -d "$LETSENCRYPT_DIR/live/$LE_IP_CERT_NAME" ]; then
        kept+=("the certificate for this server's address in $LETSENCRYPT_DIR (a reinstall reuses it): certbot delete --cert-name $LE_IP_CERT_NAME, or rm -r $LETSENCRYPT_DIR/{live,archive}/$LE_IP_CERT_NAME $LETSENCRYPT_DIR/renewal/$LE_IP_CERT_NAME.conf")
    fi
    if [ "$REMOVE_SYSBOX" != 1 ] && command -v sysbox-runc >/dev/null 2>&1; then
        kept+=("Sysbox (sysbox-ce, its services, the sysbox-runc runtime and the bridge address settings in $DOCKER_DAEMON_JSON): run this again with --remove-sysbox")
    fi
    if [ "$REMOVE_FIREWALL" != 1 ] && command -v ufw >/dev/null 2>&1; then
        kept+=("ufw, on, with the SSH allow and your own rules: ufw status numbered; --remove-firewall turns it off")
    fi
    if [ "$REMOVE_DOCKER" != 1 ] && command -v docker >/dev/null 2>&1; then
        kept+=("Docker Engine: --remove-docker purges it")
    fi
    kept+=("the packages the installer added (quota, fail2ban, jq and the like): apt-get purge <package> once nothing else needs it")
    echo_warning "Left on this host:"
    printf '  - %s\n' "${kept[@]}" >&2
}

remove_docker_if_requested() {
    if [ "$REMOVE_DOCKER" != 1 ]; then
        return 0
    fi

    local docker_packages=(
        docker-ce
        docker-ce-cli
        containerd.io
        docker-buildx-plugin
        docker-compose-plugin
    )
    local purge_packages=()
    local pkg

    for pkg in "${docker_packages[@]}"; do
        if dpkg -s "$pkg" >/dev/null 2>&1; then
            purge_packages+=("$pkg")
        fi
    done

    if [ ${#purge_packages[@]} -eq 0 ]; then
        echo_warning "Docker packages are not installed, skipping."
        return 0
    fi

    echo_info "Purging Docker packages..."
    apt-get -o DPkg::Lock::Timeout=300 purge -y "${purge_packages[@]}" || true
    apt-get -o DPkg::Lock::Timeout=300 autoremove -y || true
}

warn_leftovers() {
    local leftovers homes volumes

    if command -v docker >/dev/null 2>&1; then
        # After stack removal, leftover DinD / project containers mean account cleanup failed.
        leftovers=$(docker ps -a --format '{{.Names}}' 2>/dev/null | grep -E '^(dind-|project-)' || true)
        if [ -n "$leftovers" ]; then
            echo_warning "Containers still on this host (possible leftover projects):"
            printf '%s\n' "$leftovers" >&2
        fi
        volumes=$(docker volume ls -q --filter dangling=true 2>/dev/null || true)
        if [ -n "$volumes" ]; then
            echo_warning "Docker volumes nothing uses any more:"
            printf '%s\n' "$volumes" >&2
        fi
    fi

    if [ "$KEEP_PROJECTS" = 1 ]; then
        return 0
    fi
    homes=$(find "$HOME_DIR" -mindepth 1 -maxdepth 1 -type d 2>/dev/null || true)
    if [ -n "$homes" ]; then
        echo_warning "Home directories still present:"
        printf '%s\n' "$homes" >&2
        echo_warning "Each belongs to a UID a future install can hand to a different account."
    fi
}

check_root
confirm_uninstall

echo_info "Starting PanelAlpha engine uninstall..."

uninstall_engine_stack
remove_docker_network
remove_boot_units
clean_engine_sidecars
remove_engine_daemon_json
remove_daemon_json_backups
restore_systemd_resolved_if_requested
remove_engine_anonymous_volumes
purge_engine_images_if_requested
remove_docker_if_requested
warn_leftovers
report_kept

echo ""
echo -e "${b_green_color}PanelAlpha engine uninstall completed.${reset_color}"
