"""The engine's own services on the host's daemon: their containers, and the fixed commands core runs in them.

`core` and `metrics` in the engine's compose file are root on the host, so an engine service runs only the commands
below, each in the service's running container through the host's Engine API, as `docker compose exec` ran it.
"""

import hashlib
import json
import re
import urllib.parse
from dataclasses import dataclass

from .. import cli, composefiles, dockerapi, hostdaemon, values
from ..dockerapi import Failed, quoted
from ..refused import Refused
from . import builders, hostapi
from .sequence import flag, nothing, reads, rest
from .shell import escapeshellarg

SITES_HTTP, MAIL, FTP, SFTP, LIGHTHOUSE, SITES_DB = 'sites-http', 'mail', 'ftp', 'sftp', 'lighthouse', 'sites-db'
SITES_PGSQL = 'sites-pgsql'
# the shared PHP server behind nginx-proxy, present only while one is chosen
SITES_BACKEND = 'sites-backend'
# nginx-proxy behind an edge server: 80/443 are the edge's, this one listens on loopback for Docker projects
SITES_PROXY = 'sites-proxy'
# the services core names by the engine's project directory rather than its compose file
BY_DIRECTORY = (SITES_DB, SITES_PGSQL)

FTP_PASSWORD = 'PA_FTP_PASSWORD'
FTP_PASSWORD_PIPE = 'printf \'%s\\n%s\\n\' "$' + FTP_PASSWORD + '" "$' + FTP_PASSWORD + '" | '
LITESPEED_PASSWORD = 'PA_LITESPEED_ADMIN_PASSWORD'
IMPORT_LOCK_DIR = '/run/lock'
IMPORT_WARNINGS = 20
# Perl in sites-db, reading lines and given the import's account, the source schema and the target schema. Only the
# DEFINER clause a CREATE, ALTER or versioned-comment line opens with, before any quote, is a definer: one in a string,
# an UPDATE or a row stays as written. Each part keeps its ' or " (a bare or backticked one gets backticks), so a line
# that is really inside a string literal keeps every string where it ends. The schema is renamed outside strings only.
SCHEMA_REWRITE = r'''use strict;
use warnings;
my ($account, $from, $to) = @ARGV;
my $part = qr/`(?:[^`]|``)*`|'(?:[^'\\]|\\.|'')*'|"(?:[^"\\]|\\.|"")*"|[^\s@'"`\\*\/;(),=]+/;
sub quoted {
    my ($given, $value) = @_;
    my $quote = defined $given && $given =~ /\A(['"])/ ? $1 : '`';
    return $quote . $value . $quote;
}
sub renamed {
    my ($code) = @_;
    $code =~ s/(?<![\w\$])\Q$from\E\./$to./g;
    return $code;
}
while (my $line = <STDIN>) {
    $line =~ s{\A(\s*(?:(?:CREATE|ALTER)\b|/\*!)[^'"`\\]*?\bDEFINER\s*=\s*)(?:CURRENT_USER(?:\s*\(\s*\))?(?![\w\$])|($part)(?:\s*\@\s*($part))?)}
        {$1 . quoted($2, $account) . '@' . quoted($3, '%')}ie if $line =~ /definer/i;
    $line =~ s{('(?:[^'\\]|\\.|'')*'|"(?:[^"\\]|\\.|"")*")|`((?:[^`]|``)*)`(?=(\.?))|([^'"`]+)|(.)}
        {defined $1 ? $1 : defined $2 ? ($2 eq $from && $3 eq '.' ? "`$to`" : "`$2`") : defined $4 ? renamed($4) : $5}gse
        if $from ne $to && index($line, $from) >= 0;
    print $line;
}'''

