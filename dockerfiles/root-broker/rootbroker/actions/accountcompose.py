"""`docker compose` of an account's app stack and `docker buildx build` of its Railpack plan, one action per operation
the engine runs. The broker builds the client's argv from checked values and runs it against the account's own daemon,
outside its container (see sandbox)."""

import re
import socket
from dataclasses import dataclass

from .. import sandbox, values
from ..refused import Refused
from .accountdocker import asking
from .accountrun import absolute
from .sequence import flag, group, nothing, reads, rest, step

AS = {'': False, 'root': True}
BUILDS = {'': (), 'build': ('--build',), 'no-build': ('--no-build',)}
SERVICE = re.compile(r'[A-Za-z0-9_.][A-Za-z0-9_.-]*')
PROJECT_NAME = re.compile(r'[a-z0-9][a-z0-9_-]*')
CACHE_SOURCE = 'type=registry,ref='
IMAGE_OUTPUT = 'type=docker,name='

as_whom = values.one_of(AS, 'client identity')
build_mode = values.one_of(BUILDS, 'build mode')
service = values.matching(SERVICE, 'service')
project_name = values.matching(PROJECT_NAME, 'compose project name')


def single_line(value):
    if values.LINE_BREAK_OR_NUL.search(value):
        values.refuse('value', value)
    return value


def cache_source(value):
    """A registry cache the build imports: `type=registry,ref=<image>`."""
    if not value.startswith(CACHE_SOURCE):
        values.refuse('cache source', value)
    values.image(value[len(CACHE_SOURCE):])
    return value


@dataclass(frozen=True)
class Stack:
    """Who runs the client, its Docker config, and the stack's project directory, env files and compose files."""

    as_root: bool
    docker_config: str
    directory: str
    env_files: tuple
    files: tuple

    def paths(self):
        return (*((self.docker_config,) if self.docker_config else ()), self.directory, *self.env_files, *self.files)

    def environment(self):
        return {**({'DOCKER_CONFIG': self.docker_config} if self.docker_config else {}), 'PWD': self.directory}

    def argv(self):
        return [
            'compose', '--project-directory', self.directory,
            *(word for file in self.env_files for word in ('--env-file', file)),
            *(word for file in self.files for word in ('-f', file)),
        ]


def read_stack(given):
    as_root = AS[given.one(as_whom)]
    docker_config = given.one(values.optional(absolute))
    directory = given.one(absolute)
    env_files = tuple(file for file, in given.group(absolute))
    files = tuple(file for file, in given.group(absolute))
    if not files:
        raise Refused('compose runs with no compose file')
    return Stack(as_root, docker_config, directory, env_files, files)


stack = step(read_stack)


def in_home(account, path):
    home = account.home.rstrip('/')
    if path != home and not absolute(path).startswith(home + '/'):
        raise Refused(f"'{path}' is not in the home of {account.name}")
    return path


def connector(daemon):
    """A new connection to the daemon each call, through the socket the broker opened for it; one the daemon's full
    queue would hold back fails at once instead."""
    target = daemon.address
    if callable(target):
        return target

    def connect():
        conn = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        conn.setblocking(False)
        try:
            conn.connect(target)
        except OSError:
            conn.close()
            raise
        conn.setblocking(True)
        return conn

    return connect


def run(daemon, output, account, files, workdir, environment, argv):
    """The client as the account in the sandbox, against its own daemon.

    With `root`, the client stands in for root in the account, and keeps root's reach over the home's files. It shares
    the account container's network, which the daemon holds."""
    return sandbox.run(connector(daemon), account, workdir, environment, argv, output, files, daemon.network)


def described(words):
    """`run` under the words builder's own docstring, which is the action's line in ACTIONS.md."""
    def work(daemon, output, account, files, workdir, environment, argv):
        return run(daemon, output, account, files, workdir, environment, argv)

    work.__doc__ = words.__doc__
    return work


def compose(read, words, paths=lambda *given: ()):
    """An action on the stack: `docker compose <stack> <words(*values)>` in the stack's project directory, once every
    path it names is in the account's home."""
    def prepare(context, account, checked, *given):
        for path in (*checked.paths(), *paths(*given)):
            in_home(account, path)
        return account, checked.as_root, checked.directory, checked.environment(), [*checked.argv(), *words(*given)]

    return asking(reads(stack, read), described(words), prepare=prepare)


def up(remove_orphans, force_recreate, build):
    """`docker compose … up -d [--remove-orphans] [--force-recreate] [--build | --no-build]`."""
    return ['up', '-d', *(['--remove-orphans'] if remove_orphans else []), *(['--force-recreate'] if force_recreate else []),
            *BUILDS[build]]


