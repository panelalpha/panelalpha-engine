"""account.makeFolder, moveEntry, copyEntry, moveEntriesInto, renameOver and download on a real tree: each enters the
folder it works in from the home in the same call, so a folder swapped for a link out of the home after the engine's
confinement check is refused with exit 3, and nothing is made, moved, copied or written outside the home.
"""
import os
import shutil
import subprocess
import tempfile
import unittest

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import account, scripts


class ConfinedScriptsTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix='pa-confined-')
        self.home = os.path.join(self.root, 'home')
        self.outside = os.path.join(self.root, 'outside')
        os.mkdir(self.home)
        os.mkdir(self.outside)
        os.symlink(self.outside, self.at('race'))
        with open(self.at('file.txt'), 'w') as f:
            f.write('mine')

    def tearDown(self):
        shutil.rmtree(self.root)

    def at(self, *names):
        return os.path.join(self.home, *names)

    def run_action(self, name, *values):
        return subprocess.run(account.ACTIONS[name].build(*values), capture_output=True)

    def assert_refused(self, result):
        self.assertEqual(result.returncode, 3, result.stderr)
        self.assertIn(b'resolves outside the project home', result.stderr)
        self.assertEqual(os.listdir(self.outside), [])

    def test_mkdir_through_a_folder_link_out_of_the_home_is_refused(self):
        self.assert_refused(self.run_action('makeFolder', self.at('race', 'new'), '0', self.home))
        self.assert_refused(self.run_action('makeFolder', self.at('race', 'a', 'b'), '1', self.home))

    def test_mkdir_inside_the_home_still_makes_the_folders(self):
        self.assertEqual(self.run_action('makeFolder', self.at('a', 'b', 'c'), '1', self.home).returncode, 0)
        self.assertTrue(os.path.isdir(self.at('a', 'b', 'c')))
        self.assertEqual(self.run_action('makeFolder', self.at('a', 'b', 'c'), '1', self.home).returncode, 0)
        self.assertNotEqual(self.run_action('makeFolder', self.at('x', 'y'), '0', self.home).returncode, 0)
        self.assertFalse(os.path.exists(self.at('x')))

    def test_mkdir_in_a_folder_the_account_cannot_write_prints_it_with_exit_6(self):
        if os.geteuid() == 0:
            self.skipTest('root writes into any folder')
        os.mkdir(self.at('locked'), 0o555)
        try:
            result = self.run_action('makeFolder', self.at('locked', 'new'), '0', self.home)
            self.assertEqual((result.returncode, result.stdout), (6, os.fsencode(self.at('locked'))))
        finally:
            os.chmod(self.at('locked'), 0o755)

    def test_a_move_or_copy_into_a_folder_link_out_of_the_home_is_refused(self):
        for name in ('moveEntry', 'copyEntry'):
            with self.subTest(action=name):
                self.assert_refused(self.run_action(name, self.at('file.txt'), self.at('race'), self.home))
                self.assert_refused(self.run_action(name, self.at('file.txt'), self.at('race', 'copy.txt'), self.home))
                self.assertTrue(os.path.exists(self.at('file.txt')))

    def test_a_move_and_a_copy_inside_the_home_work_as_mv_and_cp_did(self):
        os.mkdir(self.at('dir'))
        self.assertEqual(self.run_action('copyEntry', self.at('file.txt'), self.at('dir'), self.home).returncode, 0)
        self.assertEqual(self.run_action('moveEntry', self.at('file.txt'), self.at('renamed.txt'), self.home).returncode, 0)
        self.assertEqual(sorted(os.listdir(self.home)), ['dir', 'race', 'renamed.txt'])
        self.assertEqual(os.listdir(self.at('dir')), ['file.txt'])

    def test_move_contents_into_a_folder_link_out_of_the_home_is_refused(self):
        os.mkdir(self.at('src'))
        with open(self.at('src', 'a.txt'), 'w') as f:
            f.write('a')
        self.assert_refused(self.run_action('moveEntriesInto', self.at('src'), self.at('race'), '1', self.home))
        self.assertEqual(os.listdir(self.at('src')), ['a.txt'])
        os.mkdir(self.at('dst'))
        self.assertEqual(self.run_action('moveEntriesInto', self.at('src'), self.at('dst'), '1', self.home).returncode, 0)
        self.assertEqual(os.listdir(self.at('dst')), ['a.txt'])

    def test_a_rename_into_a_folder_link_out_of_the_home_is_refused(self):
        self.assert_refused(self.run_action('renameOver', self.at('file.txt'), self.at('race', 'x.txt'), self.home))
        self.assertTrue(os.path.exists(self.at('file.txt')))

    def test_a_download_into_a_folder_link_out_of_the_home_is_refused_before_curl_runs(self):
        self.assert_refused(self.run_action('download', 'https://example.com/a.zip', self.at('race', '.pa-fetch.part'),
                                            '10', '', self.home))


    def test_a_folder_named_dash_is_entered_not_taken_for_the_previous_folder(self):
        os.makedirs(self.at('x', '-'))
        command = ['sh', '-c', scripts.IN_FOLDER_SCRIPT, 'sh', self.home, self.at('x', '-'), 'pwd', '-P']
        self.assertEqual(subprocess.run(command, capture_output=True).stdout.decode().strip(),
                         os.path.realpath(self.at('x', '-')))
        self.assertEqual(self.run_action('makeFolder', self.at('x', '-', 'new'), '1', self.home).returncode, 0)
        self.assertTrue(os.path.isdir(self.at('x', '-', 'new')))
        self.assertEqual(self.run_action('copyEntry', self.at('file.txt'), self.at('x', '-', 'copy.txt'), self.home)
                         .returncode, 0)
        self.assertTrue(os.path.isfile(self.at('x', '-', 'copy.txt')))
        self.assertEqual(self.run_action('copyEntry', self.at('file.txt'), self.at('x', '-'), self.home).returncode, 0)
        self.assertTrue(os.path.isfile(self.at('x', '-', 'file.txt')))
        self.assertEqual(sorted(os.listdir(self.at('x'))), ['-'])

    def test_a_copy_onto_a_link_to_a_file_replaces_the_link_and_leaves_its_target(self):
        with open(self.at('target.txt'), 'w') as f:
            f.write('old')
        os.symlink(self.at('target.txt'), self.at('link.txt'))
        self.assertEqual(self.run_action('copyEntry', self.at('file.txt'), self.at('link.txt'), self.home).returncode, 0)
        self.assertFalse(os.path.islink(self.at('link.txt')))
        with open(self.at('link.txt')) as f:
            self.assertEqual(f.read(), 'mine')
        with open(self.at('target.txt')) as f:
            self.assertEqual(f.read(), 'old')


if __name__ == '__main__':
    unittest.main()
