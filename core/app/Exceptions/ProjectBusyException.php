<?php

namespace App\Exceptions;

use App\Jobs\ApplyEnvVars;
use App\Jobs\CopyProject;
use App\Jobs\CreateBackup;
use App\Jobs\CreateStaging;
use App\Jobs\DeleteBackup;
use App\Jobs\DeployProject;
use App\Jobs\ExportMysqlDatabase;
use App\Jobs\FillProject;
use App\Jobs\ImportMysqlDatabase;
use App\Jobs\PushState;
use App\Jobs\RebuildProject;
use App\Jobs\RenameMysqlDatabase;
use App\Jobs\RenamePgsqlDatabase;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Project\ApiAccess;
use App\Lib\Project\ProjectRebuild;
use App\Models\Task;
use App\Models\User;

/**
 * A delete refused because something is working on the project's account; answered 409, with the task to follow
 * or cancel when there is one.
 */
class ProjectBusyException extends \RuntimeException
{
    public const CODE = 'project_busy';

    /** Busy with a task that can be followed and cancelled. */
    public const TASK = 'project_busy_task';

    private const WAIT = 'Wait for it to finish.';

    private function __construct(string $state, string $hint, public readonly ?Task $task = null)
    {
        parent::__construct("{$state} {$hint}", 409);
    }

    /**
     * @return array{code: string, task_id?: int}
     */
    public function problem(): array
    {
        return $this->task === null ? ['code' => self::CODE] : ['code' => self::TASK, 'task_id' => $this->task->id];
    }

    public static function taskRunning(string $project, Task $task): self
    {
        $state = "Project '{$project}' is busy: ".self::describe($task).'.';

        if (! self::canBeCancelled($task)) {
            return new self($state, self::WAIT);
        }

        return new self($state, "Cancel task {$task->id} or wait for it to finish.", $task);
    }

    /** Cancelled, but its job has not let go of the account yet. */
    public static function taskStopping(string $project, Task $task): self
    {
        return new self(
            "Project '{$project}' is busy: ".self::kind($task)." task {$task->id} was cancelled and is still stopping.",
            self::WAIT,
        );
    }

    /** The deploy lock is held by something with no task: a deploy started elsewhere, a delete, a backup, a restore or a database export. */
    public static function lockHeld(string $project): self
    {
        $holder = DeployLock::heldBy($project);

        return match ($holder) {
            DeployLock::HOLDER_BACKUP, DeployLock::HOLDER_RESTORE, DeployLock::HOLDER_DB_EXPORT => new self(
                "Project '{$project}' is busy: a {$holder} is running.",
                self::WAIT,
            ),
            DeployLock::HOLDER_DELETE => self::deleting($project),
            default => new self("Project '{$project}' is busy: a deploy is running.", self::WAIT),
        };
    }

    /** Another request of the project is still checking it and queueing its job. */
    public static function queueing(string $project): self
    {
        return new self("Project '{$project}' is busy: another job is being queued.", self::WAIT);
    }

    public static function deleting(string $project): self
    {
        return new self("Project '{$project}' is being deleted.", self::WAIT);
    }

    /** A change of the project's $rows (SFTP accounts, MySQL users) is still writing after the delete waited its turn. */
    public static function changing(string $project, string $rows): self
    {
        return new self("Project '{$project}' is busy: a change of its {$rows} is still running.", self::WAIT);
    }

    /** Another request changed the project's main domain after this one read it. */
    public static function mainDomainChanged(string $project): self
    {
        return new self("Project '{$project}' is busy: its main domain was changed by another request.", 'Read the project again before changing it.');
    }

    /** Another request is renaming the project's main domain right now. */
    public static function mainDomainRenaming(string $project): self
    {
        return new self("Project '{$project}' is busy: its main domain is being changed by another request.", self::WAIT);
    }

    /** Another suspend or unsuspend of the project still runs after this one waited its turn. */
    public static function suspensionChanging(string $project): self
    {
        return new self("Project '{$project}' is busy: another suspend or unsuspend of it is still running.", self::WAIT);
    }

    /** Another request is still changing the project's WordPress install after this one waited its turn. */
    public static function wordpressChanging(string $project): self
    {
        return new self("Project '{$project}' is busy: another WordPress change is still running.", 'Try again once it has finished.');
    }

    /** A restore of one of the project's backups into a new project is creating that project; its task comes next. */
    public static function restoreIntoStarting(string $project): self
    {
        return new self("Project '{$project}' is busy: one of its backups is being restored into a new project.", self::WAIT);
    }

    public static function pushRunning(string $project): self
    {
        return new self("Project '{$project}' is busy: a push is running.", self::WAIT);
    }

    public static function stagingRunning(string $project): self
    {
        return new self("Project '{$project}' is busy: a staging copy is running.", self::WAIT);
    }

    /**
     * A project a restore-into is still making has no account yet: a command run as its owner then runs with an empty
     * uid and gid, which the root broker refuses with its own guard text. Null once the restore has ended.
     */
    public static function ofRestoreInto(User $user): ?self
    {
        if ($user->status !== 'pending' || ($user->asyncStatus()['restore'] ?? null) !== 'pending') {
            return null;
        }
        $project = (string) $user->username;
        $task = Task::query()
            ->where('username', $project)
            ->where('job_type', RestoreBackupInto::class)
            ->whereIn('status', [Task::STATUS_QUEUED, Task::STATUS_RUNNING])
            ->orderByDesc('id')
            ->first();

        return $task === null
            ? new self("Project '{$project}' is busy: it is being restored from a backup.", self::WAIT)
            : self::taskRunning($project, $task);
    }

    /** The task as a refusal names it: its kind, its id and whether it is queued or running. */
    public static function describe(Task $task): string
    {
        return self::kind($task)." task {$task->id} is ".self::progress($task);
    }

    /**
     * TaskCanceller refuses a running job that records no pid, so a cancel must not be offered for it.
     */
    public static function canBeCancelled(Task $task): bool
    {
        return ! ($task->status === Task::STATUS_RUNNING && ! $task->isDeploy() && $task->pid === null);
    }

    private static function progress(Task $task): string
    {
        return $task->status === Task::STATUS_QUEUED ? 'queued' : 'running';
    }

    private static function kind(Task $task): string
    {
        return match ($task->job_type) {
            DeployProject::class => 'deploy',
            RebuildProject::class => match ($task->details['action'] ?? null) {
                ProjectRebuild::DEPLOY_ARCHIVE => 'archive deploy',
                ProjectRebuild::ATTACH_SOURCE => 'source attach',
                ProjectRebuild::GIT_PULL => 'git pull',
                ProjectRebuild::CHANGE_BRANCH => 'branch change',
                ProjectRebuild::REVERT => 'git revert',
                default => 'rebuild',
            },
            CreateStaging::class => 'staging copy',
            CopyProject::class => 'project copy',
            FillProject::class => 'project fill',
            PushState::class => 'push',
            RenameMysqlDatabase::class => 'database rename',
            RenamePgsqlDatabase::class => 'database rename',
            ImportMysqlDatabase::class => 'database import',
            ExportMysqlDatabase::class => 'database export',
            CreateBackup::class => 'backup',
            ApplyEnvVars::class => match ($task->details['action'] ?? null) {
                ApiAccess::TASK_ACTION => 'API access apply',
                default => 'environment change',
            },
            RestoreBackup::class => 'restore',
            RestoreBackupInto::class => 'restore into a new project',
            DeleteBackup::class => 'backup delete',
            default => class_basename((string) $task->job_type),
        };
    }
}
