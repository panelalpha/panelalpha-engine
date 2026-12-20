#!/bin/bash
# shellcheck disable=SC2034 # the extracted functions read the globals this file sets
#
# installer.sh's VM image modes: --prepare-image and --first-boot refuse what they cannot honour, a first boot takes
# the edition and host choices the image was prepared with unless told otherwise, a plain run on a clone still
# waiting for its first boot stops, and the panel's setup link: a token made for a fresh panel deploy, kept out of
# logs, and written to root's setup file on a clone.
#
#   bash tests/scripts/installer-image-mode.test.sh

set -uo pipefail

. "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/test-network.sh"

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

for fn in random_alnum prepared_image_file prepared_image_waiting prepared_image_value load_prepared_image_choices \
    image_mode_flags_conflict settle_image_mode_flags panel_has_env panel_env_value panel_setup_needs_token \
    panel_setup_token panel_setup_url enter_image_mode enter_first_boot write_setup_file setup_file_lines \
    firewall_open_ports secret_screen check_disk_space write_prepared_image_marker \
    image_release_in_place cloudflare_address_ranges update_recipes update_recipes_in_background; do
    sed -n "/^${fn}() {/,/^}\$/p" "$SCRIPT_DIR/installer.sh" >>"$W/funcs.sh"
done
# shellcheck source=/dev/null
source "$W/funcs.sh"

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

echo_error() {
    echo "ERROR: $*"
    exit 1
}
echo_info() { echo "INFO: $*"; }
seal_prepared_image() { echo sealed; }
panel_admin_url() { echo "admin-url"; }
deploy_retry_command() { echo "installer.sh --deploy-only"; }

PANELALPHA_DIR="$W/opt"
PREPARED_IMAGE_DIR="$W/opt/image"
SETUP_FILE="$W/root/panelalpha-setup.txt"
mkdir -p "$PREPARED_IMAGE_DIR"

reset() {
    PREPARE_IMAGE=0 FIRST_BOOT=0 SEAL_IMAGE=0 IF_MISSING=0 UPDATE_ON_FIRST_BOOT=0
    DEPLOY_REPO='' HUB_CODE='' IMPORT_1X='' MIGRATE_V1=0 DEPLOY_ONLY=0 UPDATE_ENGINE=0
    DEPLOY_EDITION='' DEPLOY_IMAGE='' DEPLOY_IMAGE_TAG=''
    PHP_WEBSERVER='' DIND_RUNTIME='' DOCKER_NETWORK_MTU='' INSTALL_SYSBOX='' HARDEN=''
    NO_CERT_REQUEST=0 UPGRADE=1 ENGINE_OP=''
    DEPLOY_ENV_VARS=() PANEL_ENV_ARGS=() PANEL_SETUP_TOKEN='' PANEL_DEPLOY_OP=install PANEL_HUB_CODE=''
    DEPLOY_PROJECT_URL='' DEPLOY_FAILED=0 DEPLOY_ERROR='' API_URL=''
    rm -rf "$PANELALPHA_DIR/shared-hosting" "$PREPARED_IMAGE_DIR/prepared.env"
}

prepared() {
    cat >"$PREPARED_IMAGE_DIR/prepared.env" <<'EOF'
ENGINE_COMMIT=0123abcd
EDITION=single-server-community
IMAGE=ghcr.io/panelalpha/single-server-community
IMAGE_TAG=2.6.0
PHP_WEBSERVER=nginx
DIND_RUNTIME=sysbox-runc
MTU=1450
INSTALL_SYSBOX=1
HARDEN=1
EOF
}

conflict() { image_mode_flags_conflict | cut -d: -f1; }

