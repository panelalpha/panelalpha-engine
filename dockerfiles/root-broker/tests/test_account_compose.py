import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import unittest

import support  # noqa: F401
from rootbroker import accountdaemon, accounts, client, protocol, sandbox
from rootbroker.actions import ROOTS, Policy, registry
from test_account_run import FakeDaemon

CLIENT = f'''#!{sys.executable}
import os, resource, socket, sys, time
def connected():
    conn = socket.socket(socket.AF_UNIX)
    conn.connect(os.environ['DOCKER_HOST'][len('unix://'):])
    return conn
def pinged(conn):
    conn.sendall(b'GET /_ping HTTP/1.1\\r\\nHost: docker\\r\\nConnection: close\\r\\n\\r\\n')
    reply = b''
    while chunk := conn.recv(65536):
        reply += chunk
    return reply.split(b'\\r\\n')[0].decode() + ' ' + reply.rsplit(b'\\r\\n', 1)[-1].decode()
if 'sleep' in sys.argv:
    with open(os.path.join(os.environ['HOME'], 'client.pid'), 'w') as f:
        f.write(str(os.getpid()))
    time.sleep(60)
if 'limits' in sys.argv:
    print(*(resource.getrlimit(kind) for kind in {tuple(kind for kind, _ in sandbox.LIMITS)}))
    print(open('/proc/self/oom_score_adj').read().strip())
    sys.exit(0)
while 'chatty' in sys.argv:
    print('line', flush=True)
    time.sleep(0.05)
if 'crowd' in sys.argv:
    crowd = [connected() for _ in range(3)]
    print('third closed', crowd[2].recv(1) == b'')
    for conn in crowd[:2]:
        print('daemon', pinged(conn))
    sys.exit(0)
reply = pinged(connected())
print('argv', ' '.join(sys.argv[1:]))
print('cwd', os.getcwd())
print('config', os.environ.get('DOCKER_CONFIG', '-'))
print('daemon', reply)
print('progress', file=sys.stderr)
sys.exit(7 if 'fail' in sys.argv else 0)
'''


class Compose(FakeDaemon):
    """The docker client against the account's daemon, with a fake client that pings what DOCKER_HOST names, and the
    sandbox's `settings` for the broker the test forks."""

    settings = {}

    def setUp(self):
        self.client_dir = tempfile.mkdtemp(prefix='broker-client-')
        self.client = os.path.join(self.client_dir, 'docker')
        with open(self.client, 'w') as f:
            f.write(CLIENT)
        os.chmod(self.client, 0o755)
        for name, value in {'CONFINED': False, 'RUN': sandbox.RUN, 'DOCKER': self.client, **self.settings}.items():
            self.addCleanup(setattr, sandbox, name, getattr(sandbox, name))
            setattr(sandbox, name, value)
        super().setUp()
        self.home = self.directory('homes', 'u')
        self.directory('homes', 'u/project')
        self.routes[('GET', '/_ping')] = (200, b'OK')

    def tearDown(self):
        super().tearDown()
        shutil.rmtree(self.client_dir, ignore_errors=True)

    def broker_policy(self):
        sandbox.RUN = os.path.join(self.base, 'run')
        os.makedirs(sandbox.RUN, exist_ok=True)
        return super().broker_policy()

    @property
    def project(self):
        return f'{self.home}/project'

    def stack(self, as_whom='', docker_config='', directory=None, env_files=(), files=None):
        directory = self.project if directory is None else directory
        files = (f'{self.project}/docker-compose.yml',) if files is None else files
        return [as_whom, docker_config, directory, str(len(env_files)), *env_files, str(len(files)), *files]

    def ask(self, action, *given, timeout=30):
        return self.pa_root(f'account-compose.{action}', 'u', *given, timeout=timeout)

    def compose(self, action, *given, timeout=30, **stack):
        return self.ask(action, *self.stack(**stack), *given, timeout=timeout)

    def stop(self, service, timeout=30, **stack):
        return self.compose('stop', service, timeout=timeout, **stack)


