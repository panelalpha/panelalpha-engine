<?php

namespace App\System\Project;

use App\Models\User;
use App\System\Project as ProjectAggregate;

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

    public function turn(bool $on): void
    {
        $user = $this->project->model();
        $user->setDetails([self::DETAIL => $on ? null : self::OFF]);
        $user->save();
    }

    /**
     * Brings the FTP and SFTP services to the project's state and, when it is off, ends the sessions already open:
     * a session keeps its rights after its login is locked. Repeating it changes nothing more.
     *
     * @throws \Throwable a service could not be reached; the logins may still be on
     */
    public function apply(): void
    {
        $user = $this->project->model();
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
