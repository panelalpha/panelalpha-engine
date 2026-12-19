<?php

namespace App\Lib\Project;

use App\Exceptions\DeployBusyException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ProblemException;
use App\Exceptions\ProjectBusyException;
use App\Jobs\CopyProject;
use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\ProcessIdentity;
use App\Lib\Domains\CopyDomain;
use App\Lib\Helper;
use App\Lib\Host\ProjectMemory;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Task\FailureCode;
use App\Lib\Task\TaskTrigger;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Projects;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A project copied from another under its own name and domain, in the request or queued ({@see CopyProject}): template,
 * limits, settings, home, the main domain's redirect and, unless asked not to, databases; never other domains or
 * aliases, FTP/SFTP accounts or dedicated IPs.
 */
class ProjectCopier
{
    /**
     * Prepared and copied in this process, as POST /projects/{name}/clone does it.
     *
     * @return array{0: User, 1: list<string>} the copy, and what it could not carry over
     *
     * @throws ValidationException|ProblemException|DeployBusyException|ProjectBusyException
     */
    public function cloneNow(User $source, ?string $name, ?string $domain, bool $copyDatabases): array
    {
        [$copy, $task] = $this->whileSourceIdle($source, function () use ($source, $name, $domain, $copyDatabases): array {
            $copy = $this->prepare($source, $name, $domain, $copyDatabases);
            $task = self::startCopyTask($source, $copy, $copyDatabases, 'clone');
            $this->refuseWhileSourceDeleting($source, $copy, $task);

            return [$copy, $task];
        });
        try {
            $copied = $this->copy($source, $copy, $copyDatabases);
        } catch (\Throwable $e) {
            $task->markFailed($e->getMessage(), FailureCode::of($e), FailureCode::facts($e));
            throw $e;
        }
        $task->markCompleted();

        return $copied;
    }

    /**
     * $start under the source's queue lock, refused with 409 while a deploy, backup, restore, staging copy or push
     * works on the source: a copy read beside it would carry a half-replaced home.
     *
     * @template T
     *
     * @param  callable(): T  $start
     * @return T
     *
     * @throws DeployBusyException|ProjectBusyException
     */
    private function whileSourceIdle(User $source, callable $start): mixed
    {
        return app(ProjectRebuild::class)->whileIdle($source, static function () use ($source, $start): mixed {
            Projects::assertIdle($source->refresh());

            return $start();
        });
    }

    /**
     * A running CopyProject task for a copy this process makes itself, with this process as its worker: the delete
     * of either project and every deploy-lock check ({@see ProjectRebuild::pendingTask()}) see it until it settles,
     * and the reconciler retires it if this process dies first.
     */
    private static function startCopyTask(User $source, User $copy, bool $copyDatabases, string $action): Task
    {
        $task = Task::start(
            jobType: CopyProject::class,
            queue: 'default',
            username: $copy->username,
            details: [
                'username' => $copy->username,
                'domain' => $copy->domain,
                'action' => $action,
                'trigger' => TaskTrigger::current(),
                'source_type' => CreateShape::SOURCE_PROJECT,
                'from' => $source->username,
                'copy_databases' => $copyDatabases,
            ],
        );
        $pid = getmypid();
        $start = is_int($pid) ? ProcessIdentity::startTime($pid) : null;
        $task->markRunning(null, $start === null ? [] : [Task::WORKER => ['pid' => $pid, 'start' => $start]]);
        // A fatal error ends the request but not its php-fpm worker, so the reconciler would see a live worker and leave
        // both projects busy for good.
        register_shutdown_function(static function () use ($task): void {
            try {
                if (! $task->refresh()->isTerminal()) {
                    $task->markFailed('The copy stopped before it finished.');
                }
            } catch (\Throwable) {
            }
        });

        return $task;
    }

    /**
     * A create with a `project` source: the copy's name and domain are taken
     * before queueing, so the 202 can say them; the copying itself is the task's.
     *
     * @throws ValidationException|ProblemException|DeployBusyException|ProjectBusyException
     */
    public function queue(User $source, ?string $name, ?string $domain, bool $copyDatabases): Task
    {
        return $this->whileSourceIdle($source, fn (): Task => $this->queueCopy($source, $name, $domain, $copyDatabases));
    }