echo "flags"
reset; PREPARE_IMAGE=1; FIRST_BOOT=1
check "--prepare-image with --first-boot" "--prepare-image builds the image and --first-boot runs on its clones" "$(conflict)"
reset; PREPARE_IMAGE=1; DEPLOY_REPO=https://github.com/acme/app
check "--prepare-image with --repo" "--prepare-image deploys nothing and connects nothing" "$(conflict)"
reset; PREPARE_IMAGE=1; UPDATE_ENGINE=1
check "--prepare-image with --update-engine" "--prepare-image needs a fresh host" "$(conflict)"
reset; SEAL_IMAGE=1; FIRST_BOOT=1
check "--seal with --first-boot" "--seal ends an image build; --first-boot runs on its clones." "$(conflict)"
reset; UPDATE_ON_FIRST_BOOT=1
check "--update-on-first-boot without --prepare-image" "--update-on-first-boot is a choice of an image build" "$(conflict)"
reset; PREPARE_IMAGE=1; UPDATE_ON_FIRST_BOOT=1
check "--prepare-image --update-on-first-boot" "" "$(conflict)"
mkdir -p "$PANELALPHA_DIR/shared-hosting" && printf 'abc123\n' >"$PANELALPHA_DIR/shared-hosting/version"
write_prepared_image_marker
check "  and the image keeps the choice for its servers" "1" "$(prepared_image_value UPDATE_ON_FIRST_BOOT)"
reset; PREPARE_IMAGE=1
write_prepared_image_marker
check "  an image built without it says 0" "0" "$(prepared_image_value UPDATE_ON_FIRST_BOOT)"
reset; PREPARE_IMAGE=1; SEAL_IMAGE=1
check "--prepare-image --seal is one build" "" "$(conflict)"
settle_image_mode_flags
check "  that asks for no certificate (a clone has its own address)" "1" "$NO_CERT_REQUEST"
reset; PREPARE_IMAGE=1; FIRST_BOOT=1
settle_image_mode_flags 2>/dev/null
check "a conflict stops the run" "1" "$?"

echo "first boot takes the image's choices"
reset; prepared; FIRST_BOOT=1
settle_image_mode_flags
check "edition, image and tag" "single-server-community ghcr.io/panelalpha/single-server-community 2.6.0" \
    "$DEPLOY_EDITION $DEPLOY_IMAGE $DEPLOY_IMAGE_TAG"
check "webserver, runtime, MTU, sysbox, hardening" "nginx sysbox-runc 1450 1 1" \
    "$PHP_WEBSERVER $DIND_RUNTIME $DOCKER_NETWORK_MTU $INSTALL_SYSBOX $HARDEN"
check "and installs no package updates" "0" "$UPGRADE"
reset; prepared; FIRST_BOOT=1; DEPLOY_EDITION=single-server-pro; PHP_WEBSERVER=apache
settle_image_mode_flags
check "an edition given at first boot wins, the image's tag is not taken" "single-server-pro  apache" \
    "$DEPLOY_EDITION $DEPLOY_IMAGE_TAG $PHP_WEBSERVER"

echo "which run this is"
reset; PREPARE_IMAGE=1
enter_image_mode
check "prepare on a host with no engine: an install" "install" "$ENGINE_OP"
reset; PREPARE_IMAGE=1; mkdir -p "$PANELALPHA_DIR/shared-hosting"; : >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
check "prepare on a host with an engine: refused" "ERROR" "$( (enter_image_mode) | cut -d: -f1)"
reset; prepared; FIRST_BOOT=1
enter_image_mode
check "first boot on a prepared clone: an install" "install" "$ENGINE_OP"
check "  with apt's lists taken as fresh (offline-capable)" "1" "${PANELALPHA_APT_UPDATED:-}"
reset; FIRST_BOOT=1; mkdir -p "$PANELALPHA_DIR/shared-hosting"; : >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
check "first boot that already ran: nothing to do" "INFO: This host's first boot already ran; nothing to do" \
    "$( (enter_image_mode) )"
reset; FIRST_BOOT=1
check "first boot on a host that was never prepared: refused" "ERROR" "$( (enter_image_mode) | cut -d: -f1)"
reset; prepared
check "a plain run on a clone waiting for its first boot: refused" "ERROR" "$( (enter_image_mode) | cut -d: -f1)"
reset; SEAL_IMAGE=1
check "--seal alone seals and stops" "sealed" "$( (enter_image_mode) )"
reset; IF_MISSING=1; mkdir -p "$PANELALPHA_DIR/shared-hosting"; : >"$PANELALPHA_DIR/shared-hosting/docker-compose.yml"
check "--if-missing on an installed engine: nothing to do" "INFO" "$( (enter_image_mode) | cut -d: -f1)"
reset; IF_MISSING=1
enter_image_mode
check "--if-missing on a bare host: the install goes on" "" "$ENGINE_OP"

