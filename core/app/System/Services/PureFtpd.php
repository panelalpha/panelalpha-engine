<?php

namespace App\System\Services;

use App\Exceptions\DockerErrorException;
use App\Exceptions\FtpUserExistsException;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Privileged\RootEngineServices;

class PureFtpd
{
    /** Carries the password from core to the ftp container's shell, never on a command line. */
    public const PASSWORD_ENV = 'PA_FTP_PASSWORD';

    /** Held while a command rewrites the passwd file or its database; read-only, so root and www-data share it. */
    private const LOCK_FILE = '/tmp/panelalpha-pureftpd.lock';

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

    /** The password hash `pure-pw show` prints for $username, null for a login pure-ftpd does not have. */
    public function passwordHash(string $username): ?string
    {
        $process = $this->system->runProcess($this->services()->ftpShowUser($username));
        if ($process->getExitCode() !== 0) {
            return null;
        }

        return preg_match('/^Password\s*:\s*(\S+)\s*$/m', $process->getOutput(), $match) === 1 ? $match[1] : null;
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
        if (! file_exists(self::LOCK_FILE)) {
            @touch(self::LOCK_FILE);
        }
        $lock = @fopen(self::LOCK_FILE, 'r');
        if ($lock === false) {
            $this->system->exec($argv, $env);

            return;
        }
        try {
            flock($lock, LOCK_EX);
            $this->system->exec($argv, $env);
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
