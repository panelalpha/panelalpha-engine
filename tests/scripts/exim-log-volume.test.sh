#!/bin/bash
#
# Exim's log on the host: the mail container writes /var/log/exim4 into logs/exim, so the failures it logs survive an
# update or a recreate; a fresh install and the update of an older host both create the directory and its rotation;
# the broker's logrotate rotates it and leaves a log core can still read. The rotation itself runs only where
# logrotate is installed (the root-broker image has it).
#
#   bash tests/scripts/exim-log-volume.test.sh

set -euo pipefail

REPO_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../.." && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT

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
yes_if() { if "$@"; then echo yes; else echo no; fi; }

# --- the mount -----------------------------------------------------------------------------------------------------
mail_service=$(awk '/^  mail:$/ { on = 1; next } on && /^  [a-z][a-z-]*:$/ { exit } on' "$REPO_DIR/docker-compose.yml")
check "the mail service mounts logs/exim as exim's log directory" 1 \
    "$(grep -cxF '      - ./logs/exim:/var/log/exim4' <<<"$mail_service")"

# --- the image's entry point: the directory is made exim's and core's before exim starts ----------------------------
sed -n '/^COPY <<EOF \/docker-entrypoint.sh$/,/^EOF$/p' "$REPO_DIR/dockerfiles/Dockerfile-exim" | sed '1d;$d' >"$W/entrypoint.sh"
mkdir -p "$W/bin"
for stub in chown chmod find service tail; do
    printf '#!/bin/bash\necho "%s $*" >>"%s/calls"\n' "$stub" "$W" >"$W/bin/$stub"
    chmod +x "$W/bin/$stub"
done
PATH="$W/bin:$PATH" bash "$W/entrypoint.sh"
check "the entry point gives the log directory to exim with core's group, the queue and the smarthost login to exim alone, then starts exim" \
    "chown Debian-exim:www-data /var/log/exim4|chmod 2750 /var/log/exim4|find /var/log/exim4 -maxdepth 1 -type f -exec chown Debian-exim:www-data {} + -exec chmod 0640 {} +|chown -R Debian-exim:Debian-exim /var/spool/exim4|chmod 0750 /var/spool/exim4|chown root:Debian-exim /etc/exim4/passwd.client|chmod 0640 /etc/exim4/passwd.client|service exim4 start|tail -f /dev/null" \
    "$(paste -sd'|' "$W/calls")"

# --- install and update ----------------------------------------------------------------------------------------------
sed -n '/^prepare_exim_logs() {/,/^}$/p' "$REPO_DIR/scripts/installer.sh" >"$W/funcs.sh"
# shellcheck source=/dev/null
source "$W/funcs.sh"
check "prepare_config_files, which install and update both run, prepares the log directory" 1 \
    "$(sed -n '/^prepare_config_files() {/,/^}$/p' "$REPO_DIR/scripts/installer.sh" | grep -cxF '    prepare_exim_logs /opt/panelalpha/shared-hosting')"

fresh="$W/fresh"
mkdir -p "$fresh/templates/config/logrotate"
cp "$REPO_DIR/templates/config/logrotate/exim.conf" "$fresh/templates/config/logrotate/"
prepare_exim_logs "$fresh"
check "a fresh install has the log directory" yes "$(yes_if test -d "$fresh/logs/exim")"
check "a fresh install rotates it" yes "$(yes_if cmp -s "$fresh/config/logrotate/exim.conf" "$REPO_DIR/templates/config/logrotate/exim.conf")"

old="$W/old"
mkdir -p "$old/templates/config/logrotate" "$old/config/logrotate" "$old/logs/exim"
cp "$REPO_DIR/templates/config/logrotate/exim.conf" "$old/templates/config/logrotate/"
echo '# an older release' >"$old/config/logrotate/exim.conf"
echo kept >"$old/config/logrotate/nginx.conf"
echo '2026-12-06 21:00:00 1aaaaa-000001-AA ** x@example.com: Unrouteable address' >"$old/logs/exim/mainlog"
prepare_exim_logs "$old"
check "an update brings the rotation up to date" yes "$(yes_if cmp -s "$old/config/logrotate/exim.conf" "$REPO_DIR/templates/config/logrotate/exim.conf")"
check "an update keeps the log already there" 1 "$(grep -c 'x@example.com' "$old/logs/exim/mainlog")"
check "an update leaves the other rotations alone" kept "$(cat "$old/config/logrotate/nginx.conf")"

older="$W/older"
mkdir -p "$older/templates/config/logrotate"
cp "$REPO_DIR/templates/config/logrotate/exim.conf" "$older/templates/config/logrotate/"
prepare_exim_logs "$older"
check "an update of a host from before logs/exim creates it" yes "$(yes_if test -d "$older/logs/exim")"

check "a source bootstrap copies the rotation too" 1 \
    "$(grep -cxF '    cp templates/config/logrotate/exim.conf config/logrotate/' "$REPO_DIR/scripts/bootstrap-from-source.sh")"

# --- the sending name's router on a fresh install --------------------------------------------------------------------
# set_default_ip and request_certificates give exim the name it sends as; the rebuild that writes the router dropping
# mail to that name has to come after both, or a fresh install queues every bounce to it until its first update.
post=$(sed -n '/^post_install_config() {/,/^}$/p' "$REPO_DIR/scripts/installer.sh")
order=$(grep -nE '^    (set_default_ip|request_certificates)$|^ +docker compose .*system:exim:rebuild --networks' <<<"$post" | sed -E 's/^[0-9]+:\s*//; s/.*system:exim:rebuild.*/rebuild/' | paste -sd' ')
check "a fresh install rebuilds exim once its address and certificate name are known" \
    "set_default_ip request_certificates rebuild" "$order"

# --- the rotation ----------------------------------------------------------------------------------------------------
conf="$REPO_DIR/templates/config/logrotate/exim.conf"
check "the rotation names exim's logs where the broker sees them" 3 \
    "$(grep -cE '^/opt/panelalpha/shared-hosting/logs/exim/(main|reject|panic)log$' "$conf")"
if command -v logrotate >/dev/null 2>&1; then
    logs="$W/logs/exim"
    mkdir -p "$logs"
    sed "s#/opt/panelalpha/shared-hosting/logs/exim#$logs#" "$conf" >"$W/exim.conf"
    chmod 0644 "$W/exim.conf"
    echo 'day one' >"$logs/mainlog"
    chmod 0640 "$logs/mainlog"
    logrotate -f -s "$W/state" "$W/exim.conf"
    check "the rotated log stays plain for a day" "day one" "$(cat "$logs/mainlog.1")"
    check "a new log takes the old one's mode" 640 "$(stat -c %a "$logs/mainlog")"
    check "a new log takes the old one's group" "$(stat -c %g "$logs/mainlog.1")" "$(stat -c %g "$logs/mainlog")"
    echo 'day two' >"$logs/mainlog"
    logrotate -f -s "$W/state" "$W/exim.conf"
    check "the day before is compressed" "day one" "$(zcat "$logs/mainlog.2.gz")"
    check "yesterday's log is plain" "day two" "$(cat "$logs/mainlog.1")"
    logrotate -f -s "$W/state" "$W/exim.conf"
    check "an empty log is not rotated" no "$(yes_if test -e "$logs/mainlog.3.gz")"
else
    echo "  skip  the rotation itself: logrotate is not installed here"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