echo "the panel's setup token"
reset; DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community
panel_setup_token
check "a fresh panel install gets a 32-character token" "32" "${#PANEL_SETUP_TOKEN}"
check "  passed to the panel" "--env-var=PANELALPHA_SETUP_TOKEN=${PANEL_SETUP_TOKEN}" "${PANEL_ENV_ARGS[*]}"
DEPLOY_PROJECT_URL="https://$(tn_host PUBLIC 7)/"
check "  and the setup URL carries it" "https://$(tn_host PUBLIC 7)/setup/${PANEL_SETUP_TOKEN}" "$(panel_setup_url)"
reset; DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community; DEPLOY_ENV_VARS=(PANELALPHA_SETUP_TOKEN=vultrT0ken)
panel_setup_token
check "the caller's token (Vultr's App Variable) is used, not a second one" "vultrT0ken 0" \
    "$PANEL_SETUP_TOKEN ${#PANEL_ENV_ARGS[@]}"
for opt_out in PANELALPHA_USER_PASSWORD=x PANELALPHA_HUB_CODE=x PANELALPHA_SETUP_TOKEN_HASH=x; do
    reset; DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community; DEPLOY_ENV_VARS=("$opt_out")
    panel_setup_token
    check "no token with ${opt_out%%=*}" "" "$PANEL_SETUP_TOKEN"
done
reset; DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community; PANEL_HUB_CODE=abc
panel_setup_token
check "no token with --hub-code" "" "$PANEL_SETUP_TOKEN"
reset; DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community; PANEL_DEPLOY_OP=update
panel_setup_token
check "no token for a panel update" "" "$PANEL_SETUP_TOKEN"
reset; DEPLOY_REPO=https://github.com/acme/app
panel_setup_token
check "no token for a repo deploy" "" "$PANEL_SETUP_TOKEN"

echo "the setup file"
ufw() {
    printf 'Status: active\n\nTo                         Action      From\n'
    printf '22/tcp                     ALLOW       Anywhere\n443                        ALLOW       Anywhere\n'
    printf '2011/tcp                   ALLOW       Anywhere\n22/tcp (v6)                ALLOW       Anywhere (v6)\n'
}
reset; DEPLOY_IMAGE=ghcr.io/panelalpha/single-server-community; PANEL_SETUP_TOKEN=s3cret
DEPLOY_PROJECT_URL="https://$(tn_host PUBLIC 7)"; API_URL="https://$(tn_host PUBLIC 7):2011/api"
write_setup_file
check "root's alone" "600" "$(stat -c %a "$SETUP_FILE")"
check "the panel, its setup link, the API and the open ports" \
    "Panel:         https://$(tn_host PUBLIC 7)
Finish setup:  https://$(tn_host PUBLIC 7)/setup/s3cret
Engine API:    https://$(tn_host PUBLIC 7):2011/api
Open ports:    2011/tcp 22/tcp 443" "$(sed -n '3,6p' "$SETUP_FILE")"
PANEL_SETUP_TOKEN=''; PANEL_DEPLOY_OP=update
check "a panel an earlier attempt deployed: how to get a new link" \
    "Finish setup:  a new link, if no admin exists yet: php artisan panel:setup-url in the panel's container" \
    "$(setup_file_lines | sed -n 4p)"
DEPLOY_FAILED=1; DEPLOY_ERROR="deploy of the panel failed"
check "a failed deploy: why, and how to try again" \
    "The panel was not deployed: deploy of the panel failed
Try again:     installer.sh --deploy-only" "$(setup_file_lines | sed -n '3,4p')"

echo "disk space"
df() { printf 'Filesystem 1B-blocks Used Available Use%% Mounted\n/dev/vda1 0 0 %s 0%% /\n' "$((14 * 1024 * 1024 * 1024))"; }
echo_warning() { :; }
reset; ENGINE_OP=install; MIGRATE_V1=0; FIRST_BOOT=1
check "a clone's first boot with 14G free: the engine is already on the disk" \
    "INFO: Disk space check passed (10G required)." "$( (check_disk_space) )"
FIRST_BOOT=0
check "a fresh install with 14G free: refused" "ERROR: Not enough disk space. Required: 20G, available: 14G" \
    "$( (check_disk_space) )"

