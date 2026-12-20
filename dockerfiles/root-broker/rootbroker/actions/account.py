"""The `account` area: one action per App\\System\\Privileged\\AccountFiles, AccountCommands and AccountFileManager method.

Paths lie under the account's `home` and `account-engine` roots, plus the engine's stage directories and the
exchange directory. AccountFileManager paths are `as-given`, since the file manager follows links on purpose.
"""

import posixpath

from .. import values
from ..paths import (AS_GIVEN, CREATE, CREATE_PRIVATE, ENTRY, EXISTING, MOVE_TARGET, NOFOLLOW, PARENTS, RESOLVE,
                     ROOT_ITSELF, TAGGED)
from ..refused import Refused
from . import ACCOUNT, Action, Param, home, scripts
from .builders import entry_types, nitro_server_entries, on_paths, script
from .params import every, every_path, path, plain

HOME = ('home',)
HOMES = ('homes',)
ENGINE = ('engine',)
EXCHANGE = ('exchange',)
ACCOUNT_ENGINE = ('account-engine',)
STAGED = ('archive-stage',)
UNZIP_STAGE = ('unzip-stage',)
ZIP_STAGES = ('archive-stage', 'unzip-stage')
FILE_STREAM = '/usr/local/lib/panelalpha/pa-file-stream'
UTF8_UNZIP = ['env', 'LC_ALL=C.UTF-8', 'unzip']

GIT_OVERRIDES = ['-c', 'core.fsmonitor=false', '-c', 'log.showSignature=false']


def given(roots):
    return Param(values.path, AS_GIVEN, roots)


def as_account(params, build, **options):
    return Action((plain(values.account_id), plain(values.account_id), *params), build, identity=ACCOUNT, **options)


def disk_usage(given_values, placed, excluded):
    original = given_values[0].rstrip('/')
    exclusions = [placed.rstrip('/') + ex[len(original):] if within(ex, original) else ex for ex in given_values[1]]
    return ['du', '-shm', *['--exclude=' + ex for ex in exclusions], '--', placed]


def within(candidate, directory):
    return candidate == directory or candidate.startswith(directory + '/')


def checkout_read(*words):
    """One read of a checkout's facts, with the config settings a read could use to run a program overridden."""
    return as_account((given(HOME),), lambda c: ['git', '-c', 'safe.directory=' + c, *GIT_OVERRIDES, '-C', c, *words])


def owned_by_the_account(account, _path, owner):
    if owner != f'{account.uid}:{account.gid}':
        raise Refused(f'owner {owner!r} is not uid:gid of {account.name}')


def zip_command(zip_path, entry, level, from_date):
    return ['zip', '-y', '-r' + level, *(['--from-date', from_date] if from_date else []), zip_path, entry]


def resolve(pin):
    return ['--resolve', pin] if pin else []


def in_folder_of(home, path, command):
    """`command(name)` run in the folder `path` is in, entered from `home` one name at a time and checked to stay in
    it, with `./<name>` for `path`."""
    folder, name = posixpath.split(path.rstrip('/'))
    return script(scripts.IN_FOLDER_SCRIPT)(home, folder or '/', command('./' + name))