    private function queueCopy(User $source, ?string $name, ?string $domain, bool $copyDatabases): Task
    {
        $copy = $this->prepare($source, $name, $domain, $copyDatabases);
        $copy->setDetails(['source' => ['type' => CreateShape::SOURCE_PROJECT, 'from' => $source->username]]);
        $copy->save();

        $task = Task::start(
            jobType: CopyProject::class,
            queue: 'default',
            username: $copy->username,
            details: [
                'username' => $copy->username,
                'domain' => $copy->domain,
                'action' => 'copy',
                'trigger' => TaskTrigger::current(),
                'source_type' => CreateShape::SOURCE_PROJECT,
                'from' => $source->username,
                'copy_databases' => $copyDatabases,
            ],
        );
        $this->refuseWhileSourceDeleting($source, $copy, $task);
        CopyProject::dispatch((int) $source->getKey(), (int) $copy->getKey(), $copyDatabases)->attachTask($task);

        return $task;
    }

    /**
     * A delete of the source that took its lock after this request's idle check did not see the copy's task, written
     * only now. Asked once the task exists, so of the delete and the copy, whichever comes second is refused.
     *
     * @throws ProjectBusyException
     */
    private function refuseWhileSourceDeleting(User $source, User $copy, Task $task): void
    {
        try {
            ProjectDeleter::assertNotDeleting($source);
        } catch (ProjectBusyException $e) {
            $task->markFailed($e->getMessage());
            $this->discard((int) $copy->getKey());
            throw $e;
        }
    }

    /**
     * The copy a CopyProject task runs into the rows its create prepared, both
     * found by id; a failure is thrown with its reason, the copy already destroyed.
     *
     * @param  callable(string): void  $log  a line for the task log
     *
     * @throws NotFoundException|RuntimeException
     */
    public function copyInto(int $copyId, int $sourceId, bool $copyDatabases, callable $log): void
    {
        $copy = User::query()->whereKey($copyId)->first()
            ?? throw new NotFoundException('The copy no longer exists.', User::class);
        $source = User::query()->whereKey($sourceId)->first()
            ?? throw new NotFoundException("The project '{$copy->username}' was being copied from no longer exists.", User::class);

        $log("Copying project {$source->username} into {$copy->username}");
        try {
            [, $warnings] = $this->copy($source, $copy, $copyDatabases);
        } catch (ValidationException $e) {
            throw new RuntimeException(implode(' | ', array_merge(...array_values($e->errors()))), 0, $e);
        }
        array_map($log, $warnings);
        $log('Copy finished');
    }

