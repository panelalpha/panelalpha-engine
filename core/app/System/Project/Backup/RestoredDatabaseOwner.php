<?php

namespace App\System\Project\Backup;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * A restore in place that finds no row of the project for a database takes the database as the project's. Only a
 * name the project could have made itself is taken: under its prefix, not a server's own, and not another project's.
 * Every load into a database checks the same, and that the project has the row.
 */
final class RestoredDatabaseOwner
{
    /**
     * @param  class-string<Model>  $rows  the model whose `database` column names each project's databases
     * @param  list<string>  $reserved  the server's own databases
     *
     * @throws \RuntimeException
     */
    public static function refuseUnlessOwnedBy(User $project, string $name, string $rows, array $reserved): void
    {
        if (! $rows::query()->where('database', $name)->where('user_id', $project->getKey())->exists()) {
            throw self::notTheProjects($name);
        }
        self::refuseUnlessTheProjects($project, $name, $rows, $reserved);
    }

    /**
     * @param  class-string<Model>  $rows  the model whose `database` column names each project's databases
     * @param  list<string>  $reserved  the server's own databases
     *
     * @throws \RuntimeException
     */
    public static function refuseUnlessTheProjects(User $project, string $name, string $rows, array $reserved): void
    {
        $prefix = $project->getMysqlPrefix();
        $anotherProjects = $rows::query()->where('database', $name)->where('user_id', '!=', $project->getKey())->exists();
        if ($anotherProjects || in_array(strtolower($name), $reserved, true) || ($prefix !== '' && ! str_starts_with($name, $prefix))) {
            throw self::notTheProjects($name);
        }
    }

    private static function notTheProjects(string $name): \RuntimeException
    {
        return new \RuntimeException("The database {$name} is not one of this project's, so nothing was restored into it.");
    }
}