IMPORT_SCRIPT = r'''set -o pipefail
A=@ACCOUNT@
D=@DATABASE@
W=@GRANTDATABASE@
TEMPORARY= G0= GSET= GRANTED=
query() { MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb -uroot -N -B -r -e "$1" </dev/null; }
# a dump's own SELECTs print to the client's output too: only the first warnings and their count leave sites-db. The
# client prints rows as XML, where a value's `<` is escaped, so a row that reads like a warning is inside a result set.
warnings() { awk '/^<resultset statement="/ { rows = 1 } !rows && /^Warning \(Code [0-9]+\): / { if (++n <= @WARNINGS@) print } /<\/resultset>$/ { rows = 0 } END { print "warnings " n + 0 }'; }
secret() { MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb -uroot; }
own() {
    local method
    method=$(query "SELECT CONCAT(JSON_VALUE(priv, '\$.plugin'), ' ', JSON_VALUE(priv, '\$.authentication_string')) FROM mysql.global_priv WHERE user = '$A' AND host = '%'") || return 2
    [[ $method =~ ^mysql_native_password\ (\*[0-9A-F]{40})?$ ]] || return 1
    H=${BASH_REMATCH[1]}
}
grant() {
    local all
    all=$(query "SHOW GRANTS FOR '$A'@'%'") || return 1
    G=$(printf '%s\n' "$all" | grep -F " ON \`$W\`.* TO \`$A\`@\`%\`")
    return 0
}
give_back_grant() {
    grant || return 1
    [ -n "$GRANTED" ] || return 0
    [ -n "$GSET" ] || GSET=$G
    [ "$G" = "$GSET" ] && [ "$G0" != "$GSET" ] || return 0
    query "REVOKE ALL PRIVILEGES ON \`$W\`.* FROM '$A'@'%'" || return 1
    [ -z "$G0" ] || query "$G0"
}
restore() {
    local status=$? failed=
    trap - EXIT
    trap '' HUP INT TERM
    if [ -n "$TEMPORARY" ]; then
        query "DROP USER IF EXISTS '$A'@'%'" || failed=1
    else
        give_back_grant || failed=1
        own
        case $? in
            0) query "ALTER USER '$A'@'%' IDENTIFIED VIA mysql_native_password USING '$H'" || failed=1 ;;
            2) failed=1 ;;
        esac
    fi
    [ -z "$failed" ] && exit $status
    echo "the temporary sign-in or grant of '$A'@'%' on '$D' was not taken back; the next import as it takes them back" >&2
    exit 1
}
exec 9>@LOCK@ && flock -w 600 9 || { echo "another import into '$D' or as its account is still running" >&2; exit 1; }
if [ -z "$A" ]; then
    TEMPORARY=1
    A=pa.import.$(tr -dc a-f0-9 </dev/urandom | head -c 16)
else
    own || { echo "refused: '$A'@'%' does not exist or does not sign in with mysql_native_password" >&2; exit 1; }
    grant || { echo "the grants of '$A'@'%' could not be read" >&2; exit 1; }
    G0=$G
fi
T=$(tr -dc A-Za-z0-9 </dev/urandom | head -c 32)
trap restore EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
if [ -n "$TEMPORARY" ]; then
    printf "CREATE USER '%s'@'%%' IDENTIFIED BY '%s'" "$A" "$T" | secret || exit
else
    printf "ALTER USER '%s'@'%%' IDENTIFIED VIA mysql_native_password USING '%s' OR mysql_native_password USING PASSWORD('%s')" "$A" "$H" "$T" | secret || exit
fi
GRANTED=1
query "GRANT ALL PRIVILEGES ON \`$W\`.* TO '$A'@'%'" || exit
[ -n "$TEMPORARY" ] || { grant || exit; GSET=$G; }
@STREAM@ | env -i PATH="$PATH" MYSQL_PWD="$T" mariadb --local-infile=0 --default-character-set=utf8mb4 --sandbox --show-warnings --xml --user="$A" -- "$D" | warnings'''

# A dump of one database as an account made for it alone, granted only what mariadb-dump reads there: root makes
# the account and drops it on the way out, pass or fail. The account's name is random and nothing else signs in as it,
# so no other dump or import waits on it.
DUMP_SCRIPT = r'''set -o pipefail
D=@DATABASE@
W=@GRANTDATABASE@
A=pa.dump.$(tr -dc a-f0-9 </dev/urandom | head -c 16)
T=$(tr -dc A-Za-z0-9 </dev/urandom | head -c 32)
query() { MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb -uroot -N -B -r -e "$1" </dev/null >/dev/null; }
secret() { MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mariadb -uroot >/dev/null; }
drop() {
    local status=$?
    trap - EXIT
    trap '' HUP INT TERM
    query "DROP USER IF EXISTS '$A'@'%'" && exit $status
    echo "the temporary account '$A'@'%' that dumped '$D' was not dropped" >&2
    exit 1
}
trap drop EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
printf "CREATE USER '%s'@'%%' IDENTIFIED BY '%s'" "$A" "$T" | secret || exit
query "GRANT @PRIVILEGES@ ON \`$W\`.* TO '$A'@'%'" || exit
env -i PATH="$PATH" MYSQL_PWD="$T" mariadb-dump @OPTIONS@ --user="$A" -- "$D"@TABLE@'''
# What mariadb-dump reads with --single-transaction --routines --triggers --events: rows, view and trigger and event
# definitions, and routine bodies (SHOW CREATE ROUTINE, MariaDB 11.3 and later), on the dumped database alone.
DUMP_PRIVILEGES = 'SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT, SHOW CREATE ROUTINE'

