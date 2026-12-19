<?php

namespace App\Lib\Project;

use App\Exceptions\ProjectBusyException;
use App\Jobs\RestoreBackup;
use App\Jobs\RestoreBackupInto;
use App\Models\Task;
use App\Models\User;
use App\System;
use App\System\Project\Cron;
use App\System\Project\Dind;
use App\System\Services\Mysql\Logins as MysqlLogins;
use App\System\Services\Mysql\SsoAccount;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What a suspend or unsuspend changes beyond the saved status; {@see self::PENDING} stays beside the status until all
 * of it ran, so {@see reapplyInterrupted()} finishes a process that died in between.
 */
class ProjectSuspension
{
    public const PENDING = 'status_pending_since_ms';

    public function __construct(private readonly System $system) {}

    /** Saves the new status, then applies it. Returns false when the web server reload is still pending. */
    public function change(User $user, string $status): bool
    {
        $since = (int) now()->getTimestampMs();
        // a suspend saves once no file manager write runs, so none goes on writing into the suspended project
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
     * Whatever its runtime, a project a restore or a staging copy is still writing is refused too: that work goes on
     * under the new status, and a restore or copy making the project saves its own status when it ends.
     */
    public function assertAppCanFollow(User $user, bool $suspend): void
    {
        self::assertNotBeingWritten($user);
        if ($this->appRuntime($user, $suspend) !== null) {
            app(ProjectRebuild::class)->assertIdle($user);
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
            ->whereIn('job_type', [RestoreBackup::class, RestoreBackupInto::class])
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
                $this->assertAppCanFollow($user, $user->isSuspended());
                $this->apply($user, $since);
                $this->system->project($user)->fileLogins()->apply();
            } catch (\Throwable $e) {
                Log::warning('The interrupted '.($user->isSuspended() ? 'suspend' : 'unsuspend')." of {$user->username} is not applied yet: ".$e->getMessage());

                continue;
            }
            Log::warning('The interrupted '.($user->isSuspended() ? 'suspend' : 'unsuspend')." of {$user->username} was applied again.");
            $done[] = $user->username;
        }

        return $done;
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
     * it off; the next token sets a fresh one. Best-effort: a failure is only logged.
     */
    private function rotatePhpMyAdminSsoPassword(User $user): void
    {
        try {
            $sso = SsoAccount::nameFor($user);
            if ($this->system->mysql()->users()->userExists($sso)) {
                $this->system->mysql()->users()->changeUserPassword($sso, Str::random(27));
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
