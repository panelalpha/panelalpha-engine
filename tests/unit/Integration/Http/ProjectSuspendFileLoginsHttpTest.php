<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\SftpAccount;
use App\System;
use App\System\Services\Webserver;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * Suspending a project turns its FTP logins off and leaves its SFTP logins out, ending their open sessions; FTP and
 * SFTP sign in past the web server, so a suspended project still read and wrote its files. Unsuspend gives them back.
 */
class ProjectSuspendFileLoginsHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PASSWD = '/pureftpd/pureftpd.passwd';

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_suspend_turns_the_ftp_logins_off_and_ends_the_ftp_and_sftp_sessions(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        SftpAccount::create(['user_id' => $user->id, 'username' => 'shop_sftp', 'auth_method' => 'password', 'password' => 'secret']);
        $this->broker->hostFile(self::PASSWD, "shop_ftp:\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n");

        $this->putJson('/api/projects/shop/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->assertContains('compose.ftpMakeDatabase', $this->broker->actions());
        $this->assertTrue($this->askedWith('compose.ftpKillSessions', '1001'), 'the FTP sessions of uid 1001 were not ended');
        $this->assertTrue($this->askedWith('compose.sftpKillSessions', 'shop_sftp'), 'the SFTP sessions of shop_sftp were not ended');
        $this->assertContains('compose.sftpSyncLogins', $this->broker->actions());
    }

    public function test_unsuspend_turns_the_ftp_logins_back_on_and_ends_no_session(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $user->status = 'suspended';
        $user->save();
        $this->broker->hostFile(self::PASSWD, "shop_ftp:!\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n");

        $this->putJson('/api/projects/shop/unsuspend')->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertContains('compose.ftpMakeDatabase', $this->broker->actions());
        $this->assertContains('compose.sftpSyncLogins', $this->broker->actions());
        $this->assertFalse($this->askedWith('compose.ftpKillSessions', '1001'));
    }

    public function test_suspend_with_the_ftp_logins_already_off_rebuilds_no_ftp_database(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->broker->hostFile(self::PASSWD, "shop_ftp:!\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n");

        $this->putJson('/api/projects/shop/suspend')->assertOk();

        $this->assertNotContains('compose.ftpMakeDatabase', $this->broker->actions());
        $this->assertTrue($this->askedWith('compose.ftpKillSessions', '1001'));
    }

    /** The broker refuses the engine a write of the passwd file: it belongs to the ftp service. */
    public function test_suspend_locks_the_ftp_logins_of_its_uid_in_the_ftp_service_and_writes_no_passwd_file(): void
    {
        $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $this->broker->hostFile(self::PASSWD, "shop_ftp:\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n"
            ."blog_ftp:\$2y\$10\$bloghash:1002:1002::/home/blog/./::::::::::::\n");

        $this->putJson('/api/projects/shop/suspend')->assertOk();

        $this->assertSame([['locked', 'shop_ftp']], $this->ftpLockRequests());
        $this->assertFalse($this->wrotePasswdFile(), 'the passwd file was written by the engine, which the broker refuses');
    }

    public function test_unsuspend_unlocks_them_in_the_ftp_service_and_writes_no_passwd_file(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001]);
        $user->status = 'suspended';
        $user->save();
        $this->broker->hostFile(self::PASSWD, "shop_ftp:!\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n"
            ."blog_ftp:!\$2y\$10\$bloghash:1002:1002::/home/blog/./::::::::::::\n");

        $this->putJson('/api/projects/shop/unsuspend')->assertOk();

        $this->assertSame([['', 'shop_ftp']], $this->ftpLockRequests());
        $this->assertFalse($this->wrotePasswdFile());
    }

    /** An FTP account added or changed while the file logins are off is held off by the same path. */
    public function test_the_ftp_logins_of_a_project_with_file_logins_off_are_locked_without_writing_the_passwd_file(): void
    {
        $user = $this->makeUser('shop', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001, 'file_logins' => 'off']);
        $this->broker->hostFile(self::PASSWD, "shop_ftp:\$2y\$10\$shophash:1001:1001::/home/shop/./::::::::::::\n");

        $user->project(app(System::class))->ftp()->applySuspension();

        $this->assertSame([['locked', 'shop_ftp']], $this->ftpLockRequests());
        $this->assertFalse($this->wrotePasswdFile());
    }

    /** @return list<list<string>> the flag and logins of each ftpLockLogins request, without the compose file */
    private function ftpLockRequests(): array
    {
        return array_map(static fn (array $values): array => array_slice($values, 1), $this->broker->valuesOf('compose.ftpLockLogins'));
    }

    private function wrotePasswdFile(): bool
    {
        foreach ($this->broker->valuesOf('files.copy') as $values) {
            if (str_ends_with((string) end($values), self::PASSWD)) {
                return true;
            }
        }

        return false;
    }

    private function askedWith(string $action, string $value): bool
    {
        foreach ($this->broker->valuesOf($action) as $values) {
            if (in_array($value, $values, true)) {
                return true;
            }
        }

        return false;
    }
}