MODSECURITY_CHECK_SCRIPT = '''T=$1
nginx -t -q -c "$T/nginx.conf" || exit
timeout -k 1 20 nginx -c "$T/nginx.conf" &
pid=$!
trap 'kill $pid 2>/dev/null; wait $pid 2>/dev/null' EXIT
trap 'exit 1' HUP INT TERM
i=0
until [ -S "$T/check.sock" ]; do
    kill -0 $pid 2>/dev/null || exit 1
    i=$((i + 1)); [ $i -lt 250 ] || { echo 'the check server did not start' >&2; exit 1; }
    sleep 0.02
done
ask() { curl -s -o /dev/null -w '%{http_code}' --max-time 5 --unix-socket "$T/check.sock" "$@"; }
for p in first phase1 phase2 phase3; do
    echo "modsecurity-check $p $(ask "http://localhost$2$p")"
done
echo "modsecurity-check body $(ask --data "$3=1" "http://localhost$2body")"
plain() { ask -A 'Mozilla/5.0 (X11; Linux x86_64; rv:128.0) Gecko/20100101 Firefox/128.0' \\
    -H 'Accept: text/html,*/*;q=0.8' -H 'Accept-Language: en' http://localhost/; }
echo "modsecurity-check plain $(plain)"'''

LITESPEED_ADMIN = '/usr/local/lsws/admin'
LITESPEED_PASSWORD_SCRIPT = f'''if [ -e {LITESPEED_ADMIN}/fcgi-bin/admin_php ]; then
  echo "admin:$({LITESPEED_ADMIN}/fcgi-bin/admin_php -q {LITESPEED_ADMIN}/misc/htpasswd.php "${LITESPEED_PASSWORD}")" > {LITESPEED_ADMIN}/conf/htpasswd;
else
  echo "admin:$({LITESPEED_ADMIN}/fcgi-bin/admin_php5 -q {LITESPEED_ADMIN}/misc/htpasswd.php "${LITESPEED_PASSWORD}")" > {LITESPEED_ADMIN}/conf/htpasswd;
fi'''

# also kills an `exim4 -bd` the init script missed, which holds 127.0.0.1:25 without a pid file
EXIM_RESTART_SCRIPT = '''service exim4 stop || true
daemons() {
    for p in /proc/[0-9]*; do
        [ "$(cat "$p/comm" 2>/dev/null)" = exim4 ] || continue
        case " $(tr '\\0' ' ' < "$p/cmdline" 2>/dev/null)" in
            *" -bd"*) echo "${p#/proc/}" ;;
        esac
    done
}
left=$(daemons)
[ -n "$left" ] && kill $left 2>/dev/null
for _ in $(seq 20); do [ -z "$(daemons)" ] && break; sleep 0.5; done
left=$(daemons)
[ -n "$left" ] && kill -9 $left 2>/dev/null
service exim4 start'''

SITES_DB_CACHE_SIZES = ('mariadb -uroot -p"$MYSQL_ROOT_PASSWORD" -N -B -e '
                        '"select @@innodb_buffer_pool_size, @@key_buffer_size, @@aria_pagecache_buffer_size"')


@dataclass(frozen=True)
class Service:
    """A compose project's service on the host's daemon, or the whole project without a `name`; a None `project` is
    the engine's, the one the broker's own container is in."""

    project: str | None
    name: str | None = None

    def containers(self, daemon, running=False):
        """`/containers/json` of the project, or of its service, under the labels compose sets on every container."""
        project = hostdaemon.engine_project(daemon) if self.project is None else self.project
        filters = dockerapi.compose_filters(project, running=running)
        if self.name is not None:
            filters['label'].append(f'{dockerapi.SERVICE}={self.name}')
        query = {'filters': json.dumps(filters), **({} if running else {'all': '1'})}
        found = daemon.json('GET', '/containers/json?' + urllib.parse.urlencode(query), missing=())
        return found if isinstance(found, list) else []

    def ids(self, daemon):
        """Every container's id, failing as compose did when the service has none."""
        found = [container['Id'] for container in self.containers(daemon) if isinstance(container.get('Id'), str)]
        if not found:
            raise Failed(f'service "{self.name}" is not running')
        return found

    def restart(self, daemon):
        for container in self.ids(daemon):
            daemon.expect('POST', f'/containers/{quoted(container)}/restart', (200, 204))

    def cpu_percents(self, daemon):
        """Each container's CPU percent off one stats sample, read as it is asked for."""
        query = urllib.parse.urlencode({'stream': 'false'})
        for container in self.ids(daemon):
            yield cli.cpu_percent(daemon.json('GET', f'/containers/{quoted(container)}/stats?{query}', missing=()))

    def exec(self, daemon, output, argv, environment=(), stdin=None):
        """`argv` in the running container of the engine's service that `docker compose exec` picks."""
        container = hostdaemon.engine_service(daemon, self.name)
        return daemon.exec(output, container, argv, environment=environment, stdin=stdin)


