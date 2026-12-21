"""account.copyEntry, moveEntry, moveEntriesInto, zipFrom and copyArchiveToStage enter their source from the home in
the same call that uses it: a folder swapped for a link out of the home since core checked the path is refused with
exit 3, and nothing from outside the home is copied, moved, archived or staged. Inside the home they work as before,
and their messages name the paths as they were given.
"""
import os
import shutil
import subprocess
import tempfile
import unittest
import zipfile

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import account


class SourceConfinedScriptsTest(unittest.TestCase):
    def setUp(self):
        self.root = os.path.realpath(tempfile.mkdtemp(prefix='pa-source-'))
        self.home = os.path.join(self.root, 'home')
        self.outside = os.path.join(self.root, 'outside')
        os.mkdir(self.home)
        os.makedirs(os.path.join(self.outside, 'folder'))
        self.secret = os.path.join(self.outside, 'passwd')
        self.write(self.secret, 'outside secret')
        self.write(os.path.join(self.outside, 'folder', 'leak.txt'), 'leak')
        os.symlink(self.outside, self.at('race'))
        os.mkdir(self.at('dst'))
        self.stage = os.path.join(self.root, 'stage')
        os.mkdir(self.stage)

    def tearDown(self):
        shutil.rmtree(self.root)

    @staticmethod
    def write(path, text):
        with open(path, 'w') as f:
            f.write(text)

    def at(self, *names):
        return os.path.join(self.home, *names)

    def run_action(self, name, *values):
        return subprocess.run(account.ACTIONS[name].build(*values), capture_output=True)

    def assert_refused(self, result):
        self.assertEqual(result.returncode, 3, result.stderr)
        self.assertIn(b'resolves outside the project home', result.stderr)

    def test_copy_entry_does_not_copy_a_source_through_a_link_out_of_the_home(self):
        self.assert_refused(self.run_action('copyEntry', self.at('race', 'passwd'), self.at('stolen'), self.home))
        self.assertFalse(os.path.lexists(self.at('stolen')))

    def test_move_entry_does_not_move_a_source_through_a_link_out_of_the_home(self):
        self.assert_refused(self.run_action('moveEntry', self.at('race', 'passwd'), self.at('stolen'), self.home))
        self.assertFalse(os.path.lexists(self.at('stolen')))
        self.assertTrue(os.path.exists(self.secret))

    def test_move_entries_does_not_move_contents_through_a_link_out_of_the_home(self):
        self.assert_refused(self.run_action('moveEntriesInto', self.at('race', 'folder'), self.at('dst'), '1', self.home))
        self.assertEqual(os.listdir(self.at('dst')), [])
        self.assertEqual(os.listdir(os.path.join(self.outside, 'folder')), ['leak.txt'])

    def test_zip_from_does_not_archive_in_a_folder_reached_through_a_link_out_of_the_home(self):
        self.assert_refused(self.run_action('zipFrom', self.at('race'), self.at('stolen.zip'), 'passwd', '', '', self.home))
        self.assertFalse(os.path.lexists(self.at('stolen.zip')))

    def test_copy_archive_to_stage_does_not_copy_a_source_through_a_link_out_of_the_home(self):
        staged = os.path.join(self.stage, 'archive.zip')
        self.assert_refused(self.run_action('copyArchiveToStage', self.at('race', 'passwd'), staged, self.home))
        self.assertFalse(os.path.lexists(staged))

    def test_copy_archive_to_stage_does_not_copy_a_file_link_out_of_the_home(self):
        os.symlink(self.secret, self.at('archive.zip'))
        staged = os.path.join(self.stage, 'archive.zip')
        self.assert_refused(self.run_action('copyArchiveToStage', self.at('archive.zip'), staged, self.home))
        self.assertFalse(os.path.lexists(staged))

    def test_copy_and_move_inside_the_home_work(self):
        os.mkdir(self.at('src'))
        self.write(self.at('src', 'a.txt'), 'a')
        copied = self.run_action('copyEntry', self.at('src', 'a.txt'), self.at('dst'), self.home)
        moved = self.run_action('moveEntry', self.at('src', 'a.txt'), self.at('dst', 'b.txt'), self.home)
        self.assertEqual((copied.returncode, moved.returncode), (0, 0), copied.stderr + moved.stderr)
        self.assertEqual(sorted(os.listdir(self.at('dst'))), ['a.txt', 'b.txt'])
        self.assertEqual(os.listdir(self.at('src')), [])

    def test_move_entries_inside_the_home_moves_every_entry(self):
        os.mkdir(self.at('src'))
        for name in ('a.txt', 'b.txt'):
            self.write(self.at('src', name), name)
        result = self.run_action('moveEntriesInto', self.at('src'), self.at('dst'), '1', self.home)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(sorted(os.listdir(self.at('dst'))), ['a.txt', 'b.txt'])

    @unittest.skipUnless(shutil.which('zip'), 'needs zip, which the broker image ships')
    def test_zip_from_inside_the_home_archives_the_entry_under_its_own_name(self):
        os.makedirs(self.at('site', 'public'))
        self.write(self.at('site', 'public', 'index.html'), 'hi')
        result = self.run_action('zipFrom', self.at('site'), self.at('dst', 'site.zip'), 'public', '', '', self.home)
        self.assertEqual(result.returncode, 0, result.stderr)
        with zipfile.ZipFile(self.at('dst', 'site.zip')) as archive:
            self.assertEqual(sorted(archive.namelist()), ['public/', 'public/index.html'])

    def test_copy_archive_to_stage_inside_the_home_copies_the_file(self):
        self.write(self.at('archive.zip'), 'zip bytes')
        staged = os.path.join(self.stage, 'archive.zip')
        result = self.run_action('copyArchiveToStage', self.at('archive.zip'), staged, self.home)
        self.assertEqual(result.returncode, 0, result.stderr)
        with open(staged) as f:
            self.assertEqual(f.read(), 'zip bytes')

    def test_a_missing_source_is_named_as_it_was_given(self):
        result = self.run_action('copyEntry', self.at('missing.txt'), self.at('dst'), self.home)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn(os.fsencode(self.at('missing.txt')), result.stderr)
        self.assertNotIn(b'/proc/self/fd', result.stderr)


if __name__ == '__main__':
    unittest.main()
