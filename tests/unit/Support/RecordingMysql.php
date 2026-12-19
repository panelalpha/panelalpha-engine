<?php

namespace Tests\Support;

use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Mysql\Users;
use ArrayObject;
use PDO;

/**
 * A sites-db that records every account, database and grant statement it is
 * asked for, and answers sizes, existence and grants from what a test set.
 */
class RecordingMysql extends Mysql
{
    /** @var ArrayObject<int, list<string>> */
    public ArrayObject $calls;

    /** @var array<string, array<string, string>> user => database => grant */
    public array $grants = [];

    /** @var array<string, list<string>> user => databases it holds through an unescaped grant */
    public array $wildcardGrants = [];

    /** @var array<string, int> */
    public array $sizes = [];

    /** @var list<string> */
    public array $existingUsers = [];

    /** @var list<string> databases the server has without a record, as a concurrent create leaves them */
    public array $existingDatabases = [];

    /** @var array<string, string> user => the mysql_native_password hash it signs in with */
    public array $nativeHashes = [];

    private PDO $unused;

    public function __construct()
    {
        parent::__construct();
        $this->calls = new ArrayObject();
        $this->unused = new PDO('sqlite::memory:');
    }

    public function users(): Users
    {
        $calls = $this->calls;
        $existing = $this->existingUsers;

        return new class($this->unused, $calls, $existing, $this->nativeHashes) extends Users
        {
            /**
             * @param  list<string>  $existing
             * @param  array<string, string>  $nativeHashes
             */
            public function __construct(PDO $pdo, private readonly ArrayObject $calls, private readonly array $existing, private readonly array $nativeHashes)
            {
                parent::__construct($pdo, '%');
            }

            public function userExists(string $name): bool
            {
                return in_array($name, $this->existing, true);
            }

            public function nativePasswordHash(string $name): ?string
            {
                return $this->nativeHashes[$name] ?? null;
            }

            public function createUserFromNativeHash(string $name, string $hash): void
            {
                $this->calls[] = ['createUserFromNativeHash', $name, $hash];
            }

            public function createUser(string $name, string $password): void
            {
                $this->calls[] = ['createUser', $name, $password];
            }

            public function deleteUser(string $name): void
            {
                $this->calls[] = ['deleteUser', $name];
            }

            public function renameUser(string $name, string $newName): void
            {
                $this->calls[] = ['renameUser', $name, $newName];
            }

            public function changeUserPassword(string $name, string $password): void
            {
                $this->calls[] = ['changeUserPassword', $name, $password];
            }

            public function killSessions(string $name): void
            {
                $this->calls[] = ['killSessions', $name];
            }

            public function setLocked(string $name, bool $locked): void
            {
                $this->calls[] = [$locked ? 'lockUser' : 'unlockUser', $name];
            }
        };
    }

    public function databases(): Databases
    {
        $calls = $this->calls;
        $sizes = $this->sizes;

        return new class($this->unused, $calls, $sizes, $this->existingDatabases) extends Databases
        {
            /**
             * @param  array<string, int>  $sizes
             * @param  list<string>  $existing
             */
            public function __construct(PDO $pdo, private readonly ArrayObject $calls, private readonly array $sizes, private readonly array $existing)
            {
                parent::__construct($pdo);
            }

            public function databaseExists(string $name): bool
            {
                return in_array($name, $this->existing, true);
            }

            public function createDatabase(string $name): void
            {
                $this->calls[] = ['createDatabase', $name];
                if (in_array($name, $this->existing, true)) {
                    $refused = new \PDOException("SQLSTATE[HY000]: General error: 1007 Can't create database '{$name}'; database exists");
                    $refused->errorInfo = ['HY000', 1007, "Can't create database '{$name}'; database exists"];
                    throw $refused;
                }
            }

            public function deleteDatabase(string $name): void
            {
                $this->calls[] = ['deleteDatabase', $name];
            }

            public function getDatabaseSize(string $name): int
            {
                return $this->sizes[$name] ?? 0;
            }
        };
    }

    public function privileges(): Privileges
    {
        $calls = $this->calls;
        $grants = $this->grants;

        return new class($this->unused, $calls, $grants, $this->wildcardGrants) extends Privileges
        {
            /**
             * @param  array<string, array<string, string>>  $grants
             * @param  array<string, list<string>>  $wildcardGrants
             */
            public function __construct(PDO $pdo, private readonly ArrayObject $calls, private readonly array $grants, private readonly array $wildcardGrants)
            {
                parent::__construct($pdo, '%');
            }

            public function escapeWildcardGrants(string $user): array
            {
                $this->calls[] = ['escapeWildcardGrants', $user];

                return $this->wildcardGrants[$user] ?? [];
            }

            public function revokeIfExists(string $user, string $database): void
            {
                $this->calls[] = ['revokeIfExists', $user, $database];
            }

            public function revokeAllOnDatabase(string $user, string $database): void
            {
                $this->calls[] = ['revokeAllOnDatabase', $user, $database];
            }

            public function revokeAll(string $user): void
            {
                $this->calls[] = ['revokeAll', $user];
            }

            public function updatePrivileges(string $user, string $database, string $privileges): void
            {
                $this->calls[] = ['updatePrivileges', $user, $database, $privileges];
            }

            public function showPrivileges(string $user): array
            {
                return $this->grants[$user] ?? [];
            }
        };
    }

    /** @return list<list<string>> */
    public function recorded(): array
    {
        return $this->calls->getArrayCopy();
    }
}
