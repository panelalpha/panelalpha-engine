<?php

namespace App\System\Services\Pgsql;

use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Pgsql;
use Illuminate\Support\Facades\Log;

/**
 * The PostgreSQL half of a staging, clone or push: every database the source
 * owns under the destination's prefix, its users with the privileges they
 * held, and for a push the target's own copy dumped first so a failure can put
 * it back.
 *
 * A copied user keeps its password: PostgreSQL stores a SCRAM verifier that
 * does not depend on the role's name, so the copy is given the same one.
 */
class ProjectDatabaseCopier
{
    public function __construct(
        private readonly Pgsql $pgsql,
    ) {}

    /**
     * The row is written before the data: a copy that dies part way must still
     * leave a database the destination's teardown can drop.
     *
     * @param  callable(string): void  $log
     * @return array<string, string> source database => destination database
     */
    public function copyProjectDatabases(User $source, User $dest, callable $log): array
    {
        $fromPrefix = $source->getMysqlPrefix();
        $toPrefix = $dest->getMysqlPrefix();

        $databases = [];
        foreach ($source->pgsqlDatabases as $row) {
            $to = DatabaseCopier::mapName($row->database, $fromPrefix, $toPrefix);
            PgsqlDatabase::create(['user_id' => $dest->id, 'database' => $to]);
            $log("Copying PostgreSQL database {$row->database} to {$to}");
            $this->pgsql->databases()->createDatabase($to);
            $this->pgsql->copyDatabase($row->database, $to);
            $databases[$row->database] = $to;
        }

        foreach ($source->pgsqlUsers as $row) {
            $to = DatabaseCopier::mapName($row->user, $fromPrefix, $toPrefix);
            PgsqlUser::create(['user_id' => $dest->id, 'user' => $to]);
            $log("Copying PostgreSQL user {$row->user} to {$to}");
            $this->pgsql->users()->copyUser($row->user, $to);
            $held = $this->pgsql->privileges()->showPrivileges($row->user, array_keys($databases));
            foreach ($held as $database => $privileges) {
                $this->pgsql->privileges()->updatePrivileges($to, $databases[$database], $privileges);
            }
        }

        return $databases;
    }

    /**
     * The target's databases replaced with the source's. One the target owns
     * is dumped into $rollbackDir first and recorded in $rollbacks only once the
     * dump is complete; one it lacks is created, without grants, and recorded
     * in $created so a failed push drops it again.
     *
     * @param  array<string, string>  $rollbacks  destination database => rollback dump
     * @param  list<string>  $created
     * @return list<string> warnings
     */
    public function pushInto(User $from, User $to, string $rollbackDir, array &$rollbacks, array &$created): array
    {
        $owned = $to->pgsqlDatabases()->pluck('database')->all();
        $users = $to->pgsqlUsers()->pluck('user')->all();
        $warnings = [];

        foreach ($from->pgsqlDatabases as $row) {
            $dest = DatabaseCopier::mapName($row->database, $from->getMysqlPrefix(), $to->getMysqlPrefix());
            if (in_array($dest, $owned, true)) {
                $dump = self::rollbackPath($rollbackDir, $dest);
                $this->pgsql->dumpToGzip($dest, $dump);
                $rollbacks[$dest] = $dump;
                $this->pgsql->replaceFromDatabase($dest, $row->database, $users);

                continue;
            }
            PgsqlDatabase::create(['user_id' => $to->id, 'database' => $dest]);
            $created[] = $dest;
            $this->pgsql->databases()->createDatabase($dest);
            $this->pgsql->copyDatabase($row->database, $dest);
            $warnings[] = "Created PostgreSQL database '{$dest}' without grants: the target does not own that database.";
        }

        return $warnings;
    }

    /**
     * @param  array<string, string>  $rollbacks
     * @param  list<string>  $created
     * @return list<string> every step that could not be undone
     */
    public function restorePush(array $rollbacks, array $created, User $to): array
    {
        $users = $to->pgsqlUsers()->pluck('user')->all();
        $failures = [];
        foreach ($rollbacks as $database => $dump) {
            try {
                $this->pgsql->replaceFromGzip($database, $dump, $users);
            } catch (\Throwable $e) {
                $failures[] = "restoring PostgreSQL database '{$database}'";
                Log::warning("Push rollback failed for PostgreSQL database '{$database}': ".$e->getMessage());
            }
        }

        foreach ($created as $database) {
            try {
                $this->pgsql->databases()->deleteDatabase($database);
                $to->pgsqlDatabases()->where('database', $database)->delete();
            } catch (\Throwable $e) {
                $failures[] = "dropping created PostgreSQL database '{$database}'";
                Log::warning("Push cleanup failed for PostgreSQL database '{$database}': ".$e->getMessage());
            }
        }

        return $failures;
    }

    public static function rollbackPath(string $rollbackDir, string $database): string
    {
        return rtrim($rollbackDir, '/').'/pgsql-'.$database.'.sql.gz';
    }

    /**
     * Names a copy under $destPrefix could not hold, found before anything is created.
     *
     * @return list<array{field: string, code: string, message: string}>
     */
    public static function nameProblems(User $source, string $destPrefix, string $field): array
    {
        $sourcePrefix = $source->getMysqlPrefix();
        $problems = [];

        foreach ($source->pgsqlDatabases as $row) {
            $mapped = DatabaseCopier::mapName($row->database, $sourcePrefix, $destPrefix);
            if (! Mysql::isValidDatabaseName($row->database)) {
                $problems[] = [
                    'field' => $field,
                    'code' => 'database_name_unsupported',
                    'message' => "PostgreSQL database '{$row->database}' is outside the name grammar the engine can copy.",
                ];
            } elseif (strlen($mapped) > NameLimits::DATABASE) {
                $problems[] = [
                    'field' => $field,
                    'code' => 'database_name_too_long',
                    'message' => "PostgreSQL database '{$row->database}' maps to '{$mapped}', longer than ".NameLimits::DATABASE.' characters.',
                ];
            }
        }

        foreach ($source->pgsqlUsers as $row) {
            $mapped = DatabaseCopier::mapName($row->user, $sourcePrefix, $destPrefix);
            if (strlen($mapped) > NameLimits::USER) {
                $problems[] = [
                    'field' => $field,
                    'code' => 'database_user_name_too_long',
                    'message' => "PostgreSQL user '{$row->user}' maps to '{$mapped}', longer than ".NameLimits::USER.' characters.',
                ];
            }
        }

        return $problems;
    }
}
