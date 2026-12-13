<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\RestoreBackup;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Deploy\DeployLog\LogStorage;
use App\Models\Task;
use App\System\Services\Webserver;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A change to the install waits for another one on the project and is refused with 409 when that one is still running
 * after the wait (none here), and while a backup or restore of the project is queued or running, before WP-CLI is called.
 */
class WordPressChangeLockHttpTest extends TestCase
{
    use InMemoryDatabase;

    /** @var resource|null the lock a change running in another request holds */
    private $held = null;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['wordpress.change_lock_wait_seconds' => 0]);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        foreach (['shop', 'blog'] as $name) {
            $main = $this->makeMainDomain($this->makeUser($name, ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1001], "{$name}.test"), "{$name}.test");
            $main->setDetails(['php_version' => '8.3']);
            $main->save();
        }
    }

    protected function tearDown(): void
    {
        if ($this->held !== null) {
            flock($this->held, LOCK_UN);
            fclose($this->held);
        }
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_a_change_while_another_runs_on_the_project_is_refused_and_runs_nothing(): void
    {
        $this->holdChangeLock('shop');

        foreach ([
            ['POST', '/api/projects/shop/wp/plugins/akismet/update', []],
            ['POST', '/api/projects/shop/wp/themes/astra/update', []],
            ['PUT', '/api/projects/shop/wp/config/WP_DEBUG', ['value' => 'true', 'raw' => true]],
            ['DELETE', '/api/projects/shop/wp/config/WP_DEBUG', []],
        ] as [$method, $uri, $body]) {
            $this->json($method, $uri, $body)
                ->assertStatus(409)
                ->assertJsonPath('code', 'project_busy')
                ->assertJsonPath('message', "Project 'shop' is busy: another WordPress change is still running. Try again once it has finished.");
        }

        $this->assertSame([], $this->wpCalls());
    }

    public function test_a_change_during_a_backup_or_restore_of_the_project_is_refused_and_runs_nothing(): void
    {
        // A running restore records no pid, which no cancel can stop: its 409 names it without offering a cancel.
        foreach ([
            [CreateBackup::class, Task::STATUS_QUEUED, 'project_busy_task'],
            [RestoreBackup::class, Task::STATUS_RUNNING, 'project_busy'],
        ] as [$job, $status, $code]) {
            Task::query()->delete();
            $task = Task::start(jobType: $job, queue: 'default', username: 'shop', details: ['backup_id' => 1]);
            $task->status = $status;
            $task->save();

            $this->postJson('/api/projects/shop/wp/plugins/akismet/update')
                ->assertStatus(409)
                ->assertJsonPath('code', $code)
                ->assertJsonPath('message', fn (string $message): bool => str_contains($message, "task {$task->id} is {$status}"));
            $this->putJson('/api/projects/shop/wp/config/WP_DEBUG', ['value' => 'true', 'raw' => true])
                ->assertStatus(409)
                ->assertJsonPath('code', $code);
        }

        $this->assertSame([], $this->wpCalls());
    }

    public function test_reads_another_projects_change_and_a_change_after_one_ended_are_not_refused(): void
    {
        $this->broker->answer('account-container.exec', json_encode([['name' => 'akismet', 'status' => 'active']]), 0, '', ['plugin', 'list']);
        $this->holdChangeLock('shop');

        $this->getJson('/api/projects/shop/wp/plugins')->assertOk();
        $this->putJson('/api/projects/blog/wp/config/WP_DEBUG', ['value' => 'true', 'raw' => true])->assertOk();

        flock($this->held, LOCK_UN);
        $this->putJson('/api/projects/shop/wp/config/WP_DEBUG', ['value' => 'true', 'raw' => true])->assertOk();
        $this->putJson('/api/projects/shop/wp/config/WP_CACHE', ['value' => 'true', 'raw' => true])->assertOk();
    }

    /** The lock as another request changing the install holds it, taken where the engine keeps it. */
    private function holdChangeLock(string $project): void
    {
        $directory = (new DeployLogPaths($project))->directory();
        LogStorage::ensureDirectory($directory);
        $this->held = fopen($directory.'/.wordpress.lock', 'c');
        $this->assertTrue(flock($this->held, LOCK_EX | LOCK_NB));
    }

    /** @return list<list<string>> */
    private function wpCalls(): array
    {
        $calls = [];
        foreach ($this->broker->valuesOf('account-container.exec') as $values) {
            $at = array_search('/opt/wp-cli.phar', $values, true);
            if ($at !== false) {
                $calls[] = array_slice($values, $at + 4);
            }
        }

        return $calls;
    }
}
