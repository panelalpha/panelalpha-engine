import json
import os
import re
import unittest

import accountwork
import casework
import support
from rootbroker.actions import registry
from rootbroker.refused import Refused

CASES = os.path.join(support.HERE, 'accountgit-cases.json')
GATEWAY = os.path.join(support.HERE, '..', '..', '..', 'core', 'app', 'System', 'Privileged', 'AccountGit.php')
HEX = '0123456789abcdef'
COMMIT = '0d2f3a4b5c6d7e8f90a1b2c3d4e5f60718293a4b'


def load():
    with open(CASES) as f:
        return json.load(f)


class CasesTest(unittest.TestCase):
    def test_each_case_runs_the_command_the_engine_ran_before_as_the_account_on_the_host(self):
        for case in load():
            with self.subTest(method=case['method'], broker=case['broker']):
                scratch = accountwork.Scratch()
                try:
                    host, name, given = casework.split_broker(case['broker'])
                    action = registry()[name]
                    plan = action.plan(action.check([scratch.word_inside(v) for v in given]), scratch.policy, host)
                    sudo = case['sudo']
                    self.assertEqual(sudo[:sudo.index('--') + 1],
                                     ['sudo', 'nsenter', '--target', '1', '--all', 'sudo', '-u', 'u', '--'])
                    self.assertEqual([scratch.word_outside(word) for word in plan.argv], sudo[sudo.index('--') + 1:])
                    self.assertEqual(scratch.word_outside(plan.environment['HOME']), '/home/u')
                    self.assertEqual(plan.environment['USER'], 'u')
                finally:
                    scratch.close()

    @unittest.skipUnless(os.path.isfile(GATEWAY), 'needs the engine checkout around the broker')
    def test_every_gateway_method_has_an_action_and_a_case(self):
        with open(GATEWAY) as f:
            methods = set(re.findall(r'public function (\w+)\(', f.read())) - {'__construct'}
        actions = {name.removeprefix('account-git.') for name in registry() if name.startswith('account-git.')}
        self.assertEqual(methods, actions)
        self.assertEqual(methods, {case['method'] for case in load()})


