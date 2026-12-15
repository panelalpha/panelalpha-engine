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
#   ensure-quota-module.sh --prefetch
#
# Exits 0 when the module is there (or was installed), or quota is not wanted on this host; 1, with the reason as the
# last line on stderr, when the module is missing and could not be installed.
#
# --prefetch only downloads the package, into PANELALPHA_QUOTA_PREFETCH_DIR, and installs nothing: the installer runs
# it in the background while it pulls the engine's images, because on a slow mirror the download alone took 3 to 9
# minutes. The run without --prefetch installs the downloaded file when it is there, and fetches the package itself
# when it is not. --prefetch does not read the quota-wanted mark (the installer starts it before writing one).
#
#   PANELALPHA_QUOTA_WANTED_FILE   the installer's mark that quota is wanted (default <engine>/data/quota-wanted)
#   PANELALPHA_SYSTEMD_DIR         where panelalpha-quota.service is (default /etc/systemd/system)
#   PANELALPHA_CONFIGURE_QUOTA     the script that turns quota on (default configure-quota.sh beside this one)
#   OS_RELEASE_FILE                (default /etc/os-release)
#   PANELALPHA_QUOTA_PREFETCH_DIR  where --prefetch puts the package (default /opt/panelalpha/tmp/quota-module)

set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
wanted_file="${PANELALPHA_QUOTA_WANTED_FILE:-$here/../data/quota-wanted}"
unit_file="${PANELALPHA_SYSTEMD_DIR:-/etc/systemd/system}/panelalpha-quota.service"
configure="${PANELALPHA_CONFIGURE_QUOTA:-$here/configure-quota.sh}"
prefetch_dir="${PANELALPHA_QUOTA_PREFETCH_DIR:-/opt/panelalpha/tmp/quota-module}"

info() { echo "quota module: $*"; }
fail() {
    echo "quota module: $*" >&2
    exit 1
}

prefetch=0
case "${1:-}" in
--prefetch) prefetch=1 ;;
'') ;;
*) fail "unknown option: $1" ;;
esac

# The installer marks a host where quota is wanted; one installed before the mark has the boot unit instead.
if [ "$prefetch" = 0 ] && [ ! -e "$wanted_file" ] && [ ! -e "$unit_file" ]; then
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

if [ "$prefetch" = 1 ]; then
    info "the running kernel $kernel has no quota_v2 module; downloading $package ahead"
    rm -rf "$prefetch_dir"
    mkdir -p "$prefetch_dir" || fail "could not create $prefetch_dir"
    # apt-get download fetches as the _apt user where it can write the folder, as root (with a warning) where not.
    chown _apt "$prefetch_dir" 2>/dev/null || true
    (cd "$prefetch_dir" && apt-get download -q "$package" >/dev/null 2>&1) ||
        fail "could not download $package ahead; turning quota on fetches it from the mirror instead"
    info "downloaded $package"
    exit 0
fi

info "the running kernel $kernel has no quota_v2 module; installing $package"
# The file --prefetch downloaded, when there is one: apt-get installs a .deb given by its path like a package.
downloaded=''
for deb in "$prefetch_dir/${package}"_*.deb; do
    [ -s "$deb" ] && downloaded=$deb
done
install_package() {
    if [ -n "$downloaded" ] &&
        DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends "$downloaded" >/dev/null 2>&1; then
        return 0
    fi
    DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends "$package" >/dev/null 2>&1
}
# A package list from before the kernel's own update may not know the package yet.
if ! install_package && ! { apt-get update -q >/dev/null 2>&1 && install_package; }; then
    fail "the running kernel $kernel has no quota_v2 module and $package could not be installed (apt-get install $package)"
fi
rm -rf "$prefetch_dir"
modprobe quota_v2 >/dev/null 2>&1 || fail "$package is installed but quota_v2 did not load (modprobe quota_v2)"

# The boot unit found no module and left quota off: it goes on now, not at the next reboot.
if [ -f "$configure" ]; then
    bash "$configure" || true
fi
info "installed $package; quota_v2 is loaded"
exit 0
