"""The scripts the `docker` area's host builds run: the broker builds them from values, and each matches word for word
what the engine ran when it sent the script itself (host-build-cases.json, recorded from the engine's own builders)."""

import json
import os
import unittest

import support
from rootbroker.actions import Policy, hostbuildscripts, registry
from rootbroker.refused import Refused

CASES = os.path.join(support.HERE, 'host-build-cases.json')
PHP_FLAGS = ('composer', '', 'lock-contradicted', 'restricted-plugins', 'mirrored-lock', 'merged-manifests')


def php_steps(install='', build='', minor='8.3', flags=('composer', 'restricted-plugins'), directories=()):
    """phpBuild's values in the order core sends them: the flags, the minor among them, the classmap directories,
    then the manifest's own commands."""
    given = [word if word in flags else '' for word in PHP_FLAGS]
    given[1] = minor
    return [*given, str(len(directories)), *directories, install, build]


PHP_STEPS = php_steps()


def load():
    with open(CASES) as f:
        return json.load(f)


class HostBuildTest(support.Tree):
    def setUp(self):
        super().setUp()
        self.policy = Policy(self.roots, owners={os.getuid()}, host_root='', engine_owners={os.getuid()},
                             render=support.no_services)
        self.checkout = self.directory('homes', 'alice/project')

    def request(self, workdir='/app', image='node:22-bookworm-slim', steps=('npm ci', 'npm run build')):
        return ['0', '1001:1002', '3072m', 'panelalpha-build', '1', '/app', self.checkout, '0', workdir, '0', image,
                *steps]

    def container(self, action, *given):
        """The container the action would create: a host build's plan runs it on the host's daemon, and this is the
        one value its run is handed."""
        found = registry()[action]
        plan = found.plan(found.check(list(given)), self.policy, False)
        (spec,) = plan.native.args[1]
        return spec

    def refused(self, action, *given, why=None):
        with self.assertRaises(Refused) as caught:
            self.container(action, *given)
        if why:
            self.assertIn(why, str(caught.exception))


class ParityTest(HostBuildTest):
    def test_every_recorded_build_runs_the_script_the_engine_sent(self):
        for case in load():
            with self.subTest(case=case['name']):
                spec = self.container(case['action'], *self.request(case['workdir'], case['image'], case['values']))
                self.assertEqual((list(spec.entrypoint), list(spec.cmd)), (case['entrypoint'], case['cmd']))

    def test_the_cases_cover_every_host_build_and_both_shapes_of_each_value(self):
        actions = {case['action'] for case in load()}
        self.assertEqual(actions, {'docker.nodeBuild', 'docker.commandBuild', 'docker.siteBuild', 'docker.phpBuild',
                                   'docker.composerInstall', 'docker.rustLibraries'})
        php = [case['values'] for case in load() if case['action'] == 'docker.phpBuild']
        for at in range(6):
            with self.subTest(value=at):
                self.assertEqual(len({values[at] == '' for values in php}), 2)


class ScriptTest(HostBuildTest):
    def test_a_node_build_reads_its_directory_from_the_working_directory(self):
        script = self.container('docker.nodeBuild', *self.request('/app/web')).cmd[-1]
        self.assertIn('if [ -f /app/web/package.json ]; then cp /app/web/package.json /tmp/pa-package.json', script)
        self.assertNotIn(' /app/package.json', script)

    def test_every_script_reports_an_oom_kill_on_its_way_out(self):
        for action, steps in (('docker.nodeBuild', ('npm ci', '')), ('docker.commandBuild', ('', 'go build')),
                              ('docker.siteBuild', ('', 'hugo')), ('docker.phpBuild', PHP_STEPS),
                              ('docker.composerInstall', ('',)), ('docker.rustLibraries', ('check',))):
            with self.subTest(action=action):
                script = self.container(action, *self.request(steps=steps)).cmd[-1]
                self.assertTrue(script.startswith(hostbuildscripts.reporting_oom('')), script)

    def test_the_projects_commands_reach_the_script_as_they_are(self):
        build = "NODE_OPTIONS='--openssl-legacy-provider' npm run build && sh -c 'echo $HOME'"
        script = self.container('docker.nodeBuild', *self.request(steps=('npm ci', build))).cmd[-1]
        self.assertTrue(script.endswith(' && ' + build), script)


