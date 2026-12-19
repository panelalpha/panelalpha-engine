<?php

namespace App\System\Services;

use App\Models\SftpAccount;
use App\Models\User as ModelsUser;
use App\System as EngineSystem;
use App\System\Privileged;
use App\System\Project\FileLogins;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Host SFTP collaborator — logins.conf and sync into the sftp container.
 */
class Sftp
{
    public const LOGINS_MODE = '0600';

    public const LOGINS_LOCK = 'sftp-logins';

    /** How long the lock lives if its holder dies; longer than a rebuild with its sync. */
    public const LOGINS_LOCK_SECONDS = 300;

    /** How long a rebuild waits for the one before it; tests shorten it with config `limits.create_lock_wait_seconds`. */
    public const LOGINS_LOCK_WAIT_SECONDS = 120;

    public function __construct(
        private EngineSystem $system,
    ) {}

    public function loginsConfPath(): string
    {
        return $this->system->engineDirPath().'/config/sftp/logins.conf';
    }

    /**
     * Every account's SFTP password hash is in this file, and only the sftp container (root) reads it. Written with
     * the default mode it was world-readable on the host, to every other account and to the web server.
     */
    public function writeLogins(string $config): void
    {
        $this->system->filesystem()->filePutContents($this->loginsConfPath(), $config, null, self::LOGINS_MODE);
    }

    public function syncLogins(): void
    {
        $this->system->runProcess(Privileged::engineServices($this->system->composeFilePath())->sftpSyncLogins());
    }

    public function applyLogins(string $config): void
    {
        $this->writeLogins($config);
        $this->syncLogins();
    }

    /**
     * End every SSH session of these logins and answer how many were open. A login is an
     * `sftp_accounts.username`; the account-name grammar is the last check before it reaches a shell pattern.
     *
     * @param  list<string>  $logins
     */
    public function killSessions(array $logins): int
    {
        $logins = $this->sessionLogins($logins);
        if ($logins === []) {
            return 0;
        }

        $output = $this->system->exec(Privileged::engineServices($this->system->composeFilePath())->sftpKillSessions($logins));

        return (int) trim($output);
    }

    /**
     * {@see killSessions()} for a delete: a host whose sftp container is down must still delete the logins.
     *
     * @param  list<string>  $logins
     */
    public function endSessions(array $logins): void
    {
        try {
            $this->killSessions($logins);
        } catch (\Throwable $e) {
            Log::warning('SFTP session kill failed for '.implode(', ', $logins).': '.$e->getMessage());
        }
    }

    /**
     * Deletes $user's account $login, then ends its sessions once the login is gone, also after a failed rebuild: a client
     * that signed in while the rebuild ran would keep its session. Ending them only logs a failure, so the rebuild's stays.
     */
    public function deleteAccount(ModelsUser $user, string $login): void
    {
        $user->sftpAccounts()->where('username', $login)->delete();
        try {
            $this->rebuildSftpAccounts();
        } finally {
            $this->endSessions([$login]);
        }
    }

    /**
     * @param  list<string>  $logins
     * @return list<string>
     */
    private function sessionLogins(array $logins): array
    {
        $valid = array_filter(
            $logins,
            static fn (mixed $login): bool => is_string($login) && preg_match('/^[a-zA-Z0-9_]+$/', $login) === 1,
        );

        return array_values(array_unique($valid));
    }

    /**
     * Runs $work, which reads the accounts and writes logins.conf from them, while no other rebuild does. Every project
     * shares the file: two rebuilds side by side could each write the rows they read, and the later write put back a
     * login the other had just locked or removed. The last rebuild to run reads every change saved before it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws \RuntimeException when the rebuild before this one does not finish in time
     */
    public function holdingLogins(callable $work): mixed
    {
        try {
            return Cache::lock(self::LOGINS_LOCK, self::LOGINS_LOCK_SECONDS)
                ->block((int) config('limits.create_lock_wait_seconds', self::LOGINS_LOCK_WAIT_SECONDS), $work);
        } catch (LockTimeoutException) {
            throw new \RuntimeException('Another change to the SFTP logins is still running; try again.');
        }
    }

    /**
     * A suspended or switched-off project's logins stay locked ({@see loginLine()}) until it is unsuspended or switched on.
     */
    public function rebuildSftpAccounts(): void
    {
        $this->holdingLogins(fn () => $this->rebuildSftpAccountsNow());
    }

    private function rebuildSftpAccountsNow(): void
    {
        $config = '';
        $users = ModelsUser::with('sftpAccounts')
            ->whereHas('sftpAccounts')
            ->get();

        foreach ($users as $user) {
            /** @var ModelsUser $user */
            try {
                $project = $user->project($this->system);
                $osUser = $project->syncLinuxUser();
                $home = $project->homeDirPath();
                $accs = $user->getSftpAccounts();
                $allowed = FileLogins::allowed($user);
                foreach ($accs as $acc) {
                    $config .= self::loginLine($acc, $osUser, $home, $allowed);
                }
            } catch (\Exception $e) {
                Log::warning('Could not rebuild SFTP accounts for user '.$user->username, [
                    'exception' => $e,
                ]);
            }
        }

        $this->applyLogins($config);
    }

    /**
     * A login that may not log in keeps its line, so sync-logins keeps the account (it deletes the ones a line no
     * longer names): its stored hash behind `!`, which no password matches and chpasswd stores as a locked one, and no
     * key.
     *
     * @param  array{UID: int, GID: int}  $osUser
     */
    public static function loginLine(SftpAccount $acc, array $osUser, string $home, bool $allowed = true): string
    {
        $auth = $acc->getAuthMethods();
        $username = $acc->username;
        $password = in_array('password', $auth, true) ? (string) $acc->password : '';
        $pubKey = in_array('public_key', $auth, true) ? $acc->public_key : '';
        if (! $allowed) {
            $password = '!'.$password;
            $pubKey = '';
        }

        return "{$username}:{$password}:{$osUser['UID']}:{$osUser['GID']}:{$home}:{$pubKey}\n";
    }
}
