<?php

namespace Tests\Integration\Console;

use App\System;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * A push that could not restore its target's databases keeps their dumps, and every later push to that target refuses
 * to run until they are gone: `project:push-rollbacks:discard` is the way out, where an operator had to remove them
 * by hand inside the core container.
 */
class ProjectPushRollbacksDiscardCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-push-rollbacks-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $root = $this->root;
        $this->app->instance(System::class, new class($root) extends System
        {
            public function __construct(private string $root) {}

            public function pushRollbacksDirPath(): string
            {
                return $this->root;
            }
        });
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_it_removes_the_dumps_kept_for_the_target(): void
    {
        mkdir("{$this->root}/live", 0777, true);
        file_put_contents("{$this->root}/live/live_wp.sql.gz", 'dump');
        mkdir("{$this->root}/other", 0777, true);

        $this->assertSame(0, Artisan::call('project:push-rollbacks:discard', ['project' => 'live', '--force' => true]));

        $this->assertDirectoryDoesNotExist("{$this->root}/live");
        $this->assertDirectoryExists("{$this->root}/other", 'only the named target');
        $this->assertStringContainsString("can be pushed to again", Artisan::output());
    }

    public function test_nothing_kept_is_nothing_to_do(): void
    {
        $this->assertSame(0, Artisan::call('project:push-rollbacks:discard', ['project' => 'live', '--force' => true]));
        $this->assertStringContainsString("No push left rollback dumps for 'live'.", Artisan::output());
    }

    public function test_a_name_that_is_a_path_is_refused(): void
    {
        mkdir("{$this->root}/keep", 0777, true);

        $this->assertSame(1, Artisan::call('project:push-rollbacks:discard', ['project' => '../'.basename($this->root), '--force' => true]));
        $this->assertDirectoryExists("{$this->root}/keep");
    }

    public function test_without_force_and_no_one_to_ask_it_changes_nothing(): void
    {
        mkdir("{$this->root}/live", 0777, true);

        $this->assertSame(1, Artisan::call('project:push-rollbacks:discard', ['project' => 'live', '--no-interaction' => true]));
        $this->assertDirectoryExists("{$this->root}/live");
    }
}
