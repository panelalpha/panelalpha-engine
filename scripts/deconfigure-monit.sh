#!/bin/bash

monit_conf_file="${PANELALPHA_MONIT_CONF:-/etc/monit/conf.d/panelalpha.conf}"
installed_marker="${PANELALPHA_MONIT_MARKER:-/etc/panelalpha/monit-installed-by-engine}"

rm -f "$monit_conf_file"

# A monit the engine installed (configure-monit.sh) goes with it; one the host
# had before keeps running with its own configuration.
if [ -f "$installed_marker" ]; then
    systemctl disable --now monit >/dev/null 2>&1 || true
    DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=300 purge -y monit >/dev/null 2>&1 || true
    rm -f "$installed_marker"
    echo -e "monit removed (installed by the engine)"
    exit 0
fi

# restart monit to apply the new configuration
systemctl restart monit || true

echo -e "monit config removed ($monit_conf_file)"
