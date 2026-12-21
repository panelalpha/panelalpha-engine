<?php

namespace App\System\Project\Dind;

use App\Models\User;
use App\System\Project;
use App\System\Services\Mysql;
use App\System\Services\Mysql\AccountMap;
use App\System\Services\Mysql\DatabaseCopyResult;
use App\System\Services\Pgsql;
use App\System\Services\Pgsql\ProjectDatabaseCopier;

/**
 * The MySQL databases of a container project beside its application's, its PostgreSQL databases, and their users,
 * named in its files and env vars. A staging copy or a clone gets its own, under its prefix and with the same
 * passwords, so its files are pointed at them; a push points the pushed files at the other side's own. A copy made
 * before that still names the live databases, and a push from it finds nothing to rename.
 */
final class CopiedDatabaseLogins
{
    public function __construct(
        private readonly Mysql $mysql,
        private readonly Pgsql $pgsql,
    ) {}

    /**
     * A copy's files and env vars pointed at the databases and users copied for it, with a warning for a file that
     * could not be rewritten.
     */
    public function pointCopyAtItsOwn(Project $copy, User $source, DatabaseCopyResult $copied): DatabaseCopyResult
    {
        $app = AppDatabase::nameFor($source);
        $names = [
            ...$copied->pgsqlDatabases,
            ...$copied->pgsqlUsers,
            ...array_diff_key([...$copied->databases, ...$copied->users], [$app => true]),
        ];
        $warnings = $this->renameInFiles($copy, $names, $source->username);
        $copy->renameDatabaseLoginsInEnvVars($names);

        return $copied->withWarnings($warnings);
    }

    /**
     * What a push renames in the files it brings, source name => target name, and the warnings for what it leaves:
     * only databases and users the target owns are named, and none of a server's when a user's password differs on
     * the two sides, as the files' login would then not sign in.
     *
     * @param  array<string, string>  $pushedDatabases  source MySQL database => the target database a push writes into
     * @return array{names: array<string, string>, warnings: list<string>}
     */
    public function forPush(User $from, User $to, array $pushedDatabases): array
    {
        $app = AppDatabase::nameFor($from);
        $mysql = self::namesOnTarget(
            'MySQL',
            $from,
            $to,
            array_diff_key($pushedDatabases, [$app => true]),
            $to->mysqlDatabases()->pluck('database')->all(),
            array_diff_key(AccountMap::between($from, $to)->accounts(), [$app => true]),
            fn (string $user): ?string => $this->mysql->users()->nativePasswordHash($user),
        );
        $pgsql = self::namesOnTarget(
            'PostgreSQL',
            $from,
            $to,
            ProjectDatabaseCopier::pushedNames($from, $to),
            $to->pgsqlDatabases()->pluck('database')->all(),
            AccountMap::map(
                $from->getMysqlPrefix(),
                $to->getMysqlPrefix(),
                array_values($from->pgsqlUsers()->pluck('user')->map(strval(...))->all()),
                array_values($to->pgsqlUsers()->pluck('user')->map(strval(...))->all()),
            )->accounts(),
            fn (string $user): ?string => $this->pgsql->users()->passwordVerifier($user),
        );

        return ['names' => [...$pgsql['names'], ...$mysql['names']], 'warnings' => [...$mysql['warnings'], ...$pgsql['warnings']]];
    }

    /**
     * @param  array<string, string>  $names
     * @return list<string>
     */
    public function renameInFiles(Project $project, array $names, string $source): array
    {
        try {
            $project->renameDatabaseLoginsInFiles($names);
        } catch (\Throwable $e) {
            return ["The files could not all be pointed at this project's databases, so some still name {$source}'s: "
                .trim($e->getMessage())];
        }

        return [];
    }

    /**
     * One server's databases and users of $from renamed to $to's.
     *
     * @param  array<string, string>  $pushedDatabases  source database => target database
     * @param  array<mixed>  $owned  the target's databases on that server
     * @param  array<string, string>  $users  source user => the target's user
     * @param  \Closure(string): ?string  $passwordOf  user => what it signs in with, as the server stores it
     * @return array{names: array<string, string>, warnings: list<string>}
     */
    private static function namesOnTarget(
        string $server,
        User $from,
        User $to,
        array $pushedDatabases,
        array $owned,
        array $users,
        \Closure $passwordOf,
    ): array {
        $databases = [];
        $warnings = [];
        foreach ($pushedDatabases as $source => $target) {
            if (in_array($target, $owned, true)) {
                $databases[$source] = $target;
            } else {
                $warnings[] = "{$to->username} has no {$server} database '{$target}', so the pushed files that name '{$source}' still name it.";
            }
        }
        $differing = self::usersWithAnotherPassword($users, $passwordOf);
        if ($differing !== []) {
            $source = array_key_first($differing);

            return ['names' => [], 'warnings' => [
                ...$warnings,
                "Where the pushed files name {$from->username}'s {$server} databases, they still do: user '{$source}' signs in "
                    ."with another password than '{$differing[$source]}' on {$to->username}, so the files' login would not "
                    ."work under {$to->username}'s names. Give both the same password and push again, or change the "
                    ."names in {$to->username}'s settings.",
            ]];
        }

        return ['names' => [...$databases, ...$users], 'warnings' => $warnings];
    }

    /**
     * @param  array<string, string>  $users  source user => target user
     * @param  \Closure(string): ?string  $passwordOf
     * @return array<string, string> source user => target user, for those whose stored passwords differ
     */
    private static function usersWithAnotherPassword(array $users, \Closure $passwordOf): array
    {
        $differing = [];
        foreach ($users as $source => $target) {
            $from = $passwordOf((string) $source);
            $to = $passwordOf($target);
            if ($from !== null && $to !== null && ! hash_equals($from, $to)) {
                $differing[$source] = $target;
            }
        }

        return $differing;
    }
}