def recreate(services):
    """`docker compose … up -d --no-build --no-deps --force-recreate <service>…`, one service at least."""
    if not services:
        raise Refused('recreate names no service')
    return ['up', '-d', '--no-build', '--no-deps', '--force-recreate', *services]


def up_beside(override, project, force_recreate, name):
    """`docker compose … -f <override> --project-name <project> up -d --no-deps --no-build --pull never
    [--force-recreate] <service>`: a second copy of the service beside the running one."""
    return ['-f', override, '--project-name', project, 'up', '-d', '--no-deps', '--no-build', '--pull', 'never',
            *(['--force-recreate'] if force_recreate else []), name]


def lifecycle(verb):
    def words(name):
        return [verb, *(['--', name] if name else [])]

    words.__doc__ = f'`docker compose … {verb} [-- <service>]`.'
    return words


def down(volumes, remove_orphans):
    """`docker compose … down [-v] [--remove-orphans]`."""
    return ['down', *(['-v'] if volumes else []), *(['--remove-orphans'] if remove_orphans else [])]


def pull(missing, services):
    """`docker compose … pull [--policy missing] [<service>…]`."""
    return ['pull', *(['--policy', 'missing'] if missing else []), *services]


def build(services):
    """`docker compose … build [<service>…]`."""
    return ['build', *services]


def run_service(name):
    """`docker compose … run --rm -T <service>`: the service's own command, once."""
    return ['run', '--rm', '-T', name]


def create():
    """`docker compose … create`: the stack's containers and volumes, nothing started."""
    return ['create']


def logs(name, tail, follow, since, until):
    """`docker compose … logs --tail=<n> --no-color [--follow --timestamps --no-log-prefix] [--since=…] [--until=…] --
    <service>`."""
    return [
        'logs', f'--tail={tail}', '--no-color', *(['--follow', '--timestamps', '--no-log-prefix'] if follow else []),
        *([f'--since={since}'] if since else []), *([f'--until={until}'] if until else []), '--', name,
    ]


def log_tail(tail):
    """`docker compose … logs --tail=<n> --no-color --timestamps` of every service."""
    return ['logs', f'--tail={tail}', '--no-color', '--timestamps']


def validate():
    """`docker compose … config --quiet`: whether compose reads the files, pulling nothing."""
    return ['config', '--quiet']


def config():
    """`docker compose … config --format json`."""
    return ['config', '--format', 'json']


def services():
    """`docker compose … --profile * config --services`: every service, of every profile."""
    return ['--profile', '*', 'config', '--services']


def build_plan(context, account, docker_config, directory, frontend, sources, plan, image):
    """The values of `buildPlan`, once its config, directory and plan are in the account's home."""
    for path in (*((docker_config,) if docker_config else ()), directory, plan):
        in_home(account, path)
    environment = {'PWD': directory, **({'DOCKER_CONFIG': docker_config} if docker_config else {})}
    argv = [
        'buildx', 'build', '--build-arg', f'BUILDKIT_SYNTAX={frontend}',
        *(word for source, in sources for word in ('--cache-from', source)),
        '-f', plan, '--output', f'{IMAGE_OUTPUT}{image}', '.',
    ]
    return account, False, directory, environment, argv


def buildx(daemon, output, account, files, workdir, environment, argv):
    """`docker buildx build --build-arg BUILDKIT_SYNTAX=<frontend> [--cache-from <cache>]… -f <plan> --output
    type=docker,name=<image> .` as the account in the sandbox, in the project directory."""
    return run(daemon, output, account, files, workdir, environment, argv)


read_build_plan = reads(
    values.optional(absolute), absolute, values.image, group(cache_source), absolute,
    values.image,
)

ACTIONS = {
    'up': compose(reads(flag('remove-orphans'), flag('force-recreate'), build_mode), up),
    'recreate': compose(rest(service), recreate),
    'upBeside': compose(reads(absolute, project_name, flag('force-recreate'), service), up_beside,
                        paths=lambda override, *given: (override,)),
    'stop': compose(values.optional(service), lifecycle('stop')),
    'start': compose(values.optional(service), lifecycle('start')),
    'restart': compose(values.optional(service), lifecycle('restart')),
    'down': compose(reads(flag('volumes'), flag('remove-orphans')), down),
    'pull': compose(reads(flag('missing'), rest(service)), pull),
    'build': compose(rest(service), build),
    'runService': compose(service, run_service),
    'create': compose(nothing, create),
    'logs': compose(reads(service, values.count, flag('follow'), values.optional(single_line),
                          values.optional(single_line)), logs),
    'logTail': compose(values.count, log_tail),
    'validate': compose(nothing, validate),
    'config': compose(nothing, config),
    'services': compose(nothing, services),
    'buildPlan': asking(read_build_plan, buildx, prepare=build_plan),
}
