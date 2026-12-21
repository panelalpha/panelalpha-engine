<?php

namespace App\System\Services\Pgsql;

use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\System\Services\Mysql;
use App\System\Services\Mysql\AccountMap;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Mysql\DatabaseCopyResult;
use App\System\Services\Mysql\RenamedNames;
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
        $names = self::namesInCopy($source, $dest);

        foreach ($names->pgsqlDatabases as $from => $to) {
            PgsqlDatabase::create(['user_id' => $dest->id, 'database' => $to]);
            $log("Copying PostgreSQL database {$from} to {$to}");
            $this->pgsql->databases()->createDatabase($to);
            $this->pgsql->copyDatabase((string) $from, $to);
        }

        foreach ($names->pgsqlUsers as $from => $to) {
            PgsqlUser::create(['user_id' => $dest->id, 'user' => $to]);
            $log("Copying PostgreSQL user {$from} to {$to}");
            $this->pgsql->users()->copyUser((string) $from, $to);
            $held = $this->pgsql->privileges()->showPrivileges((string) $from, array_keys($names->pgsqlDatabases));
            foreach ($held as $database => $privileges) {
                $this->pgsql->privileges()->updatePrivileges($to, $names->pgsqlDatabases[$database], $privileges);
            }
        }

        return $names->pgsqlDatabases;
    }

    /** The databases and users {@see copyProjectDatabases()} gives $dest, known before anything is copied. */
    public static function namesInCopy(User $source, User $dest): DatabaseCopyResult
    {
        $fromPrefix = $source->getMysqlPrefix();
        $toPrefix = $dest->getMysqlPrefix();
        $databases = [];
        foreach ($source->pgsqlDatabases as $row) {
            $databases[$row->database] = DatabaseCopier::mapName($row->database, $fromPrefix, $toPrefix);
        }
        $users = [];
        foreach ($source->pgsqlUsers as $row) {
            $users[$row->user] = DatabaseCopier::mapName($row->user, $fromPrefix, $toPrefix);
        }

        return new DatabaseCopyResult(pgsqlDatabases: $databases, pgsqlUsers: $users);
    }

    /**
     * The target database each source database is pushed into ({@see pushInto()}): the one its name maps onto, or the
     * one the engine renamed that one to.
     *
     * @return array<string, string> source database => target database
     */
    public static function pushedNames(User $from, User $to): array
    {
        $mapped = [];
        foreach ($from->pgsqlDatabases()->pluck('database') as $database) {
            $mapped[(string) $database] = DatabaseCopier::mapName((string) $database, $from->getMysqlPrefix(), $to->getMysqlPrefix());
        }

        /** @var list<PgsqlDatabase> $rows */
        $rows = $to->pgsqlDatabases()->get()->all();

        return RenamedNames::follow($mapped, $rows, 'database');
    }

    /**
     * The target's role each source role is pushed onto: the one its name maps onto, or the one the engine renamed that
     * one to. A role the target has under neither name is left out.
     *
     * @return array<string, string> source role => target role
     */
    public static function pushedUsers(User $from, User $to): array
    {
        $mapped = [];
        foreach ($from->pgsqlUsers()->pluck('user') as $user) {
            $mapped[(string) $user] = DatabaseCopier::mapName((string) $user, $from->getMysqlPrefix(), $to->getMysqlPrefix());
        }

        /** @var list<PgsqlUser> $rows */
        $rows = $to->pgsqlUsers()->get()->all();
        $owned = array_map(static fn (PgsqlUser $row): string => $row->user, $rows);

        return AccountMap::of(RenamedNames::follow($mapped, $rows, 'user'), $owned)->accounts();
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
        $destinations = self::pushedNames($from, $to);
        $warnings = [];

        foreach ($from->pgsqlDatabases as $row) {
            $dest = $destinations[$row->database];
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