class ComposeTest(Compose):
    def test_the_client_talks_to_the_account_s_daemon_and_its_output_streams_back(self):
        result = self.compose('config', docker_config=f'{self.home}/.panelalpha-docker')

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.decode().splitlines(), [
            f'argv compose --project-directory {self.project} -f {self.project}/docker-compose.yml config --format json',
            f'cwd {self.project}',
            f'config {self.home}/.panelalpha-docker',
            'daemon HTTP/1.1 200 OK OK',
        ])
        self.assertEqual(result.stderr, b'progress\n')
        self.assertIn(('GET', '/_ping'), self.asked)

    def test_the_exit_code_is_the_client_s(self):
        self.assertEqual(self.stop('fail').returncode, 7)

    def test_a_client_standing_in_for_root_is_one_it_runs_too(self):
        self.assertEqual(self.stop('', as_whom='root').returncode, 0)
        self.assertEqual(self.stop('', as_whom='admin').returncode, protocol.EXIT_REFUSED)

    def test_a_railpack_build_runs_in_the_project_directory_with_the_argv_the_broker_builds(self):
        result = self.ask('buildPlan', f'{self.home}/.docker', self.project, 'ghcr.io/railwayapp/railpack-frontend:latest',
                          '1', 'type=registry,ref=panelalpha-cache-registry:5000/panelalpha-cache/a:b',
                          f'{self.home}/.panelalpha/plan.json', 'panelalpha-u-app:latest')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.decode().splitlines()[:3], [
            'argv buildx build --build-arg BUILDKIT_SYNTAX=ghcr.io/railwayapp/railpack-frontend:latest --cache-from '
            f'type=registry,ref=panelalpha-cache-registry:5000/panelalpha-cache/a:b -f {self.home}/.panelalpha/plan.json '
            '--output type=docker,name=panelalpha-u-app:latest .',
            f'cwd {self.project}',
            f'config {self.home}/.docker',
        ])

    def test_every_operation_the_engine_runs_has_its_own_argv(self):
        project, home = self.project, self.home
        file, override = f'{project}/docker-compose.yml', f'{home}/.panelalpha-next-generation.yml'
        stack = f'compose --project-directory {project} -f {file}'
        for action, given, words in (
            ('up', ['remove-orphans', '', ''], 'up -d --remove-orphans'),
            ('up', ['', '', 'no-build'], 'up -d --no-build'),
            ('up', ['remove-orphans', 'force-recreate', 'build'], 'up -d --remove-orphans --force-recreate --build'),
            ('recreate', ['web', 'worker'], 'up -d --no-build --no-deps --force-recreate web worker'),
            ('upBeside', [override, 'project-next', 'force-recreate', 'web'],
             f'-f {override} --project-name project-next up -d --no-deps --no-build --pull never --force-recreate web'),
            ('stop', [''], 'stop'),
            ('start', ['web'], 'start -- web'),
            ('restart', [''], 'restart'),
            ('down', ['', ''], 'down'),
            ('down', ['volumes', 'remove-orphans'], 'down -v --remove-orphans'),
            ('pull', ['', ], 'pull'),
            ('pull', ['missing', 'web', 'worker'], 'pull --policy missing web worker'),
            ('build', ['release'], 'build release'),
            ('runService', ['release'], 'run --rm -T release'),
            ('create', [], 'create'),
            ('logs', ['web', '200', '', '', ''], 'logs --tail=200 --no-color -- web'),
            ('logs', ['web', '10', 'follow', '10m', '2026-11-02 10:00'],
             'logs --tail=10 --no-color --follow --timestamps --no-log-prefix --since=10m --until=2026-11-02 10:00 -- web'),
            ('logTail', ['60'], 'logs --tail=60 --no-color --timestamps'),
            ('validate', [], 'config --quiet'),
            ('config', [], 'config --format json'),
            ('services', [], '--profile * config --services'),
        ):
            with self.subTest(action=action, given=given):
                result = self.compose(action, *given)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout.decode().splitlines()[0], f'argv {stack} {words}')

    def test_the_stack_s_env_files_and_compose_files_are_named_in_order(self):
        project = self.project
        result = self.compose('create', env_files=(f'{project}/.env.a', f'{project}/.env.b'),
                              files=(f'{project}/a.yml', f'{project}/b.yml'))
        self.assertEqual(result.stdout.decode().splitlines()[0], (
            f'argv compose --project-directory {project} --env-file {project}/.env.a --env-file {project}/.env.b '
            f'-f {project}/a.yml -f {project}/b.yml create'))

    def test_a_path_outside_the_account_s_home_is_refused(self):
        home, project = self.home, self.project
        for stack in (
            {'directory': '/etc'},
            {'directory': f'{home}/../v'},
            {'directory': 'project'},
            {'docker_config': '/root/.docker'},
            {'docker_config': f'{home}/../v/.docker'},
            {'env_files': ('/etc/environment',)},
            {'files': ('/etc/docker-compose.yml',)},
            {'files': (f'{project}/a.yml', f'{home}/../v/b.yml')},
            {'files': (f'{project}/a.yml\n',)},
            {'files': ()},
        ):
            with self.subTest(stack=stack):
                self.assertEqual(self.compose('config', **stack).returncode, protocol.EXIT_REFUSED)
        self.assertEqual(self.compose('upBeside', '/tmp/next.yml', 'project-next', '', 'web').returncode,
                         protocol.EXIT_REFUSED)
        self.assertEqual(self.ask('buildPlan', '', project, 'ghcr.io/railwayapp/railpack-frontend:latest', '0',
                                  '/tmp/plan.json', 'app:latest').returncode, protocol.EXIT_REFUSED)
        self.assertNotIn(('GET', '/_ping'), self.asked)

    def test_a_value_that_is_no_name_count_or_flag_the_engine_sends_is_refused(self):
        home, project = self.home, self.project
        frontend, plan = 'ghcr.io/railwayapp/railpack-frontend:latest', f'{home}/.panelalpha/plan.json'
        for action, given in (
            ('up', ['--remove-orphans', '', '']),
            ('up', ['', 'yes', '']),
            ('up', ['', '', '--build']),
            ('up', ['', '', 'pull']),
            ('up', ['', '', '', 'web']),
            ('recreate', []),
            ('recreate', ['-d']),
            ('recreate', ['web', '--privileged']),
            ('upBeside', [f'{home}/n.yml', '-p', '', 'web']),
            ('upBeside', [f'{home}/n.yml', 'Project', '', 'web']),
            ('upBeside', [f'{home}/n.yml', 'next', '', '--build']),
            ('stop', ['--timeout=0']),
            ('stop', ['web', 'worker']),
            ('start', ['web\nid']),
            ('restart', ['-t']),
            ('down', ['-v', '']),
            ('down', ['', '--rmi']),
            ('pull', ['', '--ignore-pull-failures']),
            ('pull', ['always', 'web']),
            ('build', ['--no-cache']),
            ('build', ['--build-arg=X=1']),
            ('runService', ['-v']),
            ('runService', ['web', 'sh', '-c', 'id']),
            ('runService', []),
            ('create', ['--force-recreate']),
            ('logs', ['-f', '200', '', '', '']),
            ('logs', ['web', '-1', '', '', '']),
            ('logs', ['web', 'all', '', '', '']),
            ('logs', ['web', '10', '-f', '', '']),
            ('logs', ['web', '10', '', '10m\n--follow', '']),
            ('logs', ['web', '10', '', '', 'x\ry']),
            ('logTail', ['10; id']),
            ('validate', ['--resolve-image-digests']),
            ('config', ['--format', 'yaml']),
            ('services', ['--profile']),
        ):
            with self.subTest(action=action, given=given):
                self.assertEqual(self.compose(action, *given).returncode, protocol.EXIT_REFUSED)
        for given in (
            ['', project, '--file', '0', plan, 'app:latest'],
            ['', project, frontend, '1', 'type=local,src=/', plan, 'app:latest'],
            ['', project, frontend, '1', 'type=registry,ref=-x', plan, 'app:latest'],
            ['', project, frontend, '0', plan, '--push'],
            ['', project, frontend, '0', plan, 'app:latest', '.'],
            ['root', project, frontend, '0', plan, 'app:latest'],
        ):
            with self.subTest(action='buildPlan', given=given):
                self.assertEqual(self.ask('buildPlan', *given).returncode, protocol.EXIT_REFUSED)
        self.assertNotIn(('GET', '/_ping'), self.asked)

    def test_a_client_command_from_the_caller_is_no_action(self):
        for name in ('run', 'exec', 'cp', 'ps', 'attach'):
            with self.subTest(name=name):
                result = self.ask(name, '', '', '', '0', 'compose', 'ps')
                self.assertEqual(result.returncode, protocol.EXIT_REFUSED, result.stderr)

    def test_the_client_runs_under_its_limits_and_is_the_first_the_oom_killer_ends(self):
        result = self.stop('limits')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.decode().splitlines(), [
            ' '.join(str((value, value)) for _, value in sandbox.LIMITS), str(sandbox.OOM_SCORE_ADJ),
        ])

    def test_a_caller_that_hangs_up_stops_the_client(self):
        with self.assertRaises(subprocess.TimeoutExpired):
            self.stop('sleep', timeout=2)

        pid = int(open(os.path.join(self.home, 'client.pid')).read())
        deadline = time.monotonic() + sandbox.STOP_SECONDS + 5
        while time.monotonic() < deadline and alive(pid):
            time.sleep(0.2)
        self.assertFalse(alive(pid), 'the client still runs')


