<?php

namespace App\System\Project;

use App\Exceptions\DockerErrorException;
use App\Exceptions\FtpUserExistsException;
use App\System\Privileged;
use App\System\Project as UserProject;
use App\System\Services\PureFtpd;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

class Ftp
{
    /** pure-ftpd's usage counter at the root of an account's chroot (QUOTA_FILE in its source). */
    public const QUOTA_COUNTER = '.ftpquota';

    public function __construct(
        private readonly UserProject $project,
    ) {}

    /**
     * The Linux user is read first: a project still being created has none and no home yet, and the directory check
     * blamed a `directory` the caller never sent for it, while the SFTP sibling accepted the same request.
     */
    public function create(string $ftpUser, string $password, string $directory, ?int $quota = null): void
    {
        $directory = trim($directory, '/');
        [$uid, $gid] = $this->project->model()->linuxIds();

        $home = $this->project->homeDirPath();
        $hostPath = $home.'/'.$directory;
        if (! File::isDirectory($hostPath) || ! self::staysInside($home, $directory, $hostPath)) {
            throw ValidationException::withMessages([
                'directory' => 'The directory must be an existing directory inside the project home.',
            ]);
        }
        if (self::isEngineOwned($home, $hostPath)) {
            throw ValidationException::withMessages([
                'directory' => "The .panelalpha folder is the engine's own and cannot be an FTP account's directory.",
            ]);
        }

        $containerPath = self::containerHome($this->project->username(), $directory);

        try {
            $this->project->system()->ftp()->useradd($ftpUser, $password, $uid, $gid, $containerPath, $quota);
        } catch (FtpUserExistsException) {
            throw ValidationException::withMessages(['user' => 'User already exists.']);
        }
        $this->project->fileLogins()->lockIfOff($ftpUser);
        $this->keepQuotaCounter($directory, $quota);
        $this->keepSuspendedOff();
    }

    /**
     * Turns the project's FTP logins off while it is suspended or its file logins are switched off
     * ({@see FileLogins::allowed()}), and on otherwise: an unsuspend must not let in logins the switch keeps off.
     * pure-pw writes a new login, or a new password, as a usable hash, so it runs after those too.
     *
     * @throws DockerErrorException
     */
    public function applySuspension(): void
    {
        $uid = $this->project->model()->getUid();
        if ($uid === null || $uid <= 0) {
            return;
        }
        $this->project->system()->ftp()->setLoginsEnabled($uid, FileLogins::allowed($this->project->model()));
    }

    private function keepSuspendedOff(): void
    {
        if (! FileLogins::allowed($this->project->model())) {
            $this->applySuspension();
        }
    }

    /**
     * pure-ftpd counts an account's usage in `/.ftpquota` at the root of its chroot and opens it as the account. With no
     * such file it makes one; when it cannot, it enforces no quota at all. A sub-directory is the account's own, so the
     * file appears there at the first upload; the project home belongs to root, so an account with the whole home had a
     * quota that was stored and never enforced. For such an account the empty counter is made here, owned by the
     * account, as pure-ftpd would have made it: it counts from now on, as for a sub-directory.
     */
    public function keepQuotaCounter(string $directory, ?int $quota): void
    {
        if ($quota === null || $quota <= 0 || trim($directory, '/') !== '') {
            return;
        }
        $counter = rtrim($this->project->homeDirPath(), '/').'/'.self::QUOTA_COUNTER;
        $filesystem = $this->project->system()->filesystem();
        try {
            if ($filesystem->fileExists($counter)) {
                return;
            }
            [$uid, $gid] = $this->project->model()->linuxIds();
            $filesystem->writeFileReplacingPath($counter, '', $uid.':'.$gid, '0600');
        } catch (\Throwable $e) {
            // The account is made or changed already; without the counter it only goes unenforced.
            report($e);
        }
    }

    /**
     * pure-ftpd refuses `.ftpquota` to the FTP client (553), so the counter it left in a deleted account's directory
     * kept that directory from being removed over FTP ("Directory not empty"). It goes with the last account that had the
     * directory; it is removed as the account, so a directory swapped for a link leads nowhere else. The counter in the
     * home stays: the home is never removed over FTP.
     */
    public function forgetQuotaCounter(string $directory): void
    {
        $relative = trim($directory, '/');
        if ($relative === '') {
            return;
        }
        [$uid, $gid] = $this->project->model()->linuxIds();
        $counter = rtrim($this->project->homeDirPath(), '/').'/'.$relative.'/'.self::QUOTA_COUNTER;
        $this->project->system()->runProcess(Privileged::accountFiles($uid, $gid)->removeIfExists($counter));
    }

