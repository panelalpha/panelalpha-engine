"""The scripts the `docker` area's host build containers run, built from the values core sends.

The project's own install and build commands are its shell, spliced in as they are once checked to be one line each;
everything around them is the broker's: provisioning as the account, the git-hook strip, node_modules reuse, the PHP
dependency steps and the report of an OOM kill. Each builder takes the container's working directory first.
"""

import hashlib
import re

from .. import values
from ..refused import Refused
from .shell import escapeshellarg

TRIMMED = ' \t\n\r\0\x0b'
OOM_REPORT = 'Out of memory: the kernel killed a process in the host build container'
INSTALLED_MARKER = 'node_modules installed, building'
PROVISIONED_PATH = '/tmp/corepack-bin:/tmp/corepack-npm/bin'
MANIFEST_BACKUP = '/tmp/pa-package.json'
LOCKFILES = ('package-lock.json', 'pnpm-lock.yaml', 'yarn.lock', 'bun.lock')
PROVISIONING = (
    ('npm install -g corepack', 'npm install -g --prefix /tmp/corepack-npm corepack'),
    ('corepack enable', 'mkdir -p /tmp/corepack-bin && corepack enable --install-directory /tmp/corepack-bin'),
)
LEADING_ASSIGNMENT = re.compile(r'''[A-Za-z_][A-Za-z0-9_]*=(?:'[^']*'|"[^"]*"|\S+)\s+''', re.ASCII)
AND = re.compile(r'\s*&&\s*', re.ASCII)
TOOLING = re.compile(r"(?:corepack\s|sh -c 'command -v corepack\s|npm\s+install\s+-g\s)", re.ASCII)
STRIP_GIT_HOOKS = (
    "timeout 30 {runner} -e 'const fs=require(\"fs\");const p=JSON.parse(fs.readFileSync(\"package.json\",\"utf8\"));"
    'if(!p.scripts)process.exit(0);'
    r'const re=/\b(?:husky|lefthook|simple-git-hooks|yorkie|pre-commit|core\.hooksPath)\b'
    r'|(?:^|[^a-z0-9])git[-_.]?hooks?\b/i;'
    r'const cut=s=>s.split(/\s*(?:&&|;|\n)\s*/).map(v=>v.trim()).filter(v=>v!==""&&!re.test(v)).join(" && ");'
    'let removed=false;for(const k of["preinstall","install","postinstall","prepare"]){const s=p.scripts[k];'
    'if(typeof s!=="string")continue;const rest=cut(s);if(rest===""){delete p.scripts[k];removed=true;continue;}'
    'if(rest!==s.trim()){p.scripts[k]=rest;removed=true;}}'
    "if(removed)fs.writeFileSync(\"package.json\",JSON.stringify(p));' || true"
)

INSTALLER_PLUGINS = ('composer/installers', 'drupal/core-composer-scaffold', 'drupal/core-recipe-unpack',
                     'drupal/core-project-message', 'symfony/runtime')
MERGE_PLUGIN = 'wikimedia/composer-merge-plugin'
RUNTIME_LOCK_FILE = '.pa-runtime-composer.lock'
DEFAULT_INSTALL = 'composer install --no-dev --no-interaction --no-scripts --no-plugins --optimize-autoloader'
COMPOSER_INSTALL = 'composer install --no-dev --no-interaction --no-scripts --no-plugins'
NO_PLUGINS = re.compile(r'\s*--no-plugins\b', re.ASCII)
MERGE_CARRIED_FLAGS = ('--no-dev', '--optimize-autoloader', '--ignore-platform-req=php')
JSON_FLAGS = 'JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION'
ALLOW_MERGE_PLUGIN = (
    '$m = getenv("COMPOSER"); $r = json_decode((string) file_get_contents($m));'
    f' $r->config->{{"allow-plugins"}} = (object) (["{MERGE_PLUGIN}" => true]'
    ' + (array) $r->config->{"allow-plugins"});'
    f' file_put_contents($m, json_encode($r, {JSON_FLAGS}));'
)
RESTORE_ALLOW_PLUGINS = (
    '$m = getenv("COMPOSER"); $p = json_decode((string) file_get_contents("composer.json"));'
    ' $r = json_decode((string) file_get_contents($m)); if (!is_object($r)) { exit(0); }'
    ' if (!isset($r->config) || !is_object($r->config)) { $r->config = new stdClass(); }'
    ' if (is_object($p) && isset($p->config) && is_object($p->config)'
    ' && property_exists($p->config, "allow-plugins")) {'
    ' $r->config->{"allow-plugins"} = $p->config->{"allow-plugins"}; } else { unset($r->config->{"allow-plugins"}); }'
    f' file_put_contents($m, json_encode($r, {JSON_FLAGS}));'
)
LOCK_CONTRADICTION_NOTE = (
    'echo "[panelalpha] this project\'s composer.lock pins a PHP its own packages reject, so the locked set is '
    'installed as-is; php is the one requirement not enforced for it" >&2'
)
PHP_MINOR = re.compile(r'[0-9]+\.[0-9]+')
CLASSMAP_DIRECTORY = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_./-]*')


