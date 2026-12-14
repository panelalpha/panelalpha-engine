<?php

namespace App\System\Services;

use App\Exceptions\DockerErrorException;
use App\Exceptions\FtpUserExistsException;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Privileged\RootEngineServices;
use Illuminate\Support\Facades\Log;

class PureFtpd
{
    /** Carries the password from core to the ftp container's shell, never on a command line. */
    public const PASSWORD_ENV = 'PA_FTP_PASSWORD';

    /** Held while a command rewrites the passwd file or its database; read-only, so root and www-data share it. */
    private const LOCK_FILE = '/tmp/panelalpha-pureftpd.lock';

    /** Put before a login's hash while its project is suspended: no password crypts to it, and removed it is the hash again. */
    public const SUSPENDED_MARK = '!';

    public function __construct(
        private EngineSystem $system,
    ) {}

    /**
     * @throws DockerErrorException
     */
    public function reload(): void
    {
        $this->rewrite($this->services()->ftpTouchPasswordFile());
        $this->makeDatabase();
    }

    /**
     * @throws DockerErrorException
     */
    public function makeDatabase(): void
    {
        $this->rewrite($this->services()->ftpMakeDatabase());
    }

    /**
     * Ends the open FTP sessions of an account's uid; a session keeps its rights after its login is deleted. pure-ftpd
     * names no login on a session, so the account's other FTP sessions end too (their clients log in again). A failure
     * is logged, never thrown: the delete it follows has already happened.
     */
    public function endSessions(int $uid): void
    {
        try {
            $this->killSessions($uid);
        } catch (\Throwable $e) {
            Log::warning("FTP session kill failed for uid {$uid}: ".$e->getMessage());
        }
    }

    /**
     * Turns every FTP login of the account's uid off while its project is suspended, and back on. pure-ftpd keeps no
     * state of its own for this. The passwd file is the ftp service's: the engine reads it to find the uid's logins,
     * and the service changes them ({@see lockLogins()}), since the broker refuses the engine a write there. Turning
     * off ends the open sessions too, since a session keeps its rights.
     *
     * @throws DockerErrorException
     */
    public function setLoginsEnabled(int $uid, bool $enabled): void
    {
        $logins = self::loginsToTurn($this->system->filesystem()->fileGetContents($this->passwdPath()), $uid, $enabled);
        if ($logins !== []) {
            $this->lockLogins($logins, ! $enabled);
        }
        if (! $enabled) {
            $this->endSessions($uid);
        }
    }

    /**
     * The logins of $uid in $passwd that are not yet in the state asked for.
     *
     * @return list<string>
     */
    public static function loginsToTurn(string $passwd, int $uid, bool $enabled): array
    {
        $after = explode("\n", self::withLoginsEnabled($passwd, $uid, $enabled));
        $logins = [];
        foreach (explode("\n", $passwd) as $i => $line) {
            if ($line !== $after[$i]) {
                $logins[] = explode(':', $line, 2)[0];
            }
        }

        return $logins;
    }

    /** $passwd with the hash of each login of $uid marked off ({@see SUSPENDED_MARK}) or unmarked. */
    public static function withLoginsEnabled(string $passwd, int $uid, bool $enabled): string
    {
        $lines = explode("\n", $passwd);
        foreach ($lines as $i => $line) {
            $fields = explode(':', $line);
            if (count($fields) < 4 || $fields[2] !== (string) $uid) {
                continue;
            }
            $off = str_starts_with($fields[1], self::SUSPENDED_MARK);
            if ($enabled && $off) {
                $fields[1] = substr($fields[1], strlen(self::SUSPENDED_MARK));
            } elseif (! $enabled && ! $off) {
                $fields[1] = self::SUSPENDED_MARK.$fields[1];
            }
            $lines[$i] = implode(':', $fields);
        }

        return implode("\n", $lines);
    }

    /** pure-pw's passwd file on the host, mounted into the ftp service as /etc/pureftpd/pureftpd.passwd. */
    private function passwdPath(): string
    {
        return $this->system->engineDirPath().'/pureftpd/pureftpd.passwd';
    }

    /**
     * {@see endSessions()} for a caller that must know the sessions ended.
     *
     * @throws DockerErrorException
     */
    public function killSessions(int $uid): void
    {
        $this->system->exec($this->services()->ftpKillSessions($uid));
    }

    /**
     * Locks or unlocks these logins in the passwd file and its database: a locked one keeps its password hash behind
     * `!`, which no password matches, and unlocking takes the `!` away again. A login the file does not have is left
     * out.
     *
     * @param  list<string>  $usernames
     *
     * @throws DockerErrorException
     */
    public function lockLogins(array $usernames, bool $locked): void
    {
        $usernames = array_values(array_unique(array_filter($usernames, static fn (string $name): bool => $name !== '')));
        if ($usernames === []) {
            return;
        }
        $this->rewrite($this->services()->ftpLockLogins($locked, $usernames));
        $this->makeDatabase();
    }

    public function userExists(string $username): bool
    {
        $process = $this->system->runProcess($this->services()->ftpShowUser($username));

        if ($process->getExitCode() == 0) {
            return true;
        }

        if ($process->getExitCode() == 16) {
            return false;
        }

        throw new \Exception($process->getErrorOutput());
    }

