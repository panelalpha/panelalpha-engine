<?php

namespace Tests\Integration\System;

use App\Exceptions\MysqlUserRefusedException;
use App\Models\MysqlSsoUser;
use App\Models\MysqlUser;
use App\Models\User;
use App\System\Services\Mysql\SsoAccount;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * The account a dump import runs as is the project's phpMyAdmin one: made when missing, granted exactly the project's
 * databases, and an existing one keeps its password, so an open phpMyAdmin session is not signed out by an import.
 */
class SsoAccountTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->mysql = new RecordingMysql;
    }

    public function test_a_missing_account_is_made_and_granted_every_project_database(): void
    {
        $user = $this->projectWithDatabases('shop', ['shop_a', 'shop_b']);

        $name = (new SsoAccount($this->mysql))->provision($user);

        $this->assertSame('sso_shop', $name);
        $calls = $this->mysql->recorded();
        $this->assertSame(['createUser', 'sso_shop'], array_slice($calls[0], 0, 2));
        $this->assertSame(27, strlen($calls[0][2]));
        $this->assertSame([
            ['revokeAll', 'sso_shop'],
            ['updatePrivileges', 'sso_shop', 'shop_a', 'ALL PRIVILEGES'],
            ['updatePrivileges', 'sso_shop', 'shop_b', 'ALL PRIVILEGES'],
        ], array_slice($calls, 1));
        $this->assertTrue(MysqlSsoUser::query()->where('user_id', $user->id)->where('username', 'sso_shop')->exists());
    }

    public function test_an_existing_account_keeps_its_password_and_gets_the_project_databases_again(): void
    {
        $user = $this->projectWithDatabases('shop', ['shop_a']);
        $this->mysql->existingUsers = ['sso_shop'];

        (new SsoAccount($this->mysql))->provision($user);
        (new SsoAccount($this->mysql))->provision($user);

        $this->assertSame([
            ['revokeAll', 'sso_shop'],
            ['updatePrivileges', 'sso_shop', 'shop_a', 'ALL PRIVILEGES'],
            ['revokeAll', 'sso_shop'],
            ['updatePrivileges', 'sso_shop', 'shop_a', 'ALL PRIVILEGES'],
        ], $this->mysql->recorded());
        $this->assertSame(1, MysqlSsoUser::query()->count());
    }

    /** A dump's USE of another database of the project dropped its tables while the task reported only the target. */
    public function test_an_import_is_granted_only_the_database_it_imports_into(): void
    {
        $user = $this->projectWithDatabases('shop', ['shop_a', 'shop_b']);
        $this->mysql->existingUsers = ['sso_shop'];

        (new SsoAccount($this->mysql))->provision($user, 'shop_b');

        $this->assertSame([
            ['revokeAll', 'sso_shop'],
            ['updatePrivileges', 'sso_shop', 'shop_b', 'ALL PRIVILEGES'],
        ], $this->mysql->recorded());
    }

    public function test_a_phpmyadmin_sign_in_during_an_import_gets_only_the_database_being_imported_into(): void
    {
        $user = $this->projectWithDatabases('shop', ['shop_a', 'shop_b']);
        $this->mysql->existingUsers = ['sso_shop'];
        (new SsoAccount($this->mysql))->provision($user, 'shop_b');

        (new SsoAccount($this->mysql))->freshCredentials($user);

        $this->assertSame([
            ['revokeAll', 'sso_shop'],
            ['updatePrivileges', 'sso_shop', 'shop_b', 'ALL PRIVILEGES'],
        ], array_slice($this->mysql->recorded(), -2));
    }

    public function test_the_end_of_an_import_gives_the_account_every_project_database_again(): void
    {
        $user = $this->projectWithDatabases('shop', ['shop_a', 'shop_b']);
        $this->mysql->existingUsers = ['sso_shop'];
        $account = new SsoAccount($this->mysql);
        $account->provision($user, 'shop_b');

        $account->endImport($user);
        $account->freshCredentials($user);

        $all = [
            ['revokeAll', 'sso_shop'],
            ['updatePrivileges', 'sso_shop', 'shop_a', 'ALL PRIVILEGES'],
            ['updatePrivileges', 'sso_shop', 'shop_b', 'ALL PRIVILEGES'],
        ];
        $calls = array_values(array_filter($this->mysql->recorded(), static fn (array $call): bool => $call[0] !== 'changeUserPassword'));
        $this->assertSame([...$all, ...$all], array_slice($calls, 2));
    }

    public function test_the_name_is_the_project_username_behind_sso(): void
    {
        $user = new User;
        $user->username = 'shop';

        $this->assertSame('sso_shop', SsoAccount::nameFor($user));
    }

    /** @param list<string> $databases */
    /**
     * A project named `sso` could make `sso_shop` as its own MySQL user: signing in with it, or granting it, would hand
     * that project the password and every database of `shop`.
     */
    public function test_an_account_a_project_made_as_its_own_mysql_user_is_neither_signed_in_with_nor_granted(): void
    {
        $user = $this->projectWithDatabases('shop', ['shop_a']);
        $other = $this->makeUser('sso', ['mysql_prefix' => 'sso_']);
        MysqlUser::create(['user_id' => $other->id, 'user' => 'sso_shop']);
        $this->mysql->existingUsers = ['sso_shop'];

        foreach ([
            fn () => (new SsoAccount($this->mysql))->provision($user),
            fn () => (new SsoAccount($this->mysql))->provision($user, 'shop_a'),
            fn () => (new SsoAccount($this->mysql))->freshCredentials($user),
        ] as $call) {
            try {
                $call();
                $this->fail('the account should have been refused');
            } catch (MysqlUserRefusedException $e) {
                $this->assertStringContainsString("'sso_shop'", $e->getMessage());
            }
        }

        $this->assertSame([], $this->mysql->recorded());
        $this->assertSame(0, MysqlSsoUser::query()->count());
    }

    private function projectWithDatabases(string $username, array $databases): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        foreach ($databases as $database) {
            $user->mysqlDatabases()->create(['database' => $database]);
        }

        return $user->refresh();
    }
}
