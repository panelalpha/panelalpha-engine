"""The recipes core keeps in its storage are read as the shipped ones are, and never written or walked through a link."""

import os
import unittest

import support
from rootbroker.actions import ROOTS, registry
from rootbroker.refused import Refused

READS = ('files.isFile', 'files.isDirectory', 'files.relativeFilePaths')


class RecipeReadsTest(support.Tree):
    def plan(self, name, given):
        action = registry()[name]
        plan = action.plan(action.check(given), self.policy, False)
        for fd in [plan.cwd, *plan.fds]:
            if fd is not None:
                os.close(fd)
        return plan

    def test_the_store_is_a_root_below_core_storage(self):
        self.assertEqual(ROOTS['core-storage'] + '/recipes', ROOTS['core-recipes'])

    def test_a_downloaded_and_a_local_recipe_are_read_like_a_shipped_one(self):
        for relative in ('sets/' + 'a' * 40 + '/github.com/o/r', 'local/github.com/o/r'):
            hook = self.make('core-recipes', relative + '/hooks/prepare.sh', b'#!/bin/sh\n')
            recipe = os.path.dirname(os.path.dirname(hook))
            for name, given in (('files.isFile', [hook]), ('files.isDirectory', [recipe]),
                                ('files.relativeFilePaths', [recipe]), ('files.copy', [hook, self.path('homes', 'u/x')])):
                with self.subTest(path=relative, action=name):
                    self.plan(name, given)

    def test_nothing_writes_the_store(self):
        target = self.directory('core-recipes', 'local/github.com/o/r')
        for name, given in (('files.remove', [target]), ('files.removeTree', [target]), ('files.makeDirectories', [target + '/x']),
                            ('files.copy', [self.make('exchange', 'tmp_1', b'x'), target + '/x'])):
            with self.subTest(action=name), self.assertRaises(Refused):
                self.plan(name, given)

    def test_the_current_link_is_not_walked_through(self):
        commit = 'b' * 40
        self.make('core-recipes', 'sets/' + commit + '/github.com/o/r/panelalpha.yaml', b'id: x\n')
        os.symlink('sets/' + commit, self.path('core-recipes', 'current'))
        for name in READS:
            with self.subTest(action=name), self.assertRaises(Refused):
                self.plan(name, [self.path('core-recipes', 'current/github.com/o/r')])


if __name__ == '__main__':
    unittest.main()
