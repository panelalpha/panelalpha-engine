#!/bin/bash

engine_dir="${PANELALPHA_ENGINE_DIR:-/opt/panelalpha/shared-hosting}"
example_conf_file="$engine_dir/scripts/monit.conf.example"
conf_file="$engine_dir/scripts/monit.conf"
monit_conf_file="${PANELALPHA_MONIT_CONF:-/etc/monit/conf.d/panelalpha.conf}"

example_script_file="$engine_dir/scripts/monit-script.sh.example"
script_file="$engine_dir/scripts/monit-script.sh"

# Whether the engine brings monit: an uninstall then removes it again, and
# leaves one the host had before alone.
installed_marker="${PANELALPHA_MONIT_MARKER:-/etc/panelalpha/monit-installed-by-engine}"
had_monit=0
dpkg -s monit >/dev/null 2>&1 && had_monit=1

# install monit
[ "${PANELALPHA_APT_UPDATED:-0}" = 1 ] || apt-get update
apt-get install -y monit
if [ "$had_monit" = 0 ]; then
    mkdir -p "$(dirname "$installed_marker")"
    touch "$installed_marker"
fi

# create script file from example, only if not exists
[ -e "$script_file" ] || cp "$example_script_file" "$script_file"
chmod +x $script_file

# create conf file from example, only if not exists
[ -e "$conf_file" ] || cp "$example_conf_file" "$conf_file"

# add config file to monit's conf.d
cp $conf_file $monit_conf_file

# restart monit to apply the new configuration
systemctl restart monit

echo -e "monit config applied ($monit_conf_file)"
