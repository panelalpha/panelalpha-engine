"""The scripts the `host` and `firewall` areas run, values quoted as PHP's escapeshellarg() does.

host-cases.json holds the expected command for real callers' values, compared byte for byte by the tests.
"""

from ..composepolicy import LXCFS, LXCFS_FILES
from .shell import escapeshellarg

ENGINE_UPDATE_LOGS = '/opt/panelalpha/log/engine-updates'
ENGINE_UPDATE_PENDING = 'pending'
PANEL_EDITION_RUNS = '/opt/panelalpha/log/panel-edition'
PANEL_EDITION_SWITCH = 'scripts/panel-edition-switch.sh'
PANEL_EDITION_REPOSITORY = 'ghcr.io/panelalpha'
WORDPRESS_VERSION_FILE = 'wp-includes/version.php'
COMPOSER_CACHE = 'composer'
# One walk of a project's disk; ProjectDisk::HOST_SECONDS leaves the whole project room for several of them.
PROJECT_DISK_WALK_SECONDS = 120


# EngineUpdaterScripts

def enqueue_engine_update(engine_dir, license_key):
    return 'echo ' + escapeshellarg(updater_job(engine_dir, license_key)) + ' | at now'


def updater_job(engine_dir, license_key):
    """PHP's empty() drops a key of '0' as well as no key."""
    updater = 'bash ' + escapeshellarg(engine_dir + '/updater.sh') + ' -f --background'
    if license_key not in ('', '0'):
        updater += ' ' + escapeshellarg(license_key)
    tmp = ENGINE_UPDATE_LOGS + '/tmp'
    return f'{updater} > {tmp}/stdout 2> {tmp}/stderr || echo $? > {tmp}/exit_code'


def seed_pending_placeholder():
    logs = ENGINE_UPDATE_LOGS
    return (f'mkdir -p {logs}/tmp && date +%s > {logs}/tmp/{ENGINE_UPDATE_PENDING}'
            f' && rm -f {logs}/tmp/pid {logs}/tmp/exit_code {logs}/tmp/stdout {logs}/tmp/stderr'
            f' && ln -sfn {logs}/tmp {logs}/latest')


def record_refusal():
    tmp = ENGINE_UPDATE_LOGS + '/tmp'
    return f'printf %s "$1" > {tmp}/stderr && echo "$2" > {tmp}/exit_code'


# PanelEditionSwitch

def enqueue_panel_edition_switch(engine_dir, run_id, project, edition, image_tag, previous_image):
    """The run record seeded as queued, then the switch handed to `at`; a job `at` refuses leaves a failed record."""
    run = PANEL_EDITION_RUNS + '/' + run_id
    job = (f'bash {escapeshellarg(engine_dir + "/" + PANEL_EDITION_SWITCH)} --run-id {escapeshellarg(run_id)}'
           f' --project {escapeshellarg(project)} --edition {escapeshellarg(edition)}'
           f' --image-tag {escapeshellarg(image_tag)} > {run}/stdout 2> {run}/stderr')
    fields = (
        ('status', 'queued'),
        ('run_id', run_id),
        ('project', project),
        ('edition', edition),
        ('image', f'{PANEL_EDITION_REPOSITORY}/{edition}:{image_tag}'),
        ('previous_image', previous_image),
    )
    seed = ' && '.join(f'echo {escapeshellarg(value)} > {run}/{name}' for name, value in fields)
    return (f'mkdir -p {run} && {seed} && date +%s > {run}/queued_at && ln -sfn {run} {PANEL_EDITION_RUNS}/latest'
            f' && if ! echo {escapeshellarg(job)} | at now 2> {run}/at.log; then echo failed > {run}/status'
            f' && echo "the switch could not be queued: $(tail -n 1 {run}/at.log)" > {run}/reason'
            f' && date +%s > {run}/finished_at; exit 1; fi')


# HostReadings