    /**
     * The account's home in the ftp container: the project home, then `/./`, then the directory. pure-ftpd chroots at
     * every login to the part before `/./`, the root-owned project home the tenant cannot swap, and enters the
     * directory inside that chroot, where a symlink put in its place can lead nowhere but into the project home
     * (the image's chroot_project_home.patch then makes that directory the account's root). Chrooted to the directory
     * itself, the tenant swapped it for a symlink to `/` and the account read the container and every other home.
     */
    public static function containerHome(string $username, string $directory): string
    {
        $directory = trim($directory, '/');

        return '/home/ftpuser/'.$username.($directory === '' ? '' : '/./'.$directory);
    }

    /**
     * The FTP container mounts every home, so `..` or a symlink out of this path would be another tenant's. The stat
     * cache is cleared first: in PHP-FPM a directory since swapped for a link would still resolve as the directory.
     */
    public static function staysInside(string $home, string $directory, string $hostPath): bool
    {
        if (preg_match('#(?:^|/)\.\.?(?:/|$)#', $directory) === 1 || str_contains($directory, "\0")) {
            return false;
        }
        clearstatcache(true);
        $realHome = realpath($home);
        $real = realpath($hostPath);
        if ($realHome === false || $real === false) {
            return false;
        }

        return $real === $realHome || str_starts_with($real, rtrim($realHome, '/').'/');
    }

    /** ~/.panelalpha holds the project's generated secrets; a document root and a git checkout refuse it too. */
    private static function isEngineOwned(string $home, string $hostPath): bool
    {
        $engine = realpath(rtrim($home, '/').'/'.UserProject::ENGINE_TRACE);
        $real = realpath($hostPath);

        return $engine !== false && $real !== false && ($real === $engine || str_starts_with($real, $engine.'/'));
    }

    /**
     * @return bool false when the login was gone, deleted meanwhile, and nothing was changed
     *
     * @throws DockerErrorException
     */
    public function update(string $ftpUser, ?string $password = null, ?int $quota = null): bool
    {
        $pureFtpd = $this->project->system()->ftp();

        if (! $pureFtpd->updateUserIfExists($ftpUser, $password, $quota)) {
            return false;
        }
        $pureFtpd->makeDatabase();
        if (! empty($password)) {
            $this->project->fileLogins()->lockIfOff($ftpUser);
        }

        // A session logged in with the old password kept uploading after the change: it ends once the
        // new password is in the database, as after a delete. pure-ftpd ends sessions by the project's uid, which all
        // of its FTP accounts share.
        if (! empty($password)) {
            $this->endSessions($pureFtpd);
        }
        $this->keepSuspendedOff();

        return true;
    }

    /**
     * @throws DockerErrorException
     */
    public function delete(string $ftpUser): void
    {
        $pureFtpd = $this->project->system()->ftp();
        $deleted = $this->deleteIfExists($pureFtpd, $ftpUser);
        $pureFtpd->reload();
        if ($deleted) {
            $this->endSessions($pureFtpd);
        }
    }

    /**
     * The ftp container is an optional profile: a host without it throws
     * on reload, so it is touched only when an account was deleted.
     *
     * @param  string[]  $accounts
     *
     * @throws DockerErrorException
     */
    public function deleteMany(array $accounts): void
    {
        if ($accounts === []) {
            return;
        }

        $pureFtpd = $this->project->system()->ftp();
        $deleted = false;
        foreach ($accounts as $acc) {
            $deleted = $this->deleteIfExists($pureFtpd, $acc) || $deleted;
        }
        if ($deleted) {
            $pureFtpd->reload();
            $this->endSessions($pureFtpd);
        }
    }

    /** A deleted login's open session keeps its rights until it ends: it is ended with the account's other FTP sessions. */
    private function endSessions(PureFtpd $pureFtpd): void
    {
        $uid = $this->project->model()->getUid();
        if ($uid !== null && $uid > 0) {
            $pureFtpd->endSessions($uid);
        }
    }

    /** @return bool whether $ftpUser existed and was deleted */
    private function deleteIfExists(PureFtpd $pureFtpd, string $ftpUser): bool
    {
        return $pureFtpd->deleteUserIfExists($ftpUser);
    }

    /**
     * The account list reads this, so it changes nothing: a directory deleted since the account was made counts as
     * empty and is not made again.
     *
     * @throws DockerErrorException
     */
    public function diskUsage(string $directory): string
    {
        $home = rtrim($this->project->homeDirPath(), '/');
        $hostPath = $home.'/'.ltrim($directory, '/');
        $system = $this->project->system();
        if (! $system->filesystem()->directoryExists($hostPath)) {
            return '0';
        }
        [$uid, $gid] = $this->project->model()->linuxIds();
        $account = Privileged::accountFiles($uid, $gid);

        // A folder the account cannot read leaves it out of the total instead of failing the FTP call.
        return DiskUsage::total($system->runProcess($account->diskUsageInMegabytes($hostPath, ...$this->innerDaemonData($home))));
    }

    /**
     * A DinD account's ~/docker is its inner daemon's data root; on PHP hosting it is the customer's own content.
     *
     * @return list<string>
     */
    private function innerDaemonData(string $home): array
    {
        return $this->project->runsInDind() ? [$home.'/docker'] : [];
    }
}
