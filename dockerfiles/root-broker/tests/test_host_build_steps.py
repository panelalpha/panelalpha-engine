"""What each host build script does with its values, read from the broker's own builders."""

import os
import subprocess
import tempfile
import unittest

import support  # noqa: F401
from rootbroker.actions import hostbuildscripts as scripts
from rootbroker.refused import Refused

TRAP = scripts.reporting_oom('')
PNPM_INSTALL = 'pnpm install --frozen-lockfile'
YARN_INSTALL = 'yarn install --frozen-lockfile --ignore-engines'


def run(command, kind='command'):
    """The project's own line as its only step."""
    return () if command == '' else ((kind, False, command),)


def node(install, build, directory='/app', corepack='', ci=False, yarn=False, keep=False, legacy=False):
    installs = run(install, 'keep-lockfiles' if keep else 'command')
    return scripts.node_build(directory, corepack, ci, yarn, legacy, installs, run(build)).removeprefix(TRAP)


def plain(install, build, corepack='', ci=False):
    return scripts.plain_build('/app', corepack, ci, False, run(install), run(build)).removeprefix(TRAP)


def php(install='', build='', composer=True, minor='', contradicted=False, restricted=False, mirrored=False,
        merged=False, directories=()):
    script = scripts.php_build('/app', composer, minor, contradicted, restricted, mirrored, merged,
                               [(directory,) for directory in directories], run(install), run(build))
    return script.removeprefix(TRAP)


def install_line(script):
    return next((line for line in script.split('\n') if 'composer install' in line), '')


