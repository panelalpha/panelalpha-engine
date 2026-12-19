#!/bin/bash
# shellcheck disable=SC2034 # the extracted functions read the settings this file declares
#
# uninstall.sh removes the accounts through the engine before the runtime that
# would stop core, and leaves behind none of the files, networks and settings
# the installer wrote. Everything runs in a temporary root with fake docker,
# systemctl, nft and user tools.
#
#   bash tests/scripts/uninstall.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

STUB_DIR="$TMP/stub"
mkdir -p "$STUB_DIR"
export STUB_DIR

# uninstall.sh uninstalls when sourced, so cut out the functions. The settings
# they read are the script's defaults, pointed at this temporary root.
for fn in has_panel compose_down uninstall_firewall remove_fail2ban_jail engine_dir_since remove_engine_anonymous_volumes uninstall_sysbox_if_requested engine_core_running collect_engine_usernames \
    delete_engine_user_via_artisan delete_engine_user_manually uninstall_engine_users deconfigure_engine \
    uninstall_engine_stack collect_engine_volumes project_data_volumes remove_engine_volumes collect_engine_images clean_engine_sidecars remove_shared_installer_files remove_empty_backup_stores remove_engine_state remove_docker_network \
    remove_boot_units remove_units engine_image_refs purge_engine_images_if_requested remove_engine_daemon_json warn_leftovers \
    remove_daemon_json_backups report_kept; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/uninstall.sh" >>"$TMP/funcs.sh"
done

export PANELALPHA_DIR="$TMP/opt/panelalpha"
export ENGINE_DIR="$PANELALPHA_DIR/shared-hosting"
export APP_LITE_DIR="$PANELALPHA_DIR/app-lite"
export APP_DIR="$PANELALPHA_DIR/app"
export ENGINE_TMP_DIR="$PANELALPHA_DIR/tmp/engine"
export HOME_DIR="$TMP/home"
export CACHE_ROOT="$TMP/var/cache/panelalpha"
export COMPOSER_CACHE_ROOT="$TMP/var/cache/pa-composer"
export DOCKER_DAEMON_JSON="$TMP/etc/docker/daemon.json"
export SYSTEMD_UNIT_DIR="$TMP/etc/systemd/system"
export CRON_DIR="$TMP/etc/cron.d"
export LOCAL_BIN_DIR="$TMP/usr/local/bin"
export ENGINE_CONF_DIR="$TMP/etc/panelalpha"
export FAIL2BAN_DIR="$TMP/etc/fail2ban"
export LETSENCRYPT_DIR="$TMP/etc/letsencrypt"
LE_IP_CERT_NAME="panelalpha-engine-ip-cert"
REMOVE_SYSBOX=0
REMOVE_DOCKER=0
ENGINE_SINCE=''
DOCKER_NETWORK_NAME="pash-default-network"
TENANT_NETWORK_NAME="pash-tenants"
BUILD_NETWORK_NAME="panelalpha-build"
REGISTRY_MIRROR_URL="http://$TN_LOOPBACK:5001"
eval "$(grep '^ENGINE_IMAGE_PATTERN=' "$SCRIPT_DIR/uninstall.sh")"
ENGINE_IMAGES=()
ENGINE_VOLUMES=()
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
echo_warning() { echo "warn:$1"; }
echo_error() {
    echo "error:$1"
    exit 101
}

BIN="$TMP/bin"
mkdir -p "$BIN"
cat >"$BIN/docker" <<'EOF'
#!/bin/bash
printf 'docker %s\n' "$*" >>"$STUB_DIR/calls"
args="$*"
case "$args" in
"compose "*" ps --status running --services")
    [ -f "$STUB_DIR/core-running" ] && echo core
    ;;
"compose "*" exec -T core "*)
    [ -f "$STUB_DIR/core-delete-fails" ] && exit 1
    ;;
"compose "*" config --format json")
    cat "$STUB_DIR/compose-config.json" 2>/dev/null
    ;;
"network inspect "*)
    grep -qxF -- "${args#network inspect }" "$STUB_DIR/networks" 2>/dev/null || exit 1
    ;;
"network rm "*)
    sed -i "\#^${args#network rm }\$#d" "$STUB_DIR/networks"
    ;;
