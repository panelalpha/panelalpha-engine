"""The scripts the `docker` area's host build containers run, built from the values core sends.

The project's own install and build commands are its shell, spliced in as they are once checked to be one line each;
everything around them is the broker's: provisioning as the account, corepack and the environment core asks for by
name, the steps core names (a Go build, artisan publishes) and how a step may fail, the git-hook strip, node_modules
reuse, the lockfiles kept through an unfrozen install, the PHP dependency steps and the report of an OOM kill. Each
builder takes the container's working directory first.
"""

import hashlib
import re

from .. import values
from ..refused import Refused
from .shell import escapeshellarg

TRIMMED = ' \t\n\r\0\x0b'
OOM_REPORT = 'Out of memory: the kernel killed a process in the host build container'
SERVER_OOM_REPORT = ('Out of memory: the server ran out of memory and the kernel killed a process in the host build '
                     'container while it was below its own limit')
INSTALLED_MARKER = 'node_modules installed, building'
PROVISIONED_PATH = '/tmp/corepack-bin:/tmp/corepack-npm/bin'
MANIFEST_BACKUP = '/tmp/pa-package.json'
LOCKFILES = ('package-lock.json', 'pnpm-lock.yaml', 'yarn.lock', 'bun.lock')
COREPACK = ("sh -c 'command -v corepack >/dev/null 2>&1 || npm install -g --prefix /tmp/corepack-npm corepack'"
            ' && mkdir -p /tmp/corepack-bin && corepack enable --install-directory /tmp/corepack-bin')
COREPACK_ENABLED = 'enable'
COREPACK_SPEC = re.compile(r'pnpm@[0-9]+(?:\.[0-9]+){0,2}', re.ASCII)
CI_INSTALL_ENV = 'HUSKY=0 LEFTHOOK=0 CI=1 '
IGNORED_YARN_PATH = 'YARN_IGNORE_PATH=1 '
KEPT_LOCKFILES = 'package-lock.json npm-shrinkwrap.json pnpm-lock.yaml yarn.lock'
LEGACY_OPENSSL = ('{ case "$(node -v 2>/dev/null)" in v1[7-9].*|v[2-9][0-9].*) '
                  'export NODE_OPTIONS="${NODE_OPTIONS:+$NODE_OPTIONS }--openssl-legacy-provider";; esac; }')
LEADING_ASSIGNMENT = re.compile(r'''[A-Za-z_][A-Za-z0-9_]*=(?:'[^']*'|"[^"]*"|\S+)\s+''', re.ASCII)
AND = re.compile(r'\s*&&\s*', re.ASCII)
TOOLING = re.compile(r"(?:corepack\s|sh -c 'command -v corepack\s|npm\s+install\s+-g\s)", re.ASCII)
OWN_PROVISIONING = (
    ('npm install -g corepack', 'npm install -g --prefix /tmp/corepack-npm corepack'),
    ('corepack enable', 'mkdir -p /tmp/corepack-bin && corepack enable --install-directory /tmp/corepack-bin'),
)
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
ARTISAN_PUBLISHES = ('vendor:publish', 'filament:assets')
ARTISAN_WORD = re.compile(r'[A-Za-z0-9_=:./\\-]+', re.ASCII)
GO_OUTPUT = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]*', re.ASCII)
GO_DIRECTORY = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_.+@-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.+@-]*)*', re.ASCII)
GO_GIT = '{ command -v git >/dev/null 2>&1 || apk add --no-cache git >/dev/null 2>&1; } || true'
GO_CGO_MARKER = 'PANELALPHA: Go package needs cgo: '
VENV = 'python -m venv .venv'
PIP = '.venv/bin/pip install '
PYTHON_INSTALLS = {
    'requirements': PIP + '-r requirements.txt',
    'pipenv-sync': PIP + 'pipenv && .venv/bin/pipenv sync',
    'pipenv-deploy': PIP + 'pipenv && .venv/bin/pipenv install --deploy',
    'poetry': PIP + 'poetry && VIRTUAL_ENV="$PWD/.venv" .venv/bin/poetry install --no-root --no-interaction',
    'uv': (PIP + 'uv && UV_PYTHON_DOWNLOADS=never UV_PYTHON="$(command -v python)" VIRTUAL_ENV="$PWD/.venv"'
           ' .venv/bin/uv sync --frozen'),
    'project': PIP + '.',
    'venv': '',
}
UV_GROUP = re.compile(r'[A-Za-z0-9][A-Za-z0-9._-]*', re.ASCII)
RUST_PACKAGES = ('{ command -v c++ && command -v make && command -v pkg-config; } >/dev/null 2>&1'
                 ' || { apt-get update && apt-get install -y --no-install-recommends build-essential pkg-config'
                 ' libssl-dev ca-certificates && rm -rf /var/lib/apt/lists/*; } || true')
