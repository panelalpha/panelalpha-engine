<?php

namespace App\Lib\Backup;

use App\Lib\Project\Create\CreateShape;
use App\Models\User;
use App\System\Project;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\Networking;
use App\System\Services\Mysql;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a project was, taken before it is deleted and kept on each of its kept backups, so the backup can later be
 * restored into a new project the way restore-into restores one of a live project: `deleted_project` holds the
 * document, `mysql_password_hashes` the hash each MySQL user signs in with.
 *
 * The rows are kept as stored: the project's `details` keep their secrets sealed with the engine's APP_KEY (the
 * environment variables, the login a recipe generated, the application database password), and the password hashes
 * sit under the `encrypted` cast, so a changed APP_KEY leaves both unreadable. The values restore-into derives from
 * the live project, and what it asks the MySQL server about each of the project's users (how it signs in and what it
 * is granted), are kept beside them, read the same way it reads them.
 */
final class DeletedProjectSnapshot
{
    public const int VERSION = 1;

    /** Columns of the project row that are Laravel's sign-in leftovers, never used by a project. */
    private const LEFT_OUT = ['password', 'remember_token'];

    /**
     * @param  array<string, mixed>  $document  `deleted_project`
     * @param  array<string, string>  $passwordHashes  `mysql_password_hashes`: MySQL user => the hash its plugin keeps
     */
    private function __construct(
        public readonly array $document,
        public readonly array $passwordHashes,
    ) {}

    /**
     * A MySQL server that cannot say how a user signs in or what it is granted throws here, so the project is not
     * deleted with backups a restore could not use. The plugin and hash come from {@see Mysql\Users::authentication()},
     * the grants from {@see Mysql\Privileges::showPrivileges()}: what restore-into asks the live server for.
     */
    public static function of(Project $project, Mysql $mysql): self
    {
        $user = $project->model();
        $hashes = [];

        return new self([
            'version' => self::VERSION,
            'project' => self::projectRow($user),
            'project_kind' => self::kindOf($project),
            'runtime' => $project->kind(),
            'home_dir' => $user->getHomeDir(),
            'uid' => $user->getUid(),
            'gid' => $user->getGid(),
            'mysql_prefix' => $user->getMysqlPrefix(),
            'app_database' => AppDatabase::isOwnedBy($user) ? AppDatabase::nameFor($user) : null,
            'public_url' => Networking::publicUrlOf($user),
            'domains' => self::rows($user->domains(), ['id', 'domain', 'type', 'details', 'created_at', 'updated_at']),
            'mysql_databases' => self::rows($user->mysqlDatabases(), ['database', 'details']),
            'mysql_users' => self::mysqlUsers($user, $mysql, $hashes),
        ], $hashes);
    }

    /** `container` or `php_hosting`, the words the create body uses for the two runtimes. */
    public static function kindOf(Project $project): string
    {
        return $project->runsInDind() ? CreateShape::RUNTIME_CONTAINER : CreateShape::RUNTIME_PHP_HOSTING;
    }

    /**
     * The row as the database holds it, read again rather than taken from the model a caller may have changed.
     *
     * @return array<string, mixed>
     */
    private static function projectRow(User $user): array
    {
        $row = (array) ($user->newQuery()->toBase()->where('id', $user->id)->first() ?? []);

        return self::decoded(array_diff_key($row, array_flip(self::LEFT_OUT)));
    }

    /**
     * Each of the project's MySQL users as its row holds it, with what the server answers for it: `plugin` (null for a
     * user the server no longer has) and `grants`, database => privileges as SHOW GRANTS lists them. The hash its
     * plugin keeps goes into $hashes, never into the document.
     *
     * @param  array<string, string>  $hashes
     * @return list<array<string, mixed>>
     */
    private static function mysqlUsers(User $user, Mysql $mysql, array &$hashes): array
    {
        $rows = self::rows($user->mysqlUsers(), ['user', 'details']);
        if ($rows === []) {
            return [];
        }

        $users = $mysql->users();
        $privileges = $mysql->privileges();
        foreach ($rows as $i => $row) {
            $name = (string) $row['user'];
            $login = $users->authentication($name);
            $rows[$i]['plugin'] = $login['plugin'] ?? null;
            $rows[$i]['grants'] = $login === null ? [] : $privileges->showPrivileges($name);
            $hash = $login['hash'] ?? null;
            if ($hash !== null) {
                $hashes[$name] = $hash;
            }
        }

        return $rows;
    }

    /**
     * @param  HasMany<*, *>  $relation
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    private static function rows(HasMany $relation, array $columns): array
    {
        $rows = [];
        foreach ($relation->getQuery()->toBase()->orderBy('id')->get($columns) as $row) {
            $rows[] = self::decoded((array) $row);
        }

        return $rows;
    }

    /**
     * A `details` document as its decoded array, so the snapshot holds one JSON document rather than strings of JSON.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function decoded(array $row): array
    {
        if (is_string($row['details'] ?? null)) {
            $details = json_decode($row['details'], true);
            $row['details'] = is_array($details) ? $details : null;
        }

        return $row;
    }
}
