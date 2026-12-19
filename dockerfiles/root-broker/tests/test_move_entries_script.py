"""account.moveEntriesInto and copyEntry on a real tree, with mv or cp failing part-way as a full quota or a path over
PATH_MAX makes them: what they did is undone, so a refused request leaves both folders as they were.

A stand-in for mv or cp, first on PATH, runs the real one on part of what it was given and then fails.
"""
import os
import shutil
import subprocess
import tempfile
import unittest

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import account

# mv -t . -- a b c ...: the first two moved for real, then one "Disk quota exceeded" line for each other one.
QUOTA_MV = '''#!/bin/sh
if [ "$1" = -t ] && [ "$2" = . ] && [ "$3" = -- ]; then
    shift 3; n=0
    for e; do
        n=$((n + 1))
        if [ "$n" -le 2 ]; then /bin/mv -t . -- "$e"; else echo "mv: cannot overwrite './${e##*/}': Disk quota exceeded" >&2; fi
    done
    exit 1
fi
exec /bin/mv "$@"
'''

# cp -a ...: the real copy, then a failure, as a tree deeper than PATH_MAX makes cp stop part-way.
LONG_NAME_CP = '''#!/bin/sh
/bin/cp "$@"
echo "cp: cannot create directory 'deep': File name too long" >&2
exit 1
'''


class MoveEntriesScriptTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix='pa-move-entries-')
        self.home = os.path.join(self.root, 'home')
        self.bin = os.path.join(self.root, 'bin')
        os.makedirs(self.at('src'))
        os.makedirs(self.at('dst'))
        os.mkdir(self.bin)
        for name in ('one', 'two', 'three', 'four', 'five'):
            self.write(self.at('src', name), name)

    def tearDown(self):
        shutil.rmtree(self.root)

    def at(self, *names):
        return os.path.join(self.home, *names)

    @staticmethod
    def write(path, text):
        with open(path, 'w') as f:
            f.write(text)

    def stand_in(self, name, text):
        path = os.path.join(self.bin, name)
        self.write(path, text)
        os.chmod(path, 0o755)

    def run_action(self, name, *values):
        environment = {**os.environ, 'PATH': self.bin + os.pathsep + os.environ.get('PATH', ''), 'LC_ALL': 'C'}
        return subprocess.run(account.ACTIONS[name].build(*values), capture_output=True, env=environment)

    def test_a_move_the_quota_stops_part_way_moves_everything_back_and_says_so_in_one_line(self):
        self.stand_in('mv', QUOTA_MV)
        self.write(self.at('dst', 'kept'), 'mine')

        result = self.run_action('moveEntriesInto', self.at('src'), self.at('dst'), '1', self.home)

        self.assertEqual(result.returncode, 1)
        self.assertEqual(result.stderr.decode().splitlines(), ['mv: Disk quota exceeded; nothing was moved'])
        self.assertEqual(sorted(os.listdir(self.at('src'))), ['five', 'four', 'one', 'three', 'two'])
        self.assertEqual(os.listdir(self.at('dst')), ['kept'])

    def test_a_move_puts_new_names_in_and_replaces_taken_ones_only_with_override(self):
        self.write(self.at('dst', 'one'), 'theirs')

        kept = self.run_action('moveEntriesInto', self.at('src'), self.at('dst'), '0', self.home)

        self.assertEqual(kept.returncode, 0, kept.stderr)
        self.assertEqual(os.listdir(self.at('src')), ['one'])
        with open(self.at('dst', 'one')) as f:
            self.assertEqual(f.read(), 'theirs')

        replaced = self.run_action('moveEntriesInto', self.at('src'), self.at('dst'), '1', self.home)

        self.assertEqual(replaced.returncode, 0, replaced.stderr)
        self.assertEqual(os.listdir(self.at('src')), [])
        self.assertEqual(sorted(os.listdir(self.at('dst'))), ['five', 'four', 'one', 'three', 'two'])
        with open(self.at('dst', 'one')) as f:
            self.assertEqual(f.read(), 'one')

    def test_a_move_of_names_with_spaces_newlines_and_dots_moves_them_all(self):
        for name in ('with space', 'new\nline', '.hidden', '-dash'):
            self.write(self.at('src', name), 'x')

        result = self.run_action('moveEntriesInto', self.at('src'), self.at('dst'), '1', self.home)

        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(os.listdir(self.at('src')), [])
        self.assertEqual(len(os.listdir(self.at('dst'))), 9)

    def test_a_copy_that_fails_part_way_leaves_no_partial_copy(self):
        self.stand_in('cp', LONG_NAME_CP)

        onto = self.run_action('copyEntry', self.at('src'), self.at('copy'), self.home)
        into = self.run_action('copyEntry', self.at('src'), self.at('dst') + '/', self.home)

        self.assertEqual((onto.returncode, into.returncode), (1, 1))
        self.assertFalse(os.path.lexists(self.at('copy')))
        self.assertEqual(os.listdir(self.at('dst')), [])

    def test_a_copy_that_fails_into_a_folder_already_there_leaves_that_folder(self):
        self.stand_in('cp', LONG_NAME_CP)
        os.mkdir(self.at('dst', 'src'))
        self.write(self.at('dst', 'src', 'mine'), 'mine')

        result = self.run_action('copyEntry', self.at('src'), self.at('dst'), self.home)

        self.assertEqual(result.returncode, 1)
        self.assertTrue(os.path.isfile(self.at('dst', 'src', 'mine')))


if __name__ == '__main__':
    unittest.main()
