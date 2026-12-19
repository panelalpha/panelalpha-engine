"""account.confine's script on a real tree: an entry is checked as the entry itself, unless a trailing slash makes the
command that takes it (`cp -a link/`, `rm -r link/`) follow its link."""
import os
import shutil
import subprocess
import tempfile
import unittest

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import scripts


class ConfineScriptTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix='pa-confine-')
        self.home = os.path.join(self.root, 'alice')
        self.other = os.path.join(self.root, 'bob')
        os.makedirs(os.path.join(self.home, 'inside'))
        os.makedirs(self.other)
        os.symlink(self.other, os.path.join(self.home, 'bob'))
        os.symlink(os.path.join(self.home, 'inside'), os.path.join(self.home, 'own'))

    def tearDown(self):
        shutil.rmtree(self.root)

    def confine(self, *paths):
        return subprocess.run(['sh', '-c', scripts.CONFINE_SCRIPT, 'sh', self.home, *paths], capture_output=True)

    def test_an_entry_that_is_a_link_out_of_the_home_is_the_link_itself(self):
        self.assertEqual(self.confine('E:' + os.path.join(self.home, 'bob')).returncode, 0)

    def test_an_entry_with_a_trailing_slash_through_a_link_out_of_the_home_is_refused(self):
        for entry in ('bob/', 'bob//'):
            with self.subTest(entry=entry):
                result = self.confine('E:' + os.path.join(self.home, entry))
                self.assertEqual(result.returncode, 3)
                self.assertIn(b'resolves outside the project home', result.stderr)

    def test_an_entry_with_a_trailing_slash_inside_the_home_is_accepted(self):
        for entry in ('own/', 'inside/', ''):
            with self.subTest(entry=entry):
                self.assertEqual(self.confine('E:' + os.path.join(self.home, entry)).returncode, 0)


if __name__ == '__main__':
    unittest.main()
