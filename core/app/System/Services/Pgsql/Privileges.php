<?php

namespace App\System\Services\Pgsql;

use App\System\Services\Pgsql;
use PDO;

/**
 * What a project user may do in one of the project's databases, expressed in
 * the terms the MySQL API already uses: `ALL PRIVILEGES`, or a list of table
 * privileges.
 *
 * ALL PRIVILEGES is membership of the database's owner role, with every
 * session in the database switched to it. Anything less is granted on the
 * tables and sequences of the `public` schema, now and, through default
 * privileges of the owner role, for every table created there later.
 */
class Privileges
{
    public const ALL = 'ALL PRIVILEGES';

    /** Table privileges, in the order they are reported. */
    public const TABLE_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];

    /** Database privilege a user may hold beside table privileges. */
    public const TEMPORARY = 'TEMPORARY';

    /** @var array<string, string> aclexplode()'s privilege_type => the name the API uses */
    private const ACL_NAMES = [
        'SELECT' => 'SELECT', 'INSERT' => 'INSERT', 'UPDATE' => 'UPDATE', 'DELETE' => 'DELETE',
        'TRUNCATE' => 'TRUNCATE', 'REFERENCES' => 'REFERENCES', 'TRIGGER' => 'TRIGGER',
    ];

    public function __construct(
        private readonly Pgsql $pgsql,
    ) {}

    /** @return list<string> every value {@see updatePrivileges()} accepts in its comma-separated list */
    public static function available(): array
    {
        return [self::ALL, ...self::TABLE_PRIVILEGES, self::TEMPORARY];
    }

    /**
     * @param  string  $privileges  `ALL PRIVILEGES`, or a comma-separated list of {@see available()}
     */
    public function updatePrivileges(string $user, string $database, string $privileges): void
    {
        $this->revokeIfExists($user, $database);
        $requested = self::parse($privileges);
        if (in_array(self::ALL, $requested, true)) {
            $this->grantAll($user, $database);

            return;
        }
        $this->grantSome($user, $database, $requested);
    }

    public function revokeIfExists(string $user, string $database): void
    {
        $pdo = $this->pgsql->connection();
        $role = Pgsql::quoteIdentifier($user);
        $owner = Pgsql::quoteIdentifier(Pgsql::ownerRole($database));
        $quotedDatabase = Pgsql::quoteIdentifier($database);

        if ($this->isMember($user, Pgsql::ownerRole($database))) {
            $pdo->exec("REVOKE {$owner} FROM {$role}");
        }
        $pdo->exec("ALTER ROLE {$role} IN DATABASE {$quotedDatabase} RESET role");
        $pdo->exec("REVOKE ALL ON DATABASE {$quotedDatabase} FROM {$role}");

        $inside = $this->pgsql->connection($database);
        $inside->exec("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$role}");
        $inside->exec("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$role}");
        $inside->exec("REVOKE ALL ON SCHEMA public FROM {$role}");
        $inside->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public REVOKE ALL ON TABLES FROM {$role}");
        $inside->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public REVOKE ALL ON SEQUENCES FROM {$role}");
    }

    /**
     * Every database of $databases $user holds privileges on, and which.
     *
     * @param  list<string>  $databases
     * @return array<string, string> database => `ALL PRIVILEGES` or e.g. `SELECT, INSERT`
     */
    public function showPrivileges(string $user, array $databases): array
    {
        $privileges = [];
        foreach ($databases as $database) {
            $held = $this->held($user, $database);
            if ($held !== '') {
                $privileges[$database] = $held;
            }
        }

        return $privileges;
    }

    /**
     * Which of $users hold privileges on $database, and which.
     *
     * @param  list<string>  $users
     * @return array<string, string> user => `ALL PRIVILEGES` or e.g. `SELECT, INSERT`
     */
    public function onDatabase(string $database, array $users): array
    {
        $held = [];
        foreach ($users as $user) {
            $privileges = $this->held($user, $database);
            if ($privileges !== '') {
                $held[$user] = $privileges;
            }
        }

        return $held;
    }

    /**
     * Sets every member of $database's owner role to switch to it again. The
     * setting names the role as text, so renaming the role or the database
     * leaves members switching to a name that no longer exists.
     */
    public function repointMembers(string $database): void
    {
        $owner = Pgsql::ownerRole($database);
        $pdo = $this->pgsql->connection();
        $members = $pdo->prepare(
            'SELECT u.rolname FROM pg_catalog.pg_auth_members m JOIN pg_catalog.pg_roles o ON o.oid = m.roleid '
            .'JOIN pg_catalog.pg_roles u ON u.oid = m.member WHERE o.rolname = ?'
        );
        $members->execute([$owner]);
        foreach ($members->fetchAll(PDO::FETCH_COLUMN) as $member) {
            if (is_string($member)) {
                $this->switchTo($member, $database);
            }
        }
    }

    private function held(string $user, string $database): string
    {
        if (! $this->pgsql->databases()->databaseExists($database)) {
            return '';
        }
        if ($this->isMember($user, Pgsql::ownerRole($database))) {
            return self::ALL;
        }

        $held = $this->defaultTablePrivileges($user, $database);
        if ($this->hasTemporary($user, $database)) {
            $held[] = self::TEMPORARY;
        }

        return implode(', ', $held);
    }

    private function grantAll(string $user, string $database): void
    {
        $pdo = $this->pgsql->connection();
        $role = Pgsql::quoteIdentifier($user);
        $pdo->exec('GRANT ALL ON DATABASE '.Pgsql::quoteIdentifier($database)." TO {$role}");
        $pdo->exec('GRANT '.Pgsql::quoteIdentifier(Pgsql::ownerRole($database))." TO {$role}");
        $this->switchTo($user, $database);
    }

    /**
     * @param  list<string>  $requested
     */
    private function grantSome(string $user, string $database, array $requested): void
    {
        $role = Pgsql::quoteIdentifier($user);
        $owner = Pgsql::quoteIdentifier(Pgsql::ownerRole($database));
        $databasePrivileges = in_array(self::TEMPORARY, $requested, true) ? 'CONNECT, TEMPORARY' : 'CONNECT';
        $this->pgsql->connection()->exec(
            "GRANT {$databasePrivileges} ON DATABASE ".Pgsql::quoteIdentifier($database)." TO {$role}"
        );

        $tables = array_values(array_intersect(self::TABLE_PRIVILEGES, $requested));
        $inside = $this->pgsql->connection($database);
        $inside->exec("GRANT USAGE ON SCHEMA public TO {$role}");
        if ($tables !== []) {
            $tableList = implode(', ', $tables);
            $inside->exec("GRANT {$tableList} ON ALL TABLES IN SCHEMA public TO {$role}");
            $inside->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT {$tableList} ON TABLES TO {$role}");
        }
        $sequences = self::sequencePrivileges($tables);
        if ($sequences !== []) {
            $sequenceList = implode(', ', $sequences);
            $inside->exec("GRANT {$sequenceList} ON ALL SEQUENCES IN SCHEMA public TO {$role}");
            $inside->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$owner} IN SCHEMA public GRANT {$sequenceList} ON SEQUENCES TO {$role}");
        }
    }

    /**
     * Reading a serial column's sequence needs SELECT on it; inserting a row
     * needs USAGE to call nextval(); UPDATE on a table may call setval().
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private static function sequencePrivileges(array $tables): array
    {
        $sequences = [];
        if (in_array('SELECT', $tables, true)) {
            $sequences[] = 'SELECT';
        }
        if (in_array('INSERT', $tables, true) || in_array('UPDATE', $tables, true)) {
            $sequences[] = 'USAGE';
        }
        if (in_array('UPDATE', $tables, true)) {
            $sequences[] = 'UPDATE';
        }

        return $sequences;
    }

    private function switchTo(string $user, string $database): void
    {
        $pdo = $this->pgsql->connection();
        $pdo->exec('ALTER ROLE '.Pgsql::quoteIdentifier($user).' IN DATABASE '.Pgsql::quoteIdentifier($database)
            .' SET role = '.$pdo->quote(Pgsql::ownerRole($database)));
    }

    private function isMember(string $user, string $role): bool
    {
        $query = $this->pgsql->connection()->prepare(
            'SELECT 1 FROM pg_catalog.pg_auth_members m JOIN pg_catalog.pg_roles r ON r.oid = m.roleid '
            .'JOIN pg_catalog.pg_roles u ON u.oid = m.member WHERE r.rolname = ? AND u.rolname = ?'
        );
        $query->execute([$role, $user]);

        return $query->fetchColumn() !== false;
    }

    /** @return list<string> */
    private function defaultTablePrivileges(string $user, string $database): array
    {
        $query = $this->pgsql->connection($database)->prepare(
            'SELECT a.privilege_type FROM pg_catalog.pg_default_acl d '
            .'JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace '
            .'JOIN pg_catalog.pg_roles o ON o.oid = d.defaclrole '
            .'CROSS JOIN LATERAL pg_catalog.aclexplode(d.defaclacl) a '
            .'JOIN pg_catalog.pg_roles g ON g.oid = a.grantee '
            ."WHERE d.defaclobjtype = 'r' AND n.nspname = 'public' AND o.rolname = ? AND g.rolname = ?"
        );
        $query->execute([Pgsql::ownerRole($database), $user]);
        $types = $query->fetchAll(PDO::FETCH_COLUMN);

        $held = [];
        foreach (self::ACL_NAMES as $type => $name) {
            if (in_array($type, $types, true)) {
                $held[] = $name;
            }
        }

        return $held;
    }

    private function hasTemporary(string $user, string $database): bool
    {
        $query = $this->pgsql->connection()->prepare(
            'SELECT 1 FROM pg_catalog.pg_database d CROSS JOIN LATERAL pg_catalog.aclexplode(d.datacl) a '
            .'JOIN pg_catalog.pg_roles g ON g.oid = a.grantee '
            ."WHERE d.datname = ? AND g.rolname = ? AND a.privilege_type = 'TEMPORARY'"
        );
        $query->execute([$database, $user]);

        return $query->fetchColumn() !== false;
    }

    /** @return list<string> */
    private static function parse(string $privileges): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $privileges)), static fn (string $p): bool => $p !== ''));
    }
}