def engine_file(context, file):
    if composefiles.is_account_file(file, context.policy):
        raise Refused(f"'{file}' is an account's compose file; this runs only in the engine's")
    return file


@dataclass(frozen=True)
class EngineExec:
    """The core method's command in an engine service's running container, as `docker compose exec` ran it."""

    service: str
    command: object
    stdin: object = None
    passes: tuple = ()

    def prepare(self, context, first, *taken):
        """`command(context, *values)`, once the first value is the engine's project directory for sites-db and
        sites-pgsql and the engine's compose file for every other service."""
        if self.service in BY_DIRECTORY:
            context.engine_directory(first, ())
        else:
            engine_file(context, first)
        return (self.command(context, *taken),)

    def __call__(self, daemon, output, argv):
        environment = [(name, output.passed.get(name, '')) for name in self.passes]
        return Service(None, self.service).exec(daemon, output, argv, environment, self.stdin)


def in_service(service, read, command, stdin=None, passes=(), on_host=False):
    """An action of `service` reading the engine's file or directory, then `read`, and running `command`'s argv."""
    run = EngineExec(service, command, stdin, passes)
    return hostapi.asking(reads(values.path, read), run, run.prepare, passes=passes, on_host=on_host)


def fixed(service, *argv, on_host=False):
    return in_service(service, nothing, lambda context: list(argv), on_host=on_host)


def sites_pgsql(read, script, stdin=None):
    """`script(*values)` run by bash in sites-pgsql over the local socket, its clients signing in as a database's own
    load role."""
    return in_service(SITES_PGSQL, read, lambda context, *taken: ['bash', '-c', 'set -o pipefail; ' + script(*taken)], stdin)


def sites_db(read, script, stdin=None):
    """`script(*values)` run by bash in sites-db, root only for what `import_as()` and `dump_as()` say is root's: the
    client that reads or writes a project's database signs in as an account limited to that database."""
    return in_service(SITES_DB, read, lambda context, *taken: ['bash', '-c', script(*taken)], stdin)


litespeed_verb = values.one_of(('restart', 'fullrestart', 'condrestart', 'status'), 'lswsctrl command')
sftp_login = values.matching(re.compile(r'[a-zA-Z0-9_]+'), 'SFTP login')
database = values.matching(re.compile(r'[A-Za-z_-][A-Za-z0-9_-]*'), 'database')
table = values.matching(re.compile(r'[A-Za-z0-9_$]+'), 'table')
mysql_account = values.matching(re.compile(r'[A-Za-z0-9_-]+'), 'MySQL user')


def import_account(value):
    """A project's own account, never sites-db's root."""
    if mysql_account(value).lower() == 'root':
        values.refuse('import account', value)
    return value


def operand_matching(pattern, kind):
    """An operand `pattern` matches whole, any other refused as a `kind`."""
    check = values.matching(re.compile(pattern), kind)
    return lambda value: check(values.operand(value))


email = operand_matching(r'\S+@[^\s@]+', 'email address')
# A name or address getent may resolve: hostname characters, never an option.
host_name = operand_matching(r'[A-Za-z0-9_:\[\]](?:[A-Za-z0-9_.:\[\]-]{0,251}[A-Za-z0-9_.:\]])?', 'host name')
url = operand_matching(r'https?://\S+', 'URL')


# A project home, alone or followed by `/./` and the directory the account starts in. pure-ftpd chroots to what comes
# before the first `/./` at every login, so that part has to be a home no tenant can swap for a symlink: a directory
# inside the home, chrooted to directly, was swapped for a link to `/` and the account read the whole container.
FTP_HOME = re.compile(r'/home/ftpuser/(?!\.{1,2}(?:/|$))[^/]+(?:/\./.*)?')


