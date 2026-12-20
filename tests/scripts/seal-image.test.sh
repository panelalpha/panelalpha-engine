#!/bin/bash
# shellcheck disable=SC2034 # the sourced script reads the globals this file sets
#
# seal-image.sh: a host with projects is refused; every engine volume goes but the registry caches; the engine's
# secrets and generated config go and its release stays; pending security updates and a firewall that is off stop
# the seal, since the image would fail the marketplaces' checks.
#
#   bash tests/scripts/seal-image.test.sh

set -uo pipefail

SCRIPT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)/seal-image.sh"
W="$(mktemp -d)"
trap 'command rm -rf "$W"' EXIT

export PANELALPHA_DIR="$W/opt"
export HOMES_DIR="$W/home"
mkdir -p "$HOMES_DIR/alice"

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

# Only what is under $W is removed for real; every other path is recorded.
rm() {
    local arg
    for arg in "$@"; do
        case "$arg" in
        -*) ;;
        "$W"/*) command rm -rf "$arg" ;;
        *) printf '%s\n' "$arg" >>"$W/rm.log" ;;
        esac
    done
}

VOLUMES='shared-hosting_core-storage shared-hosting_database-core-data shared-hosting_cache-registry-data
shared-hosting_registry-proxy-data shared-hosting_ghcr-proxy-data shared-hosting_root-broker-socket'
docker() {
    case "$1 $2" in
    "volume ls") printf '%s\n' $VOLUMES ;;
    "volume inspect") printf '%s\n' "${5#shared-hosting_}" ;;
    "volume rm") printf '%s\n' "$3" >>"$W/volume-rm.log" ;;
    esac
}

echo "projects"
(refuse_a_host_with_projects) 2>/dev/null
check "a host with no project is sealed" "0" "$?"
mkdir -p "$HOMES_DIR/alice/project"
(refuse_a_host_with_projects) 2>/dev/null
check "a host with a project is refused" "1" "$?"
command rm -rf "$HOMES_DIR/alice/project"

echo "volumes"
remove_engine_volumes
check "every engine volume but the three registry caches" \
    "shared-hosting_core-storage shared-hosting_database-core-data shared-hosting_root-broker-socket" \
    "$(tr '\n' ' ' <"$W/volume-rm.log" | sed 's/ $//')"

echo "engine host state"
E="$PANELALPHA_DIR/shared-hosting"
mkdir -p "$E/crt" "$E/config/sftp" "$E/config/exim" "$E/scripts" "$E/core" "$E/webserver-config" "$PANELALPHA_DIR/image"
for f in .env .env-core crt/engine.pem config/sftp/ssh_host_ed25519_key config/sftp/sftp.conf config/exim/exim.conf \
    webserver-config/site.conf docker-compose.yml scripts/installer.sh core/artisan image/prepared.env; do
    case "$f" in image/*) : >"$PANELALPHA_DIR/$f" ;; *) : >"$E/$f" ;; esac
done
remove_engine_host_state
for f in .env .env-core config/sftp/ssh_host_ed25519_key; do
    check "removed: $f" "no" "$([ -e "$E/$f" ] && echo yes || echo no)"
done
for d in crt config/exim webserver-config; do
    check "emptied, kept for its bind mount: $d" "" "$(ls -A "$E/$d")"
done
for f in docker-compose.yml scripts/installer.sh core/artisan config/sftp/sftp.conf; do
    check "kept: $f" "yes" "$([ -e "$E/$f" ] && echo yes || echo no)"
done
check "kept: the image's marker for the first boot" "yes" \
    "$([ -e "$PANELALPHA_DIR/image/prepared.env" ] && echo yes || echo no)"
for p in /etc/letsencrypt /var/lib/panelalpha /var/log/panelalpha /root/panelalpha-setup.txt /etc/panelalpha/first-boot.env /var/lib/docker/engine-id; do
    check "removed: $p" "1" "$(grep -cx "$p" "$W/rm.log")"
done
mkdir -p "$E/users" && : >"$E/users/.gitkeep" && mkdir "$E/users/alice"
remove_engine_host_state
check "a release's .gitkeep stays" ".gitkeep" "$(ls -A "$E/users")"

echo "updates"
APT_SECURITY=0
apt-get() {
    [ "$1" = --just-print ] && { [ "$APT_SECURITY" = 0 ] || echo "Inst libssl3 (3.5 Debian-Security:13/stable-security)"; }
    return 0
}
(upgrade_packages) >/dev/null 2>&1
check "nothing pending: sealed" "0" "$?"
APT_SECURITY=1
(upgrade_packages) >/dev/null 2>&1
check "security updates still pending: refused" "1" "$?"
UPGRADE=0
(upgrade_packages) >/dev/null 2>&1
check "  unless --no-upgrade" "0" "$?"

echo "firewall"
UFW_STATUS='Status: active'
ufw() { printf '%s\n' "$UFW_STATUS"; }
(check_firewall) 2>/dev/null
check "ufw active: sealed" "0" "$?"
UFW_STATUS='Status: inactive'
(check_firewall) 2>/dev/null
check "ufw inactive: refused" "1" "$?"

echo "options"
(main --bogus) 2>/dev/null
check "an unknown option is refused" "1" "$?"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