class RefusalTest(HostBuildTest):
    def test_a_command_with_a_line_break_or_nul_is_refused(self):
        for bad in ('npm ci\nrm -rf /', 'npm ci\rx', 'npm ci\x00x', '\n'):
            for action in ('docker.nodeBuild', 'docker.commandBuild', 'docker.siteBuild'):
                for steps in ((bad, 'npm run build'), ('npm ci', bad)):
                    with self.subTest(action=action, steps=steps):
                        self.refused(action, *self.request(steps=steps), why='is not allowed')
            with self.subTest(action='docker.phpBuild', bad=bad):
                self.refused('docker.phpBuild', *self.request(steps=php_steps(install=bad)))
                self.refused('docker.phpBuild', *self.request(steps=php_steps(build=bad)))

    def test_a_command_that_is_an_option_is_refused(self):
        for action in ('docker.nodeBuild', 'docker.commandBuild', 'docker.siteBuild'):
            with self.subTest(action=action):
                self.refused(action, *self.request(steps=('--privileged', 'npm run build')))
                self.refused(action, *self.request(steps=('npm ci', '-c true')))
        self.refused('docker.phpBuild', *self.request(steps=php_steps(install='-e')))

    def test_a_build_with_nothing_to_run_is_refused(self):
        for action in ('docker.nodeBuild', 'docker.commandBuild', 'docker.siteBuild'):
            with self.subTest(action=action):
                self.refused(action, *self.request(steps=('', '  ')), why='nothing to run')
        self.refused('docker.phpBuild', *self.request(steps=php_steps(flags=())), why='nothing to run')

    def test_a_whole_script_in_place_of_the_commands_is_refused(self):
        script = "trap 'echo' EXIT; npm ci && npm run build"
        for action in ('docker.nodeBuild', 'docker.commandBuild', 'docker.siteBuild'):
            with self.subTest(action=action):
                self.refused(action, *self.request(steps=(script,)), why='too few values')
        self.refused('docker.phpBuild', *self.request(steps=(script,)), why='flag')
        self.refused('docker.composerInstall', *self.request(steps=(script,)), why='PHP minor')
        self.refused('docker.rustLibraries', *self.request(steps=(script,)), why='Rust library step')

    def test_a_php_minor_is_two_numbers_or_nothing(self):
        for minor in ('8', '8.3.1', '-8.3', '8.3 ', '8.3\n', 'latest', '8.3 && id', '8.x'):
            with self.subTest(minor=minor):
                self.refused('docker.composerInstall', *self.request(steps=(minor,)), why='PHP minor')
                self.refused('docker.phpBuild', *self.request(steps=php_steps(minor=minor)), why='PHP minor')

    def test_a_php_flag_is_its_own_word_or_nothing(self):
        for at, word in ((0, 'composer'), (2, 'lock-contradicted'), (3, 'restricted-plugins'), (4, 'mirrored-lock'),
                         (5, 'merged-manifests')):
            for bad in ('1', 'yes', word + ' ', '-' + word, 'composer' if word != 'composer' else 'merged-manifests'):
                with self.subTest(flag=word, value=bad):
                    steps = list(PHP_STEPS)
                    steps[at] = bad
                    self.refused('docker.phpBuild', *self.request(steps=steps), why='flag')

    def test_a_classmap_directory_stays_a_plain_name_inside_the_application(self):
        for directory in ('../etc', '/etc', 'a/../b', 'a/./b', './a', 'a/', '', 'a//b', 'file.php', 'a/b.d', "it's",
                          'a b', '-a', 'a\nb', '$(id)', '`id`', 'a;b'):
            with self.subTest(directory=directory):
                self.refused('docker.phpBuild', *self.request(steps=php_steps(directories=(directory,))),
                             why='classmap directory')

    def test_a_rust_library_step_is_one_the_broker_knows(self):
        for step in ('', 'Check', 'check ', 'rm -rf /', '-check', 'check\n'):
            with self.subTest(step=step):
                self.refused('docker.rustLibraries', *self.request(steps=(step,)), why='Rust library step')

    def test_a_classmap_count_beyond_the_values_or_values_beyond_the_steps_are_refused(self):
        self.refused('docker.phpBuild', *self.request(steps=[*PHP_STEPS[:6], '2', 'legacy']), why='too few values')
        self.refused('docker.phpBuild', *self.request(steps=[*PHP_STEPS, 'extra']), why='too many')
        self.refused('docker.nodeBuild', *self.request(steps=('npm ci', 'npm run build', 'id')), why='too many')
        self.refused('docker.composerInstall', *self.request(steps=('8.3', 'id')), why='too many')

    def test_a_classmap_directory_is_quoted_once_however_often_it_is_named(self):
        steps = php_steps(directories=('legacy', 'components/ILIAS', 'legacy'))
        script = self.container('docker.phpBuild', *self.request(steps=steps)).cmd[-1]
        self.assertIn("for d in 'legacy' 'components/ILIAS'; do", script)


if __name__ == '__main__':
    unittest.main()
