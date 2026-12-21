"""The `account-git` area: one action per git operation Site Git runs in a checkout on the host, as the account.

Core names the operation and gives its values: the account, the checkout, a branch, a ref, a URL, and for one that
talks to the remote the credential files the engine installed for that one command, its address pins and whether
it asks for HTTP/1.1. The broker builds the rest: git's environment, the transports it may use, the redirect
refusal, the subcommand and every option.
"""

import posixpath
import re

from .. import hostvalues, values
from ..refused import Refused
from . import USER, Action
from .account import within
from .params import every, plain

TRANSPORTS = 'http:https'
NO_PROMPT = 'GIT_TERMINAL_PROMPT=0'
NO_ASKPASS = ('GIT_ASKPASS=/bin/false', 'SSH_ASKPASS=/bin/false')
SSH_COMMAND = ('ssh -i {key} -o IdentitiesOnly=yes -o IdentityAgent=none -o BatchMode=yes -o StrictHostKeyChecking=yes'
               ' -o UserKnownHostsFile={known} -o GlobalKnownHostsFile=/dev/null')
LOG_FORMAT = '--format=%H%x1f%h%x1f%s%x1f%an%x1f%aI'
REF_FORMAT = '--format=%(refname)%1f%(refname:short)%1f%(upstream:short)%1f%(HEAD)'
NO_SUBMODULES = ('-c', 'fetch.recurseSubmodules=false')
SYNC_MESSAGE = 'Sync from PanelAlpha'
BACKUP_REF = 'refs/panelalpha/backup'
CONNECTING_KEY = 'panelalpha.connecting'
CONFIG_KEYS = ('remote.origin.url', CONNECTING_KEY, 'user.name', 'user.email')
REF_CHARACTERS = re.compile(r'[\x00-\x20\x7f~^:?*\[\\;&|$`<>\'"]')
OBJECT = re.compile(r'[0-9a-f]{40}(?:[0-9a-f]{24})?')
SAFE_PATH = re.compile(r'[A-Za-z0-9_./-]+')
CREDENTIAL = {'askpass': '.panelalpha-git-askpass-', 'key': '.panelalpha-git-ssh-key-',
              'known hosts': '.panelalpha-git-ssh-known-hosts-'}
CREDENTIAL_SUFFIX = re.compile(r'[0-9a-f]{16}')
PIN = re.compile(r'([^:\[\]]+):([0-9]+):(\[[0-9A-Fa-f:.]+\]|[0-9.]+)')


def ref(value):
    """A branch, tag or commit as `git check-ref-format --allow-onelevel` reads one, `HEAD` included."""
    if (value in ('', '@') or value.startswith(('-', '.', '/')) or value.endswith(('.', '.lock', '/'))
            or '..' in value or '@{' in value or '//' in value or REF_CHARACTERS.search(value)):
        values.refuse('git ref', value)
    return value


object_name = values.matching(OBJECT, 'git object name')


def config_key(value):
    if value not in CONFIG_KEYS:
        branch = value.removeprefix('branch.').removesuffix('.merge')
        if value != f'branch.{branch}.merge':
            values.refuse('git config key', value)
        ref(branch)
    return value


def remote_url(value):
    if value == '' or ':' not in value:
        values.refuse('repository URL', value)
    return values.operand(value)


def identity(value):
    if value == '' or values.LINE_BREAK_OR_NUL.search(value):
        values.refuse('commit identity', value)
    return value


def pin(value):
    """`host:port:address` as curl's `--resolve` takes it, an IPv6 address in brackets."""
    match = PIN.fullmatch(value)
    if match is None:
        values.refuse('address pin', value)
    values.hostname(match.group(1))
    values.port(match.group(2))
    hostvalues.address(match.group(3).strip('[]'))
    return value


def checkout(account, tree, *_):
    if not within(posixpath.normpath(tree), account.home):
        raise Refused(f"'{tree}' is not below {account.home}")


def checkout_reached(account, tree, askpass, key, known, *_):
    checkout(account, tree)
    credentials(account, posixpath.dirname(posixpath.normpath(tree)), askpass, key, known)


def home_reached(account, askpass, key, known, *_):
    credentials(account, posixpath.normpath(account.home), askpass, key, known)


def credentials(account, directory, askpass, key, known):
    if bool(key) != bool(known):
        raise Refused('a deploy key comes with its known hosts file')
    for kind, value in (('askpass', askpass), ('key', key), ('known hosts', known)):
        if value:
            credential_file(account, directory, kind, value)


def credential_file(account, directory, kind, value):
    folder, name = posixpath.split(value)
    prefix = CREDENTIAL[kind]
    if (not SAFE_PATH.fullmatch(value) or folder != directory or not name.startswith(prefix)
            or not CREDENTIAL_SUFFIX.fullmatch(name[len(prefix):])):
        raise Refused(f'{value!r} is not the {kind} file the engine installs for {account.name} in {directory}')