CARGO_LOCKED = 'cargo build --release --locked || cargo build --release'
GRADLE_WRAPPER = 'chmod +x ./gradlew && ./gradlew --no-daemon assemble'
JAVA_ARTIFACT = (
    '( first() { find . -name "$1" -not -path "./.git/*" -print -quit 2>/dev/null; };'
    ' if [ -e .panelalpha ] || [ -e panelalpha.yaml ] || [ -e panelalpha.md ]; then'
    ' echo "PANELALPHA: this repository describes its own deploy; not checking what the build produced"; exit 0; fi;'
    ' if [ -n "$(first "*.jar")" ]; then exit 0; fi;'
    ' war="$(first "*.war")";'
    ' if [ -n "$war" ]; then'
    ' echo "PANELALPHA: the build produced a WAR ($war) and no jar, and the Java strategy runs a jar'
    ' with java -jar. A WAR needs a servlet container: add a Dockerfile, or a source recipe that deploys it.";'
    ' else echo "PANELALPHA: the build produced no jar, so there is nothing to run with java -jar.'
    ' Add a Dockerfile, or a source recipe, that builds and serves this project."; fi;'
    ' exit 1 )'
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


def corepack(value):
    """'' for none, `enable` for corepack's shims, or the pnpm it prepares as well."""
    if value not in ('', COREPACK_ENABLED) and not COREPACK_SPEC.fullmatch(value):
        values.refuse('corepack', value)
    return value


def artisan_publish(value):
    """An artisan publish as core reads it from the project's composer.json: its command and allow-listed words."""
    words = value.split(' ')
    if words[0] not in ARTISAN_PUBLISHES or not all(ARTISAN_WORD.fullmatch(word) for word in words):
        values.refuse('artisan publish', value)
    return value


go_output = values.matching(GO_OUTPUT, 'Go output')


def go_package(value):
    """The Go package built: the module root or a directory below it."""
    if value != '.' and not (value.startswith('./') and GO_DIRECTORY.fullmatch(value[2:])):
        values.refuse('Go package', value)
    return value


go_directory = values.matching(GO_DIRECTORY, 'Go package directory')


def command_payload(given):
    return (given.one(command),)


def publish_payload(given):
    return (tuple(publish for (publish,) in given.group(artisan_publish)),)


def go_payload(given):
    return (given.one(go_output), given.one(go_package), given.flag('cgo'),
            tuple(directory for (directory,) in given.group(go_directory)))


def python_payload(given):
    install = given.one(values.one_of(tuple(PYTHON_INSTALLS), 'Python install'))
    group, all_groups, project = given.one(values.optional(uv_group)), given.flag('all-groups'), given.flag('project')
    if (install != 'uv' and (group or all_groups or project)) or (group and all_groups):
        raise Refused(f'a {install} install takes no uv group or project')
    return install, group, all_groups, project


uv_group = values.matching(UV_GROUP, 'uv group')


def nothing_more(given):
    return ()


PAYLOADS = {'command': command_payload, 'keep-lockfiles': command_payload, 'publish': publish_payload, 'go': go_payload,
            'python': python_payload, 'rust-packages': nothing_more, 'cargo-locked': nothing_more,
            'gradle-wrapper': nothing_more, 'java-artifact': nothing_more}


def build_steps(*kinds):
    """A list of steps, each its kind, `optional` or '', and what that kind takes: `command` the project's own
    line, `keep-lockfiles` an install of its own run keeping the checkout's lockfiles, `publish` the artisan
    publishes, `go` the output, the package, `cgo` or '' and the packages it was picked among, `python` what goes
    into the virtualenv and uv's group, `all-groups` and `project`; the Rust packages, the locked cargo build, the
    Gradle wrapper and the Java artifact check take nothing."""
    def take(given):
        count = int(given.one(values.count))
        if count > len(given.given) - given.at:
            raise Refused('too few values')
        return tuple(build_step(given, kinds) for _ in range(count))
    return take


def build_step(given, kinds):
    kind = given.one(values.one_of(kinds, 'build step'))
    return (kind, given.flag('optional'), *PAYLOADS[kind](given))


def trimmed(text):
    return text.strip(TRIMMED)


def reporting_oom(script):
    """`script`, saying on the way out that it failed on an OOM kill, which otherwise leaves no text when the victim is
    not the shell's own child. `oom_kill` counts a kill by any OOM killer, `oom` only the container reaching its own
    limit: a kill with no `oom` is the whole server running out, which picks the build first (its oom_score_adj is
    1000), and gets SERVER_OOM_REPORT, since raising the build's memory would not have helped."""
    return ('trap \'rc=$?; if [ "$rc" -ne 0 ] && grep -qs "^oom_kill [1-9]" /sys/fs/cgroup/memory.events; '
            'then if grep -qs "^oom [1-9]" /sys/fs/cgroup/memory.events; '
            f'then echo "{OOM_REPORT}" >&2; else echo "{SERVER_OOM_REPORT}" >&2; fi; fi; exit "$rc"\' EXIT; '
            + script)


def runnable(script):
    if script == '':
        raise Refused('a host build with nothing to run is not allowed')
    return reporting_oom(script)


def publishes(commands):
    """Each publish logged and allowed to fail on its own; backslashed words quoted, `--no-interaction` added."""
    lines = []
    for publish in commands:
        label = f"'[panelalpha] build: php artisan {publish}"
        words = [f"'{word}'" if '\\' in word else word for word in publish.split(' ')]
        if '--no-interaction' not in words and '-n' not in words:
            words.append('--no-interaction')
        lines += [f"echo {label}' >&2",
                  f"php artisan {' '.join(words)} || echo {label} failed (optional, continuing)' >&2"]
    return '; '.join(lines)


def go_build(output, package, cgo, ambiguous):
    """`go build` of `package` into `output`, with git for modules fetched from a VCS, failing when it built no
    program; naming the packages it picked among, and, when a build without cgo fails, the packages it needed cgo
    for, which the engine reads to compile again on its Debian image."""
    note = '' if not ambiguous else 'echo ' + escapeshellarg(
        f'PANELALPHA: several Go main packages ({", ".join(ambiguous)}); building {package}. '
        'Set the build command to choose another.') + ' && '
    build = f'go build -o {output} {package}'
    build = f'CGO_ENABLED=1 {build}' if cgo else f'{{ {build} || {{ {go_cgo_diagnosis(package)}; exit 1; }}; }}'
    return (f'{note}{GO_GIT} && {build}'
            f' && {{ [ -x {output} ] || {{ echo "PANELALPHA: no runnable Go program found"; exit 1; }}; }}')


def go_cgo_diagnosis(package):
    """With cgo off, the non-standard packages in the program's graph that have cgo files, at most five."""
    return ('[ "$(go env CGO_ENABLED)" != 0 ] || CGO_ENABLED=1 go list -e -deps'
            " -f '{{.ImportPath}} {{.Standard}} {{len .CgoFiles}}' " + package + ' 2>/dev/null'
            " | awk '$2 == \"false\" && $3 > 0 { print \"" + GO_CGO_MARKER + "\" $1 }' | head -n 5 >&2")


def python_install(install, group, all_groups, project):
    """The project's virtualenv and what goes into it; uv with the group a server runs, or every group."""
    if install == 'venv':
        return VENV
    options = ''
    if install == 'uv':
        options = (f' --group {group}' if group else ' --all-groups' if all_groups else '') + (
            '' if project else ' --no-install-project')
    return f'{VENV} && {PYTHON_INSTALLS[install]}{options}'


RENDERED = {'command': lambda run: run, 'keep-lockfiles': lambda run: keeping_lockfiles(run), 'publish': publishes,
            'go': go_build, 'python': python_install, 'rust-packages': lambda: RUST_PACKAGES,
            'cargo-locked': lambda: CARGO_LOCKED, 'gradle-wrapper': lambda: GRADLE_WRAPPER,
            'java-artifact': lambda: JAVA_ARTIFACT}


def rendered(step):
    kind, optional, *payload = step
    text = RENDERED[kind](*payload)
    return f'{{ {{ {text}; }} || true; }}' if optional else text


def joined(steps):
    """The steps one after another, each only when the one before it succeeded."""
    return trimmed(' && '.join(rendered(step) for step in steps))


def without_leading_assignments(command_text):
    """The command without its leading `KEY=value` words."""
    command_text = trimmed(command_text)
    while (match := LEADING_ASSIGNMENT.match(command_text)) is not None:
        command_text = trimmed(command_text[match.end():])
    return command_text


def split_tooling(install):
    """The project's own provisioning that leads its install (`corepack enable`, `npm install -g …`), which runs even
    on a cache hit, and the install itself, which keeps its leading `KEY=value` words."""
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
    for needle, replacement in OWN_PROVISIONING:
        prepare = [segment.replace(needle, replacement) for segment in prepare]
    return ' && '.join(prepare), '' if rest == '' else assignments + rest


def keeping_lockfiles(install):
    """The install in its own shell between a copy of the checkout's lockfiles and their return, so an unfrozen
    install leaves them as they were; the install's leading `KEY=value` words stay outside."""
    body = without_leading_assignments(install)
    if "'" in body:
        raise Refused('an install whose lockfiles are kept cannot hold a single quote')
    return (install[:len(install) - len(body)] + f"sh -c 'for f in {KEPT_LOCKFILES}; do if [ -f \"$f\" ]; then "
            f'cp "$f" "/tmp/pa-lock.$f"; fi; done; {body}; s=$?; for f in {KEPT_LOCKFILES}; do '
            f'if [ -f "/tmp/pa-lock.$f" ]; then cp "/tmp/pa-lock.$f" "$f"; fi; done; exit $s\'')


def js_install(install_steps, ci_env, ignore_yarn_path):
    """The install with the environment core asked for in front: CI and no git hooks, Yarn's own release ignored."""
    install = joined(install_steps)
    if install == '':
        if ci_env or ignore_yarn_path:
            raise Refused('an install option with no install')
        return ''
    return (CI_INSTALL_ENV if ci_env else '') + (IGNORED_YARN_PATH if ignore_yarn_path else '') + install


def provisioning(spec, install):
    """corepack's shims and the pnpm it prepares, then the install's own provisioning, installed as the account, which
    cannot write npm's global prefix or /usr/local/bin; and the install that follows."""
    own, install_rest = split_tooling(install)
    if spec == '':
        return own, install_rest
    if install == '':
        raise Refused('corepack with no install')
    prepare = COREPACK if spec == COREPACK_ENABLED else f'{COREPACK} && corepack prepare {spec} --activate'
    return ' && '.join(part for part in (prepare, own) if part != ''), install_rest


def legacy_build(build, legacy_openssl):
    """The build, on Node 17 and later with OpenSSL's legacy provider, which webpack 4's MD4 hashing needs."""
    if not legacy_openssl:
        return build
    if build == '':
        raise Refused('the legacy OpenSSL provider with no build')
    return LEGACY_OPENSSL + ' && ' + build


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


def node_build(directory, spec, ci_env, ignore_yarn_path, legacy_openssl, install_steps, build_steps):
    """A Node project's install, reusing node_modules, then its build, in the application's `directory`."""
    install = js_install(install_steps, ci_env, ignore_yarn_path)
    build = legacy_build(joined(build_steps), legacy_openssl)
    if install == '' and build == '':
        return runnable('')
    prepare, install = provisioning(spec, install)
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


def plain_build(directory, spec, ci_env, ignore_yarn_path, install_steps, build_steps):
    """The install and the build in a recipe's own image, corepack provisioned as the account."""
    prepare, install = provisioning(spec, js_install(install_steps, ci_env, ignore_yarn_path))
    parts = [f'export PATH={PROVISIONED_PATH}:$PATH', prepare] if prepare != '' else []
    parts += [part for part in (install, joined(build_steps)) if part != '']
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


def php_build(directory, composer, minor, contradicted, restricted, mirrored, merged, directories, install_steps,
              build_steps):
    """A PHP project's dependency steps, then its asset steps, under `sh -e`: Composer pinned to the served PHP minor,
    plugins only under the runtime manifest's list, the merge plugin's update and the lock mirror when asked."""
    install = joined(install_steps)
    build = joined(build_steps)
    if install == '' and composer:
        install = DEFAULT_INSTALL
    if install != '' and restricted:
        install = trimmed(NO_PLUGINS.sub('', install))
    steps = dependency_steps(install, minor, contradicted, restricted, mirrored, merged, directories) if install else []
    if build != '':
        steps.append('echo "[panelalpha] build: assets" >&2')
        if restricted:
            steps.append('php -r ' + escapeshellarg(RESTORE_ALLOW_PLUGINS))
        steps.append(build)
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