class NodeBuildTest(unittest.TestCase):
    def test_the_manifest_the_strip_rewrites_is_the_checkouts_own_again(self):
        script = node('npm ci', 'npm run build')
        order = [script.index(part) for part in ('cp /app/package.json /tmp/pa-package.json',
                                                 'fs.writeFileSync("package.json"', 'npm ci &&',
                                                 'mv /tmp/pa-package.json /app/package.json', 'npm run build')]
        self.assertEqual(order, sorted(order))

    def test_the_manifest_comes_back_even_when_the_install_fails(self):
        self.assertIn('|| pa_install_status=$?; if [ -f /tmp/pa-package.json ]; then mv /tmp/pa-package.json '
                      '/app/package.json; fi; if [ "$pa_install_status" -ne 0 ]; then exit $pa_install_status; fi; }',
                      node('npm ci', 'npm run build'))

    def test_a_subtree_project_puts_its_own_manifest_back(self):
        script = node('pnpm install --frozen-lockfile', 'pnpm run build', '/app/web')
        self.assertIn('cp /app/web/package.json /tmp/pa-package.json', script)
        self.assertIn('mv /tmp/pa-package.json /app/web/package.json', script)

    def test_only_an_existing_lockfile_is_stamped_into_node_modules(self):
        """A pnpm build printed `cp: cannot stat '/app/package-lock.json'`."""
        script = node('pnpm install --frozen-lockfile', 'pnpm run build')
        self.assertNotIn('cp /app/package-lock.json', script)
        self.assertIn('if [ -f "/app/$f" ] && [ -d /app/node_modules ]; then cp "/app/$f" /app/node_modules/.pa-lock; '
                      'break; fi', script)

    def test_a_cache_hit_needs_the_install_that_wrote_node_modules(self):
        """The same lockfile installed by another manager is no cache hit: a Bun build after an npm one ran `tsc`
        against npm's tree."""
        key = scripts.install_key('npm ci')
        self.assertRegex(key, r'^[0-9a-f]{16}$')
        self.assertNotEqual(key, scripts.install_key('bun install'))
        self.assertIn(f'grep -qsx {key} /app/node_modules/.pa-install && {{', node('npm ci', 'npm run build'))
        self.assertIn(f'then echo {key} > /app/node_modules/.pa-install; fi', node('npm ci', 'npm run build'))
        self.assertNotIn(key, node('bun install', 'bun run build'))

    def test_a_bun_install_strips_its_git_hooks_with_bun(self):
        self.assertIn('timeout 30 bun -e ', node('HUSKY=0 CI=1 bun install', 'bun run build'))
        self.assertIn('timeout 30 node -e ', node('npm ci', 'npm run build'))

    def test_package_manager_setup_runs_even_on_a_node_modules_cache_hit(self):
        script = node(PNPM_INSTALL, 'pnpm run build', corepack='pnpm@10', ci=True)
        self.assertTrue(script.startswith('export PATH=/tmp/corepack-bin:/tmp/corepack-npm/bin:$PATH && sh -c '))
        self.assertIn('corepack enable --install-directory /tmp/corepack-bin && corepack prepare pnpm@10 --activate'
                      ' && if [ -f /app/package.json ]', script)
        self.assertTrue(script.endswith(f'fi; }} && echo "{scripts.INSTALLED_MARKER}" && pnpm run build'))
        self.assertNotIn('hit"; else corepack', script)

    def test_corepack_is_provisioned_as_the_account_even_behind_the_install_environment(self):
        """corepack enabled into /usr/local/bin as the account died with `EACCES … -> '/usr/local/bin/pnpm'`."""
        for corepack, install in (('pnpm@10', PNPM_INSTALL), ('enable', YARN_INSTALL)):
            with self.subTest(corepack=corepack):
                script = node(install, 'pnpm run build', corepack=corepack, ci=True)
                self.assertIn('corepack enable --install-directory /tmp/corepack-bin', script)
                self.assertIn('npm install -g --prefix /tmp/corepack-npm corepack', script)
                self.assertNotIn('corepack enable && ', script)
                self.assertNotIn('npm install -g corepack', script)
                self.assertIn('else HUSKY=0 LEFTHOOK=0 CI=1 ' + install + ' && {', script)
        self.assertNotIn('corepack prepare', node(YARN_INSTALL, 'yarn build', corepack='enable'))

    def test_the_install_environment_leads_the_install_and_yarns_ignored_release_follows(self):
        script = node('yarn install --immutable', 'yarn build', corepack='enable', ci=True, yarn=True)
        self.assertIn('else HUSKY=0 LEFTHOOK=0 CI=1 YARN_IGNORE_PATH=1 yarn install --immutable && {', script)
        self.assertEqual(scripts.install_key('HUSKY=0 LEFTHOOK=0 CI=1 YARN_IGNORE_PATH=1 yarn install --immutable'),
                         script.split('grep -qsx ')[1].split(' ')[0])

    def test_an_unfrozen_install_keeps_the_checkouts_lockfiles(self):
        script = node('npm install --no-audit --no-fund', 'npm run build', ci=True, keep=True)
        lockfiles = 'for f in package-lock.json npm-shrinkwrap.json pnpm-lock.yaml yarn.lock; '
        kept = (f"HUSKY=0 LEFTHOOK=0 CI=1 sh -c '{lockfiles}"
                'do if [ -f "$f" ]; then cp "$f" "/tmp/pa-lock.$f"; fi; done; npm install --no-audit --no-fund; s=$?; '
                f'{lockfiles}do if [ -f "/tmp/pa-lock.$f" ]; '
                "then cp \"/tmp/pa-lock.$f\" \"$f\"; fi; done; exit $s'")
        self.assertIn('else ' + kept + ' && {', script)

    def test_the_installs_own_environment_stays_outside_the_kept_lockfiles(self):
        script = node('YARN_NODE_LINKER=node-modules yarn install --no-immutable', 'vite build', corepack='enable',
                      keep=True)
        self.assertIn("else YARN_NODE_LINKER=node-modules sh -c 'for f in ", script)
        self.assertIn('done; yarn install --no-immutable; s=$?;', script)

    def test_each_unfrozen_step_keeps_the_lockfiles_where_it_runs(self):
        steps = (('keep-lockfiles', False, 'npm install'), ('command', False, 'cd web'),
                 ('keep-lockfiles', False, 'YARN_NODE_LINKER=node-modules yarn install --no-immutable'))
        script = scripts.node_build('/app', '', True, False, False, steps, ()).removeprefix(TRAP)
        install = script.split('then echo "node_modules cache hit"; else ')[1]
        self.assertTrue(install.startswith("HUSKY=0 LEFTHOOK=0 CI=1 sh -c 'for f in "), install)
        self.assertIn("exit $s' && cd web && YARN_NODE_LINKER=node-modules sh -c 'for f in ", install)
        self.assertIn('done; yarn install --no-immutable; s=$?;', install)

    def test_legacy_openssl_leads_the_build_only(self):
        script = node('npm ci', 'npm run build && npm run docs', legacy=True)
        expected = f'echo "{scripts.INSTALLED_MARKER}" && {scripts.LEGACY_OPENSSL} && npm run build && npm run docs'
        self.assertTrue(script.endswith(expected), script)
        self.assertNotIn('openssl', node('npm ci', 'npm run build'))

    def test_only_the_declared_half_runs(self):
        self.assertEqual(node('', 'npm run build'),
                         'export PATH=/tmp/corepack-bin:/tmp/corepack-npm/bin:$PATH && npm run build')
        self.assertTrue(node('npm ci', '').endswith('then exit $pa_install_status; fi; }'))
        self.assertNotIn(scripts.INSTALLED_MARKER, node('npm ci', ''))
        with self.assertRaises(Refused):
            scripts.node_build('/app', '', False, False, False, run(' '), ())

    def test_a_projects_own_provisioning_runs_as_the_account_ahead_of_the_cached_install(self):
        """The project's own corepack or global install leading its line runs even on a cache hit, written so the
        account can run it; the rest is the cached install, its leading `KEY=value` words kept."""
        path = 'export PATH=/tmp/corepack-bin:/tmp/corepack-npm/bin:$PATH && '
        enable = 'mkdir -p /tmp/corepack-bin && corepack enable --install-directory /tmp/corepack-bin'
        for own, prepare, rest in (
                ('corepack enable && corepack prepare pnpm@10 --activate && pnpm i',
                 enable + ' && corepack prepare pnpm@10 --activate', 'pnpm i'),
                ('npm install -g bun && bun install', 'npm install -g bun', 'bun install'),
                ('A=1 B=2 corepack enable && yarn', enable, 'A=1 B=2 yarn')):
            with self.subTest(install=own):
                script = node(own, 'npm run build')
                self.assertTrue(script.startswith(path + prepare + ' && if [ -f '), script)
                self.assertIn('else ' + rest + ' && {', script)