echo "secrets without the downloader"
unset RUN_DIR
FIRST_BOOT=1
check "a first boot, logged to a file: shown nowhere" "none" "$(secret_screen)"
FIRST_BOOT=0
check "any other run without the downloader: stdout, as before" "stdout" "$(secret_screen)"

echo "a first boot skips what the image already holds"
INSTALL_DIR="$W/tmp/engine"
CLOUDFLARE_RANGE_FILES=(nginx nginx-proxy apache)
echo_warning() { echo "WARN: $*"; }
docker() { printf '%s\n' "$*" >>"$W/docker.log"; }
mkdir -p "$INSTALL_DIR/src" "$PANELALPHA_DIR/shared-hosting/scripts"
printf 'abc123\n' >"$INSTALL_DIR/src/version"
printf 'abc123\n' >"$PANELALPHA_DIR/shared-hosting/version"
printf 'ENGINE_COMMIT=abc123\n' >"$PREPARED_IMAGE_DIR/prepared.env"
FIRST_BOOT=1
check "the release the image was prepared with is already in place: no copy" "yes" \
    "$(image_release_in_place && echo yes || echo no)"
printf 'def456\n' >"$INSTALL_DIR/src/version"
check "  another release: copied as on any install" "no" "$(image_release_in_place && echo yes || echo no)"
printf 'abc123\n' >"$INSTALL_DIR/src/version"
FIRST_BOOT=0
check "  not a first boot: copied as on any install" "no" "$(image_release_in_place && echo yes || echo no)"

cat >"$PANELALPHA_DIR/shared-hosting/scripts/update-cloudflare-ips.sh" <<EOF
echo fetched >>"$W/cloudflare.log"
for f in nginx nginx-proxy apache; do mkdir -p "$PANELALPHA_DIR/shared-hosting/webserver-config/\$f"; echo "ranges \$f" >"$PANELALPHA_DIR/shared-hosting/webserver-config/\$f/cloudflare-realip.conf"; done
EOF
PREPARE_IMAGE=1 FIRST_BOOT=0
cloudflare_address_ranges >/dev/null
check "--prepare-image fetches the Cloudflare ranges and keeps a copy beside the release" "1 ranges nginx-proxy" \
    "$(grep -c fetched "$W/cloudflare.log") $(cat "$PREPARED_IMAGE_DIR/cloudflare/nginx-proxy.conf")"
rm -rf "$PANELALPHA_DIR/shared-hosting/webserver-config" "$W/cloudflare.log"
PREPARE_IMAGE=0 FIRST_BOOT=1
cloudflare_address_ranges >/dev/null
check "a first boot puts the image's copy in place and downloads nothing" "0 ranges apache" \
    "$(grep -c fetched "$W/cloudflare.log" 2>/dev/null || echo 0) $(cat "$PANELALPHA_DIR/shared-hosting/webserver-config/apache/cloudflare-realip.conf")"
rm -rf "$PREPARED_IMAGE_DIR/cloudflare"
cloudflare_address_ranges >/dev/null
check "  an image without the copy (built by an older installer): fetched" "1" "$(grep -c fetched "$W/cloudflare.log")"
FIRST_BOOT=0 PREPARE_IMAGE=0
rm -f "$W/cloudflare.log" && cloudflare_address_ranges >/dev/null
check "  any other run: fetched, no copy kept" "1 no" \
    "$(grep -c fetched "$W/cloudflare.log") $([ -e "$PREPARED_IMAGE_DIR/cloudflare" ] && echo yes || echo no)"

rm -f "$W/docker.log"
FIRST_BOOT=1
update_recipes
check "a first boot does not wait for the app recipes during the install" "" "$(cat "$W/docker.log" 2>/dev/null)"
update_recipes_in_background
check "  it starts their download detached once the panel is up, retried" \
    "-d -T core sh -c for try in 1 2 3; do php artisan recipes:update && exit 0; sleep 60; done" \
    "$(sed 's/.*exec //' "$W/docker.log")"
rm -f "$W/docker.log"
FIRST_BOOT=0
update_recipes >/dev/null
check "any other run waits for it" "-T core php artisan recipes:update" "$(sed 's/.*exec //' "$W/docker.log")"
rm -f "$PREPARED_IMAGE_DIR/prepared.env"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
