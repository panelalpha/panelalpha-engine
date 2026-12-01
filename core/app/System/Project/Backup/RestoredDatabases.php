<?php

namespace App\System\Project\Backup;

use App\Exceptions\ProblemException;
use App\Lib\Project\Restore\RestoreSource;
use App\Models\Backup as BackupRecord;
use App\Models\MysqlUser;
use App\Models\User;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql;
use App\System\Services\Mysql\DatabaseCopier;
use App\System\Services\Mysql\DatabaseCopyResult;

/**
 * The databases and logins a backup restored into a new project is loaded into, made before its dumps are: each of the
 * backup's databases under the new project's prefix, owned by it.
 *
 * A PHP hosting copy gets every user of the source with a password of its own and the grants it held, as a project copy
 * does; its WordPress is pointed at them once its files are back. In a container copy the application database is the
 * new project's own, as a deploy provisions it, and what a copy runs rewrites the restored files' login to it. Another
 * database keeps the logins the source has on it, each under the new prefix and with the same password (its
 * mysql_native_password hash), so a restored file that names one needs only its names changed. A login that signs in any
 * other way cannot be carried, and the database it uses is refused.
 */
final class RestoredDatabases
{
    public function __construct(private readonly Mysql $mysql) {}

    /**
     * @throws ProblemException 422 for a PostgreSQL database or a database whose login cannot be carried, 409 for a name already taken
     */
    public function assertCanCarry(RestoreSource $source, BackupRecord $record, string $targetPrefix): void
    {
        PgsqlNotCarried::assertNone($record);
        $uncarried = $this->uncarriedLogins($source, $record);
        if ($uncarried !== []) {
            throw ProblemException::one('backup', 'restore_into_database_unsupported', $uncarried[0]);
        }

        $taken = $this->namesTaken($source, $record, $targetPrefix);
        if ($taken !== []) {
            throw ProblemException::conflict('new_username', 'database_exists', self::takenMessage($taken[0]));
        }
    }

    /**
     * Checked again when the restore runs, before anything is created: a name taken since the call would be recorded as
     * the new project's, and dropped with it.
     */
    public function refuseTakenNames(RestoreSource $source, BackupRecord $record, User $target): void
    {
        $taken = $this->namesTaken($source, $record, $target->getMysqlPrefix());
        if ($taken !== []) {
            throw new \RuntimeException(self::takenMessage($taken[0]));
        }
    }

    /**
     * The new project's databases and logins, empty, for the backup's dumps to be loaded into as its own accounts.
     *
     * @return DatabaseCopyResult source database => new database, and source user => new user; new passwords only for
     *                            a PHP hosting copy, whose WordPress is pointed at them
     */
    public function create(RestoreSource $source, User $target, BackupRecord $record): DatabaseCopyResult
    {
        if (! $source->runsInContainers()) {
            return $this->copier()->createCopiedDatabases(
                $source->mysqlPrefix(),
                $source->mysqlUsers(),
                $source->grantsOf(...),
                $target,
                self::backedUp($record),
                static function (string $line): void {},
            );
        }

        if ($source->ownsAppDatabase()) {
            AppDatabase::provision($target, $this->mysql);
        }

        return $this->carryOtherDatabases($source, $target, $record);
    }

