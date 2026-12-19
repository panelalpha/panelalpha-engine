"""account.removeEntry's script on a real tree: a recursive remove of a tree holding a folder the account cannot list
or empty prints that folder with exit 6 before rm runs, since `rm -r` removes everything it can first. The check is
plain `test`, so a `find` without GNU's -readable (busybox) still makes it.
"""
import os
import shutil
import subprocess
import tempfile
import unittest

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import account


class RemoveEntryScriptTest(unittest.TestCase):
    def setUp(self):
        if os.geteuid() == 0:
            self.skipTest('root removes from any folder')
        self.root = tempfile.mkdtemp(prefix='pa-remove-entry-')
        self.tree = os.path.join(self.root, 'tree')
        os.makedirs(os.path.join(self.tree, 'sub'))
        with open(os.path.join(self.tree, 'first.txt'), 'w') as f:
            f.write('1')

    def tearDown(self):
        subprocess.run(['chmod', '-R', 'u+rwx', self.root])
        shutil.rmtree(self.root)

    def remove(self):
        return subprocess.run(account.ACTIONS['removeEntry'].build(self.tree, '1'), capture_output=True)

    def closed(self, folder, mode):
        path = os.path.join(self.tree, folder)
        os.mkdir(path)
        with open(os.path.join(path, 'inside.txt'), 'w') as f:
            f.write('x')
        os.chmod(path, mode)
        return path

    def test_a_folder_it_cannot_empty_is_printed_with_exit_6_and_nothing_is_removed(self):
        for folder, mode in (('ro', 0o555), ('none', 0o000), (os.path.join('sub', 'ro'), 0o555)):
            with self.subTest(folder=folder):
                path = self.closed(folder, mode)
                result = self.remove()
                self.assertEqual((result.returncode, result.stdout), (6, os.fsencode(path)), result.stderr)
                self.assertTrue(os.path.exists(os.path.join(self.tree, 'first.txt')))
                os.chmod(path, 0o755)
                shutil.rmtree(path)

    def test_a_tree_it_can_empty_is_removed(self):
        self.assertEqual(self.remove().returncode, 0)
        self.assertFalse(os.path.lexists(self.tree))


if __name__ == '__main__':
    unittest.main()
