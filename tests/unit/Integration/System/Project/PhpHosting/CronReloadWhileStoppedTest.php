<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Exceptions\DockerErrorException;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A cron job change is written to the crontab before cron is reloaded, and the account container's cron reads that
 * file when it starts. A stopped or still installing container defers the reload instead of failing a saved change
 * (503 `container … is not running` for a job that was already saved and later ran).
 *
 * The deferral is logged through the Log facade, so this runs on the application TestCase with Log spied.
 */
class CronReloadWhileStoppedTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/pa-php-cron-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/users/alice/services', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->root]))->run();
        parent::tearDown();
    }

    public function test_a_stopped_account_container_defers_the_cron_reload(): void
    {
        Log::spy();
        $system = $this->system('Error response from daemon: container alice is not running');

        $this->project($system)->reloadCron();

        $this->assertCount(1, $system->asked, 'the reload was tried once');
        Log::shouldHaveReceived('info')->once();
    }

    public function test_a_restarting_account_container_defers_the_cron_reload(): void
    {
        Log::spy();
        $system = $this->system('Error response from daemon: Container alice is restarting, wait until the container is running');

        $this->project($system)->reloadCron();

        $this->assertCount(1, $system->asked);
        Log::shouldHaveReceived('info')->once();
    }

    public function test_any_other_docker_error_still_fails_the_reload(): void
    {
        Log::spy();
        $system = $this->system('Error response from daemon: OCI runtime exec failed: exec failed: unable to start container process');

        $this->expectException(DockerErrorException::class);
        $this->project($system)->reloadCron();
    }

    private function project(System $system): PhpHosting
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $model->setRelation('domains', new \Illuminate\Database\Eloquent\Collection());
        $runtime = (new ProjectAggregate($system, $model))->runtime();
        $this->assertInstanceOf(PhpHosting::class, $runtime);

        return $runtime;
    }

    /** Every command into the account container answers as docker did with $error. */
    private function system(string $error): System
    {
        return new class ($this->root, $error) extends System {
            /** @var list<string|list<string>> */
            public array $asked = [];

            public function __construct(private string $engineRoot, private string $error)
            {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->engineRoot . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->asked[] = $cmd;

                throw new DockerErrorException($this->error);
            }
        };
    }
}
