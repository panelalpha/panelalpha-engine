<?php

namespace App\System\Project;

use App\Exceptions\ProblemException;
use App\Models\User;
use App\System\Project as ProjectAggregate;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Whether the project's FTP and SFTP accounts may log in. They may not while the project is suspended or its file
 * logins are switched off (an operator archiving the client keeps the sites running but ends every login). Off locks
 * the accounts in place: their passwords and keys stay stored, so on again they log in as before.
 *
 * The state lives in the project's row, and logins.conf and the pure-ftpd passwd file are written from it, so a
 * restart of either service or a rebuild of logins.conf keeps it.
 */
final class FileLogins
{
    /** The `details` key of the switch; absent means on. */
    public const string DETAIL = 'file_logins';

    public const string OFF = 'off';

    public const string BUSY = 'file_logins_change_running';

    /** How long the lock lives if its holder dies; longer than a switch with its rebuild. */
    private const int LOCK_SECONDS = 300;

    /** How long a switch waits for the one before it; tests shorten it with config `limits.create_lock_wait_seconds`. */
    private const int LOCK_WAIT_SECONDS = 120;

    public function __construct(
        private readonly ProjectAggregate $project,
    ) {}

    public static function allowed(User $user): bool
    {
        return $user->status !== 'suspended' && ! self::switchedOff($user);
    }

    public static function switchedOff(User $user): bool
    {
        return ($user->getDetails()[self::DETAIL] ?? null) === self::OFF;
    }

    /** `on` or `off`, as the API answers it. */
    public static function state(User $user): string
    {
        return self::allowed($user) ? 'on' : self::OFF;
    }

    /**
     * Runs $work, a switch with its apply, while no other switch of this project runs. Side by side, the switch saved
     * last could be applied first, leaving the logins in a state the project's row no longer had.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ProblemException 409 when the switch before this one does not finish in time
     */
    public function holding(callable $work): mixed
    {
        try {
            return Cache::lock(self::lockKey($this->project->model()), self::LOCK_SECONDS)
                ->block((int) config('limits.create_lock_wait_seconds', self::LOCK_WAIT_SECONDS), $work);
        } catch (LockTimeoutException) {
            throw ProblemException::conflict('project', self::BUSY, 'Another change to this project\'s file logins is still running; try again.');
        }
    }

    public static function lockKey(User $user): string
    {
        return "project-file-logins:{$user->id}";
    }

    /**
     * Saves the switch and applies it while no other switch of this project runs.
     *
     * @return \Throwable|null what kept the logins from following the saved switch; null when they follow it
     *
     * @throws ProblemException 409 when the switch before this one does not finish in time
     */
    public function switchTo(bool $on): ?\Throwable
    {
        return $this->holding(function () use ($on): ?\Throwable {
            $this->turn($on);
            try {
                $this->apply();
            } catch (\Throwable $e) {
                return $e;
            }

            return null;
        });
    }

    public function turn(bool $on): void
    {
        $user = $this->project->model();
        $user->setDetails([self::DETAIL => $on ? null : self::OFF]);
        $user->save();
    }

    /**
     * Brings the FTP and SFTP services to the project's state and, when it is off, ends the sessions already open:
     * a session keeps its rights after its login is locked. Repeating it changes nothing more. The project is read again
     * first: a suspend or another switch may have changed it since this model was read.
     *
     * @throws \Throwable a service could not be reached; the logins may still be on
     */
    public function apply(): void
    {
        $user = $this->project->model();
        $user->refresh();
        $allowed = self::allowed($user);
        $system = $this->project->system();

        /** @var list<string> $sftpLogins */
        $sftpLogins = $user->sftpAccounts()->pluck('username')->all();
        if ($sftpLogins !== []) {
            $system->sftp()->rebuildSftpAccounts();
            if (! $allowed) {
                $system->sftp()->killSessions($sftpLogins);
            }
        }

        /** @var list<string> $ftpLogins */
        $ftpLogins = $user->ftpAccounts()->pluck('user')->all();
        if ($ftpLogins !== []) {
            $ftp = $system->ftp();
            $ftp->lockLogins($ftpLogins, ! $allowed);
            $uid = $user->getUid();
            if (! $allowed && $uid !== null && $uid > 0) {
                $ftp->killSessions($uid);
            }
        }
    }

    /**
     * A login made or given a new password while the logins are off is locked like the others: pure-pw writes it
     * unlocked.
     */
    public function lockIfOff(string $ftpLogin): void
    {
        if (! self::allowed($this->project->model())) {
            $this->project->system()->ftp()->lockLogins([$ftpLogin], true);
        }
    }
}
