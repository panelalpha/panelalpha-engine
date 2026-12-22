#!/bin/bash
#
# Installs monit and the engine's host memory watch. The host's own copies, scripts/monit.conf and
# scripts/monit-script.sh, are made once from the .example files and kept over updates; scripts/monit.conf is then
# installed as /etc/monit/conf.d/panelalpha.conf on every run, so a change made in /etc is lost.

engine_dir="${PANELALPHA_ENGINE_DIR:-/opt/panelalpha/shared-hosting}"
example_conf_file="$engine_dir/scripts/monit.conf.example"
conf_file="$engine_dir/scripts/monit.conf"
monit_conf_file="${PANELALPHA_MONIT_CONF:-/etc/monit/conf.d/panelalpha.conf}"

example_script_file="$engine_dir/scripts/monit-script.sh.example"
script_file="$engine_dir/scripts/monit-script.sh"

# The defaults older engines copied there (sha256): on every cycle with host memory over 91% they restarted the two
# containers using the most memory, a site outage that freed nothing for long. A copy still
# equal to one of them was never changed on the host, so it takes the current default; a changed one is kept.
old_default_scripts=(
    3089a21ce9d32d5b8c1f4254bd5c0077dd90b5cba2eea3663ff61975ae7e8927 # Engine 1.x and 2.0
    02b47b8e5d37f6ad21d371773bb325f76183557e8b80b3d6be3384fcde694b8c # 2.1 to 2.5: tenant containers only
)
old_default_confs=(
    126a81bdcece55cab40502ff7112f415b83f9a473213849d678eaf49852c3cd4 # Engine 1.x to 2.5
)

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

replace_old_default() { # <host copy> <example> <sha256 of an old default>...
    local file="$1" example="$2" sum old
    shift 2
    [ -f "$file" ] || return 0
    sum="$(sha256sum "$file" | cut -d' ' -f1)"
    for old in "$@"; do
        if [ "$sum" = "$old" ]; then
            cp "$example" "$file"
            echo "monit: $file was an older engine default and is now the current one"
            return 0
        fi
    done
}
replace_old_default "$script_file" "$example_script_file" "${old_default_scripts[@]}"
replace_old_default "$conf_file" "$example_conf_file" "${old_default_confs[@]}"

# create script file from example, only if not exists
[ -e "$script_file" ] || cp "$example_script_file" "$script_file"
chmod +x "$script_file"

# create conf file from example, only if not exists
[ -e "$conf_file" ] || cp "$example_conf_file" "$conf_file"

if grep -q 'docker restart' "$script_file"; then
    echo "monit: warning: $script_file was changed on this host and restarts containers when host memory is high." \
        "The engine's default only records it ($example_script_file)."
fi

# A script changed on the host may do its work whatever its arguments, a restart included, so the default conf calls it
# with --recovered only when it reads that.
conf_without_recovery() {
    sed '/^[[:space:]]*else if succeeded then/,/--recovered/d' "$conf_file"
}
installed_conf() { cat "$conf_file"; }
if cmp -s "$conf_file" "$example_conf_file" && ! grep -vE '^[[:space:]]*#' "$script_file" | grep -qE -- '--recovered|memory-pressure\.sh'; then
    installed_conf() { conf_without_recovery; }
    echo "monit: $script_file does not know --recovered, so monit runs it only while host memory is high."
fi

# add config file to monit's conf.d, saying where it comes from
mkdir -p "$(dirname "$monit_conf_file")"
{
    echo "# Installed from $conf_file by $engine_dir/scripts/configure-monit.sh."
    echo "# Every engine install and update overwrites this file: change $conf_file instead."
    installed_conf
} >"$monit_conf_file"

# restart monit to apply the new configuration
systemctl restart monit

echo -e "monit config applied ($monit_conf_file)"
