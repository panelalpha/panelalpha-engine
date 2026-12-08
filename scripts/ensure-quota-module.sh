#!/bin/bash
#
# The running kernel has the quota_v2 module that filesystem quota on /home needs, on a host where quota is wanted.
# Ubuntu's cloud kernels keep it in linux-modules-extra-<kernel>, which cloud images leave out and which a kernel
# update does not bring along for the new kernel: the host boots into a kernel without it, panelalpha-quota.service
# cannot turn quota on, and project disk and inode limits silently stop being enforced.
#
# Where the module is missing on Ubuntu, the running kernel's package alone is installed (about 110 MB; the
# linux-image-extra-virtual metapackage would add some 700 MB of firmware), the module is loaded and quota is turned
# on again. Run by the installer and, daily and at every start, by the root broker's quota-module service, which
# records a failure for GET /api/system/info (quota_module).
#
#   ensure-quota-module.sh
#
# Exits 0 when the module is there (or was installed), or quota is not wanted on this host; 1, with the reason as the
# last line on stderr, when the module is missing and could not be installed.
#
#   PANELALPHA_QUOTA_WANTED_FILE   the installer's mark that quota is wanted (default <engine>/data/quota-wanted)
#   PANELALPHA_SYSTEMD_DIR         where panelalpha-quota.service is (default /etc/systemd/system)
#   PANELALPHA_CONFIGURE_QUOTA     the script that turns quota on (default configure-quota.sh beside this one)
#   OS_RELEASE_FILE                (default /etc/os-release)

set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
wanted_file="${PANELALPHA_QUOTA_WANTED_FILE:-$here/../data/quota-wanted}"
unit_file="${PANELALPHA_SYSTEMD_DIR:-/etc/systemd/system}/panelalpha-quota.service"
configure="${PANELALPHA_CONFIGURE_QUOTA:-$here/configure-quota.sh}"

info() { echo "quota module: $*"; }
fail() {
    echo "quota module: $*" >&2
    exit 1
}

# The installer marks a host where quota is wanted; one installed before the mark has the boot unit instead.
if [ ! -e "$wanted_file" ] && [ ! -e "$unit_file" ]; then
    info "filesystem quota is not wanted on this host (--no-quota); nothing to check"
    exit 0
fi

kernel=$(uname -r)
if modinfo quota_v2 >/dev/null 2>&1; then
    info "the running kernel $kernel has quota_v2"
    exit 0
fi

os_id=$( (. "${OS_RELEASE_FILE:-/etc/os-release}" 2>/dev/null && printf '%s' "${ID:-}") || true)
[ "$os_id" = ubuntu ] ||
    fail "the running kernel $kernel has no quota_v2 module, and only Ubuntu's linux-modules-extra is installed automatically"

package="linux-modules-extra-$kernel"
info "the running kernel $kernel has no quota_v2 module; installing $package"
install_package() {
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends "$package" >/dev/null 2>&1
}
# A package list from before the kernel's own update may not know the package yet.
if ! install_package && ! { apt-get update -q >/dev/null 2>&1 && install_package; }; then
    fail "the running kernel $kernel has no quota_v2 module and $package could not be installed (apt-get install $package)"
fi
modprobe quota_v2 >/dev/null 2>&1 || fail "$package is installed but quota_v2 did not load (modprobe quota_v2)"

# The boot unit found no module and left quota off: it goes on now, not at the next reboot.
if [ -f "$configure" ]; then
    bash "$configure" || true
fi
info "installed $package; quota_v2 is loaded"
exit 0