# A project's disk use, as root so files of any owner count: its home without ~/docker, then ~/docker together with
# what its account container keeps outside the home (its writable layer, its writable mounts, sysbox's directories for
# it), which the walk of the home cannot see. A walk that does not finish in time prints `?`, so the engine keeps the
# last measurement instead of storing a part. Links are never followed and no walk leaves its file system. Best-effort
# I/O at the lowest priority, not the idle class: on a disk that is never idle an idle-class walk never gets its turn.
PROJECT_DISK = r'''set -u
low=
command -v nice >/dev/null 2>&1 && low="nice -n 19"
command -v ionice >/dev/null 2>&1 && low="$low ionice -c2 -n7"
walk() {
    total=$($low timeout -k 10 __WALK_SECONDS__ du -sxP -B1 "$@" 2>/dev/null)
    [ $? -lt 124 ] || { echo '?'; return; }
    total=${total%%[!0-9]*}
    echo "${total:-?}"
}
plus() {
    case "$1$2" in
        *'?'*) echo '?' ;;
        '') echo ;;
        *) echo $(( ${1:-0} + ${2:-0} )) ;;
    esac
}
beside() {
    command -v docker >/dev/null 2>&1 || return 0
    seen=$(timeout -k 10 __WALK_SECONDS__ docker inspect --size --type container --format '{{.Id}} {{.SizeRw}}{{range .Mounts}}{{if .RW}}{{"\n"}}{{.Source}}{{end}}{{end}}' -- "$1" 2>/dev/null)
    case $? in 0) ;; 124|137) echo '?'; return ;; *) return 0 ;; esac
    sum=
    {
        read -r id rw
        case $rw in ''|*[!0-9]*) rw= ;; esac
        sum=$rw
        case $id in ''|*[!0-9a-f]*) ;; *)
            for dir in /var/lib/sysbox/*/"$id" /var/lib/sysbox/*/*/"$id"; do
                [ -d "$dir" ] && sum=$(plus "$sum" "$(walk "$dir")")
            done ;;
        esac
        while IFS= read -r source; do
            source=${source%/}
            case "$2/" in "$source"/*) continue ;; esac
            case "$source/" in "$2"/*) continue ;; esac
            [ -e "$source" ] && sum=$(plus "$sum" "$(walk "$source")")
        done
    } <<EOF
$seen
EOF
    echo "$sum"
}
set -- __PAIRS__
while [ $# -ge 2 ]; do
    name=$1 home=$2
    shift 2
    [ -d "$home" ] || continue
    files=$(walk --exclude="$home/docker" "$home")
    docker=
    [ -d "$home/docker" ] && docker=$(walk "$home/docker")
    docker=$(plus "$docker" "$(beside "$name" "$home")")
    printf 'D\t%s\t%s\t%s\n' "$name" "$files" "$docker"
done
exit 0'''


CLASSIC_APP_TYPES = r'''set -u
core=__CORE_FILE__
set -- __ARGS__
while [ $# -ge 4 ]; do
    name=$1 home=$2 docroot=$3 install=$4
    shift 4
    [ -d "$home" ] || continue
    type=php
    path=
    if [ -f "$docroot/$core" ]; then
        type=wordpress
    elif [ -n "$install" ] && [ -f "$install/$core" ]; then
        type=wordpress
        path=$install
    fi
    printf 'T\t%s\t%s\t%s\n' "$name" "$type" "$path"
done
exit 0'''


def project_disk(homes):
    pairs = ''.join(escapeshellarg(name) + ' ' + escapeshellarg(home.rstrip('/')) + ' ' for name, home in homes)
    return PROJECT_DISK.replace('__PAIRS__', pairs).replace('__WALK_SECONDS__', str(PROJECT_DISK_WALK_SECONDS))