class CasesTest(Compose):
    """Every request in account-compose-cases.json, as the engine's callers send it, plans to the client it pins."""

    def test_each_case_plans_to_the_client_it_pins(self):
        policy = Policy(dict(ROOTS), accounts_db=CaseAccounts())
        with open(os.path.join(support.HERE, 'account-compose-cases.json')) as f:
            cases = json.load(f)
        for case in cases:
            with self.subTest(case=case['name']):
                _, _, _, name, given = client.parse(case['broker'][1:])
                action = registry()[name]
                _, as_root, workdir, environment, argv = action.plan(action.check(given), policy).native.args[1]
                self.assertEqual({'argv': ['docker', *argv], 'environment': [list(pair) for pair in environment.items()],
                                  'workdir': workdir, 'root': as_root}, case['client'])
        self.assertEqual({action_name(case) for case in cases},
                         {name for name in registry() if name.startswith('account-compose.')})


class CaseAccounts:
    def by_name(self, name):
        return accounts.Account(name, 1001, 1001, f'/home/{name}', '/bin/sh')


def action_name(case):
    return client.parse(case['broker'][1:])[3]


class CrowdedRelayTest(Compose):
    """A relay that takes two of the client's connections at once."""

    settings = {'CONNECTIONS': 2}

    def test_a_connection_past_the_cap_is_closed_and_the_caller_told(self):
        result = self.stop('crowd')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout.decode().splitlines(), [
            'third closed True', 'daemon HTTP/1.1 200 OK OK', 'daemon HTTP/1.1 200 OK OK',
        ])
        self.assertEqual(result.stderr, b'docker compose for u opened more than 2 connections to its daemon at once; '
                                        b'the broker closed 1 of them\n')


