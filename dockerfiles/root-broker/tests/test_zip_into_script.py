"""account.zip's script: zip keeps a descriptor open for every folder level it is in and leaves out what lies below the
level where it runs out, still exiting 0, so it runs with every descriptor it may have.
"""
import os
import shutil
import subprocess
import tempfile
import unittest

import support  # noqa: F401 -- puts the broker on the path
from rootbroker.actions import scripts


class ZipIntoScriptTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix='pa-zip-into-')
        self.archive = os.path.join(self.root, 'tree.zip')

    def tearDown(self):
        shutil.rmtree(self.root)

    def run_script(self, *command, soft=64):
        wrapped = f'ulimit -S -n {soft}; exec sh -c "$@"'
        return subprocess.run(['sh', '-c', wrapped, 'sh', scripts.ZIP_INTO_SCRIPT, 'sh', self.archive, *command],
                              capture_output=True)

    def test_the_command_runs_with_the_hard_descriptor_limit(self):
        hard = subprocess.run(['sh', '-c', 'ulimit -Hn'], capture_output=True, text=True).stdout.strip()
        result = self.run_script('sh', '-c', 'ulimit -n')
        self.assertEqual((result.returncode, result.stdout.decode().strip()), (0, hard))

    def test_the_command_s_exit_code_is_the_script_s(self):
        self.assertEqual(self.run_script('sh', '-c', 'exit 18').returncode, 18)

    def test_a_folder_the_archive_cannot_be_written_into_is_printed_with_exit_6(self):
        self.archive = os.path.join(self.root, 'missing', 'tree.zip')
        result = self.run_script('true')
        self.assertEqual((result.returncode, result.stdout), (6, os.fsencode(os.path.join(self.root, 'missing'))))


if __name__ == '__main__':
    unittest.main()
