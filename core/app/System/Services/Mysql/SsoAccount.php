<?php

namespace App\System\Services\Mysql;

use App\Models\MysqlSsoUser;
use App\Models\User;
use App\System\Services\Mysql;
use Illuminate\Support\Str;

/**
 * The project's own engine-managed MySQL account, `sso_<username>`: phpMyAdmin signs in with it, and a dump import
 * runs as it. It holds every privilege on the project's databases and nothing else.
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
     */
    public function provision(User $user): string
    {
        $username = self::nameFor($user);
        if (! $this->mysql->users()->userExists($username)) {
            $this->mysql->users()->createUser($username, Str::random(self::PASSWORD_LENGTH));
        }
        $this->grantProjectDatabases($user, $username);

        return $username;
    }

    private function grantProjectDatabases(User $user, string $username): void
    {
        $this->mysql->privileges()->revokeAll($username);
        foreach ($user->mysqlDatabases as $db) {
            $this->mysql->privileges()->updatePrivileges($username, $db->database, 'ALL PRIVILEGES');
        }

        MysqlSsoUser::firstOrNew(['user_id' => $user->id, 'username' => $username])->save();
    }
}