def ftp_directory(value):
    if not FTP_HOME.fullmatch(values.path(value)):
        values.refuse('FTP directory', value)
    return value


def lighthouse_rules(value):
    rule = r'MAP [A-Za-z0-9*.:\[\]_-]+ (?:~NOTFOUND|[A-Za-z0-9.:\[\]]+)'
    if not all(re.fullmatch(rule, part) for part in value.split(', ')):
        values.refuse('resolver rules', value)
    return value


def modsecurity_test_dir(context, value):
    engine = re.escape(context.policy.roots['engine'].rstrip('/'))
    pattern = engine + r'/config/modsecurity/\.custom-rules-test-[0-9a-f]+'
    if not re.fullmatch(pattern, value):
        values.refuse('ModSecurity test directory', value)
    return value


def modsecurity_nginx_check(context, directory):
    return builders.script(MODSECURITY_CHECK_SCRIPT)(
        modsecurity_test_dir(context, directory), '/panelalpha-modsecurity-check/', 'panelalpha_check',
    )


def ftp_add_user(context, user, uid, gid, directory, quota):
    words = ['pure-pw', 'useradd', escapeshellarg(user), '-m', '-u', escapeshellarg(uid), '-g', escapeshellarg(gid),
             '-d', escapeshellarg(directory), *(['-N', escapeshellarg(quota)] if quota else [])]
    return ['/bin/sh', '-c', FTP_PASSWORD_PIPE + ' '.join(words)]


def ftp_set_password(context, user):
    return ['/bin/sh', '-c', FTP_PASSWORD_PIPE + ' '.join(['pure-pw', 'passwd', escapeshellarg(user), '-m'])]


def sftp_kill_script(logins):
    patterns = ' '.join(escapeshellarg('^sshd: ' + login + '(@|\\s|$)') for login in logins)
    monitors = ' '.join(escapeshellarg('^sshd: ' + login + ' \\[priv\\]') for login in logins)
    return '\n'.join([
        'killed=0',
        f'for pattern in {monitors}; do',
        '  n=$(pgrep -cf "$pattern" 2>/dev/null || true)',
        '  killed=$((killed + ${n:-0}))',
        'done',
        f'for pattern in {patterns}; do',
        '  pids=$(pgrep -f "$pattern" 2>/dev/null || true)',
        '  [ -n "$pids" ] && kill -TERM $pids 2>/dev/null || true',
        'done',
        'sleep 2',
        f'for pattern in {patterns}; do',
        '  pids=$(pgrep -f "$pattern" 2>/dev/null || true)',
        '  [ -n "$pids" ] && kill -KILL $pids 2>/dev/null || true',
        'done',
        'echo "$killed"',
    ])


def sftp_kill(context, logins):
    return ['sh', '-c', sftp_kill_script(logins)] if logins else values.refuse('SFTP logins', '')


def ftp_kill_script(uid):
    """pure-ftpd runs each logged-in session as the account's uid (the master and its privsep helpers stay root), and
    without pure-ftpwho no process names its login: every FTP session of that uid ends."""
    return '\n'.join([
        'killed=0',
        'for status in /proc/[0-9]*/status; do',
        '  dir=${status%/status}',
        f"  [ \"$(awk '/^Uid:/ {{ print $2; exit }}' \"$status\" 2>/dev/null)\" = {escapeshellarg(uid)} ] || continue",
        '  case "$(tr \'\\0\' \' \' < "$dir/cmdline" 2>/dev/null)" in',
        '    pure-ftpd*) kill -KILL "${dir#/proc/}" 2>/dev/null && killed=$((killed + 1)) ;;',
        '  esac',
        'done',
        'echo "$killed"',
    ])


def ftp_kill(context, uid):
    return ['sh', '-c', ftp_kill_script(uid)]


FTP_PASSWD = '/etc/pureftpd/pureftpd.passwd'

# A locked login keeps its line and its hash behind `!`: no password matches it, so pure-ftpd refuses the login, and
# taking the `!` away gives the same password back. The file is rewritten through a copy and `cat`, so it keeps its
# inode and mode. The logins arrive as awk operands, read without escapes, and are emptied before awk would open them.
FTP_LOCK_SCRIPT = '''set -e
mode=$1
f=$2
shift 2
[ -f "$f" ] || exit 0
tmp=$(mktemp "$f.lock.XXXXXX")
trap 'rm -f "$tmp"' EXIT
awk -F: -v OFS=: -v mode="$mode" '
BEGIN { for (i = 2; i < ARGC; i++) { users[ARGV[i]] = 1; ARGV[i] = "" } }
$1 in users { if (mode == "locked") { if (substr($2, 1, 1) != "!") $2 = "!" $2 } else sub(/^!+/, "", $2) }
{ print }
' "$f" "$@" > "$tmp"
cat "$tmp" > "$f"
'''