"images --format "*)
    cat "$STUB_DIR/images" 2>/dev/null
    ;;
"ps -a "*)
    cat "$STUB_DIR/containers" 2>/dev/null
    ;;
"volume ls "*)
    cat "$STUB_DIR/volumes" 2>/dev/null
    ;;
"volume inspect --format "*)
    # <name> <created> per line in volume-dates
    awk -v v="${args##* }" '$1 == v { print $2 }' "$STUB_DIR/volume-dates"
    ;;
"volume inspect "*)
    grep -qxF -- "${args#volume inspect }" "$STUB_DIR/volumes" 2>/dev/null || exit 1
    ;;
"volume rm "*)
    sed -i "\#^${args#volume rm }\$#d" "$STUB_DIR/volumes"
    ;;
esac
exit 0
EOF
cat >"$BIN/systemctl" <<'EOF'
#!/bin/bash
# A unit the host does not have ($STUB_DIR/missing-units) fails the whole call, as systemctl does: nothing in it is done.
for unit in $(cat "$STUB_DIR/missing-units" 2>/dev/null); do
    case " $* " in *" $unit "*) exit 5 ;; esac
done
# A unit whose file is gone but which still runs ($STUB_DIR/not-found-units, "not-found active"): disable cannot reach it.
if [ "$1" = disable ]; then
    for unit in $(cat "$STUB_DIR/not-found-units" 2>/dev/null); do
        case " $* " in *" $unit "*) exit 1 ;; esac
    done
