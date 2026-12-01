<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Exceptions\ProblemException;
use App\Jobs\CreateTemplate;
use App\Jobs\DeleteTemplate;
use App\Lib\Task\TaskTrigger;
use App\Models\BackupContainer;
use App\Models\Task;
use App\Models\User;
use App\Support\JobDeadline;
use App\System\Project\Backup\TemplateCapture;
use App\System\Projects;

/**
 * POST /projects/{username}/templates: the whole project written into a store as a named template, as the
 * {@see CreateTemplate} task. The name is checked when the call is made and again when the task starts.
 */
class TemplateCreation
{
    public const string ACTION = 'template_create';

    public function __construct(private readonly TemplateLibrary $library) {}

    /** @throws ProblemException|BackupContainerReadOnlyException 409 `template_exists`, `template_busy`, `template_pgsql_unsupported` or `backup_container_read_only` */
    public function queue(User $project, BackupContainer $container, string $name): Task
    {
        Projects::assertIdle($project);
        self::assertNoPgsql($project);
        $container->assertWritable("template '{$name}' was not written");
        $location = new TemplateLocation($container, TemplateName::assertValid($name));
        self::assertNoOtherTask($location);
        $this->library->assertFree($location);

        $task = Task::start(
            jobType: CreateTemplate::class,
            queue: 'default',
            username: $project->username,
            details: [
                'action' => self::ACTION,
                'trigger' => TaskTrigger::current(),
                'container_id' => $container->id,
                'name' => $name,
            ],
        );
        CreateTemplate::dispatch($project->username, $container->id, $name)->attachTask($task);

        return $task;
    }

    /**
     * The task's work. A template another call or engine wrote under the name since the call was accepted fails it.
     * The manifest holds the project's secrets, so it is not part of what the task carries.
     *
     * @return array{container_id: int, name: string, size_bytes: int}
     */
    public function create(User $project, BackupContainer $container, string $name, ?int $taskId): array
    {
        $container->assertWritable("template '{$name}' was not written");
        $location = new TemplateLocation($container, TemplateName::assertValid($name));
        self::assertNoOtherTask($location, $taskId);
        $this->library->assertFree($location);
        self::assertNoPgsql($project);
        $sizeBytes = (new TemplateCapture($project->project(), $location, JobDeadline::startingNow()))
            ->run($this->library->storage($container));

        return ['container_id' => $container->id, 'name' => $name, 'size_bytes' => $sizeBytes];
    }

    /**
     * A project made from a template could not be given the PostgreSQL users that sign in to its databases.
     *
     * @throws ProblemException 409 `template_pgsql_unsupported`
     */
    public static function assertNoPgsql(User $project): void
    {
        if (! $project->pgsqlDatabases()->exists()) {
            return;
        }

        throw ProblemException::conflict('project', 'template_pgsql_unsupported',
            "Project '{$project->username}' has PostgreSQL databases, which a template cannot carry: a project made "
            .'from it could not be given the PostgreSQL users that sign in to them.');
    }

    /**
     * A create or delete of the same template that has not finished, besides the task $exceptId.
     *
     * @throws ProblemException 409 `template_busy`
     */
    public static function assertNoOtherTask(TemplateLocation $location, ?int $exceptId = null): void
    {
        $task = Task::query()
            ->whereIn('job_type', [CreateTemplate::class, DeleteTemplate::class])
            ->where('details->container_id', $location->container->id)
            ->where('details->name', $location->name)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->when($exceptId !== null, static fn ($query) => $query->where('id', '!=', $exceptId))
            ->orderBy('id')
            ->first();
        if ($task !== null) {
            throw ProblemException::conflict('name', 'template_busy',
                "Task {$task->id} is still writing or deleting template '{$location->name}' in this store.");
        }
    }
}
