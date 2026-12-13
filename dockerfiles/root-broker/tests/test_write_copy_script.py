"""account.writeCopy's script on a real tree: a write that fails leaves no file it created behind, and a file that was
there keeps its mode.

The shell creates the target before `cat` copies into it, so a copy stopped by the disk quota would leave an empty
or cut-off file under the name, which the panel's next upload of that name would skip. A source that
cannot be read stands in for the quota here: `cat` fails after the redirection created the target, as it does then.
"""
import os
import shutil
import subprocess
import tempfile
import unittest

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import scripts


class WriteCopyScriptTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix='pa-write-copy-')
        self.source = os.path.join(self.root, 'source')
        with open(self.source, 'w') as f:
            f.write('payload')

    def tearDown(self):
        shutil.rmtree(self.root)

    def write(self, source, target):
        return subprocess.run(['sh', '-c', scripts.WRITE_AS_USER_SCRIPT, 'sh', source, target], capture_output=True)

    def test_a_write_lands_with_mode_644(self):
        target = os.path.join(self.root, 'home', 'a.txt')
        self.assertEqual(self.write(self.source, target).returncode, 0)
        with open(target) as f:
            self.assertEqual(f.read(), 'payload')
        self.assertEqual(os.stat(target).st_mode & 0o777, 0o644)

    def test_a_write_over_a_file_keeps_its_mode(self):
        for mode in (0o600, 0o755):
            target = os.path.join(self.root, 'kept-%o' % mode)
            with open(target, 'w') as f:
                f.write('old')
            os.chmod(target, mode)
            self.assertEqual(self.write(self.source, target).returncode, 0)
            with open(target) as f:
                self.assertEqual(f.read(), 'payload')
            self.assertEqual(os.stat(target).st_mode & 0o7777, mode)

    def test_a_write_onto_a_folder_is_exit_7_with_nothing_written(self):
        target = os.path.join(self.root, 'folder')
        os.mkdir(target)
        self.assertEqual(self.write(self.source, target).returncode, 7)
        self.assertEqual(os.listdir(target), [])
        self.assertEqual(sorted(os.listdir(self.root)), ['folder', 'source'])

    def test_a_failed_write_removes_the_file_it_created(self):
        target = os.path.join(self.root, 'a.txt')
        result = self.write(os.path.join(self.root, 'unreadable'), target)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotEqual(result.returncode, 6)
        self.assertFalse(os.path.lexists(target))

    def test_a_failed_write_keeps_a_file_that_was_there_before(self):
        target = os.path.join(self.root, 'a.txt')
        with open(target, 'w') as f:
            f.write('old')
        result = self.write(os.path.join(self.root, 'unreadable'), target)
        self.assertNotEqual(result.returncode, 0)
        self.assertTrue(os.path.exists(target))

    def test_an_unwritable_folder_is_still_exit_6_with_nothing_written(self):
        if os.geteuid() == 0:
            self.skipTest('root writes into any folder')
        locked = os.path.join(self.root, 'locked')
        os.mkdir(locked, 0o555)
        try:
            self.assertEqual(self.write(self.source, os.path.join(locked, 'a.txt')).returncode, 6)
            self.assertEqual(os.listdir(locked), [])
        finally:
            os.chmod(locked, 0o755)


if __name__ == '__main__':
    unittest.main()