ACCOUNT_FILES = {
    'write': as_account((path(ENTRY, HOME), plain(values.mode)), script(scripts.WRITE)),
    'makeDirectories': as_account((every_path(PARENTS, HOME),), on_paths('mkdir', '-p')),
    'removeIfExists': as_account((every_path(ENTRY, HOME),), on_paths('rm', '-f')),
    'changeMode': as_account(
        (plain(values.mode), every_path(NOFOLLOW, HOME)), lambda mode, ps: ['chmod', '--', mode, *ps],
    ),
    'changeModeRecursively': as_account(
        (plain(values.mode), every_path(NOFOLLOW, HOME)), lambda mode, ps: ['chmod', '-R', '--', mode, *ps],
    ),
    'moveOverwriting': as_account((path(ENTRY, HOME), path(MOVE_TARGET, HOME)), lambda a, b: ['mv', '-f', '--', a, b]),
    'replaceWithPreservedCopy': as_account(
        (path(ENTRY, HOME), path(ENTRY, HOME)),
        lambda a, b: ['cp', '-p', '--no-dereference', '--remove-destination', '--', a, b],
    ),
    'touch': as_account((every_path(CREATE, HOME),), on_paths('touch')),
    'read': as_account((path(NOFOLLOW, HOME),), lambda p: ['cat', '--', p]),
    'listAllNames': as_account((path(NOFOLLOW, HOME),), lambda p: ['ls', '-1A', '--', p]),
    'isSymlink': as_account((path(ENTRY, HOME),), lambda p: ['test', '-L', p]),
    'isRealDirectory': as_account((path(ENTRY, HOME),), script(scripts.REAL_DIRECTORY)),
    'diskUsageInMegabytes': as_account(
        (path(ENTRY, HOME), every(values.path)), disk_usage, with_values=True, rewrite=(b'\n', 0, True),
    ),
    'listEntryTypes': as_account((path(ENTRY, HOME),), entry_types),
    'nitroServerEntries': as_account(
        (path(ENTRY, HOME, trim=True), plain(values.count)), nitro_server_entries, rewrite=(b'\n', 0, False),
    ),
}

ACCOUNT_COMMANDS = {
    'listZipNames': Action((path(EXISTING, ZIP_STAGES),), lambda a: [*UTF8_UNZIP, '-Z1', a]),
    'listZipEntries': Action((path(EXISTING, ZIP_STAGES),), lambda a: [*UTF8_UNZIP, '-Z', a]),
    'readZipMember': Action(
        (path(EXISTING, ZIP_STAGES), plain(values.operand)), lambda a, name: [*UTF8_UNZIP, '-p', a, name],
    ),
    'renameInHome': Action((given(HOMES), given(HOMES), given(HOMES)), home.rename, native=True),
    'readInHome': Action((given(HOMES), given(HOMES)), home.read, native=True),
    'fileStream': as_account(
        (plain(values.fopen_mode), Param(values.path_to_resolve, RESOLVE, ('home', 'account-engine')),
         path(NOFOLLOW, ('home', 'account-engine'))),
        lambda given, mode, p, root: [FILE_STREAM, mode, p, given[2], root], with_values=True,
    ),
    'checkoutIsWorkTree': checkout_read('rev-parse', '--is-inside-work-tree'),
    'checkoutRemoteUrl': checkout_read('config', '--get', 'remote.origin.url'),
    'checkoutHeadCommit': checkout_read('log', '-1', '--format=%H %ct'),
    'checkoutBranch': checkout_read('rev-parse', '--abbrev-ref', 'HEAD'),
    'checkoutIsShallow': checkout_read('rev-parse', '--is-shallow-repository'),
    'copyReplacingAsAccount': as_account(
        (path(ENTRY, HOME), path(ENTRY, HOME)), lambda a, b: ['cp', '-P', '--remove-destination', '--', a, b],
    ),
    'extractZip': as_account((path(NOFOLLOW, STAGED), path(NOFOLLOW, HOME)), script(scripts.EXTRACT_ZIP)),
    'extractTar': as_account(
        (path(NOFOLLOW, STAGED), path(NOFOLLOW, HOME)),
        lambda a, d: ['tar', '--no-same-owner', '--no-same-permissions', '-xzf', a, '-C', d],
    ),
    'normaliseModes': as_account((path(NOFOLLOW, HOME),), lambda d: ['chmod', '-R', 'u+rwX,go=rX', '--', d]),
    'readRegularFile': as_account((path(NOFOLLOW, HOME),), script(scripts.READ_REGULAR_FILE)),
    'extractTarFromStdin': as_account(
        (path(NOFOLLOW, HOME),), lambda d: ['tar', '-xzpf', '-', '--no-same-owner', '-C', d],
    ),
    'mergeTree': as_account(
        (path(NOFOLLOW, HOME), path(NOFOLLOW, HOME), every(values.entry_name)), script(scripts.COPY_THROUGH_TAR, 'bash'),
    ),
    'placeFile': as_account(
        (path(ROOT_ITSELF, HOME), plain(values.relative_path), plain(values.octal_mode), plain(values.entry_name)),
        script(scripts.WRITE_FILE),
    ),
    'removeFileBelow': as_account(
        (path(ROOT_ITSELF, HOME), plain(values.relative_path), plain(values.entry_name)), script(scripts.REMOVE_FILE),
    ),
    'ensureDirectoryBelow': as_account(
        (path(ROOT_ITSELF, HOME), plain(values.relative_path), plain(values.octal_mode)), script(scripts.ENTER_DIRECTORY),
    ),
    'lastLinesOfLog': as_account((path(ENTRY, ACCOUNT_ENGINE), plain(values.count)), script(scripts.TAIL_LOG)),
    'ensureLogFile': as_account(
        (path(ENTRY, ACCOUNT_ENGINE), plain(values.owner_ids)), script(scripts.ENSURE_LOG_FILE),
        verify=owned_by_the_account,
    ),
    'selfSignedCertificate': Action(
        (path(CREATE_PRIVATE, ENGINE, writes=True), path(CREATE, ENGINE, writes=True), plain(values.certificate_subject),
         plain(values.hostname), every(values.hostname)),
        lambda key, cert, subject, domain, aliases: [
            'openssl', 'req', '-x509', '-newkey', 'rsa:4096', '-keyout', key, '-out', cert, '-sha256', '-days', '365',
            '-nodes', '-subj', subject, '-addext', 'subjectAltName=' + ','.join('DNS:' + n for n in [domain, *aliases]),
            # OpenSSL 3 marks a self-signed certificate CA:TRUE, and Apache warns about a CA as server certificate.
            '-addext', 'basicConstraints=critical,CA:FALSE',
        ],
    ),
}

