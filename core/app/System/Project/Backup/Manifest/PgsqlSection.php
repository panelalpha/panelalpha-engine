<?php

namespace App\System\Project\Backup\Manifest;

use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\System\Project as UserProject;

/**
 * The project's PostgreSQL databases and what each of its PostgreSQL users holds on them. No password verifier: nothing
 * restores a user from a manifest, and a backup holding PostgreSQL databases is restored only into its own project.
 */
final class PgsqlSection implements ManifestSection
{
    public function name(): string
    {
        return 'pgsql';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();
        $databases = array_map(
            static fn (PgsqlDatabase $database): string => $database->database,
            PgsqlDatabase::query()->where('user_id', $user->id)->orderBy('id')->get()->all(),
        );

        return [
            'databases' => $databases,
            'users' => array_map(
                fn (PgsqlUser $account): array => $this->user($project, $account->user, $databases),
                PgsqlUser::query()->where('user_id', $user->id)->orderBy('id')->get()->all(),
            ),
        ];
    }

    /**
     * @param  list<string>  $databases
     * @return array{name: string, grants: array<string, string>}
     */
    private function user(UserProject $project, string $name, array $databases): array
    {
        return ['name' => $name, 'grants' => $databases === [] ? [] : $project->system()->pgsql()->privileges()->showPrivileges($name, $databases)];
    }
}
