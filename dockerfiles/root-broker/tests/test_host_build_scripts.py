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
    then the steps of the manifest's own commands."""
    given = [word if word in flags else '' for word in PHP_FLAGS]
    given[1] = minor
    return [*given, str(len(directories)), *directories, *support.build_steps(install), *support.build_steps(build)]


PHP_STEPS = php_steps()
PLAIN_BUILDS = ('docker.commandBuild', 'docker.siteBuild')
JS_BUILDS = ('docker.nodeBuild', *PLAIN_BUILDS)


def js_values(action, install='', build=''):
    """The values of a Node, command-runtime or site build of the project's own install and build."""
    return (support.node_values if action == 'docker.nodeBuild' else support.plain_values)(install, build)


def steps(*given):
    """A list of steps of any kind, each given as its values."""
    return [str(len(given)), *(value for step in given for value in step)]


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
        script = self.container('docker.nodeBuild', *self.request('/app/web', steps=js_values(
            'docker.nodeBuild', 'npm ci', 'npm run build'))).cmd[-1]
        self.assertIn('if [ -f /app/web/package.json ]; then cp /app/web/package.json /tmp/pa-package.json', script)
        self.assertNotIn(' /app/package.json', script)

    def test_every_script_reports_an_oom_kill_on_its_way_out(self):
        for action, given in (('docker.nodeBuild', js_values('docker.nodeBuild', 'npm ci')),
                              ('docker.commandBuild', js_values('docker.commandBuild', '', 'go build')),
                              ('docker.siteBuild', js_values('docker.siteBuild', '', 'hugo')),
                              ('docker.phpBuild', PHP_STEPS),
                              ('docker.composerInstall', ('',)), ('docker.rustLibraries', ('check',))):
            with self.subTest(action=action):
                script = self.container(action, *self.request(steps=given)).cmd[-1]
                self.assertTrue(script.startswith(hostbuildscripts.reporting_oom('')), script)

    def test_the_projects_commands_reach_the_script_as_they_are(self):
        build = "NODE_OPTIONS='--openssl-legacy-provider' npm run build && sh -c 'echo $HOME'"
        for action in JS_BUILDS:
            with self.subTest(action=action):
                script = self.container(action, *self.request(steps=js_values(action, 'npm ci', build))).cmd[-1]
                self.assertTrue(script.endswith(' && ' + build), script)

    def test_a_projects_own_corepack_line_runs_as_written(self):
        """Only core's `corepack` value provisions corepack; a line of the project's own is never rewritten."""
        own = 'corepack enable && corepack prepare pnpm@9 --activate && pnpm install'
        script = self.container('docker.nodeBuild', *self.request(steps=js_values('docker.nodeBuild', own))).cmd[-1]
        self.assertIn('else ' + own + ' && {', script)
        self.assertNotIn('--install-directory', script)

    def test_the_options_core_names_are_the_ones_the_script_carries(self):
        given = ['pnpm@9.15.0', 'ci-install-env', '', 'keep-lockfiles', 'legacy-openssl',
                 *support.build_steps('pnpm install --no-frozen-lockfile'), *support.build_steps('pnpm run build')]
        script = self.container('docker.nodeBuild', *self.request(steps=given)).cmd[-1]
        self.assertIn('corepack enable --install-directory /tmp/corepack-bin && corepack prepare pnpm@9.15.0 --activate'
                      ' && if [ -f /app/package.json ]', script)
        self.assertIn("else HUSKY=0 LEFTHOOK=0 CI=1 sh -c 'for f in ", script)
        self.assertIn('pnpm install --no-frozen-lockfile; s=$?;', script)
        self.assertTrue(script.endswith(f' && {hostbuildscripts.LEGACY_OPENSSL} && pnpm run build'), script)

    def test_a_go_step_and_a_publish_step_are_written_by_the_broker(self):
        go = steps(('go', '', 'app', './cmd/api', 'cgo', '2', 'cmd/api', 'cmd/worker'))
        script = self.container('docker.commandBuild', *self.request(steps=['', '', '', '0', *go])).cmd[-1]
        self.assertIn("echo 'PANELALPHA: several Go main packages (cmd/api, cmd/worker); building ./cmd/api.", script)
        self.assertIn('CGO_ENABLED=1 go build -o app ./cmd/api && { [ -x app ] ||', script)
        publish = steps(('publish', 'optional', '1', 'vendor:publish --provider=Vendor\\Assets'))
        given = [*php_steps()[:7], '0', *publish]
        script = self.container('docker.phpBuild', *self.request(steps=given)).cmd[-1]
        self.assertIn("{ { echo '[panelalpha] build: php artisan vendor:publish --provider=Vendor\\Assets' >&2; "
                      "php artisan vendor:publish '--provider=Vendor\\Assets' --no-interaction || echo", script)
        self.assertTrue(script.endswith("failed (optional, continuing)' >&2; } || true; }"), script)