ACCOUNT_FILE_MANAGER = {
    'makeFolder': as_account((given(HOME), plain(values.flag), path(ROOT_ITSELF, HOME)), script(scripts.MKDIR_SCRIPT)),
    'writeCopy': as_account(
        (given(EXCHANGE), given(HOME), path(ROOT_ITSELF, HOME)), script(scripts.WRITE_AS_USER_SCRIPT),
    ),
    'exists': as_account((given(HOME),), lambda p: ['test', '-e', p]),
    'isFile': as_account((given(HOME),), lambda p: ['test', '-f', p]),
    'resolvedFile': as_account((Param(values.path_to_resolve, RESOLVE, HOME),), script(scripts.RESOLVED_FILE_SCRIPT)),
    'entryFields': as_account((given(HOME),), lambda p: ['find', p, '-maxdepth', '0', '-printf', scripts.ENTRY_FIELDS]),
    'listPage': as_account(
        (given(HOME), plain(values.count), plain(values.flag)),
        lambda d, limit, hidden: script(scripts.LIST_PAGE_SCRIPT)(
            d, limit, [] if hidden == '1' else ['!', '-name', '.*'],
        ),
    ),
    'subdirectoryParents': as_account(
        (given(HOME),), lambda d: ['find', d, '-mindepth', '2', '-maxdepth', '2', '-type', 'd', '-printf', '%h\\0'],
    ),
    'moveEntry': as_account(
        (given(HOME), given(HOME), path(ROOT_ITSELF, HOME)),
        lambda a, b, h: script(scripts.MOVE_OR_COPY_SCRIPT)(a, b, 'mv', h),
    ),
    'copyEntry': as_account(
        (given(HOME), given(HOME), path(ROOT_ITSELF, HOME)),
        lambda a, b, h: script(scripts.MOVE_OR_COPY_SCRIPT)(a, b, 'cp', h),
    ),
    'zip': as_account(
        (given(HOME), given(HOME), plain(values.optional(values.count)), plain(values.optional(values.operand))),
        lambda zip_path, *rest: script(scripts.ZIP_INTO_SCRIPT)(zip_path, zip_command(zip_path, *rest)),
    ),
    'zipFrom': as_account(
        (given(HOME), given(HOME), plain(lambda name: values.operand(values.entry_name(name))),
         plain(values.optional(values.count)), plain(values.optional(values.operand))),
        lambda workdir, zip_path, *rest: script(scripts.ZIP_INTO_SCRIPT)(
            zip_path, ['env', '--chdir=' + workdir, *zip_command(zip_path, *rest)],
        ),
    ),
    'copyArchiveToStage': as_account((given(HOME), given(UNZIP_STAGE)), script(scripts.STAGE_COPY_SCRIPT)),
    'unzipInto': as_account((given(UNZIP_STAGE), given(UNZIP_STAGE)), script(scripts.EXTRACT_ZIP)),
    'untarInto': as_account((given(UNZIP_STAGE), given(UNZIP_STAGE)), lambda a, d: ['tar', '-zxvf', a, '-C', d]),
    'gunzipTo': as_account((given(UNZIP_STAGE), given(UNZIP_STAGE)), script(scripts.GUNZIP_SCRIPT)),
    'moveUnpackedInto': as_account(
        (given(UNZIP_STAGE), path(ROOT_ITSELF, HOME), given(HOME)), script(scripts.MOVE_UNPACKED_SCRIPT),
    ),
    'removeEntry': as_account(
        (given(HOME), plain(values.flag)),
        lambda p, recursive: script(scripts.REMOVE_ENTRY_SCRIPT)(
            p, recursive, ['-f', *(['-r'] if recursive == '1' else []), p],
        ),
    ),
    'diskUsageExcluding': as_account(
        (given(HOME), plain(values.path)), lambda p, ex: ['du', '-shm', '--exclude=' + ex, p],
    ),
    'moveEntriesInto': as_account(
        (given(HOME), given(HOME), plain(values.flag), path(ROOT_ITSELF, HOME)),
        lambda a, b, override, h: script(scripts.MOVE_ENTRIES_SCRIPT, 'bash')(h, b, a, override),
    ),
    'renameOver': as_account(
        (given(HOME), given(HOME), path(ROOT_ITSELF, HOME)),
        lambda a, b, h: in_folder_of(h, b, lambda name: ['mv', '-fT', '--', a, name]),
    ),
    'removeFile': as_account((given(HOME),), lambda p: ['rm', '-f', '--', p]),
    'download': as_account(
        (plain(values.url), given(HOME), plain(values.count), plain(values.optional(values.operand)),
         path(ROOT_ITSELF, HOME)),
        lambda url, d, limit, pin, h: in_folder_of(h, d, lambda name: [
            'curl', '-fsS', '--max-filesize', limit, '-o', name, '-w', '%{http_code}', *resolve(pin), url,
        ]),
    ),
    'redirectLocation': as_account(
        (plain(values.url), plain(values.optional(values.operand))),
        lambda url, pin: ['curl', '-sS', '-o', '/dev/null', '-w', '%{redirect_url}', *resolve(pin), url],
    ),
    'setMode': as_account((given(HOME), plain(values.octal_mode)), lambda p, mode: ['chmod', mode, p]),
    'confine': as_account(
        (path(ROOT_ITSELF, HOME), Param(values.tagged_path, TAGGED, HOME, many=True)), script(scripts.CONFINE_SCRIPT),
    ),
    'entryType': as_account((given(HOME),), lambda p: script(scripts.ENTRY_TYPE_SCRIPT)(p, p.rstrip('/'))),
}

ACTIONS = {**ACCOUNT_FILES, **ACCOUNT_COMMANDS, **ACCOUNT_FILE_MANAGER}
