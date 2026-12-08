<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\System\Project as UserProject;
use App\System\Project\Dind\AppDatabase;

/** The project's databases, its application database, and each MySQL user with the hash it signs in with and its grants. */
final class DatabasesSection implements ManifestSection
{
    public function name(): string
    {
        return 'mysql';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();

        return [
            'prefix' => $user->getMysqlPrefix(),
            'databases' => array_map(
                static fn (MysqlDatabase $database): string => $database->database,
                $user->getMysqlDatabases(),
            ),
            'app_database' => AppDatabase::isOwnedBy($user) ? AppDatabase::nameFor($user) : null,
            'users' => array_map(
                fn (MysqlUser $account): array => $this->user($project, $account->user),
                MysqlUser::query()->where('user_id', $user->id)->orderBy('id')->get()->all(),
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function user(UserProject $project, string $name): array
    {
        $mysql = $project->system()->mysql();

        return [
            'name' => $name,
            'sign_in' => $this->signIn($mysql->users()->authentication($name)),
            'grants' => $mysql->privileges()->showPrivileges($name),
        ];
    }

    /**
     * @param  array{plugin: string, hash: ?string}|null  $login
     * @return array{plugin: string, authentication_string: string}|null
     */
    private function signIn(?array $login): ?array
    {
        return $login === null ? null : ['plugin' => $login['plugin'], 'authentication_string' => $login['hash'] ?? ''];
    }
}
