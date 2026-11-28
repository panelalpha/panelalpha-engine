"""`acme.removeChallenges`: core names a domain, the broker removes that domain's challenge directory and nothing else."""

import os

import support
from rootbroker.actions import registry

CHALLENGES = os.path.join('data', 'webserver', 'acme-challenges')


class RemoveChallengesTest(support.Serving):
    actions = registry()

    def challenge(self, domain, token='tok_1'):
        return self.make('engine', os.path.join(CHALLENGES, domain, token), b'tok_1.thumbprint')

    def challenge_dir(self, domain):
        return self.path('engine', CHALLENGES, domain)

    def test_the_named_domains_directories_go_and_another_domains_stays(self):
        self.challenge('shop.example.com')
        self.challenge('blog.example.com')
        self.challenge('xn--bcher-kva.example')

        result = self.pa_root('acme.removeChallenges', 'shop.example.com', 'xn--bcher-kva.example')

        self.assert_answered(result, 0, b'')
        self.assertFalse(os.path.exists(self.challenge_dir('shop.example.com')))
        self.assertFalse(os.path.exists(self.challenge_dir('xn--bcher-kva.example')))
        self.assertTrue(os.path.isfile(os.path.join(self.challenge_dir('blog.example.com'), 'tok_1')))
        self.assertEqual(self.audited()['values'], ['shop.example.com', 'xn--bcher-kva.example'])

    def test_a_domain_without_challenges_is_nothing_to_remove(self):
        self.assert_answered(self.pa_root('acme.removeChallenges', 'shop.example.com'), 0, b'')

        os.makedirs(self.path('engine', CHALLENGES))
        self.assert_answered(self.pa_root('acme.removeChallenges', 'shop.example.com'), 0, b'', request=2)

    def test_a_value_that_is_not_one_plain_domain_is_refused_and_nothing_is_removed(self):
        self.challenge('shop.example.com')
        kept = self.make('engine', 'crt/acme-account.key', b'key')
        for request, given in enumerate((
            [], [''], ['*.shop.example.com'], ['..'], ['.'], ['../../crt'], ['shop.example.com/tok_1'],
            ['-rf'], ['shop.example.com;id'], ['shop.example.com', '../crt'], ['/etc'],
        ), start=1):
            with self.subTest(given=given):
                result = self.pa_root('acme.removeChallenges', *given)
                self.assertEqual(result.returncode, 77, result.stderr)
                self.assertEqual(self.audited(request)['exit'], 77)
        self.assertTrue(os.path.isfile(os.path.join(self.challenge_dir('shop.example.com'), 'tok_1')))
        self.assertTrue(os.path.isfile(kept))

    def test_a_challenge_tree_reached_through_a_link_is_refused(self):
        elsewhere = self.make('homes', os.path.join('alice', 'shop.example.com', 'kept'), b'mine')
        os.makedirs(self.path('engine', 'data', 'webserver'))
        os.symlink(self.path('homes', 'alice'), self.path('engine', CHALLENGES))

        result = self.pa_root('acme.removeChallenges', 'shop.example.com')

        self.assertEqual(result.returncode, 77, result.stderr)
        self.assertTrue(os.path.isfile(elsewhere))

    def test_a_domain_directory_that_is_a_link_goes_without_what_it_points_at(self):
        elsewhere = self.make('homes', os.path.join('alice', 'kept'), b'mine')
        os.makedirs(self.path('engine', CHALLENGES))
        os.symlink(self.path('homes', 'alice'), self.challenge_dir('shop.example.com'))

        self.assert_answered(self.pa_root('acme.removeChallenges', 'shop.example.com'), 0, b'')

        self.assertFalse(os.path.lexists(self.challenge_dir('shop.example.com')))
        self.assertTrue(os.path.isfile(elsewhere))


class RemoveStaleChallengesTest(support.Serving):
    actions = registry()

    def challenge(self, domain, minutes_old):
        token = self.make('engine', os.path.join(CHALLENGES, domain, 'tok_1'), b'tok_1.thumbprint')
        directory = os.path.dirname(token)
        then = os.stat(directory).st_mtime - minutes_old * 60
        os.utime(directory, (then, then))
        return directory

    def test_only_a_named_directory_untouched_for_the_minutes_goes(self):
        stale = self.challenge('gone.example.com', 120)
        fresh = self.challenge('renaming.example.com', 1)
        other = self.challenge('owned.example.com', 120)

        result = self.pa_root('acme.removeStaleChallenges', '60', 'gone.example.com', 'renaming.example.com')

        self.assert_answered(result, 0, b'')
        self.assertFalse(os.path.exists(stale))
        self.assertTrue(os.path.isfile(os.path.join(fresh, 'tok_1')))
        self.assertTrue(os.path.isfile(os.path.join(other, 'tok_1')))

    def test_an_age_or_a_domain_that_is_not_one_is_refused(self):
        stale = self.challenge('gone.example.com', 120)
        for request, given in enumerate((
            ['0', 'gone.example.com'], ['-1', 'gone.example.com'], ['60'], ['60', '*'], ['60', '*.example.com'],
            ['60', '..'], ['60', '-delete'], ['60', 'gone.example.com', '('], ['+60', 'gone.example.com'],
        ), start=1):
            with self.subTest(given=given):
                result = self.pa_root('acme.removeStaleChallenges', *given)
                self.assertEqual(result.returncode, 77, result.stderr)
                self.assertEqual(self.audited(request)['exit'], 77)
        self.assertTrue(os.path.isfile(os.path.join(stale, 'tok_1')))