def environment(askpass='', key='', known=''):
    ssh = ['GIT_SSH_COMMAND=' + SSH_COMMAND.format(key=key, known=known)] if key else []
    prompts = ['SSH_ASKPASS=/bin/false', 'GIT_ASKPASS=' + askpass] if askpass else list(NO_ASKPASS)
    return ['env', *ssh, 'GIT_ALLOW_PROTOCOL=' + ('ssh:' if key else '') + TRANSPORTS, NO_PROMPT, *prompts]


def in_checkout(tree):
    return ['-c', 'safe.directory=' + tree, '-C', tree]


def outbound(pins, http11):
    resolved = [word for address in pins for word in ('-c', 'http.curloptResolve=' + address)]
    return [*resolved, '-c', 'http.followRedirects=false', *(['-c', 'http.version=HTTP/1.1'] if http11 == '1' else [])]


ACCOUNT_VALUE = plain(values.username)
CHECKOUT = plain(values.path)
REACHED_WITH = (plain(values.optional(values.path)), plain(values.optional(values.path)),
                plain(values.optional(values.path)), plain(values.flag))
PINS = every(pin)


def local(words, *checks):
    """`words` of the values after the checkout, run in the checkout with no prompt and no credential."""
    return Action(
        (ACCOUNT_VALUE, CHECKOUT, *checks),
        lambda tree, *given: [*environment(), 'git', *in_checkout(tree), *words(*given)],
        identity=USER, host_only=True, verify=checkout,
    )


def remote(words, *checks):
    """`words` run in the checkout against its origin, with the credentials, pins and HTTP version given, and never
    into a submodule, whose remote the checkout's own config names and no pin covers."""
    return Action(
        (ACCOUNT_VALUE, CHECKOUT, *REACHED_WITH, *checks, PINS),
        lambda tree, askpass, key, known, http11, *given: [
            *environment(askpass, key, known), 'git', *outbound(given[-1], http11), *NO_SUBMODULES, *in_checkout(tree),
            *words(*given[:-1]),
        ],
        identity=USER, host_only=True, verify=checkout_reached,
    )


def tracking(branch):
    return 'origin/' + branch


def refspec(branch):
    return f'+refs/heads/{branch}:refs/remotes/origin/{branch}'


BRANCH = plain(ref)
REF = plain(ref)
OBJECT_NAME = plain(object_name)
CHECKOUT_PATHS = every(values.relative_path)

