<?php

namespace Tests\Integration\System;

use App\Models\MysqlSsoUser;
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

    public function test_the_name_is_the_project_username_behind_sso(): void
    {
        $user = new User;
        $user->username = 'shop';

        $this->assertSame('sso_shop', SsoAccount::nameFor($user));
    }

    /** @param list<string> $databases */
    private function projectWithDatabases(string $username, array $databases): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        foreach ($databases as $database) {
            $user->mysqlDatabases()->create(['database' => $database]);
        }

        return $user->refresh();
    }
}