class RefusedTest(support.Tree):
    def setUp(self):
        super().setUp()
        self.home = self.path('homes', 'u')
        self.checkout = self.path('homes', 'u', 'public html')

    def plan(self, action, *given, host=True):
        entry = registry()['account-git.' + action]
        return entry.plan(entry.check(list(given)), self.policy, host=host)

    def credential(self, prefix, home='u'):
        return self.path('homes', home, f'.panelalpha-git-{prefix}-{HEX}')

    def reached(self, *values, askpass='', key='', known='', http11='0', pins=()):
        return [askpass, key, known, http11, *values, *pins]

    def assert_refused(self, action, *given):
        with self.assertRaises(Refused):
            self.plan(action, *given)

    def test_a_good_request_plans_so_the_refusals_below_are_the_values_alone(self):
        self.plan('resetHard', 'u', self.checkout, 'origin/main')
        self.plan('push', 'u', self.checkout, *self.reached('main', askpass=self.credential('askpass'),
                  key=self.credential('ssh-key'), known=self.credential('ssh-known-hosts'), http11='1',
                  pins=['github.com:443:140.82.121.4', 'github.com:443:[2606:50c0:8000::154]']))
        self.plan('headsAt', 'u', *self.reached('git@github.com:org/repo.git', askpass=self.credential('askpass')))

    def test_only_a_request_for_the_hosts_namespaces_runs(self):
        with self.assertRaises(Refused):
            self.plan('status', 'u', self.checkout, host=False)

    def test_an_account_that_is_none_is_refused(self):
        for name in ('root', 'nobody', 'nosuch', 'low', '-u'):
            with self.subTest(name=name):
                self.assert_refused('status', name, self.checkout)

    def test_a_checkout_outside_the_accounts_home_is_refused(self):
        for checkout in (self.path('homes', 'v', 'public_html'), self.path('homes', 'u', '..', 'v'), 'public_html',
                         self.path('engine', 'x'), self.checkout + '\nx', '-C' + self.checkout):
            with self.subTest(checkout=checkout):
                self.assert_refused('status', 'u', checkout)

    def test_a_value_more_or_less_than_the_operation_takes_is_refused(self):
        self.assert_refused('status', 'u', self.checkout, '--porcelain=v2')
        self.assert_refused('resetHard', 'u', self.checkout)
        self.assert_refused('commit', 'u', self.checkout, 'Jane')

    def test_a_branch_or_ref_that_git_would_read_as_an_option_or_a_range_is_refused(self):
        for branch in ('-x', '--upload-pack=touch /tmp/x', '--exec=id', 'a..b', 'a b', 'a\nb', '@{upstream}', 'x~1', 'x^',
                       'a:b', '.hidden', 'x.lock', 'a//b', '/abs', 'x/', '', '@', 'a;id', '$(id)', 'a`id`'):
            with self.subTest(branch=branch):
                self.assert_refused('switchBranch', 'u', self.checkout, branch)
                self.assert_refused('resetHard', 'u', self.checkout, branch)
                self.assert_refused('fetchBranch', 'u', self.checkout, *self.reached(branch))

    def test_an_object_name_is_a_hash(self):
        for name in ('HEAD', 'main', COMMIT[:39], COMMIT.upper(), '--keep', COMMIT + '\n'):
            with self.subTest(name=name):
                self.assert_refused('resetKeep', 'u', self.checkout, name)
                self.assert_refused('readTree', 'u', self.checkout, name)

    def test_only_the_config_keys_the_engine_reads_are_read(self):
        for key in ('core.fsmonitor', 'core.sshCommand', 'remote.origin.uploadpack', 'branch.-x.merge', 'branch..merge',
                    'branch.main.remote', 'user.name\n', '--get-regexp'):
            with self.subTest(key=key):
                self.assert_refused('configValue', 'u', self.checkout, key)
        self.plan('configValue', 'u', self.checkout, 'branch.feature/x.merge')

    def test_a_url_that_is_an_option_or_spans_lines_is_refused(self):
        for url in ('--upload-pack=touch /tmp/x', '-u', 'https://example.com/r.git\n-c x', 'no-scheme', ''):
            with self.subTest(url=url):
                self.assert_refused('addOrigin', 'u', self.checkout, url)
                self.assert_refused('headsAt', 'u', *self.reached(url))

    def test_a_credential_file_is_the_one_the_engine_installs_beside_the_checkout(self):
        refused = [
            {'askpass': '/tmp/evil'},
            {'askpass': self.credential('askpass', home='v')},
            {'askpass': self.path('homes', 'u', 'public html', f'.panelalpha-git-askpass-{HEX}')},
            {'askpass': self.credential('ssh-key')},
            {'askpass': self.path('homes', 'u', '.panelalpha-git-askpass-x')},
            {'key': self.credential('ssh-key')},
            {'known': self.credential('ssh-known-hosts')},
            {'key': self.credential('ssh-key') + ' -oProxyCommand=id', 'known': self.credential('ssh-known-hosts')},
            {'key': self.credential('ssh-known-hosts'), 'known': self.credential('ssh-key')},
            {'key': 'relative', 'known': self.credential('ssh-known-hosts')},
        ]
        for credentials in refused:
            with self.subTest(credentials=credentials):
                self.assert_refused('fetchOrigin', 'u', self.checkout, *self.reached(**credentials))

    def test_the_credentials_of_a_read_outside_a_checkout_lie_in_the_home(self):
        self.assert_refused('headsAt', 'u', *self.reached(
            'https://github.com/org/repo.git', askpass=self.path('homes', f'.panelalpha-git-askpass-{HEX}')))

    def test_a_pin_is_a_host_a_port_and_an_address(self):
        for address in ('github.com:443:example.com', 'github.com:443', 'github.com:99999:1.2.3.4', 'a b:443:1.2.3.4',
                        'github.com:443:1.2.3.4 -c core.sshCommand=id', 'github.com:443:1.2.3.4\n', '-c:443:1.2.3.4',
                        'github.com:443:[1.2.3.4.5]'):
            with self.subTest(pin=address):
                self.assert_refused('fetchOrigin', 'u', self.checkout, *self.reached(pins=[address]))

    def test_the_http_version_is_a_flag(self):
        self.assert_refused('fetchOrigin', 'u', self.checkout, *self.reached(http11='2'))

    def test_a_count_is_a_number(self):
        for count in ('-1', 'x', '1 --all', ''):
            with self.subTest(count=count):
                self.assert_refused('log', 'u', self.checkout, count, '')
                self.assert_refused('markConnecting', 'u', self.checkout, count)
                self.assert_refused('deepen', 'u', self.checkout, *self.reached(count, 'main'))
        self.assert_refused('deepen', 'u', self.checkout, *self.reached('0', 'main'))

    def test_a_checkout_path_stays_in_the_checkout_on_one_line(self):
        for path in ('../x', '/etc/passwd', 'a/../../x', 'a\nb', ''):
            with self.subTest(path=path):
                self.assert_refused('unstage', 'u', self.checkout, 'package-lock.json', path)
                self.assert_refused('trackedAmong', 'u', self.checkout, path)

    def test_a_commit_identity_is_one_line(self):
        for name in ('Jane\nDoe', 'Jane\rDoe', '', 'a\x00b'):
            with self.subTest(name=name):
                self.assert_refused('commit', 'u', self.checkout, name, 'jane@example.com')
                self.assert_refused('commit', 'u', self.checkout, 'Jane', name)
                self.assert_refused('merge', 'u', self.checkout, 'main', name, 'jane@example.com')
                self.assert_refused('merge', 'u', self.checkout, 'main', 'Jane', name)
