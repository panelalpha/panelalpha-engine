<?php

namespace App\Lib\Project;

use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Jobs\CopyProject;
use App\Jobs\FillProject;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\Create\SourceSpec;
use App\Lib\Task\TaskTrigger;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\EmptyTarget;
use App\System\Projects;

/**
 * PUT /projects/{username}/source with a `project` source: an empty project filled with a copy of another on this
 * engine, as the {@see FillProject} task. The target keeps its name, domains, limits and settings.
 */
class ProjectFiller
{
    public const ACTION = 'attach_copy';

    public function __construct(
        private readonly ProjectRebuild $rebuild,
        private readonly EmptyTarget $emptyTarget,
    ) {}

    /**
     * @throws ProblemException 422 naming `source.from` or `source.copy_databases`, 409 naming `source.type`
     */
    public function queue(User $target, SourceSpec $source): Task
    {
        $original = $this->original($target, $source);
        $copyDatabases = $source->copyDatabases();
        $this->assertCopyable($original, $target, $copyDatabases);

        return $this->rebuild->whileIdle($target, function () use ($original, $target, $copyDatabases): Task {
            Projects::assertPushIdle($original, $target);
            self::assertNotBeingCopiedElsewhere($original);
            $this->emptyTarget->assert($target);
            $this->assertDatabasesFree($original, $target, $copyDatabases);

            return $this->start($original, $target, $copyDatabases);
        });
    }

    private function original(User $target, SourceSpec $source): User
    {
        $from = (string) $source->copiedFrom();
        $original = User::findByUsername($from)
            ?? throw ProblemException::one('source.from', 'source_project_not_found', "No project named '{$from}' to copy.");
        if ($original->is($target)) {
            throw ProblemException::one('source.from', 'source_is_target', "Project '{$from}' cannot be filled with a copy of itself.");
        }
        if ($original->status === 'pending') {
            throw ProblemException::one('source.from', 'source_project_pending', "Project '{$from}' is still being created.");
        }

        return $original;
    }

    /** Two copies of one template at once would each pause and resume it under the other. */
    private static function assertNotBeingCopiedElsewhere(User $original): void
    {
        $copy = Task::query()
            ->whereIn('job_type', [CopyProject::class, FillProject::class])
            ->where('details->from', $original->username)
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->orderByDesc('id')
            ->first();
        if ($copy !== null) {
            throw ProjectBusyException::taskRunning($original->username, $copy);
        }
    }

    private function assertCopyable(User $original, User $target, bool $copyDatabases): void
    {
        if (Projects::isDind($original) !== Projects::isDind($target)) {
            throw ProblemException::one('source.from', 'source_kind_mismatch', self::kindMismatch($original, $target));
        }

        $problems = (new System)->projects()->wordPressCopyProblems($original, $copyDatabases);
        if ($problems !== []) {
            throw ProblemException::of(array_map(self::asSourceField(...), $problems));
        }
        if ($copyDatabases) {
            self::assertNoPgsql($original);
            Projects::assertDatabaseNamesFit($original, $target->getMysqlPrefix(), 'source.from');
        }
    }

    /** A fill copies MySQL databases only, so one that would leave the source's PostgreSQL databases behind is refused. */
    private static function assertNoPgsql(User $original): void
    {
        if (! $original->pgsqlDatabases()->exists()) {
            return;
        }

        throw ProblemException::one('source.copy_databases', 'copy_pgsql_unsupported',
            "Project '{$original->username}' has PostgreSQL databases, which a fill does not copy. Send copy_databases "
            .'false to fill with its files alone.');
    }

    /**
     * @param  array{field: string, code: string, message: string}  $problem
     * @return array{field: string, code: string, message: string}
     */
    private static function asSourceField(array $problem): array
    {
        return ['field' => $problem['field'] === 'copy_databases' ? 'source.copy_databases' : 'source.from'] + $problem;
    }

    private static function kindMismatch(User $original, User $target): string
    {
        $kind = static fn (User $user): string => Projects::isDind($user) ? 'a container project' : 'a PHP hosting project';

        return "Project '{$original->username}' is {$kind($original)} and '{$target->username}' is {$kind($target)}; "
            .'a project is filled only with a copy of one of its own kind.';
    }

    /** A container project's application database is provisioned under its own name, so only PHP hosting can collide. */
    private function assertDatabasesFree(User $original, User $target, bool $copyDatabases): void
    {
        if (! $copyDatabases || Projects::isDind($target)) {
            return;
        }

        $taken = (new System)->projects()->copiedDatabaseNamesTaken($original, $target);
        if ($taken !== []) {
            throw ProblemException::conflict('source.copy_databases', 'database_exists',
                "The copy's {$taken[0]['kind']} would be named '{$taken[0]['name']}', which already exists.");
        }
    }

    private function start(User $original, User $target, bool $copyDatabases): Task
    {
        $target->setDetails(['source' => ['type' => CreateShape::SOURCE_PROJECT, 'from' => $original->username]]);
        $target->save();

        $task = Task::start(
            jobType: FillProject::class,
            queue: 'default',
            username: $target->username,
            details: [
                'username' => $target->username,
                'domain' => $target->domain,
                'action' => self::ACTION,
                'trigger' => TaskTrigger::current(),
                'source_type' => CreateShape::SOURCE_PROJECT,
                'from' => $original->username,
                'copy_databases' => $copyDatabases,
            ],
        );
        $this->refuseWhileOriginalDeleting($original, $target, $task);
        FillProject::dispatch($original->username, $target->username, $copyDatabases, (int) $original->getKey())->attachTask($task);

        return $task;
    }

    /**
     * A delete of the original that took its lock after this request's checks did not see the fill's task, written only
     * now. Asked once the task exists, so of the delete and the fill, whichever comes second is refused.
     *
     * @throws ProjectBusyException
     */
    private function refuseWhileOriginalDeleting(User $original, User $target, Task $task): void
    {
        try {
            ProjectDeleter::assertNotDeleting($original);
        } catch (ProjectBusyException $e) {
            $task->markFailed($e->getMessage());
            $target->setDetails(['source' => null]);
            $target->save();
            throw $e;
        }
    }
}