    /** A copy that will not be made: the rows its create saved are removed, best effort. */
    public function discard(int $copyId): void
    {
        $copy = User::query()->whereKey($copyId)->first();
        if ($copy === null) {
            return;
        }

        try {
            $copy->project()->destroy();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * The copy's account rows, saved: name, domain and the MySQL names its databases would take checked free, the
     * original's memory limit, at most this host's, checked to fit. Nothing is copied yet.
     *
     * @throws ValidationException naming `new_username` or `domain`
     */
    public function prepare(User $source, ?string $name, ?string $domain, bool $copyDatabases = true): User
    {
        $system = new System;
        $newUsername = $this->copyName($source, $name, $system);
        $copyDomain = $this->copyDomain($source, $domain, $newUsername);
        ProjectMemory::assertCopyFits($source->getMemoryLimit(), Projects::isDind($source));
        Projects::assertDatabaseNamesFit($source, $newUsername.'_');
        $system->projects()->assertCopiedDatabaseNamesFree($source, $newUsername.'_', $copyDatabases);
        $this->assertHostingFree($source, $newUsername, $system);

        try {
            return $source->makeClone($newUsername, $copyDomain);
        } catch (UniqueConstraintViolationException $e) {
            throw self::takenMeanwhile($e, $newUsername);
        }
    }

    /**
     * The name or domain was free when checked and taken by the insert: two clones of one source at once both plan
     * `clone.<domain>`, and the second one's row hits users.domain's unique index. Two staging copies of different
     * sources sent with one name or domain collide the same way.
     */
    public static function takenMeanwhile(UniqueConstraintViolationException $e, string $newUsername): ProblemException
    {
        if (User::existsByUsername($newUsername)) {
            return ProblemException::one('new_username', 'name_taken', ProjectNameRefusal::taken($newUsername));
        }

        return ProblemException::one('domain', 'domain_taken', 'Another project took this domain while the copy was '
            .'being prepared; send the request again for a new one, or name a `domain`.');
    }

    /**
     * Copy $source into the prepared $copy; a copy that fails is destroyed.
     *
     * @return array{0: User, 1: list<string>} the copy, and what it could not carry over
     *
     * @throws ProblemException `clone_failed`, or the rule the failure matched
     */
    public function copy(User $source, User $copy, bool $copyDatabases): array
    {
        try {
            $warnings = $this->copyFiles($source, $copy, $copyDatabases);

            return [$copy->refresh(), $warnings];
        } catch (\Throwable $e) {
            $this->failed($source, $copy, $e);
        }
    }

    /**
     * The copying itself: files, databases, the copy's site and app.
     *
     * @return list<string> what it could not carry over
     */
    protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
    {
        return (new System)->projects()->clone($source, $copy, $copyDatabases)->warnings ?? [];
    }

    /** @throws ValidationException when no free name can be generated, or the name is taken */
    private function copyName(User $source, ?string $requested, System $system): string
    {
        $newUsername = ! empty($requested) ? $requested : Helper::generateCloneUsername($source->username);
        if ($newUsername === null) {
            throw ValidationException::withMessages([
                'new_username' => 'Could not generate an available username for the clone.',
            ]);
        }

        $refusal = ProjectNameRefusal::messageFor($newUsername, $system);
        if ($refusal !== null) {
            throw ValidationException::withMessages(['new_username' => $refusal]);
        }

        return $newUsername;
    }

    /**
     * The requested domain without `www.`, or a planned one ({@see CopyDomain}), `clone.` for a clone.
     *
     * @throws ValidationException when none can be generated, or the copy may not take the domain
     */
    private function copyDomain(User $source, ?string $requested, string $newUsername): CopyDomain
    {
        $copyDomain = CopyDomain::forClone($source->domain, $requested);
        if ($copyDomain === null) {
            throw ValidationException::withMessages([
                'domain' => 'Could not generate an available name for the clone.',
            ]);
        }

        $refusal = $copyDomain->refusal($newUsername, $source);
        if ($refusal !== null) {
            throw ProblemException::one('domain', $refusal['code'], $refusal['message']);
        }

        return $copyDomain;
    }

    /** @throws ValidationException when an account by that name is already on the host */
    private function assertHostingFree(User $source, string $newUsername, System $system): void
    {
        $probe = new User(['username' => $newUsername, 'email' => $source->email]);
        if ($probe->project()->hostingExists()) {
            throw ValidationException::withMessages([
                'new_username' => ProjectNameRefusal::heldOnHost($newUsername, $system),
            ]);
        }
    }

    /**
     * Destroys the half-made copy, best-effort, and reports the failure as a deploy problem. Both are logged, so a copy
     * its rollback could not remove has a reason on the engine's side.
     */
    private function failed(User $source, User $copy, \Throwable $e): never
    {
        Log::warning("Copying project {$source->username} into {$copy->username} failed: ".$e->getMessage(), ['exception' => $e]);
        try {
            $copy->refresh()->project()->destroy();
        } catch (\Throwable $rollback) {
            Log::error("The failed copy {$copy->username} could not be removed; delete it once the cause is fixed: "
                .$rollback->getMessage(), ['exception' => $rollback]);
        }
        $match = DeployFailureExplainer::match($e->getMessage());
        throw ProblemException::deploy(
            $match['rule'] ?? 'clone_failed',
            $match['message'] ?? $e->getMessage(),
            null
        );
    }
}
