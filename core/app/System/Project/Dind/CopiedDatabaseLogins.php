<?php

namespace App\System\Project\Dind;

use App\Models\User;
use App\System\Project;
use App\System\Services\Mysql;
use App\System\Services\Mysql\AccountMap;
use App\System\Services\Mysql\DatabaseCopyResult;

/**
 * The MySQL databases of a container project beside its application's, and their users, named in its files and env
 * vars. A staging copy or a clone gets its own, under its prefix and with the same passwords, so its files are pointed
 * at them; a push points the pushed files at the other side's own. A copy made before that still names the live
 * databases, and a push from it finds nothing to rename.
 */
final class CopiedDatabaseLogins
{
    public function __construct(private readonly Mysql $mysql) {}

    /**
     * A copy's files and env vars pointed at the databases and users copied for it, with a warning for a file that
     * could not be rewritten.
     */
    public function pointCopyAtItsOwn(Project $copy, User $source, DatabaseCopyResult $copied): DatabaseCopyResult
    {
        $app = AppDatabase::nameFor($source);
        $names = array_diff_key([...$copied->databases, ...$copied->users], [$app => true]);
        $warnings = $this->renameInFiles($copy, $names, $source->username);
        $copy->renameDatabaseLoginsInEnvVars($names);

        return $copied->withWarnings($warnings);
    }

    /**
     * What a push renames in the files it brings, source name => target name, and the warnings for what it leaves:
     * only databases and users the target owns are named, and none when a user's password differs on the two sides,
     * as the files' login would then not sign in.
     *
     * @param  array<string, string>  $pushedDatabases  source database => the target database a push writes into
     * @return array{names: array<string, string>, warnings: list<string>}
     */
    public function forPush(User $from, User $to, array $pushedDatabases): array
    {
        $owned = $to->mysqlDatabases()->pluck('database')->all();
        $app = AppDatabase::nameFor($from);
        $databases = [];
        $warnings = [];
        foreach (array_diff_key($pushedDatabases, [$app => true]) as $source => $target) {
            if (in_array($target, $owned, true)) {
                $databases[$source] = $target;
            } else {
                $warnings[] = "{$to->username} has no MySQL database '{$target}', so the pushed files that name '{$source}' still name it.";
            }
        }
        $users = array_diff_key(AccountMap::between($from, $to)->accounts(), [$app => true]);
        $differing = $this->usersWithAnotherPassword($users);
        if ($differing !== []) {
            $source = array_key_first($differing);

            return ['names' => [], 'warnings' => [
                ...$warnings,
                "Where the pushed files name {$from->username}'s MySQL databases, they still do: user '{$source}' signs in "
                    ."with another password than '{$differing[$source]}' on {$to->username}, so the files' login would not "
                    ."work under {$to->username}'s names. Give both the same password and push again, or change the "
                    ."names in {$to->username}'s settings.",
            ]];
        }

        return ['names' => [...$databases, ...$users], 'warnings' => $warnings];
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
            return ["The files could not all be pointed at this project's MySQL databases, so some still name {$source}'s: "
                .trim($e->getMessage())];
        }

        return [];
    }

    /**
     * @param  array<string, string>  $users  source user => target user
     * @return array<string, string> source user => target user, for those whose mysql_native_password hashes differ
     */
    private function usersWithAnotherPassword(array $users): array
    {
        $differing = [];
        foreach ($users as $source => $target) {
            $from = $this->mysql->users()->nativePasswordHash($source);
            $to = $this->mysql->users()->nativePasswordHash($target);
            if ($from !== null && $to !== null && ! hash_equals($from, $to)) {
                $differing[$source] = $target;
            }
        }

        return $differing;
    }
}