class SilentDaemon(Compose):
    """An account daemon that queues connections and never takes or answers one: `backlog` sizes its queue, and
    `waiting` connections of the test's own wait in it."""

    backlog = 8
    waiting = 0

    def setUp(self):
        super().setUp()
        listener = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        self.addCleanup(listener.close)
        listener.bind(self.silent)
        listener.listen(self.backlog)
        for _ in range(self.waiting):
            conn = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            self.addCleanup(conn.close)
            conn.connect(self.silent)

    @property
    def silent(self):
        return os.path.join(self.scratch, 'silent.sock')

    def open_daemon(self, account, accounts_directory):
        return accountdaemon.Daemon(account.name, os.open(self.silent, os.O_PATH | os.O_CLOEXEC))


class DeadlineTest(SilentDaemon):
    """A request under a deadline of two seconds."""

    settings = {'DEADLINE_SECONDS': 2}

    def test_the_deadline_stops_the_client_and_says_so(self):
        started = time.monotonic()
        result = self.compose('up', '', '', '')
        self.assertLess(time.monotonic() - started, 2 + sandbox.STOP_SECONDS)
        self.assertEqual((result.returncode, result.stdout, result.stderr), (
            protocol.EXIT_UNAVAILABLE, b'', b'docker compose for u did not finish within 2s; the broker stopped it\n'))

    def test_a_client_that_keeps_writing_is_stopped_at_the_deadline_too(self):
        started = time.monotonic()
        result = self.stop('chatty')
        self.assertLess(time.monotonic() - started, 2 + sandbox.STOP_SECONDS)
        self.assertEqual((result.returncode, result.stderr), (
            protocol.EXIT_UNAVAILABLE, b'docker compose for u did not finish within 2s; the broker stopped it\n'))
        self.assertTrue(result.stdout.startswith(b'line\nline\n'), result.stdout)


class FullQueueTest(SilentDaemon):
    """A daemon whose queue is full."""

    backlog = 0
    waiting = 1

    def test_the_relay_hangs_up_on_the_client_at_once(self):
        result = self.stop('', timeout=10)
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertTrue(result.stderr.endswith(b'ConnectionResetError: [Errno 104] Connection reset by peer\n'),
                        result.stderr)


def alive(pid):
    try:
        os.kill(pid, 0)
    except ProcessLookupError:
        return False
    with open(f'/proc/{pid}/stat') as stat:
        return stat.read().split()[2] != 'Z'


if __name__ == '__main__':
    unittest.main()