def command(value):
    """A project's own install or build command: one line, never an option."""
    return values.operand(value)


php_minor = values.optional(values.matching(PHP_MINOR, 'PHP minor'))


def classmap_directory(value):
    """An autoload classmap directory relative to the application, as core picks them out of its composer.json."""
    parts = value.split('/')
    if not CLASSMAP_DIRECTORY.fullmatch(value) or '.' in parts[-1] or {'.', '..', ''} & set(parts):
        values.refuse('classmap directory', value)
    return value


def trimmed(text):
    return text.strip(TRIMMED)


def reporting_oom(script):
    """`script`, saying OOM_REPORT on the way out when it failed on an OOM kill, which otherwise leaves no text when
    the victim is not the shell's own child."""
    return ('trap \'rc=$?; if [ "$rc" -ne 0 ] && grep -qs "^oom_kill [1-9]" /sys/fs/cgroup/memory.events; '
            f'then echo "{OOM_REPORT}" >&2; fi; exit "$rc"\' EXIT; ' + script)


def runnable(script):
    if script == '':
        raise Refused('a host build with nothing to run is not allowed')
    return reporting_oom(script)


def without_leading_assignments(command_text):
    """The command without its leading `KEY=value` words."""
    command_text = trimmed(command_text)
    while (match := LEADING_ASSIGNMENT.match(command_text)) is not None:
        command_text = trimmed(command_text[match.end():])
    return command_text


def split_tooling(install):
    """The install as its provisioning (`corepack enable`), which runs even on a cache hit, and the install itself,
    which keeps the leading `HUSKY=0 …` words."""
    whole = trimmed(install)
    body = without_leading_assignments(whole)
    assignments = whole[:len(whole) - len(body)]
    segments = AND.split(body)
    if segments == ['']:
        return '', ''
    prepare = []
    while segments and TOOLING.match(segments[0]):
        prepare.append(segments.pop(0))
    rest = ' && '.join(segments)
    return ' && '.join(prepare), '' if rest == '' else assignments + rest


def provisioning(install):
    """The provisioning run as the account, which cannot write npm's global prefix or /usr/local/bin."""
    prepare, _ = split_tooling(install)
    for needle, replacement in PROVISIONING:
        prepare = prepare.replace(needle, replacement)
    return prepare


def install_key(install):
    """Hex, so the script needs no quoting for it."""
    return hashlib.sha256(install.encode('utf-8', 'surrogateescape')).hexdigest()[:16]


def strip_git_hooks_step(install, manifest):
    strip = STRIP_GIT_HOOKS.replace('{runner}', 'bun' if 'bun ' in install else 'node', 1)
    return f'if [ -f {manifest} ]; then cp {manifest} {MANIFEST_BACKUP} && {{ {strip}; }}; fi'


