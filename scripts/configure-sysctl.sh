#!/bin/bash
#
# Host kernel tuning for a PanelAlpha engine host.
#
# Idempotent: rewrites /etc/sysctl.d/99-panelalpha.conf and reloads it.
# Called by installer.sh, bootstrap-from-source.sh and int-updater.sh.
#
#   PANELALPHA_SYSCTL_FILE      where to write (default /etc/sysctl.d/99-panelalpha.conf)
#   PANELALPHA_SYSCTL_NO_APPLY  1 to write the file without running `sysctl --system`
#
# The two overrides exist so the file's contents can be tested without root and
# without touching a running kernel. See tests/scripts/configure-sysctl.test.sh.

set -euo pipefail

sysctl_file="${PANELALPHA_SYSCTL_FILE:-/etc/sysctl.d/99-panelalpha.conf}"

# vm.panic_on_oom must be 0 on a hosting host: with 1 (and kernel.panic = 3) an
# out-of-memory panics and reboots the host, killing every tenant's work instead
# of the one runaway process. kernel.panic stays so a host that really panics
# reboots instead of hanging.
#
# panic_on_oom is written explicitly: `sysctl --system` never resets a value a
# file stopped naming, so a host that had 1 would keep it until its next reboot.
cat > "$sysctl_file" <<'EOF'
# Written by PanelAlpha (scripts/configure-sysctl.sh).
#
# Re-running the installer, the bootstrap script or the updater rewrites this
# file, so change it there rather than here.
#
# vm.panic_on_oom is 0 on purpose: an out-of-memory condition must kill the
# process using the memory, not panic and reboot the host. It was 1 until
# 2026-09-14, and hosts rebooted mid-deploy because of it. See the script for
# the measurements.

# Wait 3s after a real panic, then reboot. Does not fire on a plain OOM while
# vm.panic_on_oom is 0.
kernel.panic = 3

# Let the OOM killer choose a process instead of taking the machine down.
vm.panic_on_oom = 0
EOF

echo "sysctl config written ($sysctl_file)"

if [ "${PANELALPHA_SYSCTL_NO_APPLY:-0}" != "1" ]; then
    sysctl --system
    echo "sysctl settings applied"
fi

echo "sysctl config applied ($sysctl_file)"
