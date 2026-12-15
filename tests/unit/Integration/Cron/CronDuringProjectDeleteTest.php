<?php

namespace Tests\Integration\Cron;

use App\Exceptions\ProblemException;
use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Project\ProjectDeleter;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project\CrontabLock;
use ArrayObject;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A cron change racing a project delete: one that starts once the delete holds the project is refused before it
 * writes, and the delete waits for one already writing, so no job lands in the crontab of an account being removed.
 */
class CronDuringProjectDeleteTest extends TestCase
{
    use InMemoryDatabase;

    private const JOB = [
        'command' => 'echo late',
        'minute' => '5',
        'hour' => '*',
        'day_of_month' => '*',
        'month' => '*',
        'day_of_week' => '*',
    ];

    private const CRONTAB = "MAILTO=\"\"\n1 2 * * * echo kept\n";

    private string $root;

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['cron.crontab_lock_wait_seconds' => 0]);
        Queue::fake();
        $this->name = 'crondel'.bin2hex(random_bytes(3));
        $this->root = sys_get_temp_dir().'/pa-cron-delete-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/engine/users/'.$this->name.'/crontabs', 0777, true);
        file_put_contents($this->root.'/engine/users/'.$this->name.'/docker-compose.yml', '');
        file_put_contents($this->crontab(), self::CRONTAB);
        $this->app->instance(System::class, $this->system());
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->name);
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_job_created_while_the_project_is_being_deleted_is_refused_and_not_written(): void
    {
        $this->makeUser($this->name, ['template' => 'default', 'UID' => 1003, 'GID' => 1003]);
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);

        try {
            $this->postJson("/api/projects/{$this->name}/cron-jobs", self::JOB)
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
            $this->putJson("/api/projects/{$this->name}/cron-jobs/abc", self::JOB)
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
        } finally {
            $delete->release();
        }

        $this->assertSame(self::CRONTAB, file_get_contents($this->crontab()));
    }

    public function test_a_delete_waits_for_a_cron_change_already_writing_and_removes_nothing_meanwhile(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $destroyed = new ArrayObject;
        $writing = Cache::lock(CrontabLock::key($this->name), CrontabLock::SECONDS);
        $this->assertTrue($writing->get());

        try {
            $this->deleter($destroyed)->delete($user);
            $this->fail('the delete ran while a cron change was writing');
        } catch (ProblemException $e) {
            $this->assertSame('crontab_busy', $e->problems[0]['code']);
        } finally {
            $writing->release();
        }

        $this->assertSame([], $destroyed->getArrayCopy());
        $this->assertNull(DeployLock::heldBy($this->name), 'the refused delete released the project');
        $this->assertTrue(Cache::lock(CrontabLock::key($this->name), 1)->get(), 'the delete left the crontab lock free');
    }

    private function crontab(): string
    {
        return $this->root.'/engine/users/'.$this->name.'/crontabs/www-data';
    }

    private function deleter(ArrayObject $destroyed): ProjectDeleter
    {
        return new class($destroyed) extends ProjectDeleter
        {
            public function __construct(private ArrayObject $destroyed)
            {
                parent::__construct();
            }

            protected function destroy(User $user, bool $keepBackups): array
            {
                $this->destroyed->append($user->username);

                return [];
            }
        };
    }

    /** The engine dir under a temp root; the crontab is read and written there, every other command answers empty. */
    private function system(): System
    {
        return new class($this->root) extends System
        {
            public function __construct(private string $root) {}

            public function engineDirPath(): string
            {
                return $this->root.'/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function fileGetContents(string $path): string
                    {
                        return (string) file_get_contents($path);
                    }

                    public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        file_put_contents($path, $contents);
                    }
                };
            }
        };
    }
}