def cached_install_step(install, directory):
    """The install, skipped while node_modules/.pa-lock matches a lockfile and .pa-install the install that wrote it;
    only an existing lockfile is copied, and only into a node_modules the install created."""
    key = install_key(install)
    modules = f'{directory}/node_modules'
    matches = ' || '.join(f'cmp -s {directory}/{lockfile} {modules}/.pa-lock' for lockfile in LOCKFILES)
    return (f'if [ -f {modules}/.pa-lock ] && grep -qsx {key} {modules}/.pa-install && {{ {matches}; }}; '
            'then echo "node_modules cache hit"; '
            f'else {install} && {{ for f in {" ".join(LOCKFILES)}; do '
            f'if [ -f "{directory}/$f" ] && [ -d {modules} ]; then cp "{directory}/$f" {modules}/.pa-lock; break; fi; '
            f'done; if [ -d {modules} ]; then echo {key} > {modules}/.pa-install; fi; true; }}; fi')


def install_step(install, directory):
    """The install against a manifest stripped of the git-hook scripts it cannot run, with the checkout's own manifest
    back afterwards whatever the install did, and the install's own exit code the step's."""
    manifest = f'{directory}/package.json'
    restoring = ('{ pa_install_status=0; ' + cached_install_step(install, directory) + ' || pa_install_status=$?; '
                 f'if [ -f {MANIFEST_BACKUP} ]; then mv {MANIFEST_BACKUP} {manifest}; fi; '
                 'if [ "$pa_install_status" -ne 0 ]; then exit $pa_install_status; fi; }')
    return strip_git_hooks_step(install, manifest) + ' && ' + restoring


def node_build(directory, install, build):
    """A Node project's install, reusing node_modules, then its build, in the application's `directory`."""
    if trimmed(install) == '' and trimmed(build) == '':
        return runnable('')
    build = trimmed(build)
    prepare = provisioning(install)
    _, install = split_tooling(install)
    parts = [f'export PATH={PROVISIONED_PATH}:$PATH']
    if prepare != '':
        parts.append(prepare)
    if install != '':
        parts.append(install_step(install, directory))
    if install != '' and build != '':
        parts.append(f'echo "{INSTALLED_MARKER}"')
    if build != '':
        parts.append(build)
    return runnable(' && '.join(parts))


def plain_build(directory, install, build):
    """The install and the build in a recipe's own image, the install's provisioning run as the account."""
    prepare = provisioning(install)
    _, install = split_tooling(install)
    parts = [f'export PATH={PROVISIONED_PATH}:$PATH', prepare] if prepare != '' else []
    parts += [part for part in (trimmed(install), trimmed(build)) if part != '']
    return runnable(' && '.join(parts))


def platform_pin(minor):
    return f'composer config --no-plugins platform.php {minor}.99' if minor != '' else ''


def classmap_step(directories):
    quoted = list(dict.fromkeys(escapeshellarg(directory) for (directory,) in directories))
    if not quoted:
        return ''
    return (f'for d in {" ".join(quoted)}; do [ -e "$d" ] || {{ '
            'echo "[panelalpha] creating autoload classmap directory missing from the checkout: $d" >&2; '
            'mkdir -p "$d"; }; done')


def merge_steps(install):
    """The merge plugin allowed only once installed, then an update that merges its manifests, carrying over the
    install's dev mode, autoloader and php platform check."""
    flags = ['--minimal-changes', '--no-interaction', '--no-scripts', '--no-audit']
    flags += [flag for flag in MERGE_CARRIED_FLAGS if re.search(r'(?<!\S)' + re.escape(flag) + r'(?!\S)', install)]
    return [f'echo "[panelalpha] composer plugin allowed after the install: {MERGE_PLUGIN}" >&2',
            'php -r ' + escapeshellarg(ALLOW_MERGE_PLUGIN), 'composer update ' + ' '.join(flags)]


def dependency_steps(install, minor, contradicted, restricted, mirrored, merged, directories):
    steps = ['echo "[panelalpha] build: dependencies" >&2']
    if restricted:
        steps.append(f'echo "[panelalpha] composer plugins allowed: {", ".join(INSTALLER_PLUGINS)}; '
                     'any other plugin is installed but not run" >&2')
    steps += [step for step in (platform_pin(minor), classmap_step(directories)) if step != '']
    if contradicted:
        steps.append(LOCK_CONTRADICTION_NOTE)
        install += ' --ignore-platform-req=php'
    steps.append(install)
    if restricted and merged:
        steps += merge_steps(install)
    if mirrored:
        steps.append(f'[ -e composer.lock ] || cp {RUNTIME_LOCK_FILE} composer.lock')
    return steps