def ftp_lock(context, locked, users, passwd=FTP_PASSWD):
    if not users:
        values.refuse('FTP logins', '')
    return ['sh', '-c', FTP_LOCK_SCRIPT, 'sh', 'locked' if locked else 'unlocked', passwd, *users]


def test_email(context, address):
    message = ('From: PanelAlpha Engine <noreply@example.invalid>\n'
               f'To: {address}\n'
               'Subject: Test email from PanelAlpha Engine\n\n'
               'This is a test email sent from PanelAlpha Engine.\n')
    return ['bash', '-c', 'echo ' + escapeshellarg(message) + " | exim4 -v -odf -f '<>' " + escapeshellarg(address)]


def lighthouse_audit(context, address, desktop, rules):
    flags = ['--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--ignore-certificate-errors',
             f'--host-resolver-rules="{rules}"']
    report = hashlib.md5(address.encode()).hexdigest() + ('-desktop' if desktop else '-mobile') + '.json'
    return [
        'lighthouse', address, '--output', 'json', '--output-path', f'/data/{report}',
        '--chrome-flags=' + escapeshellarg(' '.join(flags)),
        '--ignore-status-code', '--no-enable-error-reporting', '--only-audits=final-screenshot',
        '--only-categories=performance', *(['--preset=desktop'] if desktop else []),
    ]


def schema_rewrite(source, target):
    """The stream with `source` renamed to `target` and every DEFINER given to the import's account `$A`."""
    return ('LC_ALL=C perl -e ' + escapeshellarg(SCHEMA_REWRITE) + ' -- "$A" '
            + escapeshellarg(source) + ' ' + escapeshellarg(target))


def grant_database(name):
    """`name` in a database-level grant, where MariaDB reads `_` and `%` as wildcards, also inside backticks: unescaped,
    `abc__app` would also cover another project's `abcb_app`."""
    return name.replace('\\', '\\\\').replace('_', '\\_').replace('%', '\\%').replace('`', '``')


def import_as(account, name, stream):
    """`stream` loaded into `name` as `account`, which gets a password made here and `ALL PRIVILEGES` on `name` for
    this import only; the trap puts back its sign-in and its grant on `name` as they are by then. With no `account` a
    temporary one is made and dropped, so what it defined is left with a definer that no longer exists.

    The stream can be a client's dump, and the client runs as root inside sites-db: with LOCAL INFILE on, its
    `LOAD DATA LOCAL INFILE '/proc/self/environ'` stored the client's environment, MYSQL_ROOT_PASSWORD included, in
    a table the project reads back. So the client reads no local file and starts with nothing of the script's
    environment but PATH and its own temporary password. With no locale its default character set is latin1, which
    would store a dump without SET NAMES double-encoded, so it is told utf8mb4."""
    lock = f'{IMPORT_LOCK_DIR}/panelalpha-sites-db-import-' + (account or f'database-{name}')
    return (IMPORT_SCRIPT
            .replace('@ACCOUNT@', escapeshellarg(account))
            .replace('@LOCK@', escapeshellarg(lock))
            .replace('@WARNINGS@', str(IMPORT_WARNINGS))
            .replace('@GRANTDATABASE@', escapeshellarg(grant_database(name)))
            .replace('@STREAM@', stream)
            .replace('@DATABASE@', escapeshellarg(name)))


def dump_as(name, only):
    """`name`, or only its table `only`, dumped by a temporary account granted DUMP_PRIVILEGES on `name` alone, which
    is dropped again whether the dump passes or fails. The client starts with nothing of the script's environment but
    PATH and the account's password. A whole database comes with its routines, triggers and events; a table with its
    triggers. No tablespace is dumped: MariaDB keeps none a dump could make again."""
    options = '--single-transaction --no-tablespaces' + ('' if only else ' --routines --triggers --events')
    return (DUMP_SCRIPT
            .replace('@PRIVILEGES@', DUMP_PRIVILEGES)
            .replace('@OPTIONS@', options)
            .replace('@TABLE@', ' ' + escapeshellarg(only) if only else '')
            .replace('@GRANTDATABASE@', escapeshellarg(grant_database(name)))
            .replace('@DATABASE@', escapeshellarg(name)))


