<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Project;
use PHPUnit\Framework\TestCase;

/**
 * A rebuild prepares the account through prepareLinuxIsolation(), which for a running account also puts a disk or inode
 * limit changed since the account started on the filesystem.
 */
class ProjectRebuildQuotaTest extends TestCase
{
    public function test_a_running_account_has_its_quota_set_again(): void
    {
        $project = $this->project(running: true);

        $project->prepareLinuxIsolation();

        $this->assertSame(['syncLinuxUser', 'configureQuota'], $project->calls);
    }

    public function test_a_stopped_account_is_set_up_with_its_quota_as_before(): void
    {
        $project = $this->project(running: false);

        $project->prepareLinuxIsolation();

        $this->assertSame(['createHomeDir', 'createProjectDir', 'syncLinuxUser', 'configureQuota'], $project->calls);
    }

    /** @return Project&object{calls: list<string>} */
    private function project(bool $running): Project
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'default', 'disk_space_limit' => 200, 'inodes_limit' => 2000]);

        return new class (new System(), $model, $running) extends Project {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(System $system, ModelsUser $model, private bool $running)
            {
                parent::__construct($system, $model);
            }

            public function isRunning(): bool
            {
                return $this->running;
            }

            public function createHomeDir(): void
            {
                $this->calls[] = 'createHomeDir';
            }

            public function createProjectDir(): void
            {
                $this->calls[] = 'createProjectDir';
            }

            public function syncLinuxUser(): array
            {
                $this->calls[] = 'syncLinuxUser';

                return [];
            }

            public function configureQuota(): bool
            {
                $this->calls[] = 'configureQuota';

                return true;
            }
        };
    }
}