class StepsTest(unittest.TestCase):
    def test_steps_run_one_after_another_and_an_optional_one_may_fail(self):
        self.assertEqual(scripts.joined((('command', False, 'npm run build'), ('command', True, 'npm run docs'))),
                         'npm run build && { { npm run docs; } || true; }')
        self.assertEqual(scripts.joined(()), '')

    def test_each_publish_is_logged_and_may_fail_on_its_own(self):
        self.assertEqual(scripts.publishes(('vendor:publish --tag=laravel-assets --ansi --force',
                                            'vendor:publish --provider=A\\B -n')), (
            "echo '[panelalpha] build: php artisan vendor:publish --tag=laravel-assets --ansi --force' >&2; "
            'php artisan vendor:publish --tag=laravel-assets --ansi --force --no-interaction || '
            "echo '[panelalpha] build: php artisan vendor:publish --tag=laravel-assets --ansi --force failed "
            "(optional, continuing)' >&2; "
            "echo '[panelalpha] build: php artisan vendor:publish --provider=A\\B -n' >&2; "
            "php artisan vendor:publish '--provider=A\\B' -n || "
            "echo '[panelalpha] build: php artisan vendor:publish --provider=A\\B -n failed (optional, continuing)' >&2"
        ))

    def test_a_go_build_fails_without_a_program_and_names_what_it_picked_among(self):
        self.assertEqual(scripts.go_build('app', '.', False, ()), (
            f'{scripts.GO_GIT} && {{ go build -o app . || {{ {scripts.go_cgo_diagnosis(".")}; exit 1; }}; }} && {{ [ -x app ] || '
            '{ echo "PANELALPHA: no runnable Go program found"; exit 1; }; }'
        ))
        self.assertEqual(scripts.go_cgo_diagnosis('./cmd/api'), (
            '[ "$(go env CGO_ENABLED)" != 0 ] || CGO_ENABLED=1 go list -e -deps'
            " -f '{{.ImportPath}} {{.Standard}} {{len .CgoFiles}}' ./cmd/api 2>/dev/null"
            ' | awk \'$2 == "false" && $3 > 0 { print "PANELALPHA: Go package needs cgo: " $1 }\' | head -n 5 >&2'
        ))
        script = scripts.go_build('server', './cmd/api', True, ('cmd/api', 'cmd/worker'))
        self.assertTrue(script.startswith("echo 'PANELALPHA: several Go main packages (cmd/api, cmd/worker); building "
                                          "./cmd/api. Set the build command to choose another.' && "), script)
        self.assertIn('CGO_ENABLED=1 go build -o server ./cmd/api && { [ -x server ] ||', script)