def php_build(directory, composer, minor, contradicted, restricted, mirrored, merged, directories, install, build):
    """A PHP project's dependency steps, then its asset steps, under `sh -e`: Composer pinned to the served PHP minor,
    plugins only under the runtime manifest's list, the merge plugin's update and the lock mirror when asked."""
    install = trimmed(install)
    if install == '' and composer:
        install = DEFAULT_INSTALL
    if install != '' and restricted:
        install = trimmed(NO_PLUGINS.sub('', install))
    steps = dependency_steps(install, minor, contradicted, restricted, mirrored, merged, directories) if install else []
    if trimmed(build) != '':
        steps.append('echo "[panelalpha] build: assets" >&2')
        if restricted:
            steps.append('php -r ' + escapeshellarg(RESTORE_ALLOW_PLUGINS))
        steps.append(trimmed(build))
    return runnable('\n'.join(steps))


def composer_install(directory, minor):
    """`composer install` with scripts and plugins off, pinned to the app's PHP minor; extensions stay ignored, as the
    Composer image does not carry the app's set."""
    if minor == '':
        return runnable(COMPOSER_INSTALL + ' --ignore-platform-reqs')
    return runnable(platform_pin(minor) + ' && ' + COMPOSER_INSTALL + " --ignore-platform-req='ext-*'")


RUST_LIBRARIES = 'target/.panelalpha-libs'
RUST_MISSING = RUST_LIBRARIES + '/.missing'
RUST_PROVIDED = RUST_LIBRARIES + '/.provided'
RUST_LDD = ("find ./target/release -maxdepth 1 -type f -perm -u+x ! -name '*.d' ! -name '*.so'"
            r' -exec ldd {} \; 2>/dev/null')
RUST_NOT_FOUND = "awk '$2 == \"=>\" && $3 == \"not\" {print $1}' | sort -u"
RUST_RESOLVED = "awk '$2 == \"=>\" && $3 ~ /^\\// {print $1}'"
RUST_LIBRARY_STEPS = {
    'check': (
        f'd={RUST_LIBRARIES}; rm -rf "$d"; command -v ldd >/dev/null 2>&1 || exit 0;'
        f' m=$({RUST_LDD} | {RUST_NOT_FOUND}); [ -z "$m" ] && exit 0;'
        f" mkdir -p \"$d\" && printf '%s\\n' $m > {RUST_MISSING} &&"
        f" {{ ldconfig -p 2>/dev/null | awk 'NR > 1 {{print $1}}'; {RUST_LDD} | {RUST_RESOLVED}; }}"
        f' | sort -u > {RUST_PROVIDED} && echo "PANELALPHA: the runtime image has no" $m'
    ),
    'bundle': (
        f"d={RUST_LIBRARIES}; {RUST_LDD} | awk '$2 == \"=>\" && $3 ~ /^\\// {{print $1, $3}}' | sort -u |"
        f' while read -r so path; do grep -qxF "$so" {RUST_PROVIDED} && continue;'
        ' cp -L "$path" "$d/$so" || exit 1; echo "PANELALPHA: bundling $so from the build image"; done'
    ),
    'verify': (
        f'd={RUST_LIBRARIES}; m=$(LD_LIBRARY_PATH="$PWD/$d" {RUST_LDD} | {RUST_NOT_FOUND});'
        f' rm -f {RUST_MISSING} {RUST_PROVIDED}; [ -z "$m" ] && exit 0;'
        ' echo "PANELALPHA: the Rust binary needs" $m "and neither the runtime nor the build image has it" >&2; exit 1'
    ),
}
rust_library_step = values.one_of(tuple(RUST_LIBRARY_STEPS), 'Rust library step')


def rust_libraries(directory, step):
    """One step of copying the shared libraries a Rust binary links and the slim runtime image lacks from the build
    image: `check` in the runtime image writes what is missing, `bundle` in the build image copies it beside cargo's
    output, `verify` in the runtime image fails naming anything still unresolved."""
    return runnable(RUST_LIBRARY_STEPS[step])