def sites_db_copy(source, target, only, account):
    dump = 'bash -c ' + escapeshellarg(dump_as(source, only))
    return import_as(account, target, f'{dump} | {schema_rewrite(source, target)}')


def sites_db_restore_copy(source, target, account):
    return import_as(account, target, schema_rewrite(source, target))


def pgsql_owner(name):
    """The role a database's objects belong to; a name `database` accepts holds no double quote."""
    return '"' + name + ':owner"'


def sites_pgsql_dump(name):
    """A plain dump without owners or grants, read as the database's load role: core lets that role log in, read past
    row security and use the owner's rights only for the dump, so it reads nothing outside `name`. `--role` names the
    load role itself, since a role setting on the database would switch the session to one without those rights."""
    return ('pg_dump --username=' + escapeshellarg(name + ':load') + ' --role=' + escapeshellarg(name + ':load')
            + ' --no-owner --no-privileges --dbname=' + escapeshellarg(name))


# A restore runs as the database's own load role ("<db>:load"), a non-superuser
# login core lets log in and grants the owner role for the restore only, then
# SET ROLEs to the owner. Core connects as the superuser, so a RESET ROLE or
# RESET SESSION AUTHORIZATION in the dump would climb back to it; the load role
# has nothing to climb back to beyond its own database.
def sites_pgsql_restore(name):
    return ('psql -U ' + escapeshellarg(name + ':load') + ' -q -v ON_ERROR_STOP=1 --dbname=' + escapeshellarg(name)
            + ' -c ' + escapeshellarg('SET ROLE ' + pgsql_owner(name)) + ' -f -')


def sites_pgsql_copy(source, target):
    return sites_pgsql_dump(source) + ' | ' + sites_pgsql_restore(target)


def sites_db_drop_table(name, only, account):
    """The table dropped as `import_as()` loads a stream: by `account`, or a temporary one, on `name` alone."""
    drop = 'DROP TABLE IF EXISTS `' + only + '`;'
    return import_as(account, name, 'printf \'%s\\n\' ' + escapeshellarg(drop))


