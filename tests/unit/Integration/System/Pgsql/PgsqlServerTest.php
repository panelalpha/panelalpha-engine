<?php

namespace Tests\Integration\System\Pgsql;

use App\System\Services\Pgsql;
use Tests\Support\FakePgsqlServer;
use Tests\TestCase;

/**
 * What the PostgreSQL service asks the server for: a database owned by a role
 * of its own and closed to everyone else, users given ALL PRIVILEGES through
 * that role, and anything less as table privileges that follow new tables.
 */
class PgsqlServerTest extends TestCase
{
    private FakePgsqlServer $server;

    private Pgsql $pgsql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = new FakePgsqlServer;
        $this->pgsql = $this->server->pgsql();
    }

    public function test_a_database_is_owned_by_its_own_role_and_closed_to_public(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');

        $this->assertContains('CREATE ROLE "shop_app:owner" NOLOGIN', $this->server->sql());
        $this->assertContains('CREATE DATABASE "shop_app" OWNER "shop_app:owner"', $this->server->sql());
        $this->assertContains('REVOKE ALL ON DATABASE "shop_app" FROM PUBLIC', $this->server->sql());
        $this->assertTrue($this->pgsql->databases()->databaseExists('shop_app'));
    }

    public function test_an_existing_owner_role_is_reused(): void
    {
        $this->server->roles['shop_app:owner'] = ['login' => false, 'password' => null];

        $this->pgsql->databases()->createDatabase('shop_app');

        $this->assertNotContains('CREATE ROLE "shop_app:owner" NOLOGIN', $this->server->sql());
    }

    public function test_deleting_a_database_ends_its_sessions_and_drops_its_owner_role(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');

        $this->pgsql->databases()->deleteDatabase('shop_app');

        $this->assertContains('DROP DATABASE IF EXISTS "shop_app" WITH (FORCE)', $this->server->sql());
        $this->assertContains('DROP ROLE IF EXISTS "shop_app:owner"', $this->server->sql());
        $this->assertFalse($this->pgsql->databases()->databaseExists('shop_app'));
        $this->assertArrayNotHasKey('shop_app:owner', $this->server->roles);
    }

    public function test_identifiers_are_quoted_and_a_password_is_a_quoted_literal(): void
    {
        $this->pgsql->users()->createUser('shop_a"b', "it's");

        $this->assertSame([
            'CREATE ROLE "shop_a""b" LOGIN PASSWORD \'it\'\'s\'',
        ], $this->server->sql());
        $this->assertSame("it's", $this->server->roles['shop_a"b']['password']);
    }

    public function test_all_privileges_is_membership_of_the_owner_role_and_a_switch_to_it(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');
        $this->pgsql->users()->createUser('shop_u', 'password1');

        $this->pgsql->privileges()->updatePrivileges('shop_u', 'shop_app', 'ALL PRIVILEGES');

        $this->assertArrayHasKey('shop_u', $this->server->members['shop_app:owner']);
        $this->assertSame('shop_app:owner', $this->server->roleSettings['shop_app']['shop_u']);
        $this->assertSame(['shop_app' => 'ALL PRIVILEGES'], $this->pgsql->privileges()->showPrivileges('shop_u', ['shop_app']));
    }

    public function test_table_privileges_are_granted_now_and_for_tables_made_later(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');
        $this->pgsql->users()->createUser('shop_ro', 'password1');

        $this->pgsql->privileges()->updatePrivileges('shop_ro', 'shop_app', 'SELECT,INSERT');

        $inside = array_column(array_filter($this->server->statements, static fn (array $s): bool => $s['database'] === 'shop_app'), 'sql');
        $this->assertContains('GRANT USAGE ON SCHEMA public TO "shop_ro"', $inside);
        $this->assertContains('GRANT SELECT, INSERT ON ALL TABLES IN SCHEMA public TO "shop_ro"', $inside);
        $this->assertContains('ALTER DEFAULT PRIVILEGES FOR ROLE "shop_app:owner" IN SCHEMA public GRANT SELECT, INSERT ON TABLES TO "shop_ro"', $inside);
        $this->assertContains('GRANT SELECT, USAGE ON ALL SEQUENCES IN SCHEMA public TO "shop_ro"', $inside);
        $this->assertContains('GRANT CONNECT ON DATABASE "shop_app" TO "shop_ro"', $this->server->sql());
        $this->assertArrayNotHasKey('shop_app:owner', $this->server->members);
        $this->assertSame(['shop_app' => 'SELECT, INSERT'], $this->pgsql->privileges()->showPrivileges('shop_ro', ['shop_app']));
    }

    public function test_temporary_is_reported_after_table_privileges(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');

        $this->pgsql->privileges()->updatePrivileges('shop_ro', 'shop_app', 'TEMPORARY,SELECT');

        $this->assertSame('SELECT, TEMPORARY', $this->pgsql->privileges()->showPrivileges('shop_ro', ['shop_app'])['shop_app']);
    }

    public function test_a_new_set_of_privileges_replaces_the_old_one(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');
        $this->pgsql->privileges()->updatePrivileges('shop_u', 'shop_app', 'ALL PRIVILEGES');

        $this->pgsql->privileges()->updatePrivileges('shop_u', 'shop_app', 'SELECT');

        $this->assertArrayNotHasKey('shop_u', $this->server->members['shop_app:owner'] ?? []);
        $this->assertArrayNotHasKey('shop_u', $this->server->roleSettings['shop_app'] ?? []);
        $this->assertSame(['shop_app' => 'SELECT'], $this->pgsql->privileges()->showPrivileges('shop_u', ['shop_app']));
    }

    public function test_revoking_leaves_nothing_held(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');
        $this->pgsql->privileges()->updatePrivileges('shop_u', 'shop_app', 'SELECT,TEMPORARY');

        $this->pgsql->privileges()->revokeIfExists('shop_u', 'shop_app');

        $this->assertSame([], $this->pgsql->privileges()->showPrivileges('shop_u', ['shop_app']));
    }

    public function test_a_database_that_is_gone_holds_no_privileges(): void
    {
        $this->assertSame([], $this->pgsql->privileges()->showPrivileges('shop_u', ['shop_gone']));
    }

    public function test_deleting_a_user_hands_what_it_owns_to_each_database_first(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');
        $this->pgsql->users()->createUser('shop_u', 'password1');

        $this->pgsql->users()->deleteUser('shop_u', ['shop_app', 'shop_gone']);

        $inside = array_column(array_filter($this->server->statements, static fn (array $s): bool => $s['database'] === 'shop_app'), 'sql');
        $this->assertSame(['REASSIGN OWNED BY "shop_u" TO "shop_app:owner"', 'DROP OWNED BY "shop_u"'], $inside);
        $this->assertSame([], array_filter($this->server->statements, static fn (array $s): bool => $s['database'] === 'shop_gone'));
        $this->assertSame('DROP ROLE IF EXISTS "shop_u"', $this->server->sql()[array_key_last($this->server->sql())]);
        $this->assertArrayNotHasKey('shop_u', $this->server->roles);
    }

    public function test_a_rename_moves_the_owner_role_and_repoints_its_members(): void
    {
        $this->pgsql->databases()->createDatabase('shop_old');
        $this->pgsql->privileges()->updatePrivileges('shop_u', 'shop_old', 'ALL PRIVILEGES');

        $this->pgsql->databases()->renameDatabase('shop_old', 'shop_new');

        $sql = $this->server->sql();
        $closed = array_search('ALTER DATABASE "shop_old" ALLOW_CONNECTIONS false', $sql, true);
        $renamed = array_search('ALTER DATABASE "shop_old" RENAME TO "shop_new"', $sql, true);
        $this->assertNotFalse($closed);
        $this->assertGreaterThan($closed, $renamed);
        $this->assertContains('ALTER DATABASE "shop_new" ALLOW_CONNECTIONS true', $sql);
        $this->assertContains('ALTER ROLE "shop_old:owner" RENAME TO "shop_new:owner"', $sql);
        $this->assertSame('shop_new:owner', $this->server->roleSettings['shop_new']['shop_u']);
        $this->assertSame(['shop_new' => 'ALL PRIVILEGES'], $this->pgsql->privileges()->showPrivileges('shop_u', ['shop_new']));
    }

    public function test_the_size_is_read_from_the_server(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');

        $this->assertSame(4096, $this->pgsql->databases()->getDatabaseSize('shop_app'));
        $this->assertSame(0, $this->pgsql->databases()->getDatabaseSize('shop_gone'));
    }

    /**
     * Every catalog table and function the engine reads is schema-qualified, so
     * a project owner who sets a database search_path cannot make an unqualified
     * name resolve to a tenant object on the engine's superuser connection.
     */
    public function test_catalog_lookups_are_schema_qualified(): void
    {
        $this->pgsql->databases()->createDatabase('shop_app');
        $this->pgsql->users()->createUser('shop_ro', 'password1');
        $this->pgsql->privileges()->updatePrivileges('shop_ro', 'shop_app', 'SELECT');
        $this->pgsql->privileges()->showPrivileges('shop_ro', ['shop_app']);
        $this->pgsql->users()->userExists('shop_ro');
        $this->pgsql->databases()->databaseExists('shop_app');
        $this->pgsql->databases()->getDatabaseSize('shop_app');
        $this->pgsql->databases()->renameDatabase('shop_app', 'shop_new');

        $catalogs = [
            'aclexplode(', 'pg_default_acl', 'pg_namespace', 'pg_roles', 'pg_auth_members',
            'pg_database', 'pg_authid', 'pg_database_size(', 'pg_terminate_backend(',
            'pg_stat_activity', 'pg_backend_pid(',
        ];
        foreach ($this->server->sql() as $sql) {
            foreach ($catalogs as $catalog) {
                $unqualified = preg_match('/(?<!pg_catalog\.)(?<![a-z_.])'.preg_quote($catalog, '/').'/', $sql);
                $this->assertSame(0, $unqualified, "Unqualified catalog reference `{$catalog}` in: {$sql}");
            }
        }
    }
}
