<?php

namespace Tests\Integration\System\Project;

use App\Models\FtpAccount;
use App\Models\SftpAccount;
use App\Models\User;
use App\System\Privileged;
use App\System\Services\Sftp;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A project's FTP and SFTP accounts are locked while it is suspended or its file logins are off, as for an archived
 * client, and come back with the same password and key.
 */
class FileLoginsTest extends TestCase
{
    use InMemoryDatabase;

    private const HASH = '$6$salt$storedhash';

    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExampleKey alice@laptop';

    private FileLoginsSystem $system;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->system = new FileLoginsSystem();
        $this->alice = $this->makeUser('alice', ['UID' => 1001, 'GID' => 1001]);
        SftpAccount::create([
            'user_id' => $this->alice->id, 'username' => 'alice_sftp', 'auth_method' => 'password,public_key',
            'password' => self::HASH, 'public_key' => self::KEY,
        ]);
        FtpAccount::create(['user_id' => $this->alice->id, 'user' => 'ftp@alice.test', 'directory' => '/']);
    }

    public function test_a_suspended_project_s_logins_are_locked_and_its_open_sessions_end(): void
    {
        $this->setAliceStatus('suspended');

        $this->alice->project($this->system)->fileLogins()->apply();

        $this->assertSame($this->line('!'.self::HASH, ''), $this->system->loginsConf);
        $services = Privileged::engineServices($this->system->composeFilePath());
        $this->assertContains($services->sftpSyncLogins(), $this->system->commands);
        $this->assertContains($services->sftpKillSessions(['alice_sftp']), $this->system->commands);
        $this->assertContains($services->ftpLockLogins(true, ['ftp@alice.test']), $this->system->commands);
        $this->assertContains($services->ftpKillSessions(1001), $this->system->commands);
        $this->assertGreaterThan(
            array_search($services->ftpLockLogins(true, ['ftp@alice.test']), $this->system->commands, true),
            array_search($services->ftpMakeDatabase(), $this->system->commands, true),
            'pure-ftpd reads the database, not the passwd file',
        );
    }

    public function test_an_unsuspended_project_logs_in_again_with_the_same_password_and_key(): void
    {
        $this->setAliceStatus('suspended');
        $this->alice->project($this->system)->fileLogins()->apply();
        $this->system->commands = [];

        $this->setAliceStatus('active');
        $this->alice->project($this->system)->fileLogins()->apply();

        $this->assertSame($this->line(self::HASH, self::KEY), $this->system->loginsConf);
        $services = Privileged::engineServices($this->system->composeFilePath());
        $this->assertContains($services->ftpLockLogins(false, ['ftp@alice.test']), $this->system->commands);
        $this->assertNotContains($services->sftpKillSessions(['alice_sftp']), $this->system->commands);
        $this->assertNotContains($services->ftpKillSessions(1001), $this->system->commands);
    }

    /** The archive's switch: off without a suspension, and an unsuspend does not bring the logins back while it is off. */
    public function test_switched_off_logins_stay_off_through_an_unsuspend_and_come_back_when_switched_on(): void
    {
        $logins = $this->alice->project($this->system)->fileLogins();
        $logins->turn(false);
        $logins->apply();
        $this->assertSame($this->line('!'.self::HASH, ''), $this->system->loginsConf);
        $this->assertSame('active', $this->alice->refresh()->status);

        $this->setAliceStatus('suspended');
        $this->setAliceStatus('active');
        $this->alice->project($this->system)->fileLogins()->apply();
        $this->assertSame($this->line('!'.self::HASH, ''), $this->system->loginsConf);

        $logins = $this->alice->refresh()->project($this->system)->fileLogins();
        $logins->turn(true);
        $logins->apply();
        $this->assertSame($this->line(self::HASH, self::KEY), $this->system->loginsConf);
    }

    /** Switched on while still suspended, the logins wait for the unsuspend. */
    public function test_logins_switched_on_while_suspended_stay_off_until_the_unsuspend(): void
    {
        $this->setAliceStatus('suspended');
        $logins = $this->alice->project($this->system)->fileLogins();
        $logins->turn(false);
        $logins->turn(true);
        $logins->apply();

        $this->assertSame($this->line('!'.self::HASH, ''), $this->system->loginsConf);
        $services = Privileged::engineServices($this->system->composeFilePath());
        $this->assertContains($services->ftpLockLogins(true, ['ftp@alice.test']), $this->system->commands);
    }

    /** logins.conf is written again on an engine update or `system:sftp:rebuild`; it keeps the lock. */
    public function test_a_rebuild_of_logins_conf_keeps_a_suspended_project_locked(): void
    {
        $this->setAliceStatus('suspended');

        $this->system->sftp()->rebuildSftpAccounts();

        $this->assertSame($this->line('!'.self::HASH, ''), $this->system->loginsConf);
    }

    /**
     * A switch read the project, saved it and applied what it had read: one saved just before by another request was
     * undone on the FTP side. The apply follows the row as it is saved.
     */
    public function test_the_apply_follows_the_saved_switch_not_the_model_it_was_given(): void
    {
        $stale = User::query()->findOrFail($this->alice->id);
        $this->alice->project($this->system)->fileLogins()->turn(false);

        $stale->project($this->system)->fileLogins()->apply();

        $this->assertSame($this->line('!'.self::HASH, ''), $this->system->loginsConf);
        $services = Privileged::engineServices($this->system->composeFilePath());
        $this->assertContains($services->ftpLockLogins(true, ['ftp@alice.test']), $this->system->commands);
        $this->assertNotContains($services->ftpLockLogins(false, ['ftp@alice.test']), $this->system->commands);
        $this->assertContains($services->sftpKillSessions(['alice_sftp']), $this->system->commands);
        $this->assertContains($services->ftpKillSessions(1001), $this->system->commands);
    }

    /**
     * Every project shares logins.conf: two rebuilds side by side each wrote the rows they had read, and the later
     * write put back a login the other had just locked. A rebuild waits for the one running.
     */
    public function test_a_rebuild_of_logins_conf_waits_for_the_one_running(): void
    {
        config(['limits.create_lock_wait_seconds' => 0]);
        $running = Cache::lock(Sftp::LOGINS_LOCK, 30);
        $this->assertTrue($running->get());

        try {
            foreach ([
                fn () => $this->system->sftp()->rebuildSftpAccounts(),
                fn () => $this->alice->project($this->system)->sftp()->rebuild(),
            ] as $rebuild) {
                try {
                    $rebuild();
                    $this->fail('A rebuild ran beside another one.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('still running', $e->getMessage());
                }
            }
        } finally {
            $running->release();
        }

        $this->assertNull($this->system->loginsConf);

        $this->system->sftp()->rebuildSftpAccounts();
        $this->assertSame($this->line(self::HASH, self::KEY), $this->system->loginsConf);
    }

    /** pure-pw writes a new or changed login unlocked. */
    public function test_an_ftp_password_changed_while_the_logins_are_off_is_locked_again(): void
    {
        $this->setAliceStatus('suspended');

        $this->assertTrue($this->alice->project($this->system)->ftp()->update('ftp@alice.test', 'n3w-Secret!', null));

        $services = Privileged::engineServices($this->system->composeFilePath());
        $set = array_search($services->ftpSetPassword('ftp@alice.test'), $this->system->commands, true);
        $lock = array_search($services->ftpLockLogins(true, ['ftp@alice.test']), $this->system->commands, true);
        $this->assertIsInt($set);
        $this->assertIsInt($lock, 'the new password logs in while the logins are off');
        $this->assertGreaterThan($set, $lock);
    }

    public function test_a_project_without_ftp_or_sftp_accounts_asks_no_service(): void
    {
        $bob = $this->makeUser('bob', ['UID' => 1002, 'GID' => 1002]);
        $bob->status = 'suspended';
        $bob->save();

        $bob->project($this->system)->fileLogins()->apply();

        $this->assertSame([], $this->system->commands);
    }

    private function setAliceStatus(string $status): void
    {
        $this->alice->status = $status;
        $this->alice->save();
    }

    private function line(string $password, string $key): string
    {
        return "alice_sftp:{$password}:1001:1001:{$this->system->projectHomeDirPath('alice')}:{$key}\n";
    }
}
