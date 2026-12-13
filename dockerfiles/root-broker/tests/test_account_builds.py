"""What an `account-docker.build` may mount and how its container is made: the account's home and its own project cache,
the account image's CA bundle read-only, as the account, and nothing a request could add."""

import os
import unittest

import support
from rootbroker.actions import Policy, registry
from rootbroker.refused import Refused

CA = '/etc/ssl/certs/ca-certificates.crt'


def build_values(mounts, labels=(), environment=(), image='node:22', entrypoint=(), argv=('sh', '-c', 'npm ci'),
                 account='u'):
    given = [account, str(len(labels))]
    for name, value in labels:
        given += [name, value]
    given += ['2048m', str(len(mounts))]
    for mount in mounts:
        given += mount
    given += ['/app', str(len(environment))]
    for name, value in environment:
        given += [name, value]
    return [*given, image, str(len(entrypoint)), *entrypoint, *argv]


class AccountBuildTest(support.Tree):
    def setUp(self):
        super().setUp()
        self.policy = Policy(self.roots, accounts_db=self.accounts, owners={os.getuid()}, host_root='',
                             engine_owners={os.getuid()}, render=support.no_services)
        self.checkout = self.directory('homes', 'u/project')
        self.cache = self.directory('project-caches', 'u')

    def spec(self, *given):
        found = registry()['account-docker.build']
        plan = found.plan(found.check(list(given)), self.policy, False)
        (spec,) = plan.native.args[1]
        return spec

    def refused(self, *given, why=''):
        with self.assertRaises(Refused) as caught:
            self.spec(*given)
        self.assertIn(why, str(caught.exception))


class ContainerTest(AccountBuildTest):
    def test_a_build_runs_as_the_account_on_its_mounts_with_the_images_ca_bundle(self):
        modules = os.path.join(self.cache, 'node_modules')
        body = self.spec(*build_values([(self.checkout, '/app', 'rw'), (self.cache, '/var/cache/pa-js', 'ro'),
                                        (modules, '/app/node_modules', 'rw')])).body()
        self.assertEqual(body['User'], f'{support.UID}:{support.GID}')
        self.assertEqual(body['HostConfig']['Binds'], [
            f'{self.checkout}:/app:rw', f'{self.cache}:/var/cache/pa-js:ro', f'{modules}:/app/node_modules:rw',
            f'{CA}:{CA}:ro',
        ])

    def test_a_build_runs_the_command_it_is_given(self):
        script = "npm ci &&\n  echo \"$HOME\" 'done' ``"
        body = self.spec(*build_values([], entrypoint=('sh', '-e'), argv=('-c', script, '--privileged'))).body()
        self.assertEqual((list(body['Entrypoint']), body['Cmd']), (['sh', '-e'], ['-c', script, '--privileged']))
        self.assertNotIn('Entrypoint', self.spec(*build_values([])).body())

    def test_a_build_takes_its_accounts_network_and_runtime_never_one_of_its_own(self):
        host = self.spec(*build_values([(self.checkout, '/app', 'rw')])).body()['HostConfig']
        self.assertNotIn('NetworkMode', host)
        self.assertNotIn('Runtime', host)
        self.assertEqual((list(host['SecurityOpt']), list(host['CapDrop'])), (['no-new-privileges'], ['ALL']))

    def test_a_build_with_nothing_to_run_is_refused(self):
        self.refused(*build_values([], argv=()), why='nothing to run')


class MountTest(AccountBuildTest):
    def test_anything_in_the_accounts_home_its_own_cache_and_a_volume_of_its_daemon_is_mounted(self):
        for source in (self.checkout, self.path('homes', 'u', 'project', 'web'), self.path('homes', 'u', '.cache'),
                       self.cache, self.path('project-caches', 'u', 'npm'),
                       self.path('project-caches', 'u', 'a-cache-core-adds-later'),
                       self.path('project-caches', 'u', 'npm', 'x'), 'a-volume'):
            with self.subTest(source=source):
                self.assertIn(f'{source}:/x:rw', self.spec(*build_values([(source, '/x', 'rw')])).binds)

    def test_a_mount_from_anywhere_else_is_refused(self):
        sources = ['/', '/etc', '/home', '/var/run/docker.sock', '../etc', '', self.roots['homes'],
                   self.path('homes', 'v', 'project'), self.path('homes', 'u') + 'x',
                   self.path('homes', 'u', 'project', '..', '..', 'v'),
                   self.roots['project-caches'], self.path('project-caches', 'v'), self.path('project-caches', 'ux'),
                   self.path('project-caches', 'v', 'node_modules'), self.path('project-caches', 'u', '..', 'v'),
                   self.path('project-caches', 'u', 'npm:ro'), self.path('engine', 'users', 'u')]
        for source in sources:
            with self.subTest(source=source):
                self.refused(*build_values([(source, '/app', 'rw')]))

    def test_another_accounts_checkout_is_refused_whoever_asks(self):
        self.refused(*build_values([(self.checkout, '/app', 'rw')], account='v'))

    def test_a_mount_names_where_it_goes_and_how(self):
        for target, mode in (('app', 'rw'), ('/app:ro', 'rw'), ('/app/../etc', 'rw'), ('/app', 'rshared'), ('/app', '')):
            with self.subTest(target=target, mode=mode):
                self.refused(*build_values([(self.checkout, target, mode)]))

    def test_labels_and_lists_cannot_be_misread(self):
        given = build_values([(self.checkout, '/app', 'rw')])
        self.refused('u', '1', '--privileged', 'x', *given[2:])
        self.refused('u', '0', '--privileged', *given[3:])
        self.refused(*build_values([(self.checkout, '/app', 'rw')], image='--privileged'))


if __name__ == '__main__':
    unittest.main()