    /**
     * The password hash `pure-pw show` prints for $username, null for a login pure-ftpd does not have. A locked login's
     * is its hash without the lock ({@see lockLogins()}).
     */
    public function passwordHash(string $username): ?string
    {
        $process = $this->system->runProcess($this->services()->ftpShowUser($username));
        if ($process->getExitCode() !== 0) {
            return null;
        }

        return preg_match('/^Password\s*:\s*!*(\S+)\s*$/m', $process->getOutput(), $match) === 1 ? $match[1] : null;
    }

    /**
     * @throws FtpUserExistsException when the login exists, as one created meanwhile does
     * @throws DockerErrorException
     */
    public function useradd(
        string $ftpUser,
        string $password,
        int $uid,
        int $gid,
        string $containerPath,
        ?int $quota = null,
    ): void {
        $enforcedQuota = $this->enforcedQuota($quota);
        try {
            $this->withPassword($password, $this->services()->ftpAddUser(
                $ftpUser, $uid, $gid, $containerPath, $enforcedQuota === null ? '' : (string) $enforcedQuota,
            ));
        } catch (\Exception $e) {
            throw $this->existsAfterRefusal($ftpUser) ? FtpUserExistsException::named($ftpUser) : $e;
        }
        $this->makeDatabase();
    }

    /** A lookup that fails too leaves the add's own failure to be reported. */
    private function existsAfterRefusal(string $ftpUser): bool
    {
        try {
            return $this->userExists($ftpUser);
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @throws DockerErrorException
     */
    public function passwd(string $ftpUser, string $password): void
    {
        $this->withPassword($password, $this->services()->ftpSetPassword($ftpUser));
    }

    /**
     * An empty value clears the quota; omitting the option keeps the old one.
     *
     * @throws DockerErrorException
     */
    public function usermodQuota(string $ftpUser, ?int $quota): void
    {
        $enforcedQuota = $this->enforcedQuota($quota);
        $this->rewrite($this->services()->ftpSetQuota($ftpUser, $enforcedQuota === null ? '' : (string) $enforcedQuota));
    }

    /**
     * @throws DockerErrorException
     */
    public function deleteUser(string $username): void
    {
        $this->rewrite($this->services()->ftpDeleteUser($username));
    }

    /**
     * The lookup and the delete hold the lock together, so two deletes of one login at once cannot both see it exist
     * and run `pure-pw userdel` on a login already gone.
     *
     * @return bool whether the login existed and was deleted
     *
     * @throws DockerErrorException
     */
    public function deleteUserIfExists(string $username): bool
    {
        return $this->locked(function () use ($username): bool {
            if (! $this->userExists($username)) {
                return false;
            }
            $this->system->exec($this->services()->ftpDeleteUser($username));

            return true;
        });
    }

    /**
     * The lookup and the change hold the lock together, as a delete does, so a password or quota change racing the
     * delete of its login never runs `pure-pw` on a login already gone.
     *
     * @return bool whether the login existed and was changed
     *
     * @throws DockerErrorException
     */
    public function updateUserIfExists(string $username, ?string $password, ?int $quota): bool
    {
        return $this->locked(function () use ($username, $password, $quota): bool {
            if (! $this->userExists($username)) {
                return false;
            }
            if ($password !== null && $password !== '') {
                $this->system->exec($this->services()->ftpSetPassword($username), [self::PASSWORD_ENV => $password]);
            }
            $enforcedQuota = $this->enforcedQuota($quota);
            $this->system->exec($this->services()->ftpSetQuota($username, $enforcedQuota === null ? '' : (string) $enforcedQuota));

            return true;
        });
    }

    /** Only a positive quota is set: 0 and unlimited (any negative) set none. */
    private function enforcedQuota(?int $quota): ?int
    {
        return $quota !== null && $quota > 0 ? $quota : null;
    }

    /**
     * pure-pw reads the password twice from stdin. It travels in the environment and a builtin printf, never in an argv.
     *
     * @param  list<string>  $argv
     *
     * @throws DockerErrorException
     */
    private function withPassword(string $password, array $argv): void
    {
        $this->rewrite($argv, [self::PASSWORD_ENV => $password]);
    }

    /**
     * pure-pw rewrites one host-wide passwd file through one temporary file, and mkdb one database, so two at once fail
     * each other ("Unable to close the database"); every command that writes them runs alone.
     *
     * @param  list<string>  $argv
     * @param  array<string, string>  $env
     *
     * @throws DockerErrorException
     */
    private function rewrite(array $argv, array $env = []): void
    {
        $this->locked(fn (): string => $this->system->exec($argv, $env));
    }

    /**
     * $work run while this process holds the pure-pw lock. Not reentrant: $work never calls rewrite().
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        if (! file_exists(self::LOCK_FILE)) {
            @touch(self::LOCK_FILE);
        }
        $lock = @fopen(self::LOCK_FILE, 'r');
        if ($lock === false) {
            return $work();
        }
        try {
            flock($lock, LOCK_EX);

            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function services(): RootEngineServices
    {
        return Privileged::engineServices($this->system->composeFilePath());
    }
}
