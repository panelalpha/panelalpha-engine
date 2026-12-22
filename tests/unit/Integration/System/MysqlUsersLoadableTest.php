<?php

namespace Tests\Integration\System;

use App\System\Services\Mysql\Users;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What canLoadAs() makes of an account's row in mysql.global_priv, read as MariaDB's JSON_VALUE reads it: true is 1. */
class MysqlUsersLoadableTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function accounts(): iterable
    {
        yield 'an ordinary account' => ['{"plugin":"mysql_native_password"}', true];
        yield 'one unlocked again' => ['{"plugin":"mysql_native_password","account_locked":false}', true];
        yield 'one of a suspended project' => ['{"plugin":"mysql_native_password","account_locked":true}', false];
        yield 'one that signs in some other way' => ['{"plugin":"ed25519"}', false];
    }

    #[DataProvider('accounts')]
    public function test_only_an_unlocked_native_account_can_load(string $row, bool $loadable): void
    {
        $this->assertSame($loadable, $this->users(['shop_web' => $row])->canLoadAs('shop_web'));
    }

    public function test_an_account_that_is_not_there_cannot_load(): void
    {
        $this->assertFalse($this->users([])->canLoadAs('shop_web'));
    }

    /** @param  array<string, string>  $rows  user => its Priv */
    private function users(array $rows): Users
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->sqliteCreateFunction('JSON_VALUE', static function (string $json, string $path): ?string {
            $value = json_decode($json, true)[substr($path, 2)] ?? null;

            return is_bool($value) ? ($value ? '1' : '0') : $value;
        });
        $pdo->exec("ATTACH ':memory:' AS mysql");
        $pdo->exec('CREATE TABLE mysql.global_priv (User TEXT, Host TEXT, Priv TEXT)');
        foreach ($rows as $user => $priv) {
            $pdo->prepare('INSERT INTO mysql.global_priv VALUES (?, ?, ?)')->execute([$user, '%', $priv]);
        }

        return new Users($pdo, '%');
    }
}
