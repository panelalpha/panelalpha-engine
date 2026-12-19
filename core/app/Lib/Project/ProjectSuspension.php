<?php

namespace App\Lib\Project;

use App\Exceptions\FileLoginsNotAppliedException;
use App\Exceptions\ProjectBusyException;
use App\Jobs\ImportMysqlDatabase;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Cron;
use App\System\Project\Dind;
use App\System\Services\Mysql\Logins as MysqlLogins;
use App\System\Services\Mysql\SsoAccount;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What a suspend or unsuspend changes beyond the saved status; {@see self::PENDING} stays beside the status until all
 * of it ran, so {@see reapplyInterrupted()} finishes a process that died in between.
 */
class ProjectSuspension
{
    public const PENDING = 'status_pending_since_ms';

    /** How long the lock lives if its holder dies; longer than a suspend that stops a container app. */
    public const LOCK_SECONDS = 300;

    /** How long a suspend or unsuspend waits for another one of the same project. Tests shorten it with config `projects.suspension_lock_wait_seconds`. */
    public const WAIT_SECONDS = 20;

    public function __construct(private readonly System $system) {}

    /**
     * Suspends the project and its FTP and SFTP logins.
     *
     * @return bool false when the web server reload is still pending
     *
     * @throws ProjectBusyException|FileLoginsNotAppliedException
     */
    public function suspend(User $user): bool
    {
        return $this->switchTo($user, 'suspended', 'The project is suspended');
    }

    /**
     * Unsuspends the project and its FTP and SFTP logins.
     *
     * @return bool false when the web server reload is still pending
     *
     * @throws ProjectBusyException|FileLoginsNotAppliedException
     */
    public function unsuspend(User $user): bool
    {
        return $this->switchTo($user, 'active', 'The project is unsuspended');
    }

    private function switchTo(User $user, string $status, string $done): bool
    {
        return $this->exclusively($user, function () use ($user, $status, $done): bool {
            $this->assertAppCanFollow($user, $status === 'suspended');
            $reloaded = $this->change($user, $status);
            $this->applyFileLogins($user, $done);

            return $reloaded;
        });
    }

    /** @throws FileLoginsNotAppliedException */
    private function applyFileLogins(User $user, string $done): void
    {
        try {
            $this->system->project($user)->fileLogins()->apply();
        } catch (\Throwable $e) {
            throw new FileLoginsNotAppliedException($user, $done, $e);
        }
    }

    /**
     * Runs $change while no other suspend or unsuspend of the project runs, with the project read again once it is its
     * turn. Side by side, their steps interleave (an unsuspend unlocking the MySQL users a suspend has just locked), and
     * a burst of them on one project races on the same rows.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     *
     * @throws ProjectBusyException when another one still runs after the wait
     */
    public function exclusively(User $user, callable $change): mixed
    {
        $release = $this->acquire($user, (int) config('projects.suspension_lock_wait_seconds', self::WAIT_SECONDS));
        if ($release === null) {
            throw ProjectBusyException::suspensionChanging((string) $user->username);
        }
        try {
            $user->refresh();

            return $change();
        } finally {
            $release();
        }
    }

    /**
     * Takes the project's suspension lock within $wait seconds. A cache that cannot hold the lock at all (its file
     * written by root through the operator CLI) hands it to a file lock of the project ({@see fileLock()}).
     *
     * @return (callable(): void)|null what releases the lock, or null when another holder kept it past the wait
     */
    private function acquire(User $user, int $wait): ?callable
    {
        $lock = Cache::lock(self::lockKey($user), self::LOCK_SECONDS);
        try {
            $lock->block($wait);

            return static function () use ($lock): void {
                $lock->release();
            };
        } catch (LockTimeoutException) {
            return null;
        } catch (\Throwable $e) {
            return self::fileLock($user, $wait, $e);
        }
    }

    /**
     * A file root created is still locked through a read-only handle; a file that cannot be opened at all lets the
     * change go ahead without a lock, as it would without this lock.
     *
     * @return (callable(): void)|null
     */
    private static function fileLock(User $user, int $wait, \Throwable $cause): ?callable
    {
        $path = self::lockFile($user);
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            $handle = @fopen($path, 'r');
        }
        if ($handle === false) {
            Log::warning("Changing the suspension of {$user->username} without its lock: it could not be taken: {$cause->getMessage()}; nor could {$path} be opened.");

            return static function (): void {};
        }

        $deadline = microtime(true) + $wait;
        while (! flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);