ACTIONS = {
    'isInsideWorkTree': local(lambda: ['rev-parse', '--is-inside-work-tree']),
    'repositoryDirs': local(lambda: ['rev-parse', '--path-format=absolute', '--absolute-git-dir', '--git-common-dir']),
    'headCommit': local(lambda: ['rev-parse', 'HEAD']),
    'verifyHead': local(lambda: ['rev-parse', '--verify', 'HEAD']),
    'isShallow': local(lambda: ['rev-parse', '--is-shallow-repository']),
    'upstream': local(lambda: ['rev-parse', '--abbrev-ref', '@{upstream}']),
    'verifyCommit': local(lambda r: ['rev-parse', '--verify', '--quiet', '--end-of-options', r + '^{commit}'], REF),
    'verifyRemoteBranch': local(lambda b: ['rev-parse', '--verify', '--end-of-options', tracking(b)], BRANCH),
    'status': local(lambda: ['status', '--porcelain']),
    'configValue': local(lambda key: ['config', '--get', key], plain(config_key)),
    'originFetchSpecs': local(lambda: ['config', '--get-all', 'remote.origin.fetch']),
    'markConnecting': local(lambda since: ['config', CONNECTING_KEY, since], plain(values.count)),
    'clearConnecting': local(lambda: ['config', '--unset', CONNECTING_KEY]),
    'setBranchRemote': local(lambda b: ['config', f'branch.{b}.remote', 'origin'], BRANCH),
    'setBranchMerge': local(lambda b: ['config', f'branch.{b}.merge', 'refs/heads/' + b], BRANCH),
    'removeOrigin': local(lambda: ['remote', 'remove', 'origin']),
    'addOrigin': local(lambda url: ['remote', 'add', 'origin', url], plain(remote_url)),
    'setOriginUrl': local(lambda url: ['remote', 'set-url', 'origin', url], plain(remote_url)),
    'addOriginBranch': local(lambda b: ['remote', 'set-branches', '--add', 'origin', b], BRANCH),
    'originUrls': local(lambda: ['remote', 'get-url', '--all', 'origin']),
    'originPushUrls': local(lambda: ['remote', 'get-url', '--all', '--push', 'origin']),
    'currentBranch': local(lambda: ['branch', '--show-current']),
    'setUpstream': local(lambda b: ['branch', '--set-upstream-to=' + tracking(b), b], BRANCH),
    'pointHeadAt': local(lambda b: ['symbolic-ref', 'HEAD', 'refs/heads/' + b], BRANCH),
    'init': local(lambda: ['init']),
    'branchRefs': local(lambda: ['for-each-ref', REF_FORMAT, 'refs/heads/', 'refs/remotes/origin/']),
    'log': local(
        lambda limit, revision: ['log', '-n', limit, LOG_FORMAT, *([revision] if revision else [])],
        plain(values.count), plain(values.optional(ref)),
    ),
    'countAhead': local(lambda: ['rev-list', '--count', '@{upstream}..HEAD']),
    'countBehind': local(lambda: ['rev-list', '--count', 'HEAD..@{upstream}']),
    'resetHard': local(lambda r: ['reset', '--hard', r], REF),
    'resetKeep': local(lambda commit: ['reset', '--keep', commit], OBJECT_NAME),
    'resetQuiet': local(lambda commit: ['reset', '--quiet', commit], OBJECT_NAME),
    'unstage': local(lambda files: ['--literal-pathspecs', 'reset', '--quiet', '--', *files], CHECKOUT_PATHS),
    'clean': local(lambda: ['clean', '-fd']),
    'switchBranch': local(lambda b: ['checkout', '-B', b, tracking(b)], BRANCH),
    'writeTree': local(lambda: ['write-tree']),
    'keepBackup': local(lambda commit: ['update-ref', BACKUP_REF, commit], OBJECT_NAME),
    'deleteHead': local(lambda: ['update-ref', '-d', 'HEAD']),
    'readTree': local(lambda tree: ['read-tree', tree], OBJECT_NAME),
    'merge': local(
        lambda b, name, email: ['-c', 'user.name=' + name, '-c', 'user.email=' + email, 'merge', tracking(b)],
        BRANCH, plain(identity), plain(identity),
    ),
    'mergeFastForward': local(lambda b: ['merge', '--ff-only', tracking(b)], BRANCH),
    'abortMerge': local(lambda: ['merge', '--abort']),
    'headIsAncestorOf': local(lambda b: ['merge-base', '--is-ancestor', 'HEAD', tracking(b)], BRANCH),
    'unmergedPaths': local(lambda: ['diff', '--name-only', '--diff-filter=U']),
    'stagedPaths': local(lambda: ['-c', 'core.quotepath=off', 'diff', '--cached', '--name-only']),
    'changedPaths': local(lambda: ['diff', '--name-only', '--no-renames', '-z', 'HEAD']),
    'incomingPaths': local(lambda b: ['diff', '--name-only', '--no-renames', '-z', 'HEAD', tracking(b)], BRANCH),
    'treePaths': local(lambda b: ['ls-tree', '-r', '--name-only', '-z', tracking(b)], BRANCH),
    'indexPaths': local(lambda: ['ls-files', '-z']),
    'untrackedPaths': local(lambda: ['ls-files', '--others', '--exclude-standard', '-z']),
    'trackedAmong': local(
        lambda files: ['-c', 'core.quotepath=off', '--literal-pathspecs', 'ls-files', '--', *files], CHECKOUT_PATHS,
    ),
    'addAll': local(lambda: ['add', '-A']),
    'commit': local(
        lambda name, email: ['-c', 'user.name=' + name, '-c', 'user.email=' + email, 'commit', '-m', SYNC_MESSAGE],
        plain(identity), plain(identity),
    ),
    'push': remote(lambda b: ['push', 'origin', 'HEAD:' + b], BRANCH),
    'originHeads': remote(lambda: ['ls-remote', '--heads', 'origin']),
    'originHead': remote(lambda b: ['ls-remote', '--heads', 'origin', 'refs/heads/' + b], BRANCH),
    'fetchTags': remote(lambda: ['fetch', '--tags', 'origin']),
    'fetchUnshallow': remote(lambda: ['fetch', '--unshallow', '--tags', 'origin']),
    'fetchShallow': remote(lambda r: ['fetch', '--depth=1', 'origin', r], REF),
    'deepen': remote(
        lambda count, b: ['fetch', '--deepen=' + count, 'origin', refspec(b)],
        plain(values.positive), BRANCH,
    ),
    'fetchOrigin': remote(lambda: ['fetch', 'origin']),
    'fetchBranch': remote(lambda b: ['fetch', 'origin', refspec(b)], BRANCH),
    'headsAt': Action(
        (ACCOUNT_VALUE, *REACHED_WITH, plain(remote_url), PINS),
        lambda askpass, key, known, http11, url, pins: [
            *environment(askpass, key, known), 'git', *outbound(pins, http11), 'ls-remote', '--heads', url,
        ],
        identity=USER, host_only=True, verify=home_reached,
    ),
}
