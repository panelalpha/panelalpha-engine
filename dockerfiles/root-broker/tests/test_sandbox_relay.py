"""The relay socket the confined docker client connects to: handed to the account as its own, and a relay that
cannot be made or handed over leaves nothing behind in RUN.

The account's quota takes the socket's inode like any other file's: an account at its disk or file (inode) limit
refuses the chown with EDQUOT, which the broker used to answer as the bare kernel line `pa-root: Disk quota
exceeded` (Monitoring problem group f6e0c317931f7765).
"""

import errno
import os
import shutil
import stat
import tempfile
import unittest
from unittest import mock

import support
from rootbroker import sandbox
from rootbroker.dockerapi import Failed


class Account:
    def __init__(self, name='acme', uid=support.UID, gid=support.GID):
        self.name = name
        self.uid = uid
        self.gid = gid


class RelayTest(unittest.TestCase):
    def setUp(self):
        self.run = tempfile.mkdtemp(prefix='relay-run-')
        self.addCleanup(shutil.rmtree, self.run, ignore_errors=True)
        patcher = mock.patch.object(sandbox, 'RUN', self.run)
        patcher.start()
        self.addCleanup(patcher.stop)

    @support.needs_root
    def test_the_socket_is_the_accounts_and_private(self):
        relay = sandbox.Relay(lambda: None, Account())
        try:
            path = relay.path
            self.assertEqual(sorted(os.listdir(relay.directory)), ['docker.sock', 'root'])
            self.assertEqual(stat.S_IMODE(os.stat(path).st_mode), 0o600)
            self.assertEqual((os.stat(path).st_uid, os.stat(path).st_gid), (support.UID, support.GID))
        finally:
            relay.close()

    def test_closing_the_relay_removes_its_directory(self):
        with mock.patch.object(sandbox, 'CONFINED', False):
            relay = sandbox.Relay(lambda: None, Account())
        self.assertEqual(os.listdir(self.run), [relay.directory.rsplit('/', 1)[1]])
        relay.close()
        self.assertEqual(os.listdir(self.run), [])

    def test_an_account_at_its_quota_is_named_and_nothing_is_left_behind(self):
        denied = OSError(errno.EDQUOT, 'Disk quota exceeded', os.path.join(self.run, 'acme-x', 'docker.sock'))
        with mock.patch.object(sandbox.os, 'chown', side_effect=denied):
            with self.assertRaises(Failed) as raised:
                sandbox.Relay(lambda: None, Account())

        self.assertEqual(
            'the account acme is at its disk or inode limit, so the docker client cannot be given its socket: '
            'Disk quota exceeded',
            str(raised.exception),
        )
        self.assertEqual(os.listdir(self.run), [])

    def test_another_error_on_the_chown_is_not_worded_as_the_quota(self):
        denied = OSError(errno.EPERM, 'Operation not permitted', '/run/panelalpha-compose/x/docker.sock')
        with mock.patch.object(sandbox.os, 'chown', side_effect=denied):
            with self.assertRaises(OSError) as raised:
                sandbox.Relay(lambda: None, Account())

        self.assertNotIsInstance(raised.exception, Failed)
        self.assertEqual(errno.EPERM, raised.exception.errno)
        self.assertEqual(os.listdir(self.run), [])

    def test_a_socket_that_cannot_be_bound_leaves_nothing_behind(self):
        listener = mock.Mock()
        listener.bind.side_effect = OSError(errno.ENOSPC, 'No space left on device')
        with mock.patch.object(sandbox.socket, 'socket', return_value=listener):
            with self.assertRaises(OSError):
                sandbox.Relay(lambda: None, Account())

        self.assertEqual(os.listdir(self.run), [])