                return null;
            }
            usleep(100_000);
        }
        Log::warning("The suspension lock of {$user->username} could not be taken in the cache ({$cause->getMessage()}), so {$path} holds it instead.");

        return static function () use ($handle): void {
            flock($handle, LOCK_UN);
            fclose($handle);
        };
    }

    /** Tests point it elsewhere with config `projects.suspension_lock_dir`. */
    public static function lockFile(User $user): string
    {
        return rtrim((string) config('projects.suspension_lock_dir', storage_path('framework')), '/')."/project-suspension-{$user->id}.lock";
    }

    public static function lockKey(User $user): string
    {
        return "project-suspension:{$user->id}";
    }

    /**
     * Saves the new status, then applies it; a suspend saves once no file manager write runs, or once the wait is over.
     * Returns false when the web server reload is still pending.
     */
    public function change(User $user, string $status): bool
    {
        $since = (int) now()->getTimestampMs();
        $save = static function () use ($user, $status, $since): void {
            $user->status = $status;
            $user->setDetails([self::PENDING => $since]);
            $user->save();
        };
        $status === 'suspended' ? ProjectFileWrites::afterRunningOnes($user, $save) : $save();

        return $this->apply($user, $since);
    }

    /**
     * A busy project is refused before its state changes: a queued deploy starts the app again and a backup holds it up.
     * Whatever its runtime, a project a restore, a staging copy, a deploy or a database import is still writing is
     * refused too: that work goes on under the new status, and a restore or copy making the project saves its own
     * status when it ends.
     */
    public function assertAppCanFollow(User $user, bool $suspend): void
    {
        self::assertNotBeingWritten($user);
        if ($this->appRuntime($user, $suspend) !== null) {
            app(ProjectRebuild::class)->assertIdle($user);
        } else {
            ProjectRebuild::assertNoDeploy($user);
        }
    }

    /** @throws ProjectBusyException */
    private static function assertNotBeingWritten(User $user): void
    {
        $restoring = ProjectBusyException::ofRestoreInto($user);
        if ($restoring !== null) {
            throw $restoring;
        }
        if (($user->asyncStatus()['staging'] ?? null) === 'running') {
            throw ProjectBusyException::stagingRunning($user->username);
        }
        $restore = Task::query()
            ->where('username', $user->username)
            ->whereIn('job_type', [RestoreBackup::class, RestoreBackupInto::class, ImportMysqlDatabase::class])
            ->whereNotIn('status', Task::TERMINAL_STATUSES)
            ->orderByDesc('id')
            ->first();
        if ($restore !== null) {
            throw ProjectBusyException::taskRunning($user->username, $restore);
        }
    }

    /**
     * Applies again the status of every project whose suspend or unsuspend stopped more than $olderThanSeconds ago
     * without finishing; one still busy waits for the next run.
     *
     * @return list<string> the projects applied again
     */
    public function reapplyInterrupted(int $olderThanSeconds): array
    {
        $done = [];
        $users = User::query()->where('details', 'like', '%"'.self::PENDING.'"%')->get();
        foreach ($users as $user) {
            $since = $user->getDetails()[self::PENDING] ?? null;
            if (! is_int($since) || $since > (int) now()->subSeconds($olderThanSeconds)->getTimestampMs()) {
                continue;
            }
            try {
                if (! $this->reapplyLocked($user, $since)) {
                    continue;
                }
            } catch (\Throwable $e) {
                Log::warning('The interrupted '.($user->isSuspended() ? 'suspend' : 'unsuspend')." of {$user->username} is not applied yet: ".$e->getMessage());

                continue;
            }
            Log::warning('The interrupted '.($user->isSuspended() ? 'suspend' : 'unsuspend')." of {$user->username} was applied again.");
            $done[] = $user->username;
        }

        return $done;
    }

    /**
     * A suspend or unsuspend running now is left to finish its own change. False when one finished the change while
     * this waited for the lock.
     *
     * @throws ProjectBusyException
     */
    private function reapplyLocked(User $user, int $since): bool
    {
        $release = $this->acquire($user, 0);
        if ($release === null) {
            throw ProjectBusyException::suspensionChanging((string) $user->username);
        }
        try {
            $user->refresh();
            if (($user->getDetails()[self::PENDING] ?? null) !== $since) {
                return false;
            }
            $this->assertAppCanFollow($user, $user->isSuspended());
            $this->apply($user, $since);
            $this->system->project($user)->fileLogins()->apply();

            return true;
        } finally {
            $release();
        }
    }

    /** @param  int  $since  the marker this run applies; a newer one belongs to a later request, which applies its own */
    private function apply(User $user, int $since): bool
    {
        $suspended = $user->isSuspended();
        if ($suspended) {
            $this->rotatePhpMyAdminSsoPassword($user);
        }
        $this->applyFileLoginSuspension($user);
        $this->applyCronSuspension($user);
        $this->applyMysqlSuspension($user);
        if ($suspended) {
            $reloaded = $this->system->rebuildProjectDomains($user);
            $this->applyAppSuspension($user);
        } else {
            $this->applyAppSuspension($user);
            $reloaded = $this->system->rebuildProjectDomains($user);
        }

        $user->refresh();
        $details = $user->getDetails();
        if (($details[self::PENDING] ?? null) === $since) {
            unset($details[self::PENDING]);
            $user->details = $details;
            $user->save();
        }

        return $reloaded;
    }

    /**
     * An open phpMyAdmin session works through any domain's /phpmyadmin, so a new SSO password cuts
     * it off; the next token sets a fresh one. A query already running keeps its connection, so the
     * connections are ended too. Best-effort: a failure is only logged.
     */
    private function rotatePhpMyAdminSsoPassword(User $user): void
    {
        try {
            $sso = SsoAccount::nameFor($user);
            $users = $this->system->mysql()->users();
            if ($users->userExists($sso)) {
                $users->changeUserPassword($sso, Str::random(27));
                $users->killSessions($sso);
            }
        } catch (\Throwable $e) {
            Log::warning("Could not rotate the phpMyAdmin SSO password of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * FTP and SFTP sign in past the web server, so their logins are off and their sessions ended while suspended.
     * Best-effort: a host without the ftp or sftp profile still suspends, and a failure is only logged.
     */
    private function applyFileLoginSuspension(User $user): void
    {
        try {
            $user->project($this->system)->ftp()->applySuspension();
        } catch (\Throwable $e) {
            Log::warning("Could not apply the suspension to the FTP logins of {$user->username}: ".$e->getMessage());
        }
        try {
            $this->system->sftp()->rebuildSftpAccounts();
            if ($user->isSuspended()) {
                $this->system->sftp()->endSessions($user->sftpAccounts()->pluck('username')->all());
            }
        } catch (\Throwable $e) {
            Log::warning("Could not apply the suspension to the SFTP logins of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * cron runs the account's jobs past the web server, so the crontab keeps them as comments while suspended
     * ({@see Cron}). Best-effort: a failure is only logged.
     */
    private function applyCronSuspension(User $user): void
    {
        try {
            $project = $user->project($this->system);
            $project->cron()->rewrite();
            if ($project->cron()->contents() !== '') {
                $project->reloadCron();
            }
        } catch (\Throwable $e) {
            Log::warning("Could not apply the suspension to the cron jobs of {$user->username}: ".$e->getMessage());
        }
    }

    /** MySQL users sign in past the web server, so they are locked while suspended. Best-effort: a failure is only logged. */
    private function applyMysqlSuspension(User $user): void
    {
        try {
            (new MysqlLogins($user, $this->system->mysql()))->apply();
        } catch (\Throwable $e) {
            Log::error("Could not apply the suspension to the MySQL users of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * A container app would keep running behind the suspended page, so it is stopped, and started on unsuspend unless a
     * stop was requested. A busy project is refused up front ({@see assertAppCanFollow()}); a later failure is only logged.
     */
    private function applyAppSuspension(User $user): void
    {
        $runtime = $this->appRuntime($user, $user->isSuspended());
        if ($runtime === null) {
            return;
        }
        $action = $user->isSuspended() ? 'stop' : 'start';
        try {
            $result = app(ProjectRebuild::class)->whileIdle($user, static fn (): array => $runtime->projectAction($action));
            if ($result['exit_code'] !== 0) {
                Log::warning("Could not {$action} the app of {$user->username} for its suspension: ".trim($result['stderr']));
            }
        } catch (\Throwable $e) {
            Log::warning("Could not {$action} the app of {$user->username} for its suspension: ".$e->getMessage());
        }
    }

    /** The container runtime whose app a suspend stops or an unsuspend starts, or null when there is none to switch. */
    private function appRuntime(User $user, bool $suspend): ?Dind
    {
        $runtime = $this->system->project($user)->runtime();

        return $runtime instanceof Dind && ($suspend || ! $user->isAppStoppedByRequest()) ? $runtime : null;
    }
}