fi
printf 'systemctl %s\n' "$*" >>"$STUB_DIR/calls"
exit 0
EOF
cat >"$BIN/nft" <<'EOF'
#!/bin/bash
printf 'nft %s\n' "$*" >>"$STUB_DIR/calls"
exit 0
EOF
cat >"$BIN/id" <<'EOF'
#!/bin/bash
[ "$1" = "-u" ] && exit 0
grep -qxF -- "$1" "$STUB_DIR/users" 2>/dev/null
EOF
cat >"$BIN/userdel" <<'EOF'
#!/bin/bash
printf 'userdel %s\n' "$*" >>"$STUB_DIR/calls"
sed -i "\#^$1\$#d" "$STUB_DIR/users"
EOF
chmod +x "$BIN"/*
PATH="$BIN:$PATH"

calls() { sed "s#$TMP#ROOT#g" "$STUB_DIR/calls"; }
logged() { grep -qxF -- "$1" <<<"$(calls)" && echo yes || echo no; }
there() { [ -e "$1" ] || [ -L "$1" ] && echo yes || echo no; }
reset() {
    : >"$STUB_DIR/calls"
    : >"$STUB_DIR/users"
    : >"$STUB_DIR/networks"
    : >"$STUB_DIR/images"
    : >"$STUB_DIR/containers"
    : >"$STUB_DIR/volumes"
    : >"$STUB_DIR/volume-dates"
    rm -f "$STUB_DIR/core-running" "$STUB_DIR/core-delete-fails" "$STUB_DIR/compose-config.json"
    ENGINE_VOLUMES=()
}

# An engine tree with one account, the two scripts an uninstall runs, and core up.
stack() {
    mkdir -p "$ENGINE_DIR/scripts" "$ENGINE_DIR/users/alice"
    printf 'services: {}\n' >"$ENGINE_DIR/docker-compose.yml"
    printf 'services: {}\n' >"$ENGINE_DIR/users/alice/docker-compose.yml"
    printf '#!/bin/bash\nprintf "firewall %%s\\n" "$*" >>"$STUB_DIR/calls"\n' >"$ENGINE_DIR/scripts/firewall.sh"
    printf '#!/bin/bash\nprintf "sysbox %%s\\n" "$*" >>"$STUB_DIR/calls"\n' >"$ENGINE_DIR/scripts/install-sysbox.sh"
    mkdir -p "$HOME_DIR/alice"
    echo alice >>"$STUB_DIR/users"
    touch "$STUB_DIR/core-running"
}

reset
stack
REMOVE_SYSBOX=1
KEEP_PROJECTS=0
REMOVE_FIREWALL=0
uninstall_engine_stack >/dev/null
check "the accounts go through the engine, before the runtime that stops every container" \
    "firewall --unhook|docker compose -f ROOT/opt/panelalpha/shared-hosting/docker-compose.yml ps --status running --services|docker compose -f ROOT/opt/panelalpha/shared-hosting/docker-compose.yml exec -T core php artisan project:delete --all --force|docker compose -f ROOT/opt/panelalpha/shared-hosting/docker-compose.yml --profile * down -v --remove-orphans|sysbox --uninstall" \
    "$(paste -sd'|' <<<"$(calls | grep -v ' config --format json$')")"
check "the stack goes down with every profile, so a service the host's profiles leave out goes too" "yes" \
    "$(logged 'docker compose -f ROOT/opt/panelalpha/shared-hosting/docker-compose.yml --profile * down -v --remove-orphans')"
check "the engine directory is gone" "no" "$(there "$ENGINE_DIR")"

reset
stack
rm -f "$STUB_DIR/core-running"
uninstall_engine_stack >/dev/null 2>&1
check "without core the account is cleaned by hand instead" "yes" \
    "$(logged "docker compose -f ROOT/opt/panelalpha/shared-hosting/users/alice/docker-compose.yml down -v --remove-orphans")"
check "the home and the OS account go with it" "no/yes" "$(there "$HOME_DIR/alice")/$(logged 'userdel alice')"
check "nothing asks the engine to delete anything" "0" "$(calls | grep -c 'project:delete')"

reset
mkdir -p "$PANELALPHA_DIR/log/engine-installs" "$PANELALPHA_DIR/log/letsencrypt" "$PANELALPHA_DIR/log/change-webserver" \
    "$PANELALPHA_DIR/log/prewarm" "$PANELALPHA_DIR/tmp/engine" "$PANELALPHA_DIR/backups/local" "$PANELALPHA_DIR/app-lite"
touch "$PANELALPHA_DIR/engine-installer.sh" "$PANELALPHA_DIR/panelalpha-installer.sh" "$PANELALPHA_DIR/installer-origin" \
    "$PANELALPHA_DIR/lock" "$PANELALPHA_DIR/.panelalpha-install-id" "$PANELALPHA_DIR/log/letsencrypt/renew.log" \
    "$PANELALPHA_DIR/log/prewarm/latest"
printf 'services: {}\n' >"$PANELALPHA_DIR/app-lite/docker-compose.yml"
mkdir -p "$HOME_DIR/.panelalpha-unzip-stage" "$HOME_DIR/.panelalpha-write-stage" "$HOME_DIR/.panelalpha-restore-stage" \
    "$HOME_DIR/alice" "$CACHE_ROOT/projects/alice" "$COMPOSER_CACHE_ROOT/alice" "$CRON_DIR" "$LOCAL_BIN_DIR" "$ENGINE_CONF_DIR"
touch "$CRON_DIR/panelalpha-letsencrypt" "$LOCAL_BIN_DIR/pae" "$LOCAL_BIN_DIR/pae-artisan" "$ENGINE_CONF_DIR/paengine.yaml"
out=$(clean_engine_sidecars 2>&1)
check "the engine's installer goes" "no" "$(there "$PANELALPHA_DIR/engine-installer.sh")"
check "the files the panel's installer reads stay while the panel is installed" "yes yes yes yes" \
    "$(there "$PANELALPHA_DIR/panelalpha-installer.sh") $(there "$PANELALPHA_DIR/installer-origin") $(there "$PANELALPHA_DIR/lock") $(there "$PANELALPHA_DIR/.panelalpha-install-id")"
check "its log directories go" "no no no no" \
    "$(there "$PANELALPHA_DIR/log/letsencrypt") $(there "$PANELALPHA_DIR/log/change-webserver") $(there "$PANELALPHA_DIR/log/prewarm") $(there "$PANELALPHA_DIR/log/engine-installs")"
check "the empty default store goes with the backups directory, unreported" "no no" \
    "$(there "$PANELALPHA_DIR/backups") $(grep -qF 'backups are left' <<<"$out" && echo yes || echo no)"
check "the staging trees and build caches go" "no no no no no" \
    "$(there "$HOME_DIR/.panelalpha-unzip-stage") $(there "$HOME_DIR/.panelalpha-write-stage") $(there "$HOME_DIR/.panelalpha-restore-stage") $(there "$CACHE_ROOT") $(there "$COMPOSER_CACHE_ROOT")"
check "the cron job, the wrapper binaries and their config go" "no no no no" \
    "$(there "$CRON_DIR/panelalpha-letsencrypt") $(there "$LOCAL_BIN_DIR/pae") $(there "$LOCAL_BIN_DIR/pae-artisan") $(there "$ENGINE_CONF_DIR/paengine.yaml")"
check "project homes and the panel stay" "yes yes" "$(there "$HOME_DIR/alice") $(there "$PANELALPHA_DIR/app-lite/docker-compose.yml")"

rm -rf "$PANELALPHA_DIR/app-lite"
clean_engine_sidecars >/dev/null
check "without a panel the installer's shared files go too" "no no no no" \
    "$(there "$PANELALPHA_DIR/panelalpha-installer.sh") $(there "$PANELALPHA_DIR/installer-origin") $(there "$PANELALPHA_DIR/lock") $(there "$PANELALPHA_DIR/.panelalpha-install-id")"

mkdir -p "$PANELALPHA_DIR/backups/local/alice" "$PANELALPHA_DIR/backups/offsite"
printf 'x\n' >"$PANELALPHA_DIR/backups/engine-abc-20260101.tgz"
printf 'x\n' >"$PANELALPHA_DIR/backups/local/alice/b1.tar.gz"
out=$(clean_engine_sidecars 2>&1)
check "engine and project backups stay and are reported" "yes yes yes" \
    "$(grep -qF 'backups are left' <<<"$out" && echo yes || echo no) $(there "$PANELALPHA_DIR/backups/engine-abc-20260101.tgz") $(there "$PANELALPHA_DIR/backups/local/alice/b1.tar.gz")"
check "an empty store beside them goes" "no" "$(there "$PANELALPHA_DIR/backups/offsite")"

reset
printf '%s\n' pash-tenants pash-default-network panelalpha-build >"$STUB_DIR/networks"
remove_docker_network >/dev/null
check "every network the engine made goes" "no no no" \
    "$(grep -qxF pash-tenants "$STUB_DIR/networks" && echo yes || echo no) $(grep -qxF pash-default-network "$STUB_DIR/networks" && echo yes || echo no) $(grep -qxF panelalpha-build "$STUB_DIR/networks" && echo yes || echo no)"
check "and the tenant guard's nft table with them" "yes" "$(logged 'nft delete table bridge pa_tenants')"

reset
cat >"$STUB_DIR/images" <<EOF
ghcr.io/panelalpha/engine-core:v2.3.0
panelalpha/php:8.3-apache-bookworm-pa20261007
panelalpha/ruby:3.3-slim-bookworm-pa0c53db49
$TN_LOOPBACK:5000/panelalpha/php:8.3-apache-bookworm-pa20261007
moby/buildkit:v0.34.1
ghcr.io/regclient/regctl:v0.11.7
certbot/certbot:latest
nginx:alpine
python:3.13-slim
EOF
ENGINE_IMAGES=(registry:3.1.1)
PURGE_IMAGES=0
out=$(purge_engine_images_if_requested 2>&1)
check "without --purge-images the images are listed" "yes" "$(grep -qF 'panelalpha/ruby:3.3-slim-bookworm-pa0c53db49' <<<"$out" && echo yes || echo no)"
check "and none is removed" "0" "$(grep -c '^docker rmi' "$STUB_DIR/calls")"

reset
cat >"$STUB_DIR/images" <<EOF
ghcr.io/panelalpha/engine-core:v2.3.0
panelalpha/php:8.3-apache-bookworm-pa20261007
panelalpha/ruby:3.3-slim-bookworm-pa0c53db49
$TN_LOOPBACK:5000/panelalpha/php:8.3-apache-bookworm-pa20261007
$TN_LOOPBACK:5000/ghcr.io/railwayapp/railpack-builder:v0.15.1
ghcr.io/railwayapp/railpack-frontend:latest
moby/buildkit:v0.34.1
ghcr.io/regclient/regctl:v0.11.7
certbot/certbot:latest
nginx:alpine
python:3.13-slim
node:22-bookworm
maven:3.9-eclipse-temurin-21
oven/bun:1
EOF
ENGINE_IMAGES=(registry:3.1.1)
PURGE_IMAGES=1
purge_engine_images_if_requested >/dev/null
check "with --purge-images every image the engine built, cached or pulled goes" \
    "$(printf '%s\n' "$TN_LOOPBACK":5000/panelalpha/php:8.3-apache-bookworm-pa20261007 "$TN_LOOPBACK":5000/ghcr.io/railwayapp/railpack-builder:v0.15.1 ghcr.io/railwayapp/railpack-frontend:latest certbot/certbot:latest ghcr.io/panelalpha/engine-core:v2.3.0 ghcr.io/regclient/regctl:v0.11.7 moby/buildkit:v0.34.1 panelalpha/php:8.3-apache-bookworm-pa20261007 panelalpha/ruby:3.3-slim-bookworm-pa0c53db49 registry:3.1.1 | LC_ALL=C sort | paste -sd' ')" \
    "$(sed -n 's/^docker rmi -f //p' "$STUB_DIR/calls" | tr ' ' '\n' | LC_ALL=C sort | paste -sd' ')"
check "images from elsewhere on the host stay" "no no" \
    "$(grep -q nginx:alpine "$STUB_DIR/calls" && echo yes || echo no) $(grep -q python:3.13-slim "$STUB_DIR/calls" && echo yes || echo no)"
check "and so do the public images project builds pulled, as uninstall.md says" "0" \
    "$(grep -cE 'node:22-bookworm|maven:3\.9-eclipse-temurin-21|oven/bun:1' "$STUB_DIR/calls")"

if command -v jq >/dev/null 2>&1; then
    reset
    mkdir -p "$(dirname "$DOCKER_DAEMON_JSON")"
    cat >"$DOCKER_DAEMON_JSON" <<EOF
{
  "bip": "$TN_DOCKER_BRIDGE_GATEWAY/16",
  "features": {"time-namespaces": false},
  "registry-mirrors": ["http://$TN_LOOPBACK:5001", "https://mirror.example"]
}
EOF
    remove_engine_daemon_json >/dev/null
    check "the installer's mirror entry goes" "https://mirror.example" \
        "$(jq -r '.["registry-mirrors"] | join(",")' "$DOCKER_DAEMON_JSON")"
    check "everything else in daemon.json is kept" "$TN_DOCKER_BRIDGE_GATEWAY/16 false" \
        "$(jq -r '.bip, .features["time-namespaces"]' "$DOCKER_DAEMON_JSON" | paste -sd' ')"
    check "the daemon is reloaded" "yes" "$(logged 'systemctl reload docker')"

    cat >"$DOCKER_DAEMON_JSON" <<EOF
{"registry-mirrors": ["http://$TN_LOOPBACK:5001"]}
EOF
    remove_engine_daemon_json >/dev/null
    check "a list holding only that entry loses it rather than staying empty" "{}" \
        "$(jq -cS . "$DOCKER_DAEMON_JSON")"

    printf '{"registry-mirrors": ["https://mirror.example"]}\n' >"$DOCKER_DAEMON_JSON"
    cp "$DOCKER_DAEMON_JSON" "$TMP/daemon.before"
    remove_engine_daemon_json >/dev/null
    check "a daemon.json without it is not touched" "yes" "$(cmp -s "$DOCKER_DAEMON_JSON" "$TMP/daemon.before" && echo yes || echo no)"
fi

reset
printf 'dind-alice\n' >"$STUB_DIR/containers"
printf 'abc123def456\n' >"$STUB_DIR/volumes"
mkdir -p "$HOME_DIR/alice"
KEEP_PROJECTS=0
out=$(warn_leftovers 2>&1)
check "a container or volume left behind is named" "yes yes" \
    "$(grep -qF dind-alice <<<"$out" && echo yes || echo no) $(grep -qF abc123def456 <<<"$out" && echo yes || echo no)"
check "so is a home directory" "yes" "$(grep -qF "$HOME_DIR/alice" <<<"$out" && echo yes || echo no)"
KEEP_PROJECTS=1
check "kept projects are not reported as leftovers" "no" "$(warn_leftovers 2>&1 | grep -qF 'Home directories' && echo yes || echo no)"
KEEP_PROJECTS=0

# What the engine set up on the host goes with it.
reset
remove_boot_units >/dev/null
remove_docker_network >/dev/null
units=(panelalpha-home-mounts.service panelalpha-quota.service panelalpha-tenant-guard.service panelalpha-tenant-bind.service)
check "the boot units are stopped as well as disabled, so none stays 'not-found active'" "yes yes yes yes" \
    "$(for u in "${units[@]}"; do logged "systemctl disable --now $u"; done | tr '\n' ' ' | sed 's/ $//')"
check "  and their state is cleared" "yes yes yes yes" \
    "$(for u in "${units[@]}"; do logged "systemctl reset-failed $u"; done | tr '\n' ' ' | sed 's/ $//')"

reset
echo panelalpha-quota.service >"$STUB_DIR/missing-units"
remove_boot_units >/dev/null
check "a host without the quota unit (no quota_v2) still stops the home mounts unit" "yes yes" \
    "$(logged 'systemctl disable --now panelalpha-home-mounts.service') $(logged 'systemctl reset-failed panelalpha-home-mounts.service')"
rm -f "$STUB_DIR/missing-units"

# The -bind unit file is normally gone by then, and a call naming both would leave tenant-guard "not-found active".
reset
echo panelalpha-tenant-bind.service >"$STUB_DIR/missing-units"
remove_docker_network >/dev/null
check "a host without the tenant-bind unit still stops and clears tenant-guard" "yes yes" \
    "$(logged 'systemctl disable --now panelalpha-tenant-guard.service') $(logged 'systemctl reset-failed panelalpha-tenant-guard.service')"
rm -f "$STUB_DIR/missing-units"

# A unit already "not-found active" is not stopped by disable --now; stop reaches it.
reset
echo panelalpha-tenant-guard.service >"$STUB_DIR/not-found-units"
remove_docker_network >/dev/null
check "a tenant-guard unit whose file is already gone is still stopped, then cleared" "yes yes" \
    "$(logged 'systemctl stop panelalpha-tenant-guard.service') $(logged 'systemctl reset-failed panelalpha-tenant-guard.service')"
check "  after the reload that forgets its file" "yes" \
    "$([ "$(grep -nxF 'systemctl daemon-reload' "$STUB_DIR/calls" | head -1 | cut -d: -f1)" -lt "$(grep -nxF 'systemctl stop panelalpha-tenant-guard.service' "$STUB_DIR/calls" | cut -d: -f1)" ] && echo yes || echo no)"
rm -f "$STUB_DIR/not-found-units"

reset
stack
mkdir -p "$FAIL2BAN_DIR/jail.d" "$FAIL2BAN_DIR/action.d"
touch "$FAIL2BAN_DIR/jail.d/panelalpha.local" "$FAIL2BAN_DIR/action.d/panelalpha-ufw.conf" "$FAIL2BAN_DIR/jail.d/other.local"
REMOVE_FIREWALL=0
uninstall_firewall >/dev/null
check "with ufw kept, the engine's fail2ban jail and action still go" "no no" \
    "$(there "$FAIL2BAN_DIR/jail.d/panelalpha.local") $(there "$FAIL2BAN_DIR/action.d/panelalpha-ufw.conf")"
check "  another jail stays, and fail2ban is restarted" "yes yes" "$(there "$FAIL2BAN_DIR/jail.d/other.local") $(logged 'systemctl restart fail2ban')"
check "  and ufw is only unhooked" "yes" "$(logged 'firewall --unhook')"
reset
uninstall_firewall >/dev/null
check "no jail, no fail2ban restart" "no" "$(logged 'systemctl restart fail2ban')"

reset
stack
mkdir -p "$FAIL2BAN_DIR/filter.d"
touch "$FAIL2BAN_DIR/filter.d/panelalpha-sshd.conf" "$FAIL2BAN_DIR/filter.d/panelalpha-api.conf" \
    "$FAIL2BAN_DIR/filter.d/sshd.conf" "$FAIL2BAN_DIR/panelalpha-ignoreip" "$FAIL2BAN_DIR/panelalpha-api-ignoreip"
uninstall_firewall >/dev/null
check "the jail's filters and trusted lists go too, though the jail file was gone" "no no no no" \
    "$(there "$FAIL2BAN_DIR/filter.d/panelalpha-sshd.conf") $(there "$FAIL2BAN_DIR/filter.d/panelalpha-api.conf") $(there "$FAIL2BAN_DIR/panelalpha-ignoreip") $(there "$FAIL2BAN_DIR/panelalpha-api-ignoreip")"
check "  fail2ban's own filter stays" "yes" "$(there "$FAIL2BAN_DIR/filter.d/sshd.conf")"

reset
mkdir -p "$(dirname "$DOCKER_DAEMON_JSON")"
echo '{}' >"$DOCKER_DAEMON_JSON"
for t in 1765000001 1765000002 1765000003; do echo '{}' >"$DOCKER_DAEMON_JSON.bak.$t"; done
out=$(remove_daemon_json_backups)
check "the copies the Sysbox setup kept of daemon.json go" "0" "$(find "$(dirname "$DOCKER_DAEMON_JSON")" -name 'daemon.json.bak.*' | wc -l)"
check "  daemon.json stays" "yes" "$(there "$DOCKER_DAEMON_JSON")"
check "  and it says how many" "info:Removed 3 copies of $DOCKER_DAEMON_JSON the Sysbox setup kept" "$out"
check "none, nothing said" "" "$(remove_daemon_json_backups)"

reset
mkdir -p "$LETSENCRYPT_DIR/live/$LE_IP_CERT_NAME"
printf '#!/bin/bash\nexit 0\n' >"$BIN/sysbox-runc"
printf '#!/bin/bash\nexit 0\n' >"$BIN/ufw"
chmod +x "$BIN/sysbox-runc" "$BIN/ufw"
REMOVE_FIREWALL=0
REMOVE_SYSBOX=0
out=$(report_kept 2>&1)
check "what stays is listed: the address's certificate" "1" "$(grep -c "certbot delete --cert-name $LE_IP_CERT_NAME" <<<"$out")"
check "  Sysbox and the flag that removes it" "1" "$(grep -c 'Sysbox (sysbox-ce.*--remove-sysbox' <<<"$out")"
check "  ufw, on" "1" "$(grep -c 'ufw, on, with the SSH allow' <<<"$out")"
check "  the installer's packages" "1" "$(grep -c 'packages the installer added' <<<"$out")"
REMOVE_SYSBOX=1
REMOVE_FIREWALL=1
rm -rf "$LETSENCRYPT_DIR"
out=$(report_kept 2>&1)
check "what was removed is not listed" "0 0 0" \
    "$(grep -c 'Sysbox' <<<"$out") $(grep -c 'ufw, on' <<<"$out") $(grep -c 'certbot' <<<"$out")"
rm -f "$BIN/sysbox-runc" "$BIN/ufw"
REMOVE_SYSBOX=0
REMOVE_FIREWALL=0

# down -v leaves a declared volume without Compose labels (an older install made it); only the engine's go.
reset
printf '%s\n' shared-hosting_database-core-data shared-hosting_database-pgsql-data other_data >"$STUB_DIR/volumes"
ENGINE_VOLUMES=(shared-hosting_core-storage shared-hosting_database-core-data shared-hosting_database-pgsql-data)
out=$(remove_engine_volumes)
check "a declared volume down -v left without labels goes" "yes" "$(logged 'docker volume rm shared-hosting_database-core-data')"
check "  and so does the profiled pgsql service's" "yes" "$(logged 'docker volume rm shared-hosting_database-pgsql-data')"
check "  one already gone is not removed again" "no" "$(logged 'docker volume rm shared-hosting_core-storage')"
check "  a volume the engine does not declare stays" "no other_data" \
    "$(logged 'docker volume rm other_data') $(paste -sd' ' "$STUB_DIR/volumes")"
check "  and it says which" \
    "info:Removed the engine's Docker volumes compose left: shared-hosting_database-core-data shared-hosting_database-pgsql-data" "$out"
check "  the foreign one is still listed as a leftover" "yes" \
    "$(KEEP_PROJECTS=1 warn_leftovers 2>&1 | grep -qxF other_data && echo yes || echo no)"

if command -v jq >/dev/null 2>&1; then
    reset
    stack
    cat >"$STUB_DIR/compose-config.json" <<'JSON'
{"name": "shared-hosting", "volumes": {
  "core-storage": {"name": "shared-hosting_core-storage"},
  "database-core-data": {"name": "shared-hosting_database-core-data"},
  "database-pgsql-data": {"name": "shared-hosting_database-pgsql-data"},
  "operator-data": {"name": "operator-data", "external": true}}}
JSON
    check "the declared volumes are read with every profile, external ones left out" \
        "shared-hosting_core-storage shared-hosting_database-core-data shared-hosting_database-pgsql-data" \
        "$(collect_engine_volumes | LC_ALL=C sort | paste -sd' ')"
    check "  from the engine's compose file" "yes" \
        "$(logged 'docker compose -f ROOT/opt/panelalpha/shared-hosting/docker-compose.yml --profile * config --format json')"

    reset
    stack
    cat >"$STUB_DIR/compose-config.json" <<'JSON'
{"name": "shared-hosting", "volumes": {
  "database-core-data": {"name": "shared-hosting_database-core-data"},
  "database-pgsql-data": {"name": "shared-hosting_database-pgsql-data"},
  "operator-data": {"name": "operator-data", "external": true}}}
JSON
    printf '%s\n' shared-hosting_database-core-data shared-hosting_database-pgsql-data operator-data other_data >"$STUB_DIR/volumes"
    uninstall_engine_stack >/dev/null
    check "an uninstall removes the engine's database volumes compose left" "yes yes" \
        "$(logged 'docker volume rm shared-hosting_database-core-data') $(logged 'docker volume rm shared-hosting_database-pgsql-data')"
    check "  and keeps an external one and a foreign one" "operator-data other_data" "$(paste -sd' ' "$STUB_DIR/volumes")"

    reset
    stack
    cat >"$STUB_DIR/compose-config.json" <<'JSON'
{"name": "shared-hosting", "volumes": {
  "database-core-data": {"name": "shared-hosting_database-core-data"},
  "database-users-data": {"name": "shared-hosting_database-users-data"},
  "database-pgsql-data": {"name": "shared-hosting_database-pgsql-data"}}}
JSON
    printf '%s\n' shared-hosting_database-core-data shared-hosting_database-users-data shared-hosting_database-pgsql-data >"$STUB_DIR/volumes"
    KEEP_PROJECTS=1
    uninstall_engine_stack >/dev/null
    KEEP_PROJECTS=0
    check "with --keep-projects the stack goes down without -v" "yes no" \
        "$(logged 'docker compose -f ROOT/opt/panelalpha/shared-hosting/docker-compose.yml --profile * down --remove-orphans') $(calls | grep -q ' down -v' && echo yes || echo no)"
    check "  the engine's own volumes still go by name" "yes" "$(logged 'docker volume rm shared-hosting_database-core-data')"
    check "  and the projects' databases stay" "shared-hosting_database-users-data shared-hosting_database-pgsql-data" \
        "$(paste -sd' ' "$STUB_DIR/volumes")"
fi

reset
mkdir -p "$ENGINE_DIR"
since=$(engine_dir_since)
check "the engine directory's age is read" "yes" "$([ -n "$since" ] && [ "$since" -gt 0 ] && echo yes || echo no)"
ENGINE_SINCE=1765000000
printf '%s\n' oldvol newvol1 newvol2 >"$STUB_DIR/volumes"
printf '%s\n' 'oldvol 2025-12-01T00:00:00Z' 'newvol1 2026-12-06T01:00:00Z' 'newvol2 2026-12-06T02:00:00+01:00' >"$STUB_DIR/volume-dates"
out=$(remove_engine_anonymous_volumes)
check "only anonymous, dangling volumes are listed" "yes" "$(logged 'docker volume ls -q --filter dangling=true --filter label=com.docker.volume.anonymous')"
check "the ones made since the engine came go" "yes yes" "$(logged 'docker volume rm newvol1') $(logged 'docker volume rm newvol2')"
check "one from before stays" "no" "$(logged 'docker volume rm oldvol')"
check "and it says how many" "info:Removed 2 anonymous Docker volumes the engine left" "$out"
reset
ENGINE_SINCE=''
printf '%s\n' newvol1 >"$STUB_DIR/volumes"
remove_engine_anonymous_volumes >/dev/null
check "with no install time nothing is removed" "0" "$(grep -c '^docker volume rm' "$STUB_DIR/calls")"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