class PlainBuildTest(unittest.TestCase):
    def test_a_site_build_provisions_corepack_like_a_node_build(self):
        """VitePress's `{{js.install}}` in a generator image died with `EACCES … -> '/usr/local/bin/pnpm'`."""
        script = plain(PNPM_INSTALL, 'npx vitepress build docs', corepack='pnpm@10', ci=True)
        self.assertTrue(script.startswith('export PATH=/tmp/corepack-bin:/tmp/corepack-npm/bin:$PATH && '))
        self.assertIn('corepack enable --install-directory /tmp/corepack-bin', script)
        self.assertIn('npm install -g --prefix /tmp/corepack-npm corepack', script)
        self.assertNotIn('corepack enable && ', script)
        self.assertIn('HUSKY=0 LEFTHOOK=0 CI=1 pnpm install --frozen-lockfile', script)
        self.assertTrue(script.endswith('&& npx vitepress build docs'))

    def test_a_build_without_node_tooling_is_left_as_the_recipe_wrote_it(self):
        self.assertEqual(plain('bundle install --jobs 4 --retry 3', 'bundle exec jekyll build'),
                         'bundle install --jobs 4 --retry 3 && bundle exec jekyll build')
        self.assertEqual(plain('', 'hugo --gc --minify --baseURL /'), 'hugo --gc --minify --baseURL /')
        with self.assertRaises(Refused):
            scripts.plain_build('/app', '', False, False, (), ())