class RefusalTest(HostBuildTest):
    def test_a_command_with_a_line_break_or_nul_is_refused(self):
        for bad in ('npm ci\nrm -rf /', 'npm ci\rx', 'npm ci\x00x', '\n'):
            for action in JS_BUILDS:
                for commands in ((bad, 'npm run build'), ('npm ci', bad)):
                    with self.subTest(action=action, commands=commands):
                        self.refused(action, *self.request(steps=js_values(action, *commands)), why='is not allowed')
            with self.subTest(action='docker.phpBuild', bad=bad):
                self.refused('docker.phpBuild', *self.request(steps=php_steps(install=bad)))
                self.refused('docker.phpBuild', *self.request(steps=php_steps(build=bad)))

    def test_a_command_that_is_an_option_is_refused(self):
        for action in JS_BUILDS:
            with self.subTest(action=action):
                self.refused(action, *self.request(steps=js_values(action, '--privileged', 'npm run build')))
                self.refused(action, *self.request(steps=js_values(action, 'npm ci', '-c true')))
        self.refused('docker.phpBuild', *self.request(steps=php_steps(install='-e')))

    def test_a_build_with_nothing_to_run_is_refused(self):
        for action in JS_BUILDS:
            with self.subTest(action=action):
                self.refused(action, *self.request(steps=js_values(action, '', '  ')), why='nothing to run')
        self.refused('docker.phpBuild', *self.request(steps=php_steps(flags=())), why='nothing to run')

    def test_a_whole_script_in_place_of_the_commands_is_refused(self):
        script = "trap 'echo' EXIT; npm ci && npm run build"
        for action in JS_BUILDS:
            with self.subTest(action=action):
                self.refused(action, *self.request(steps=(script,)), why='corepack')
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
        self.refused('docker.nodeBuild', *self.request(steps=[*js_values('docker.nodeBuild', 'npm ci', 'npm run build'),
                                                              'id']), why='too many')
        self.refused('docker.composerInstall', *self.request(steps=('8.3', 'id')), why='too many')

    def test_a_classmap_directory_is_quoted_once_however_often_it_is_named(self):
        steps = php_steps(directories=('legacy', 'components/ILIAS', 'legacy'))
        script = self.container('docker.phpBuild', *self.request(steps=steps)).cmd[-1]
        self.assertIn("for d in 'legacy' 'components/ILIAS'; do", script)


