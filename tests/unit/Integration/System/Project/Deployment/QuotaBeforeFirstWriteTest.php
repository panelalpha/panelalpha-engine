<?php

namespace Tests\Integration\System\Project\Deployment;

use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\User as ModelsUser;
use App\System\Project as SystemProject;
use App\System\Project\Deployment\DindDeployMechanics;
use App\System\Project\Deployment\TemplateDeployMechanics;
use App\System\Project\Dind;
use App\System\Project\Dind\ShellOperations;
use Mockery;
use Tests\Support\InMemoryDatabase;
use Tests\Support\QuotaHost;
use Tests\Support\RecordingSystem;
use Tests\TestCase;

/**
 * A new account can be handed the uid of one that failed under a one-inode limit, with that quota still on it. The
 * account's own quota was set only after its container had started and written its first file, so every create after
 * the failed one died on the earlier quota.
 */
class QuotaBeforeFirstWriteTest extends TestCase
{
    use InMemoryDatabase;

    private QuotaHost $host;

    private string $username = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->username = 'qfw-'.bin2hex(random_bytes(4));
        $this->host = new QuotaHost;
        $failed = $this->host->addAccount('failedapp');
        $this->host->limitInodes($failed, 1);
        $this->host->writeAs('failedapp');
        $this->host->removeAccount('failedapp');
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        DeployLogger::deleteUserLogs($this->username);
        parent::tearDown();
    }

    public function test_a_template_create_on_a_reused_uid_sets_its_quota_before_the_first_write(): void
    {
        $user = $this->makeUser($this->username);
        $project = $this->projectOnHost($user);

        (new TemplateDeployMechanics($project))->prepareHostingEnvironment();

        $this->assertSame(1000, $this->host->uidOf($this->username));
        $this->assertSame(5000, $this->host->inodeLimit(1000));
    }

    public function test_a_container_create_on_a_reused_uid_sets_its_quota_before_the_first_write(): void
    {
        $project = $this->projectOnHost(Mockery::mock(ModelsUser::class, ['save' => true]));
        $project->shouldReceive('hostingExists')->andReturn(false);

        (new DindDeployMechanics($this->dind($project)))->prepareHostingEnvironment();

        $this->assertSame(1000, $this->host->uidOf($this->username));
        $this->assertSame(5000, $this->host->inodeLimit(1000));
    }

    /** The account's container writes its first files on start, as the account: its error log and session directory. */
    private function projectOnHost(ModelsUser $user): SystemProject&Mockery\MockInterface
    {
        $project = Mockery::mock(SystemProject::class);
        $project->shouldReceive('model')->andReturn($user);
        $project->shouldReceive('createDirectories', 'createFromTemplate', 'fixPermissions', 'waitForAllRunning');
        $project->shouldReceive('syncLinuxUser')->once()->andReturnUsing(function (): array {
            $uid = $this->host->addAccount($this->username);

            return ['UID' => $uid, 'GID' => $uid];
        });
        $project->shouldReceive('configureQuota')->once()->andReturnUsing(function (): bool {
            $this->host->limitInodes((int) $this->host->uidOf($this->username), 5000);

            return true;
        });
        $project->shouldReceive('up')->once()->andReturnUsing(function (): void {
            $this->host->writeAs($this->username);
            $this->host->writeAs($this->username);
        });

        return $project;
    }

    private function dind(SystemProject $project): Dind
    {
        $dind = Mockery::mock(Dind::class);
        $dind->shouldReceive('project')->andReturn($project);
        $dind->shouldReceive('username')->andReturn($this->username);
        $dind->shouldReceive('shell')->andReturnUsing(fn (): ShellOperations => new ShellOperations($dind));
        $dind->shouldReceive('system')->andReturn(new RecordingSystem);
        $dind->shouldReceive('innerDockerIsUp')->andReturn(true);

        return $dind;
    }
}