class PhpBuildTest(unittest.TestCase):
    def test_dependencies_run_before_assets(self):
        script = php('composer install --no-dev', 'composer run-script post-autoload-dump')
        self.assertLess(script.index('composer install --no-dev'), script.index('post-autoload-dump'))

    def test_the_manifest_decides_what_may_fail(self):
        """Adminer's `compile.php` writes the only index.php there is: an unmarked command stays load-bearing."""
        self.assertNotIn('|| true', php('composer install', 'php compile.php'))
        self.assertIn('composer run-script dump || true', php('composer install', 'composer run-script dump || true'))

    def test_a_project_with_composer_gets_an_install_its_manifest_never_declared(self):
        self.assertEqual(php(), 'echo "[panelalpha] build: dependencies" >&2\n' + scripts.DEFAULT_INSTALL)
        self.assertIn('--no-scripts', scripts.DEFAULT_INSTALL)
        self.assertIn('--no-plugins', scripts.DEFAULT_INSTALL)

    def test_a_project_without_composer_gets_no_install(self):
        """osTicket vendors its dependencies and ships no composer.json."""
        with self.assertRaises(Refused):
            php(composer=False)
        self.assertNotIn('composer install', php(build='php compile.php', composer=False, minor='8.4'))
        self.assertNotIn('platform.php', php(build='php compile.php', composer=False, minor='8.4'))

    def test_a_declared_install_is_kept(self):
        script = php('composer install --prefer-dist')
        self.assertIn('composer install --prefer-dist', script)
        self.assertNotIn(scripts.DEFAULT_INSTALL, script)
        self.assertEqual(php('composer install --no-dev'),
                         'echo "[panelalpha] build: dependencies" >&2\ncomposer install --no-dev')

    def test_only_the_declared_half_is_emitted(self):
        self.assertNotIn('assets', php('composer install'))
        self.assertNotIn('dependencies', php(build='php compile.php', composer=False))

    def test_the_platform_is_pinned_to_the_engines_minor_before_composer_reads_it(self):
        """YOURLS pins `8.1.0` while requiring `^8.4`: the project's own `config.platform` decided the resolve."""
        script = php('composer install --no-dev', minor='8.4')
        self.assertIn('composer config --no-plugins platform.php 8.4.99', script)
        self.assertNotIn('--file', script)
        self.assertNotIn('--ignore-platform-reqs', script)
        self.assertLess(script.index('composer config'), script.index('composer install'))
        self.assertIn('platform.php 8.4.99', php(minor='8.4'))

    def test_a_self_contradicting_lock_installs_with_php_ignored(self):
        """egroupware locks under `--ignore-platform-reqs`: only php is relaxed, extensions stay enforced."""
        script = php('composer install --no-dev', minor='8.2', contradicted=True)
        self.assertIn('composer install --no-dev --ignore-platform-req=php', script)
        self.assertNotIn('--ignore-platform-reqs', script)
        self.assertIn('platform.php 8.2.99', script)
        self.assertIn(scripts.LOCK_CONTRADICTION_NOTE, script)
        self.assertNotIn('--ignore-platform-req', php('composer install --no-dev', minor='8.2'))
        self.assertNotIn('--ignore-platform-req', php(build='php compile.php', composer=False, contradicted=True))

    def test_the_install_runs_with_plugins_only_under_the_runtime_manifest_and_says_which(self):
        restricted = php(minor='8.2', restricted=True)
        self.assertNotIn('--no-plugins', install_line(restricted))
        self.assertIn('--no-scripts', install_line(restricted))
        self.assertIn('composer config --no-plugins platform.php', restricted)
        self.assertIn('composer plugins allowed: ' + ', '.join(scripts.INSTALLER_PLUGINS), restricted)
        unrestricted = php(minor='8.2')
        self.assertIn('--no-plugins', install_line(unrestricted))
        self.assertNotIn('composer plugins allowed', unrestricted)
        self.assertEqual(install_line(php('composer install --no-dev --no-plugins --no-scripts', restricted=True)),
                         'composer install --no-dev --no-scripts')

    def test_the_asset_half_gets_the_projects_allow_plugins_back(self):
        """bolt/project's post-autoload-dump needs its own plugins."""
        build = '{ composer run-script --no-interaction post-autoload-dump; } || true'
        lines = php(build=build, minor='8.2', restricted=True).split('\n')
        restore = lines.index('php -r ' + scripts.escapeshellarg(scripts.RESTORE_ALLOW_PLUGINS))
        self.assertGreater(restore, lines.index(install_line('\n'.join(lines))))
        self.assertEqual(lines[restore + 1], build)
        self.assertNotIn('php -r', php(build=build, minor='8.2'))

    def test_a_lockless_build_leaves_composer_lock_for_the_container(self):
        """contao's container installs from the lock the host wrote."""
        self.assertEqual(php(restricted=True, mirrored=True).split('\n')[-1],
                         '[ -e composer.lock ] || cp .pa-runtime-composer.lock composer.lock')
        self.assertNotIn(' cp ', php(restricted=True))

    def test_the_merge_plugin_runs_only_after_the_install_that_installs_it(self):
        lines = php(minor='8.3', restricted=True, mirrored=True, merged=True).split('\n')
        install = lines.index(install_line('\n'.join(lines)))
        self.assertEqual(lines[install + 2], 'php -r ' + scripts.escapeshellarg(scripts.ALLOW_MERGE_PLUGIN))
        self.assertEqual(lines[install + 3], 'composer update --minimal-changes --no-interaction --no-scripts '
                                             '--no-audit --no-dev --optimize-autoloader')
        self.assertEqual(lines[-1], '[ -e composer.lock ] || cp .pa-runtime-composer.lock composer.lock')
        self.assertNotIn(scripts.MERGE_PLUGIN, scripts.INSTALLER_PLUGINS)

    def test_the_merge_update_skips_the_php_check_the_install_skipped(self):
        self.assertIn('composer update --minimal-changes --no-interaction --no-scripts --no-audit --no-dev '
                      '--optimize-autoloader --ignore-platform-req=php',
                      php(minor='8.3', contradicted=True, restricted=True, merged=True))

    def test_no_merge_step_without_the_runtime_manifest(self):
        self.assertNotIn('composer update', php(minor='8.3', merged=True))
        self.assertNotIn(scripts.MERGE_PLUGIN, php(minor='8.3', restricted=True))

    def test_missing_classmap_directories_are_made_before_the_install(self):
        """ILIAS lists a gitignored directory its own `pre-install-cmd` creates, and `--no-scripts` skips it."""
        script = php('composer install --no-dev', directories=('public/Customizing/global/plugins', 'components'))
        self.assertIn("for d in 'public/Customizing/global/plugins' 'components'; do [ -e \"$d\" ] || {", script)
        self.assertLess(script.index("'components'"), script.index('composer install --no-dev'))
        self.assertNotIn('mkdir', php(build='php compile.php', composer=False, directories=('legacy',)))
        self.assertNotIn('classmap', php('composer install --no-dev'))


