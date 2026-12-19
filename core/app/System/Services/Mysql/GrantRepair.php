<?php

namespace App\System\Services\Mysql;

use App\Models\MysqlSsoUser;
use App\Models\MysqlUser;
use App\Models\User;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings the grants of project and phpMyAdmin MySQL users in line with how they are granted: a database grant with
 * live wildcards is granted again escaped, and a project's `sso_*` user loses every database its project does not own.
 * Running it again changes nothing; a user that fails is logged and the rest carry on.
 */
class GrantRepair
{
    private int $escaped = 0;

    /** @var list<string> */
    private array $exposingProjects = [];

    public function __construct(
        private readonly Mysql $mysql,
    ) {}

    /** @return array{escaped: int, exposing_projects: list<string>} users granted again escaped, projects whose `sso_*` user held others' databases */
    public function repair(): array
    {
        $this->escaped = 0;
        $this->exposingProjects = [];
        $projectUsers = MysqlUser::query()->orderBy('id')->get();
        foreach ($projectUsers as $mysqlUser) {
            $this->repairUser($mysqlUser->user, fn () => $this->repairProjectUser($mysqlUser));
        }

        $projectNames = $projectUsers->pluck('user')->all();
        foreach (MysqlSsoUser::query()->orderBy('id')->pluck('username')->unique() as $name) {
            if (! in_array($name, $projectNames, true)) {
                $this->repairUser((string) $name, fn () => $this->escape((string) $name));
            }
        }

        return ['escaped' => $this->escaped, 'exposing_projects' => $this->exposingProjects];
    }

    private function repairUser(string $name, callable $repair): void
    {
        try {
            $repair();
        } catch (Throwable $e) {
            Log::warning('The database grants of a MySQL user could not be repaired', ['user' => $name, 'error' => $e->getMessage()]);
        }
    }

    private function repairProjectUser(MysqlUser $mysqlUser): void
    {
        if (SsoAccount::isReservedName($mysqlUser->user)) {
            $this->revokeForeignDatabases($mysqlUser);
        }
        $this->escape($mysqlUser->user);
    }

    private function escape(string $name): void
    {
        if ($this->mysql->privileges()->escapeWildcardGrants($name) !== []) {
            $this->escaped++;
        }
    }

    private function revokeForeignDatabases(MysqlUser $mysqlUser): void
    {
        $project = User::query()->find($mysqlUser->user_id);
        $owned = $project?->mysqlDatabases()->pluck('database')->map(static fn (mixed $name): string => (string) $name)->all() ?? [];
        $foreign = array_values(array_diff(array_map('strval', array_keys($this->mysql->privileges()->showPrivileges($mysqlUser->user))), $owned));
        if ($foreign === []) {
            return;
        }

        $projectName = $project === null ? (string) $mysqlUser->user_id : $project->username;
        $this->exposingProjects[] = $projectName;
        Log::warning('A project MySQL user named as a phpMyAdmin account holds databases of other projects; revoking them', [
            'project' => $projectName,
            'mysql_user' => $mysqlUser->user,
            'databases' => $foreign,
        ]);
        foreach ($foreign as $database) {
            $this->mysql->privileges()->revokeAllOnDatabase($mysqlUser->user, $database);
        }
    }
}
