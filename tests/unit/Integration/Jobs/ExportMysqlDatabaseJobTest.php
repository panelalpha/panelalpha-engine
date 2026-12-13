<?php

namespace Tests\Integration\Jobs;

use App\Exceptions\NotFoundException;
use App\Jobs\ExportMysqlDatabase;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Models\Task;
use App\Models\User;
use App\System;
use Tests\Support\DatabaseExportHost;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The queued export runs the service and leaves its result on the task, so a
 * client polling GET /tasks/{id} learns where the dump is and what it holds.
 */
class ExportMysqlDatabaseJobTest extends TestCase
{
    use InMemoryDatabase;

    private string $name;

    private DatabaseExportHost $host;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->name = 'jx'.bin2hex(random_bytes(4));
        $this->host = new DatabaseExportHost(dumpContents: 'the dump');
        $this->app->instance(System::class, $this->host);
    }

    protected function tearDown(): void
    {
        $this->host->discard();
        DeployLogger::deleteUserLogs($this->name);
        parent::tearDown();
    }

    public function test_the_finished_task_carries_the_dump_it_wrote(): void
    {
        $task = $this->runJob();

        $this->assertSame(Task::STATUS_COMPLETED, $task->status);
        $this->assertMatchesRegularExpression(
            '#^/home/alice/exports/'.$this->name.'_wp-\d{8}T\d{6}Z\.sql\.gz$#',
            (string) $task->details['path'],
        );
        $this->assertSame(8, $task->details['size_bytes']);
        $this->assertSame(hash('sha256', 'the dump'), $task->details['sha256']);
        $this->assertSame($this->name.'_wp', $task->details['database']);
    }

    public function test_a_failed_dump_fails_the_task_and_names_the_reason(): void
    {
        $this->host->dumpFails = true;

        try {
            $this->runJob();
            $this->fail('the export should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('mysqldump failed: boom', $e->getMessage());
        }

        $this->assertSame(Task::STATUS_FAILED, Task::query()->latest('id')->first()?->status);
    }

    public function test_an_unknown_database_fails_the_task(): void
    {
        $this->project();
        $task = $this->task($this->name.'_gone');

        try {
            (new ExportMysqlDatabase($this->name, $this->name.'_gone'))->attachTask($task)->handle();
            $this->fail('the export should have failed');
        } catch (NotFoundException $e) {
            $this->assertSame("MySQL database '{$this->name}_gone' not found.", $e->getMessage());
        }

        $this->assertSame(Task::STATUS_FAILED, $task->refresh()->status);
    }

    public function test_an_export_for_a_deleted_project_fails_its_task(): void
    {
        $task = $this->task($this->name.'_wp');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage("Project '{$this->name}' not found.");

        (new ExportMysqlDatabase($this->name, $this->name.'_wp'))->attachTask($task)->handle();
    }

    private function runJob(): Task
    {
        $this->project();

        $job = (new ExportMysqlDatabase($this->name, $this->name.'_wp'))
            ->attachTask($this->task($this->name.'_wp'));
        $job->handle();

        return $job->task()?->refresh() ?? $this->fail('the job keeps its task');
    }

    private function task(string $database): Task
    {
        return Task::start(
            jobType: ExportMysqlDatabase::class,
            queue: 'default',
            username: $this->name,
            details: ['action' => 'mysql_database_export', 'database' => $database, 'table' => null],
        );
    }

    private function project(): User
    {
        $user = $this->makeUser($this->name, [
            'mysql_prefix' => $this->name.'_',
            'UID' => 4242,
            'GID' => 4242,
        ]);
        $user->mysqlDatabases()->create(['database' => $this->name.'_wp']);

        return $user->refresh();
    }
}