class ComposerInstallTest(unittest.TestCase):
    def test_the_install_resolves_for_the_apps_php_with_extensions_ignored(self):
        script = scripts.composer_install('/app', '8.3').removeprefix(TRAP)
        self.assertEqual(script, 'composer config --no-plugins platform.php 8.3.99 && composer install --no-dev '
                                 "--no-interaction --no-scripts --no-plugins --ignore-platform-req='ext-*'")

    def test_without_a_minor_every_platform_requirement_is_ignored(self):
        self.assertEqual(scripts.composer_install('/app', '').removeprefix(TRAP),
                         'composer install --no-dev --no-interaction --no-scripts --no-plugins --ignore-platform-reqs')


class OomReportTest(unittest.TestCase):
    def test_a_failure_on_an_oom_kill_says_so_on_its_way_out(self):
        self.assertEqual(scripts.reporting_oom('true'), (
            'trap \'rc=$?; if [ "$rc" -ne 0 ] && grep -qs "^oom_kill [1-9]" /sys/fs/cgroup/memory.events; then '
            'if grep -qs "^oom [1-9]" /sys/fs/cgroup/memory.events; then echo '
            '"Out of memory: the kernel killed a process in the host build container" >&2; else echo '
            '"Out of memory: the server ran out of memory and the kernel killed a process in the host build container '
            'while it was below its own limit" >&2; fi; fi; exit "$rc"\' EXIT; true'
        ))

    def test_the_report_names_whose_memory_ran_out(self):
        """memory.events as the kernel left it in a build container: its own limit (oom and oom_kill), the whole
        server running out (oom_kill alone, measured on a pa-vm), and no kill at all."""
        cases = {
            'low 0\nhigh 0\nmax 108\noom 3\noom_kill 1\noom_group_kill 0\n': scripts.OOM_REPORT,
            'low 0\nhigh 0\nmax 0\noom 0\noom_kill 1\noom_group_kill 0\n': scripts.SERVER_OOM_REPORT,
            'low 0\nhigh 0\nmax 0\noom 0\noom_kill 0\noom_group_kill 0\n': '',
        }
        for events, report in cases.items():
            with tempfile.TemporaryDirectory() as root:
                path = os.path.join(root, 'memory.events')
                with open(path, 'w') as f:
                    f.write(events)
                script = scripts.reporting_oom('exit 137').replace('/sys/fs/cgroup/memory.events', path)
                run = subprocess.run(['sh', '-c', script], capture_output=True, text=True)
            self.assertEqual(run.returncode, 137, events)
            self.assertEqual(run.stderr.strip(), report, events)

    def test_a_build_that_succeeded_reports_nothing(self):
        with tempfile.TemporaryDirectory() as root:
            path = os.path.join(root, 'memory.events')
            with open(path, 'w') as f:
                f.write('oom 1\noom_kill 1\n')
            script = scripts.reporting_oom('true').replace('/sys/fs/cgroup/memory.events', path)
            run = subprocess.run(['sh', '-c', script], capture_output=True, text=True)
        self.assertEqual((run.returncode, run.stderr), (0, ''))


if __name__ == '__main__':
    unittest.main()
