<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\SftpAccount;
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
