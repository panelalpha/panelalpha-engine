<?php

namespace Tests\Integration\Http;

use App\Exceptions\DeployBusyException;
use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\CreateBackup;
use App\Jobs\DeployProject;
use App\Jobs\ImportMysqlDatabase;
use App\Jobs\RebuildProject;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FileLoginsSystem;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * Work a suspend raced. A PHP hosting project took a suspend while its rebuild, its create deploy or a database import
 * still wrote into it; a phpMyAdmin query started before the suspend committed after it; and two suspends or
 * unsuspends of one project ran their steps over each other.
 */
class ProjectSuspendRacesHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        config(['projects.suspension_lock_wait_seconds' => 0]);
        $this->withoutMiddleware(Authenticate::class);

        $this->makeUser('alice', ['UID' => 1001, 'GID' => 1001, 'template' => 'default', 'mysql_prefix' => 'alice_']);

        $this->mysql = new RecordingMysql;
        $this->app->instance(System::class, new class($this->mysql) extends FileLoginsSystem
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->app->instance(SiteDatabase::class, new class extends SiteDatabase
        {
            public function nameOf(User $user): ?string
            {
                return null;
            }

            public function userOf(User $user): ?string
            {
                return null;
            }
        });
    }

    public function test_a_suspend_while_the_rebuild_of_a_php_hosting_project_is_queued_is_refused(): void
    {
        $rebuild = $this->task(RebuildProject::class, ['action' => 'rebuild']);

        $response = $this->putJson('/api/projects/alice/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', DeployBusyException::TASK);
        $this->assertStringContainsString("rebuild task {$rebuild->id} is queued", (string) $response->json('message'));
        $this->assertSame('active', $this->alice()->status);
    }

    public function test_a_suspend_while_the_create_deploy_of_a_php_hosting_project_is_queued_is_refused(): void
    {
        $this->task(DeployProject::class, []);

        $response = $this->putJson('/api/projects/alice/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('active', $this->alice()->status);
    }

    public function test_an_unsuspend_while_a_rebuild_is_queued_is_refused(): void
    {
        $this->suspendAlice();
        $this->task(RebuildProject::class, ['action' => 'rebuild']);

        $response = $this->putJson('/api/projects/alice/unsuspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('suspended', $this->alice()->status);
    }

    public function test_a_suspend_while_a_mysql_import_is_queued_is_refused(): void
    {
        $import = $this->task(ImportMysqlDatabase::class, ['action' => 'mysql_database_import', 'database' => 'alice_db']);

        $response = $this->putJson('/api/projects/alice/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', ProjectBusyException::TASK);
        $this->assertStringContainsString("database import task {$import->id} is queued", (string) $response->json('message'));
        $this->assertSame('active', $this->alice()->status);
    }

    /** A backup only reads the project: a PHP hosting project is still suspended while one runs, as before. */
    public function test_a_backup_of_a_php_hosting_project_does_not_hold_its_suspend_back(): void
    {
        $this->task(CreateBackup::class, []);

        $this->putJson('/api/projects/alice/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');
    }

    public function test_a_suspend_ends_the_open_phpmyadmin_sessions_after_the_new_password(): void
    {
        $this->mysql->existingUsers = ['sso_alice'];

        $this->putJson('/api/projects/alice/suspend')->assertOk();

        $sso = array_values(array_filter(
            $this->mysql->recorded(),
            static fn (array $call): bool => ($call[1] ?? null) === 'sso_alice',
        ));
        $this->assertSame(['changeUserPassword', 'killSessions'], array_column($sso, 0));
    }

    public function test_a_suspend_while_another_suspend_or_unsuspend_of_the_project_runs_is_refused_and_changes_nothing(): void
    {
        $other = Cache::lock('project-suspension:'.$this->alice()->id, 60);
        $this->assertTrue($other->get());

        $response = $this->putJson('/api/projects/alice/suspend');

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('code', ProjectBusyException::CODE);
        $this->assertSame("Project 'alice' is busy: another suspend or unsuspend of it is still running. Wait for it to finish.", $response->json('message'));
        $this->assertSame('active', $this->alice()->status);
        $this->assertSame([], $this->mysql->recorded());

        $other->release();
        $this->putJson('/api/projects/alice/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');
    }

    public function test_an_interrupted_suspend_is_left_to_the_one_that_runs_now(): void
    {
        $alice = $this->alice();
        $alice->status = 'suspended';
        $alice->setDetails(['status_pending_since_ms' => (int) now()->subMinutes(5)->getTimestampMs()]);
        $alice->save();
        $other = Cache::lock('project-suspension:'.$alice->id, 60);
        $this->assertTrue($other->get());

        $this->assertSame(0, Artisan::call('project:suspension:reapply'));

        $this->assertArrayHasKey('status_pending_since_ms', $this->alice()->getDetails());
        $this->assertSame([], $this->mysql->recorded());
        $other->release();
    }

    private function suspendAlice(): void
    {
        $alice = $this->alice();
        $alice->status = 'suspended';
        $alice->save();
    }

    private function alice(): User
    {
        return User::findByUsernameOrFail('alice');
    }

    /** @param  array<string, mixed>  $details */
    private function task(string $jobType, array $details): Task
    {
        return Task::start(jobType: $jobType, queue: 'default', username: 'alice', details: $details);
    }
}