ACTIONS = {
    'sitesDbCacheSizes': in_service(SITES_DB, nothing, lambda context: ['sh', '-c', SITES_DB_CACHE_SIZES]),
    'sitesDbDump': sites_db(reads(database, values.optional(table)), dump_as),
    'sitesDbCopy': sites_db(
        reads(database, database, values.optional(table), values.optional(import_account)), sites_db_copy,
    ),
    'sitesDbRestoreCopy': sites_db(
        reads(database, database, values.optional(import_account)), sites_db_restore_copy, stdin=dockerapi.CLIENT,
    ),
    'sitesDbDropTable': sites_db(reads(database, table, values.optional(import_account)), sites_db_drop_table),
    'sitesPgsqlReady': in_service(
        SITES_PGSQL, nothing, lambda context: ['pg_isready', '-q', '-h', '127.0.0.1', '-U', 'postgres'],
    ),
    'sitesPgsqlDump': sites_pgsql(database, sites_pgsql_dump),
    'sitesPgsqlRestore': sites_pgsql(database, sites_pgsql_restore, stdin=dockerapi.CLIENT),
    'sitesPgsqlCopy': sites_pgsql(reads(database, database), sites_pgsql_copy),
    'nginxConfigTest': fixed(SITES_HTTP, 'nginx', '-t', on_host=True),
    'apacheConfigTest': fixed(SITES_HTTP, 'apachectl', '-t', on_host=True),
    'openTcpSockets': fixed(SITES_HTTP, 'cat', '/proc/net/tcp'),
    'nginxReload': fixed(SITES_HTTP, 'sh', '-c', '/etc/init.d/nginx reload'),
    'nginxVersion': fixed(SITES_HTTP, 'sh', '-c', 'nginx -v 2>&1'),
    'modsecurityNginxCheck': in_service(SITES_HTTP, values.path, modsecurity_nginx_check, on_host=True),
    # the same commands in the internal nginx-proxy that runs behind an edge server
    'proxyNginxConfigTest': fixed(SITES_PROXY, 'nginx', '-t', on_host=True),
    'proxyOpenTcpSockets': fixed(SITES_PROXY, 'cat', '/proc/net/tcp'),
    'proxyNginxReload': fixed(SITES_PROXY, 'sh', '-c', '/etc/init.d/nginx reload'),
    'proxyNginxVersion': fixed(SITES_PROXY, 'sh', '-c', 'nginx -v 2>&1'),
    'proxyModsecurityNginxCheck': in_service(SITES_PROXY, values.path, modsecurity_nginx_check, on_host=True),
    'modsecurityApacheCheck': in_service(
        SITES_HTTP, values.path,
        lambda context, directory: ['httpd', '-t', '-f', modsecurity_test_dir(context, directory) + '/httpd.conf'],
        on_host=True,
    ),
    'apacheGraceful': fixed(SITES_HTTP, 'apachectl', '-k', 'graceful'),
    'apacheRestart': fixed(SITES_HTTP, 'apachectl', '-k', 'restart'),
    'apacheVersion': fixed(SITES_HTTP, 'httpd', '-v'),
    'phpServerApacheGraceful': fixed(SITES_BACKEND, 'apachectl', '-k', 'graceful'),
    'phpServerApacheRestart': fixed(SITES_BACKEND, 'apachectl', '-k', 'restart'),
    'phpServerNginxReload': fixed(SITES_BACKEND, 'sh', '-c', '/etc/init.d/nginx reload'),
    'phpServerNginxVersion': fixed(SITES_BACKEND, 'sh', '-c', 'nginx -v 2>&1'),
    'phpServerApacheVersion': fixed(SITES_BACKEND, 'httpd', '-v'),
    'phpServerLitespeedVersion': fixed(SITES_BACKEND, 'cat', '/usr/local/lsws/VERSION'),
    'phpServerLitespeedControl': in_service(
        SITES_BACKEND, litespeed_verb, lambda context, verb: ['/usr/local/lsws/bin/lswsctrl', verb],
    ),
    'litespeedControl': in_service(SITES_HTTP, litespeed_verb, lambda context, verb: ['/usr/local/lsws/bin/lswsctrl', verb]),
    'litespeedVersion': fixed(SITES_HTTP, 'cat', '/usr/local/lsws/VERSION'),
    'litespeedConfigTest': fixed(SITES_HTTP, '/usr/local/lsws/bin/lshttpd', '-r'),
    'litespeedResetAdminPassword': in_service(
        SITES_HTTP, nothing, lambda context: ['bash', '-c', LITESPEED_PASSWORD_SCRIPT], passes=(LITESPEED_PASSWORD,),
    ),
    'eximUpdateConfig': fixed(MAIL, 'update-exim4.conf'),
    'eximRestart': fixed(MAIL, 'sh', '-c', EXIM_RESTART_SCRIPT),
    'eximSendTestEmail': in_service(MAIL, email, test_email),
    # The mail container is on the host's network with the host's /etc/hosts, which core does not see.
    'eximResolveHost': in_service(MAIL, host_name, lambda context, host: ['getent', 'ahosts', host]),
    'sftpSyncLogins': fixed(SFTP, 'bash', '/etc/sftp/sync-logins.sh'),
    'sftpKillSessions': in_service(SFTP, rest(sftp_login), sftp_kill),
    'ftpTouchPasswordFile': fixed(FTP, 'touch', '/etc/pureftpd/pureftpd.passwd'),
    'ftpMakeDatabase': fixed(FTP, 'pure-pw', 'mkdb'),
    'ftpShowUser': in_service(FTP, values.operand, lambda context, user: ['pure-pw', 'show', user]),
    'ftpSetQuota': in_service(
        FTP, reads(values.operand, values.optional(values.positive)),
        lambda context, user, quota: ['pure-pw', 'usermod', user, '-N', quota],
    ),
    'ftpDeleteUser': in_service(FTP, values.operand, lambda context, user: ['pure-pw', 'userdel', user, '-m']),
    'ftpKillSessions': in_service(FTP, values.positive, ftp_kill),
    'ftpLockLogins': in_service(FTP, reads(flag('locked'), rest(values.operand)), ftp_lock),
    'ftpAddUser': in_service(
        FTP, reads(values.text, values.positive, values.positive, ftp_directory, values.optional(values.positive)),
        ftp_add_user, passes=(FTP_PASSWORD,),
    ),
    'ftpSetPassword': in_service(FTP, values.text, ftp_set_password, passes=(FTP_PASSWORD,)),
    'lighthouseAudit': in_service(LIGHTHOUSE, reads(url, flag('desktop'), lighthouse_rules), lighthouse_audit),
}
