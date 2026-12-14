<?php

namespace Tests\Integration\System\Project;

use App\System;
use App\System\Services\Sftp;
use App\System\Services\Webserver;
use Mockery;
use RuntimeException;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\QuotaHost;
use Tests\TestCase;

/**
 * The kernel keeps a quota by uid, and userdel leaves it there. A create that failed under a small limit rolled back
 * with its quota still on the uid, and every later create was handed that uid and failed on its first file.
 */
class QuotaReleasedWithAccountTest extends TestCase
{
    use InMemoryDatabase;

    private string $home;

    private string $projectDir;

    private QuotaHost $host;

    private const OVER_QUOTA = "mkdir: cannot create directory './public_html': Disk quota exceeded";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->host = new QuotaHost;
        $this->home = sys_get_temp_dir().'/pa-quota-home-'.bin2hex(random_bytes(4));
        $this->projectDir = sys_get_temp_dir().'/pa-quota-project-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        @rmdir($this->home);
        @rmdir($this->projectDir);
        parent::tearDown();
    }

    public function test_a_delete_clears_the_quota_before_the_account_goes(): void
    {
        $uid = $this->host->addAccount('quotaapp');
        $this->host->limitInodes($uid, 1);

        $this->system()->project($this->makeUser('quotaapp', ['inodes_limit' => 1]))->destroy();

        $this->assertQuotaClearedBeforeUserdel('quotaapp');
        $this->assertSame(0, $this->host->inodeLimit($uid));
    }

    public function test_a_create_rolled_back_by_its_deploy_clears_the_quota_before_the_account_goes(): void
    {
        $uid = $this->host->addAccount('quotaapp');
        $this->host->limitInodes($uid, 1);

        $this->system()->project($this->makeUser('quotaapp', ['inodes_limit' => 1]))->delete();

        $this->assertQuotaClearedBeforeUserdel('quotaapp');
        $this->assertSame(0, $this->host->inodeLimit($uid));
    }

    public function test_a_failed_provision_clears_its_quota_before_the_account_goes(): void
    {
        $this->failCreate();

        $this->assertContains('users.setQuota quotaapp 0 1 /home', $this->host->requests);
        $this->assertQuotaClearedBeforeUserdel('quotaapp');
        $this->assertSame(0, $this->host->inodeLimit(1000));
    }

    public function test_the_next_account_on_a_failed_creates_uid_writes_freely(): void
    {
        $this->failCreate();

        $this->system()->project($this->makeUser('nextapp'))->syncLinuxUser();

        $this->assertSame(1000, $this->host->uidOf('nextapp'));
        $this->host->writeAs('nextapp');
        $this->host->writeAs('nextapp');
        $this->addToAssertionCount(1);
    }

    /** A create under a one-inode limit, which fails on the first file it makes once that limit is set. */
    private function failCreate(): void
    {
        try {
            $this->system()->project($this->makeUser('quotaapp', ['inodes_limit' => 1]))->provision();
        } catch (RuntimeException $e) {
            $this->assertSame(self::OVER_QUOTA, $e->getMessage());

            return;
        }
        $this->fail('The create was expected to fail.');
    }

    private function assertQuotaClearedBeforeUserdel(string $name): void
    {
        $requests = $this->host->requests;
        $reset = array_search("users.setQuota {$name} 0 0 /home", $requests, true);
        $userdel = array_search("users.delete {$name}", $requests, true);
        $this->assertNotFalse($userdel, 'the account was not removed');
        $this->assertNotFalse($reset, 'the quota was not cleared');
        $this->assertLessThan($userdel, $reset, 'the quota was cleared after the account was gone');
    }

    private function system(): System
    {
        $sftp = Mockery::mock(Sftp::class);
        $sftp->shouldReceive('endSessions');
        $webserver = Mockery::mock(Webserver::class);
        $webserver->shouldReceive('deleteDomainsConfigs', 'deleteDomainsLogsDirs');
        // The first thing a php_hosting create renders, after its quota was set.
        $webserver->shouldReceive('phpServingWebserver')->andThrow(new RuntimeException(self::OVER_QUOTA));

        $system = Mockery::mock(System::class)->makePartial();
        $system->shouldReceive('sftp')->andReturn($sftp);
        $system->shouldReceive('webserver')->andReturn($webserver);
        $system->shouldReceive('projectDirPath')->andReturn($this->projectDir);
        $system->shouldReceive('projectHomeDirPath')->andReturn($this->home);
        $system->shouldReceive('runProcessOnHost', 'runProcess')->andReturnUsing(
            fn (array $cmd) => $this->host->answer($cmd) ?? FakeProcess::forCommand($cmd)
        );
        $system->shouldReceive('execOnHost', 'exec')->andReturnUsing(
            fn (array $cmd): string => ($this->host->answer($cmd) ?? FakeProcess::ok())->getOutput()
        );

        return $system;
    }
}