    /**
     * @return list<string> the databases the backup holds
     */
    public static function backedUp(BackupRecord $record): array
    {
        $record->loadMissing('items');
        $names = [];
        foreach ($record->items as $item) {
            $name = $item->details['name'] ?? null;
            if (($item->details['type'] ?? null) === 'database' && is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    private function carryOtherDatabases(RestoreSource $source, User $target, BackupRecord $record): DatabaseCopyResult
    {
        $copier = $this->copier();
        $databases = [];
        foreach ($this->otherDatabases($source, $record) as $name) {
            $databases[$name] = self::mapped($name, $source, $target->getMysqlPrefix());
            $copier->createTargetDatabase($target, $databases[$name]);
        }

        $users = [];
        foreach ($this->loginsOn($source, array_keys($databases)) as $user => $grants) {
            if ($this->isApplicationLogin($source, $user)) {
                $login = AppDatabase::nameFor($target);
            } else {
                $login = $users[$user] = self::mapped($user, $source, $target->getMysqlPrefix());
                $this->carryLogin($source, $target, $user, $login);
            }
            foreach ($grants as $database => $privileges) {
                $this->mysql->privileges()->updatePrivileges($login, $databases[$database], $privileges);
            }
        }

        return new DatabaseCopyResult($databases, $users);
    }

    /** As {@see DatabaseCopier::createTargetDatabase()}: a user the server refused, one already there among them, is not the copy's to drop. */
    private function carryLogin(RestoreSource $source, User $target, string $from, string $to): void
    {
        $hash = $source->nativePasswordHash($from);
        if ($hash === null) {
            throw new \RuntimeException("MySQL user '{$from}' no longer signs in with mysql_native_password, so '{$to}' cannot be given its password.");
        }

        $row = MysqlUser::create(['user_id' => $target->id, 'user' => $to]);
        try {
            $this->mysql->users()->createUserFromNativeHash($to, $hash);
        } catch (\Throwable $e) {
            $row->delete();
            throw $e;
        }
    }

    /**
     * Only a container backup's databases beside the application's need a login carried, and a password nobody knows
     * travels only as a mysql_native_password hash.
     *
     * @return list<string> one message per database that cannot be repointed, naming it
     */
    private function uncarriedLogins(RestoreSource $source, BackupRecord $record): array
    {
        if (! $source->runsInContainers()) {
            return [];
        }

        $messages = [];
        foreach ($this->loginsOn($source, $this->otherDatabases($source, $record)) as $user => $grants) {
            if ($this->isApplicationLogin($source, $user) || $source->nativePasswordHash($user) !== null) {
                continue;
            }
            foreach (array_keys($grants) as $database) {
                $messages[] = "Database '{$database}' is used by MySQL user '{$user}', which does not sign in with "
                    .'mysql_native_password, so the new project\'s copy of that user could not be given its password '
                    .'and the restored files would not reach the new database.';
            }
        }

        return $messages;
    }

    /**
     * @return list<array{kind: string, name: string}>
     */
    private function namesTaken(RestoreSource $source, BackupRecord $record, string $targetPrefix): array
    {
        if (! $source->runsInContainers()) {
            $databases = self::backedUp($record);
            $users = $source->mysqlUsers();
        } else {
            $databases = $this->otherDatabases($source, $record);
            $users = array_values(array_filter(
                array_keys($this->loginsOn($source, $databases)),
                fn (string $user): bool => ! $this->isApplicationLogin($source, $user),
            ));
        }
        $mapped = static fn (string $name): string => self::mapped($name, $source, $targetPrefix);

        return $this->copier()->namesTaken(array_map($mapped, $databases), array_map($mapped, $users));
    }

    /** @return list<string> a container backup's databases beside the application's */
    private function otherDatabases(RestoreSource $source, BackupRecord $record): array
    {
        $application = AppDatabase::nameForPrefix($source->mysqlPrefix());

        return array_values(array_filter(self::backedUp($record), static fn (string $name): bool => $name !== $application));
    }

    /**
     * The source's users granted on any of $databases, with what each holds there.
     *
     * @param  list<string>  $databases
     * @return array<string, array<string, string>> user => database => privileges
     */
    private function loginsOn(RestoreSource $source, array $databases): array
    {
        if ($databases === []) {
            return [];
        }

        $logins = [];
        foreach ($source->mysqlUsers() as $user) {
            $grants = array_intersect_key($source->grantsOf($user), array_flip($databases));
            if ($grants !== []) {
                $logins[$user] = $grants;
            }
        }

        return $logins;
    }

    /** The login the source's deploy made for its application database, which the new project gets anew. */
    private function isApplicationLogin(RestoreSource $source, string $user): bool
    {
        return $user === AppDatabase::nameForPrefix($source->mysqlPrefix()) && $source->ownsAppDatabase();
    }

    private static function mapped(string $name, RestoreSource $source, string $targetPrefix): string
    {
        return DatabaseCopier::mapName($name, $source->mysqlPrefix(), $targetPrefix);
    }

    /** @param array{kind: string, name: string} $taken */
    private static function takenMessage(array $taken): string
    {
        return "The new project's {$taken['kind']} would be named '{$taken['name']}', which already exists.";
    }

    private function copier(): DatabaseCopier
    {
        return new DatabaseCopier($this->mysql);
    }
}
