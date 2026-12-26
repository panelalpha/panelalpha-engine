<?php

namespace Tests\Integration\Deploy\DeployLog;

use App\Exceptions\DeployAlreadyRunningException;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\DeployStatus;
use App\Lib\Deploy\DeployLog\LogStorage;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * One deploy at a time per account.
 *
 * An advisory lock on a file rather than a flag in latest.json, because the
 * kernel releases it when the process dies: a deploy killed by an OOM or a
 * restarted php-fpm leaves a status flag saying "running" forever, and the
 * account can never deploy again without someone clearing it by hand.
 */
class DeployLockTest extends TestCase
{
    private string $username = '';

    private DeployLogPaths $paths;

    protected function setUp(): void
    {
        parent::setUp();
        $this->username = 'lock-' . bin2hex(random_bytes(6));
        $this->paths = new DeployLogPaths($this->username);
        // The lock file lives in the account's log directory, which the
        // first deploy would have created.
        (new DeployStatus($this->paths))->write([]);
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->username);
        parent::tearDown();
    }

    public function test_a_lock_can_be_taken(): void
    {
        $lock = new DeployLock($this->paths);
        $lock->acquire();

        $this->assertFileExists($this->paths->lock());

        $lock->release();
    }

    public function test_a_second_deploy_for_the_same_account_is_refused(): void
    {
        $first = new DeployLock($this->paths);
        $first->acquire();

        try {
            $this->expectException(DeployAlreadyRunningException::class);
            (new DeployLock($this->paths))->acquire();
        } finally {
            $first->release();
        }
    }

    public function test_releasing_lets_the_next_deploy_through(): void
    {
        $first = new DeployLock($this->paths);
        $first->acquire();
        $first->release();

        $second = new DeployLock($this->paths);
        $second->acquire();

        $this->addToAssertionCount(1);
        $second->release();
    }

    public function test_another_account_is_not_blocked(): void
    {
        // The lock is per account, or one slow deploy would stop the host.
        $mine = new DeployLock($this->paths);
        $mine->acquire();

        $otherName = 'lock-' . bin2hex(random_bytes(6));
        $otherPaths = new DeployLogPaths($otherName);
        (new DeployStatus($otherPaths))->write([]);
        $theirs = new DeployLock($otherPaths);

        try {
            $theirs->acquire();
            $this->addToAssertionCount(1);
        } finally {
            $theirs->release();
            $mine->release();
            DeployLogger::deleteUserLogs($otherName);
        }
    }

    public function test_an_engine_update_s_turn_at_the_project_is_waited_out(): void
    {
        $update = $this->anotherProcessHolding(DeployLock::HOLDER_ENGINE_UPDATE, 1);

        try {
            $deploy = new DeployLock($this->paths);
            $deploy->acquire();
            $this->assertTrue($deploy->isHeld());
            $deploy->release();
        } finally {
            proc_close($update);
        }
    }

    public function test_an_engine_update_that_stays_at_the_project_is_named(): void
    {
        config(['projects.engine_update_wait_seconds' => 1]);
        $update = $this->anotherProcessHolding(DeployLock::HOLDER_ENGINE_UPDATE, 30);

        try {
            $this->expectException(DeployAlreadyRunningException::class);
            $this->expectExceptionMessage('An engine update is bringing the project of this user up to date.');
            (new DeployLock($this->paths))->acquire();
        } finally {
            proc_terminate($update);
            proc_close($update);
        }
    }

    public function test_a_step_of_the_update_that_asks_for_the_lock_it_holds_does_not_wait_for_itself(): void
    {
        $turn = DeployLock::acquireFor($this->username, DeployLock::HOLDER_ENGINE_UPDATE);
        $started = microtime(true);

        try {
            DeployLock::acquireFor($this->username);
            $this->fail('The lock was given twice.');
        } catch (DeployAlreadyRunningException) {
            $this->assertLessThan(5, microtime(true) - $started);
        } finally {
            $turn->release();
        }
    }

    /** @return resource a process that has the lock by now and keeps it for $seconds */
    private function anotherProcessHolding(string $holder, int $seconds)
    {
        $code = '$lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); fwrite($lock, $argv[2]); fflush($lock); echo "held\n"; sleep((int) $argv[3]);';
        $process = proc_open([PHP_BINARY, '-r', $code, '--', $this->paths->lock(), $holder, (string) $seconds], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->assertSame("held\n", fgets($pipes[1]));

        return $process;
    }

    public function test_is_held_reports_a_lock_another_handle_holds_without_taking_it(): void
    {
        $observer = new DeployLock($this->paths);
        $this->assertFalse($observer->isHeld());

        $holder = new DeployLock($this->paths);
        $holder->acquire();

        try {
            $this->assertTrue($observer->isHeld());
            $this->assertTrue($holder->isHeld());
        } finally {
            $holder->release();
        }

        $this->assertFalse($observer->isHeld(), 'asking must not have taken the lock');
        (new DeployLock($this->paths))->acquire();
        $this->addToAssertionCount(1);
    }

    public function test_is_held_is_false_for_an_account_with_no_log_directory(): void
    {
        $this->assertFalse((new DeployLock(new DeployLogPaths('lock-' . bin2hex(random_bytes(6)))))->isHeld());
    }

    public function test_the_holder_is_named_only_while_it_holds_the_lock(): void
    {
        $this->assertNull(DeployLock::heldBy($this->username));

        $delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);
        $this->assertSame(DeployLock::HOLDER_DELETE, DeployLock::heldBy($this->username));
        $delete->release();
        $this->assertNull(DeployLock::heldBy($this->username));

        // A holder that died left its name in the file; the next one must not inherit it.
        file_put_contents($this->paths->lock(), DeployLock::HOLDER_DELETE);
        $deploy = new DeployLock($this->paths);
        $deploy->acquire();
        try {
            $this->assertNull(DeployLock::heldBy($this->username));
        } finally {
            $deploy->release();
        }
    }

    /**
     * A delete takes the lock before it looks at the account's tasks, so a deploy whose task is running finds it held by a
     * delete that is about to refuse: it waits for it, rather than failing at once and leaving neither.
     */
    public function test_a_deploy_waits_for_a_delete_to_let_go_of_the_lock(): void
    {
        $delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);
        $pauses = 0;

        $free = DeployLock::waitWhileDeleting($this->username, 15, static function () use ($delete, &$pauses): void {
            if (++$pauses === 3) {
                $delete->release();
            }
        });

        $this->assertTrue($free);
        $this->assertSame(3, $pauses);
        $this->assertNull(DeployLock::heldBy($this->username));
    }

    /**
     * A delete removes the account's logs, its lock file with them, and then the row: a project made again under the name
     * deploys while the delete is still finishing. The delete letting go of its lock must leave the new deploy's lock
     * file alone, or the deploy reads as one whose process is gone and the reconcile closes it as failed mid-build.
     */
    public function test_a_delete_letting_go_leaves_the_lock_of_a_deploy_started_after_its_logs_went(): void
    {
        $username = 'lock-' . bin2hex(random_bytes(6));
        $delete = DeployLock::acquireFor($username, DeployLock::HOLDER_DELETE);
        DeployLogger::deleteUserLogs($username);
        $deploy = DeployLogger::start($username);

        try {
            $delete->release();

            $this->assertFileExists((new DeployLogPaths($username))->lock());
            $this->assertTrue(DeployLogger::isLockedFor($username));
            $this->assertNull(DeployLogger::settleOrphaned($username), 'a deploy whose process runs is not closed');
            $this->assertSame(DeployLogger::STATUS_RUNNING, DeployLogger::readLatestFor($username)['status']);
        } finally {
            $deploy->finish(DeployLogger::STATUS_SUCCESS);
            DeployLogger::deleteUserLogs($username);
        }
    }

    public function test_a_lock_that_made_its_directory_still_removes_it_on_release(): void
    {
        $username = 'lock-' . bin2hex(random_bytes(6));
        $paths = new DeployLogPaths($username);

        DeployLock::acquireFor($username, DeployLock::HOLDER_DELETE)->release();

        $this->assertFileDoesNotExist($paths->lock());
        $this->assertDirectoryDoesNotExist($paths->directory());
    }

    public function test_the_wait_for_a_delete_ends_after_its_seconds(): void
    {
        $delete = DeployLock::acquireFor($this->username, DeployLock::HOLDER_DELETE);
        $pauses = 0;

        try {
            $free = DeployLock::waitWhileDeleting($this->username, 2, static function () use (&$pauses): void {
                $pauses++;
            });
        } finally {
            $delete->release();
        }

        $this->assertFalse($free);
        $this->assertSame(10, $pauses, 'five checks a second');
    }

    /** A `pae` command's lock is root's file, so a web worker that opened it for writing answered that nobody holds it. */
    public function test_asking_who_holds_the_lock_opens_it_for_reading_only(): void
    {
        $paths = new DeployLogPaths($this->username);
        LogStorage::ensureDirectory($paths->directory());

        $this->assertNull(DeployLock::heldBy($this->username));
        $this->assertFileDoesNotExist($paths->lock());
    }

    public function test_only_a_delete_is_waited_for(): void
    {
        $pauses = 0;
        $pause = static function () use (&$pauses): void {
            $pauses++;
        };

        $this->assertTrue(DeployLock::waitWhileDeleting($this->username, 15, $pause), 'nobody holds it');
        $backup = DeployLock::acquireFor($this->username, DeployLock::HOLDER_BACKUP);
        try {
            $this->assertTrue(DeployLock::waitWhileDeleting($this->username, 15, $pause), 'a backup is not about to refuse');
        } finally {
            $backup->release();
        }
        $this->assertSame(0, $pauses);
    }

    public function test_a_backup_and_a_restore_leave_their_own_names(): void
    {
        foreach ([DeployLock::HOLDER_BACKUP, DeployLock::HOLDER_RESTORE] as $holder) {
            $lock = DeployLock::acquireFor($this->username, $holder);
            $this->assertSame($holder, DeployLock::heldBy($this->username));
            $lock->release();
            $this->assertNull(DeployLock::heldBy($this->username));
        }
    }

    public function test_a_refused_second_lock_names_the_backup_that_holds_it(): void
    {
        $backup = DeployLock::acquireFor($this->username, DeployLock::HOLDER_BACKUP);

        try {
            $this->expectException(DeployAlreadyRunningException::class);
            $this->expectExceptionMessage('A backup is already running for this user.');
            (new DeployLock($this->paths))->acquire();
        } finally {
            $backup->release();
        }
    }

    public function test_a_refused_second_lock_names_the_restore_that_holds_it(): void
    {
        $restore = DeployLock::acquireFor($this->username, DeployLock::HOLDER_RESTORE);

        try {
            $this->expectException(DeployAlreadyRunningException::class);
            $this->expectExceptionMessage('A restore is already running for this user.');
            (new DeployLock($this->paths))->acquire();
        } finally {
            $restore->release();
        }
    }

    public function test_releasing_a_lock_never_taken_is_harmless(): void
    {
        (new DeployLock($this->paths))->release();

        $this->addToAssertionCount(1);
    }

    public function test_it_reports_a_lock_this_process_holds_and_forgets_it_on_release(): void
    {
        $this->assertFalse(DeployLock::heldByThisProcess($this->username));

        $lock = new DeployLock($this->paths);
        $lock->acquire();
        $this->assertTrue(DeployLock::heldByThisProcess($this->username));

        $lock->release();
        $this->assertFalse(DeployLock::heldByThisProcess($this->username));
    }

    public function test_anothers_lock_is_not_reported_as_this_processes(): void
    {
        $held = fopen($this->paths->lock(), 'c');
        flock($held, LOCK_EX | LOCK_NB);

        try {
            $this->assertFalse(DeployLock::heldByThisProcess($this->username));
            $this->assertTrue((new DeployLock($this->paths))->isHeld());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
    }

    public function test_releasing_twice_is_harmless(): void
    {
        $lock = new DeployLock($this->paths);
        $lock->acquire();
        $lock->release();
        $lock->release();

        $this->addToAssertionCount(1);
    }

    public function test_a_lock_file_it_cannot_open_is_handed_to_www_data_and_opened_again(): void
    {
        $broker = sys_get_temp_dir().'/pa-lock-broker-'.bin2hex(random_bytes(6));
        $requests = $broker.'.requests';
        mkdir($this->paths->lock());
        file_put_contents($broker, "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($requests)."\nrmdir ".escapeshellarg($this->paths->lock())."\n");
        chmod($broker, 0755);
        LocalRoot::answerWith($broker);

        try {
            $lock = new DeployLock($this->paths);
            $lock->acquire();
            $lock->release();
        } finally {
            LocalRoot::answerByBroker();
            $recorded = is_file($requests) ? file($requests, FILE_IGNORE_NEW_LINES) : [];
            @unlink($broker);
            @unlink($requests);
        }

        $this->assertSame(['files.changeOwnerRecursively -- www-data:www-data '.$this->paths->directory()], $recorded);
        $this->assertFileExists($this->paths->lock());
    }
}
