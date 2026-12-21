<?php

namespace App\System\Services\Pgsql;

use App\System\Services\Pgsql;

class Users
{
    public function __construct(
        private readonly Pgsql $pgsql,
    ) {}

    public function userExists(string $name): bool
    {
        $query = $this->pgsql->connection()->prepare('SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?');
        $query->execute([$name]);

        return $query->fetchColumn() !== false;
    }

    /** PostgreSQL takes no bound parameter in CREATE ROLE, so the password goes in as a quoted literal. */
    public function createUser(string $name, string $password): void
    {
        $pdo = $this->pgsql->connection();
        $pdo->exec('CREATE ROLE '.Pgsql::quoteIdentifier($name).' LOGIN PASSWORD '.$pdo->quote($password));
    }

    /**
     * $to, logging in with whatever password $from has: the stored SCRAM
     * verifier is handed over as it is, which PostgreSQL accepts in place of a
     * password and which does not depend on the role's name.
     */
    public function copyUser(string $from, string $to): void
    {
        $verifier = $this->passwordVerifier($from);
        $pdo = $this->pgsql->connection();
        $role = 'CREATE ROLE '.Pgsql::quoteIdentifier($to).' LOGIN';
        $pdo->exec($verifier !== null ? $role.' PASSWORD '.$pdo->quote($verifier) : $role);
    }

    /** The stored verifier $name logs in with, null when it has no password. */
    public function passwordVerifier(string $name): ?string
    {
        $query = $this->pgsql->connection()->prepare('SELECT rolpassword FROM pg_catalog.pg_authid WHERE rolname = ?');
        $query->execute([$name]);
        $verifier = $query->fetchColumn();

        return is_string($verifier) && $verifier !== '' ? $verifier : null;
    }

    /**
     * A role that still holds a grant or owns an object in any database cannot
     * be dropped, so whatever it has in $databases is handed to that database's
     * owner role and its grants there removed first.
     *
     * @param  list<string>  $databases  the project's databases
     */
    public function deleteUser(string $name, array $databases): void
    {
        $role = Pgsql::quoteIdentifier($name);
        $databaseList = $this->pgsql->databases();
        foreach ($databases as $database) {
            if (! $databaseList->databaseExists($database)) {
                continue;
            }
            $pdo = $this->pgsql->connection($database);
            $pdo->exec("REASSIGN OWNED BY {$role} TO ".Pgsql::quoteIdentifier(Pgsql::ownerRole($database)));
            $pdo->exec("DROP OWNED BY {$role}");
        }
        $this->pgsql->connection()->exec("DROP ROLE IF EXISTS {$role}");
    }

    /** SCRAM verifiers do not depend on the role name, so the password survives the rename. */
    public function renameUser(string $name, string $newName): void
    {
        $this->pgsql->connection()->exec(
            'ALTER ROLE '.Pgsql::quoteIdentifier($name).' RENAME TO '.Pgsql::quoteIdentifier($newName)
        );
    }

    public function changeUserPassword(string $name, string $password): void
    {
        $pdo = $this->pgsql->connection();
        $pdo->exec('ALTER ROLE '.Pgsql::quoteIdentifier($name).' PASSWORD '.$pdo->quote($password));
    }
}