def classic_app_types(docroots):
    args = ''.join(f'{escapeshellarg(name)} {escapeshellarg(home)} {escapeshellarg(docroot)} {escapeshellarg(install)} ' for name, home, docroot, install in docroots)
    return CLASSIC_APP_TYPES.replace('__ARGS__', args).replace('__CORE_FILE__', escapeshellarg(WORDPRESS_VERSION_FILE))


def edge_probe(domain, ip, timeout, https, port):
    timeout = max(1, int(timeout))
    host, addr, secure = escapeshellarg(domain), escapeshellarg(ip), 1 if https else 0
    port_suffix = '' if port == '443' else ':' + port
    return f'''set -u
host={host}
addr={addr}
f=$(mktemp)
scheme=http
out=000
if [ {secure} = 1 ]; then
  out=$(curl -sS -k -m {timeout} -o "$f" -w '%{{http_code}} %{{redirect_url}}' --resolve "$host:{port}:$addr" "https://$host{port_suffix}/" 2>/dev/null) || out=000
  [ "${{out%% *}}" = 000 ] || scheme=https
fi
if [ "$scheme" = http ]; then
  out=$(curl -sS -m {timeout} -o "$f" -w '%{{http_code}} %{{redirect_url}}' -H "Host: $host" "http://$addr/" 2>/dev/null) || out=000
fi
code=${{out%% *}}
location=$(printf '%s' "${{out#* }}" | tr -d '\t\r\n')
[ "$location" = "$out" ] && location=
marker=no
if [ "$code" = "404" ] && grep -q 'Page Not Found' "$f" && grep -q 'error-page' "$f"; then marker=yes; fi
printf '%s\t%s\t%s\t\t%s\t%s' "${{code:-000}}" "$(head -c 2048 "$f" | sha256sum | cut -d' ' -f1)" "$marker" "$location" "$scheme"
rm -f "$f"
exit 0'''


def lxcfs_files():
    return 'for f in ' + ' '.join(LXCFS_FILES) + f'; do [ -f {LXCFS}/$f ] && echo "$f"; done; true'


# ProjectCachePreparation

def project_cache_preparation(directory, legacy_js, legacy_composer, identity, names):
    caches = ' '.join(escapeshellarg(directory + '/' + name) for name in names)
    group = identity.split(':')[1]
    d, js, composer = escapeshellarg(directory), escapeshellarg(legacy_js), escapeshellarg(legacy_composer)
    return (
        f'mkdir -p -- {d} && chown -h -- {escapeshellarg("0:" + group)} {d} && chmod -- 750 {d} && touch -- {d} || exit 1'
        f'; if [ -d {js} ]; then mv -- {js}/* {d}/ 2>/dev/null; rmdir -- {js} 2>/dev/null; fi'
        f'; if [ -d {composer} ] && [ ! -d {d}/{COMPOSER_CACHE} ]; then mv -- {composer} {d}/{COMPOSER_CACHE} 2>/dev/null; fi'
        f'; for cache in {caches}; do '
        'if [ -L "$cache" ] || { [ -e "$cache" ] && [ ! -d "$cache" ]; }; then rm -rf -- "$cache" || exit 1; fi; '
        f'mkdir -p -- "$cache" && chown -h -- {escapeshellarg(identity)} "$cache" || exit 1; done'
    )


# RootFirewall

WRITE_LIST = r'''mkdir -p "$(dirname "$1")" && printf "%s" "$2" > "$1"'''

ENSURE_LOCK = r'''mkdir -p "$(dirname "$1")" && touch "$1" && chmod 0644 "$1"'''

SNAPSHOT_RULES = r'''snapshot=$1; shift; rm -rf "$snapshot" && mkdir -p "$snapshot" && for f; do [ ! -e "$f" ] || cp -p "$f" "$snapshot/" || exit 1; done && sed -n "s/^ENABLED=//p" "$snapshot/ufw.conf"'''

RESTORE_RULES = r'''snapshot=$1; shift; for f; do b="$snapshot/${f##*/}"; [ ! -e "$b" ] || cp -p "$b" "$f" || exit 1; done'''
