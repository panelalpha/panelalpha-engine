<?php

namespace App\System\Services\Mysql;

use App\Models\MysqlSsoUser;
use App\Models\User;
use App\Support\JobBudget;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The project's own engine-managed MySQL account, `sso_<username>`: phpMyAdmin signs in with it, and a dump import
 * runs as it. It holds every privilege on the project's databases and nothing else; while an import runs, on the
 * database it imports into alone.
 */
class SsoAccount
{
    private const int PASSWORD_LENGTH = 27;

    public function __construct(
        private readonly Mysql $mysql,
    ) {}

    public static function nameFor(User $user): string
    {
        return 'sso_'.$user->username;
    }

    /**
     * A new password on every sign-in, so a token handed out earlier cannot be replayed.
     *
     * @return array{username: string, password: string}
     */
    public function freshCredentials(User $user): array
    {
        $username = self::nameFor($user);
        $password = Str::random(self::PASSWORD_LENGTH);

        if (! $this->mysql->users()->userExists($username)) {
            $this->mysql->users()->createUser($username, $password);
        } else {
            $this->mysql->users()->changeUserPassword($username, $password);
        }
        $this->grantProjectDatabases($user, $username);

        return [
            'username' => $username,
            'password' => $password,
        ];
    }

    /**
     * The account, made when missing and granted exactly the project's databases. An existing one keeps its password,
     * so an open phpMyAdmin session is not signed out: the import signs in with a password of its own.
     *
     * With $importInto it is granted that database alone until endImport(), phpMyAdmin sign-ins in between included:
     * a dump's statements for another database of the project are then refused as another project's are.
     */
    public function provision(User $user, ?string $importInto = null): string
    {
        $username = self::nameFor($user);
        if (! $this->mysql->users()->userExists($username)) {
            $this->mysql->users()->createUser($username, Str::random(self::PASSWORD_LENGTH));
        }
        if ($importInto !== null) {
            Cache::put(self::importKey($user), $importInto, JobBudget::SECONDS);
        }
        $this->grantProjectDatabases($user, $username);

        return $username;
    }

    /** Every database of the project again, once the import provision() was given has ended. */
    public function endImport(User $user): void
    {
        Cache::forget(self::importKey($user));
        $this->grantProjectDatabases($user, self::nameFor($user));
    }

    private function grantProjectDatabases(User $user, string $username): void
    {
        $importing = Cache::get(self::importKey($user));
        $databases = is_string($importing)
            ? [$importing]
            : $user->mysqlDatabases()->pluck('database')->map(static fn (mixed $name): string => (string) $name)->all();

        $this->mysql->privileges()->revokeAll($username);
        foreach ($databases as $database) {
            $this->mysql->privileges()->updatePrivileges($username, $database, 'ALL PRIVILEGES');
        }

        MysqlSsoUser::firstOrNew(['user_id' => $user->id, 'username' => $username])->save();
    }

    private static function importKey(User $user): string
    {
        return "mysql-sso-import:{$user->id}";
    }
}
