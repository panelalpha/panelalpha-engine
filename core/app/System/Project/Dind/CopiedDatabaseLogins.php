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
     * What a push renames in the files it brings, source name => target name, and the warnings for what it leaves: a
     * database the target owns and the users granted on it are named together ({@see PushedLoginNames}), and none of a
     * server's when a user's password differs on the two sides, as the files' login would then not sign in.
     *
     * @param  array<string, string>  $pushedDatabases  source MySQL database => the target database a push writes into
     * @return array{names: array<string, string>, warnings: list<string>}
     */
    public function forPush(User $from, User $to, array $pushedDatabases): array
    {
        $app = [AppDatabase::nameFor($from) => true];
        $names = new PushedLoginNames;
        $warnings = [
            ...self::nameOnTarget(
                $names,
                'MySQL',
                $from,
                $to,
                array_diff_key($pushedDatabases, $app),
                $to->mysqlDatabases()->pluck('database')->all(),
                array_diff_key(array_fill_keys(self::userNames($from->mysqlUsers()->pluck('user')->all()), null), $app),
                AccountMap::between($from, $to)->accounts(),
                fn (string $user): ?string => $this->mysql->users()->nativePasswordHash($user),
                fn (string $user): array => $this->mysql->users()->userExists($user) ? $this->mysql->privileges()->showPrivileges($user) : [],
            ),
            ...self::nameOnTarget(
                $names,
                'PostgreSQL',
                $from,
                $to,
                ProjectDatabaseCopier::pushedNames($from, $to),
                $to->pgsqlDatabases()->pluck('database')->all(),
                array_fill_keys(self::userNames($from->pgsqlUsers()->pluck('user')->all()), null),
                ProjectDatabaseCopier::pushedUsers($from, $to),
                fn (string $user): ?string => $this->pgsql->users()->passwordVerifier($user),
                fn (string $user, array $databases): array => $this->pgsql->privileges()->showPrivileges($user, $databases),
            ),
        ];
        $left = $names->warning($from->username, $to->username);

        return ['names' => $names->names(), 'warnings' => $left === null ? $warnings : [...$warnings, $left]];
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
     * One server's databases and users of $from, and which signs in to which, added to $names under $to's.
     *
     * @param  array<string, string>  $pushedDatabases  source database => target database
     * @param  array<mixed>  $owned  the target's databases on that server
     * @param  array<string, null>  $sourceUsers  every user of the source's on that server, as keys
     * @param  array<string, string>  $targetUsers  source user => the target's user, for those it has
     * @param  \Closure(string): ?string  $passwordOf  user => what it signs in with, as the server stores it
     * @param  \Closure(string, list<string>): array<string, string>  $grantsOf  a user and the databases asked about => database => its privileges
     * @return list<string> warnings
     */
    private static function nameOnTarget(
        PushedLoginNames $names,
        string $server,
        User $from,
        User $to,
        array $pushedDatabases,
        array $owned,
        array $sourceUsers,
        array $targetUsers,
        \Closure $passwordOf,
        \Closure $grantsOf,
    ): array {
        $warnings = [];
        $targetUsers = array_intersect_key($targetUsers, $sourceUsers);
        foreach ($pushedDatabases as $source => $target) {
            $names->add($source, $target);
            if (! in_array($target, $owned, true)) {
                $names->keepCovered($source, "{$to->username} has no {$server} database '{$target}'");
                $warnings[] = "{$to->username} has no {$server} database '{$target}', so the pushed files that name '{$source}' still name it.";
            }
        }
        foreach ($targetUsers as $source => $target) {
            $names->add($source, $target);
        }
        foreach (array_keys($sourceUsers) as $user) {
            $granted = array_intersect_key($pushedDatabases, $grantsOf($user, array_keys($pushedDatabases)));
            self::pairLogins($names, $server, $to, $user, $targetUsers[$user] ?? null, $granted, $grantsOf);
        }

        $differing = self::usersWithAnotherPassword($targetUsers, $passwordOf);
        if ($differing === []) {
            return $warnings;
        }
        $source = array_key_first($differing);
        foreach (array_keys($pushedDatabases + $targetUsers) as $name) {
            $names->keepCovered($name, "'{$source}' has another password on {$to->username}");
        }

        return [
            ...$warnings,
            "Where the pushed files name {$from->username}'s {$server} databases, they still do: user '{$source}' signs in "
                ."with another password than '{$differing[$source]}' on {$to->username}, so the files' login would not "
                ."work under {$to->username}'s names. Give both the same password and push again, or change the "
                ."names in {$to->username}'s settings.",
        ];
    }

    /**
     * $user's sign-ins to the databases it is granted, each kept as it is when the target has no user for it or that
     * one is granted nothing on the target's database.
     *
     * @param  array<string, string>  $databases  source database $user is granted on => target database
     * @param  \Closure(string, list<string>): array<string, string>  $grantsOf
     */
    private static function pairLogins(
        PushedLoginNames $names,
        string $server,
        User $to,
        string $user,
        ?string $targetUser,
        array $databases,
        \Closure $grantsOf,
    ): void {
        $held = $targetUser === null || $databases === [] ? [] : $grantsOf($targetUser, array_values($databases));
        foreach ($databases as $source => $target) {
            $names->login($source, $user);
            if ($targetUser === null) {
                $names->keep($user, "{$to->username} has no {$server} user for '{$user}'");
            } elseif (! isset($held[$target])) {
                $names->keep($source, "{$server} user '{$targetUser}' has no access to '{$target}' on {$to->username}");
            }
        }
    }

    /**
     * @param  array<mixed>  $names
     * @return list<string>
     */
    private static function userNames(array $names): array
    {
        return array_values(array_filter($names, is_string(...)));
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
