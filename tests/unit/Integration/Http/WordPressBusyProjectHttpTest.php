<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\RebuildProject;
use App\Jobs\RestoreBackup;
use App\Models\Task;
use App\Models\User;
use App\System\Services\Webserver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * While a restore, backup, rebuild or push of the project is queued or running, a write on any /wp/* route is the busy
 * 409, and WP-CLI is not run; reads still pass, and another project is not held up.
 */
class WordPressBusyProjectHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        foreach (['shop', 'other'] as $name) {
            $main = $this->makeMainDomain($this->makeUser($name, ['template' => 'wordpress', 'UID' => 1001, 'GID' => 1001], "{$name}.test"), "{$name}.test");
            $main->setDetails(['php_version' => '8.3']);
            $main->save();
        }
        $this->broker->answer('account-container.exec', json_encode([['ID' => 1, 'user_login' => 'admin']]), match: ['user', 'list']);
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, array<string, mixed>}> */
    public static function writes(): array
    {
        return [
            'user update' => ['PUT', '/wp/users/admin', ['role' => 'editor']],
            'user create' => ['POST', '/wp/users', ['login' => 'h', 'email' => 'h@example.test', 'password' => 'long-password']],
            'option' => ['PUT', '/wp/options/blogname', ['value' => 'Shop']],
            'plugin activate' => ['POST', '/wp/plugins/hello/activate', []],
            'theme activate' => ['POST', '/wp/themes/astra/activate', []],
            'command' => ['POST', '/wp/command', ['args' => ['option', 'get', 'blogname']]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('writes')]
    public function test_a_write_during_a_restore_is_the_busy_409_and_runs_no_wp_cli(string $method, string $uri, array $body): void
    {
        $this->taskOf('shop', RestoreBackup::class, Task::STATUS_RUNNING);

        $this->json($method, '/api/projects/shop'.$uri, $body)->assertStatus(409);

        $this->assertSame([], $this->broker->valuesOf('account-container.exec'), 'WP-CLI is not run');
    }

    public function test_a_write_while_a_backup_or_a_rebuild_is_queued_is_refused_too(): void
    {
        foreach ([CreateBackup::class, RebuildProject::class] as $job) {
            $task = $this->taskOf('shop', $job, Task::STATUS_QUEUED);

            $this->putJson('/api/projects/shop/wp/users/admin', ['role' => 'editor'])->assertStatus(409);

            $task->status = Task::STATUS_COMPLETED;
            $task->save();
        }
        $this->assertSame([], $this->broker->valuesOf('account-container.exec'));
    }

    public function test_a_write_while_a_push_lands_on_the_project_is_refused(): void
    {
        $shop = User::findByUsernameOrFail('shop');
        $shop->setDetails(['async_status' => ['push' => 'running']]);
        $shop->save();

        $this->putJson('/api/projects/shop/wp/options/blogname', ['value' => 'Shop'])->assertStatus(409);
        $this->assertSame([], $this->broker->valuesOf('account-container.exec'));
    }

    public function test_reads_and_another_project_are_not_held_up(): void
    {
        $this->taskOf('shop', RestoreBackup::class, Task::STATUS_RUNNING);

        $this->getJson('/api/projects/shop/wp/users')->assertOk();
        $this->postJson('/api/projects/other/wp/users', ['login' => 'h', 'email' => 'h@example.test', 'password' => 'long-password'])
            ->assertStatus(200);
    }

    private function taskOf(string $project, string $job, string $status): Task
    {
        $task = Task::start(jobType: $job, queue: 'default', username: $project, details: ['backup_id' => 1]);
        $task->status = $status;
        $task->save();

        return $task;
    }
}