class OptionRefusalTest(HostBuildTest):
    """The options and steps core names are read as the words it sends and nothing else."""

    INSTALL = support.build_steps('npm ci')
    BUILD = support.build_steps('npm run build')

    def node(self, corepack='', ci='', yarn='', keep='', legacy='', install=INSTALL, build=BUILD):
        return self.request(steps=[corepack, ci, yarn, keep, legacy, *install, *build])

    def test_corepack_is_off_shims_or_a_pnpm_release(self):
        for spec in ('', 'enable', 'pnpm@9', 'pnpm@9.15', 'pnpm@10.20.0'):
            with self.subTest(spec=spec):
                self.container('docker.nodeBuild', *self.node(corepack=spec))
        for spec in ('pnpm', 'pnpm@latest', 'yarn@4.5.0', 'npm@10', 'pnpm@9.15.0.1', '-enable', 'enable ', 'Enable',
                     'pnpm@9 && id', 'pnpm@9\n', 'pnpm@9;id', '$(id)'):
            with self.subTest(spec=spec):
                self.refused('docker.nodeBuild', *self.node(corepack=spec), why='corepack')
                self.refused('docker.siteBuild', *self.request(steps=[spec, '', '', *self.INSTALL, *self.BUILD]),
                             why='corepack')

    def test_each_flag_is_its_own_word_or_nothing(self):
        for at, word in ((1, 'ci-install-env'), (2, 'ignore-yarn-path'), (3, 'keep-lockfiles'), (4, 'legacy-openssl')):
            for bad in ('1', 'yes', 'true', word + ' ', '-' + word, 'ci-install-env' if at != 1 else 'keep-lockfiles'):
                with self.subTest(flag=word, value=bad):
                    given = ['', '', '', '', '', *self.INSTALL, *self.BUILD]
                    given[at] = bad
                    self.refused('docker.nodeBuild', *self.request(steps=given), why='flag')

    def test_only_a_node_build_keeps_lockfiles_or_turns_on_legacy_openssl(self):
        for action in PLAIN_BUILDS:
            with self.subTest(action=action):
                kept = ['', '', '', 'keep-lockfiles', '', *self.INSTALL, *self.BUILD]
                self.refused(action, *self.request(steps=kept))

    def test_an_option_with_nothing_to_apply_it_to_is_refused(self):
        self.refused('docker.nodeBuild', *self.node(corepack='enable', install=['0']), why='corepack with no install')
        for option in ({'ci': 'ci-install-env'}, {'yarn': 'ignore-yarn-path'}, {'keep': 'keep-lockfiles'}):
            with self.subTest(option=option):
                self.refused('docker.nodeBuild', *self.node(install=['0'], **option), why='option with no install')
        self.refused('docker.nodeBuild', *self.node(legacy='legacy-openssl', build=['0']), why='with no build')

    def test_kept_lockfiles_never_take_a_quote_into_their_shell(self):
        quoted = support.build_steps("npm install --registry='https://x'")
        self.refused('docker.nodeBuild', *self.node(keep='keep-lockfiles', install=quoted), why='single quote')
        own = support.build_steps("A='x y' npm install")
        script = self.container('docker.nodeBuild', *self.node(keep='keep-lockfiles', install=own)).cmd[-1]
        self.assertIn("else A='x y' sh -c 'for f in ", script)

    def test_a_step_is_one_of_the_kinds_its_build_takes(self):
        go = ('go', '', 'app', '.', '', '0')
        publish = ('publish', '', '1', 'vendor:publish --tag=x')
        for action, kind in (('docker.nodeBuild', go), ('docker.nodeBuild', publish), ('docker.siteBuild', go),
                             ('docker.commandBuild', publish)):
            with self.subTest(action=action, kind=kind[0]):
                prefix = ['', '', '', '', ''] if action == 'docker.nodeBuild' else ['', '', '']
                self.refused(action, *self.request(steps=[*prefix, '0', *steps(kind)]), why='build step')
        for kind in ('run', 'shell', 'script', 'Command', 'command ', '-command', ''):
            with self.subTest(kind=kind):
                self.refused('docker.nodeBuild', *self.node(build=steps((kind, '', 'npm run build'))), why='build step')
        self.refused('docker.commandBuild', *self.request(steps=['', '', '', '0', *steps(go)[:-1]]), why='too few')
        self.refused('docker.phpBuild', *self.request(steps=[*PHP_STEPS[:7], *steps(go)]), why='build step')
        self.refused('docker.phpBuild', *self.request(steps=[*PHP_STEPS[:7], *steps(publish), '0']), why='build step')

    def test_a_step_is_optional_or_not_and_its_count_covers_its_values(self):
        for bad in ('1', 'yes', 'optional ', '-optional'):
            with self.subTest(optional=bad):
                self.refused('docker.nodeBuild', *self.node(build=steps(('command', bad, 'npm run build'))), why='flag')
        self.refused('docker.nodeBuild', *self.node(build=['3', 'command', '', 'npm run build']), why='too few')
        self.refused('docker.nodeBuild', *self.node(build=['-1']), why='count')

    def test_an_artisan_publish_is_a_publish_command_of_allow_listed_words(self):
        for publish in ('vendor:publish --tag=x', 'filament:assets', 'vendor:publish --provider=Vendor\\Pkg -n'):
            with self.subTest(publish=publish):
                self.container('docker.phpBuild', *self.request(steps=[*PHP_STEPS[:7], '0', *steps(
                    ('publish', 'optional', '1', publish))]))
        for publish in ('migrate --force', 'vendor:publish --tag=x; id', "vendor:publish --tag='x'",
                        'vendor:publish --tag=$(id)', 'vendor:publish  --tag=x', ' vendor:publish', 'vendor:publish ',
                        '-n', '', 'vendor:publish --tag=x\nid', 'vendor:publish --tag=x && id', 'tinker'):
            with self.subTest(publish=publish):
                self.refused('docker.phpBuild', *self.request(steps=[*PHP_STEPS[:7], '0', *steps(
                    ('publish', '', '1', publish))]), why='artisan publish')

    def test_a_go_build_names_its_output_and_a_package_below_the_module(self):
        def go(output='app', package='.', cgo='', ambiguous=()):
            return self.request(steps=['', '', '', '0', *steps(('go', '', output, package, cgo, str(len(ambiguous)),
                                                                *ambiguous))])
        for package in ('.', './cmd/api', './cmd/my-app_v2', './internal/x.y'):
            with self.subTest(package=package):
                self.container('docker.commandBuild', *go(package=package))
        for output in ('', '../app', '/tmp/app', '-o', 'a b', 'app;id', '.app'):
            with self.subTest(output=output):
                self.refused('docker.commandBuild', *go(output=output), why='Go output')
        for package in ('', './', './../etc', '/etc', 'cmd/api', './cmd/api;id', './-x', './a b', '..', './cmd//api',
                        './cmd/.hidden', '$(id)', './cmd/api\n'):
            with self.subTest(package=package):
                self.refused('docker.commandBuild', *go(package=package), why='Go package')
        for directory in ('', '../x', '-x', 'a b', "it's", 'cmd/../x', '/cmd'):
            with self.subTest(directory=directory):
                self.refused('docker.commandBuild', *go(ambiguous=(directory,)), why='Go package directory')
        self.refused('docker.commandBuild', *go(cgo='yes'), why='flag')


    def test_a_python_install_is_a_known_variant_and_only_uv_takes_a_group(self):
        def python(install, group='', all_groups='', project=''):
            return self.request(steps=['', '', '', *steps(('python', '', install, group, all_groups, project)), '0'])
        for given in (('requirements',), ('pipenv-sync',), ('pipenv-deploy',), ('poetry',), ('venv',), ('project',),
                      ('uv',), ('uv', 'server'), ('uv', '', 'all-groups'), ('uv', 'web', '', 'project'),
                      ('uv', '', 'all-groups', 'project')):
            with self.subTest(given=given):
                self.container('docker.commandBuild', *python(*given))
        for install in ('', 'pip', 'uv ', 'Uv', 'requirements;id', 'poetry --root', '$(id)'):
            with self.subTest(install=install):
                self.refused('docker.commandBuild', *python(install), why='Python install')
        for group in ('-x', '.x', 'a b', 'x;id', '$(id)', 'server\n', 'dev --all-groups'):
            with self.subTest(group=group):
                self.refused('docker.commandBuild', *python('uv', group), why='uv group')
        for given in (('requirements', 'server'), ('poetry', '', 'all-groups'), ('venv', '', '', 'project'),
                      ('project', 'web'), ('uv', 'server', 'all-groups')):
            with self.subTest(given=given):
                self.refused('docker.commandBuild', *python(*given), why='uv group or project')
        for at, word in ((1, 'all-groups'), (2, 'project')):
            for bad in ('1', 'yes', word + ' ', '-' + word, 'project' if at == 1 else 'all-groups'):
                with self.subTest(flag=word, value=bad):
                    given = ['uv', '', '', '']
                    given[at + 1] = bad
                    self.refused('docker.commandBuild', *python(*given), why='flag')

    def test_the_rust_java_and_python_steps_take_nothing_and_stay_in_their_list(self):
        def command(install=(), build=()):
            return self.request(steps=['', '', '', *steps(*install), *steps(*build)])
        self.container('docker.commandBuild', *command(install=[('rust-packages', '')], build=[('cargo-locked', '')]))
        self.container('docker.commandBuild', *command(build=[('gradle-wrapper', ''), ('java-artifact', 'optional')]))
        for install, build in (((), [('rust-packages', '')]), ((), [('python', '', 'venv', '', '', '')]),
                               ([('cargo-locked', '')], ()), ([('gradle-wrapper', '')], ()),
                               ([('java-artifact', '')], ()),
                               ([('go', '', 'app', '.', '', '0')], ())):
            with self.subTest(install=install, build=build):
                self.refused('docker.commandBuild', *command(install=install, build=build), why='build step')
        for kind in ('rust-packages', 'cargo-locked', 'gradle-wrapper', 'java-artifact', 'python'):
            payload = ('venv', '', '', '') if kind == 'python' else ()
            with self.subTest(kind=kind):
                self.refused('docker.nodeBuild', *self.node(build=steps((kind, '', *payload))), why='build step')
                site = ['', '', '', *self.INSTALL, *steps((kind, '', *payload))]
                self.refused('docker.siteBuild', *self.request(steps=site), why='build step')
        extra = ['', '', '', '0', '1', 'cargo-locked', '', 'cargo build']
        self.refused('docker.commandBuild', *self.request(steps=extra), why='values too many')


if __name__ == '__main__':
    unittest.main()
