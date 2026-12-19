<?php

namespace Tests\Integration\System;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use App\System\Services\Mysql\SsoAccount;
use PDO;
use PDOException;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The grants of the project's sso_ account as a real MariaDB applies them. A recorded REVOKE cannot show what the server
 * keeps: REVOKE ALL ON *.* leaves every database grant in place, so a dump's USE of another database of the project
 * went through.
 *
 * Runs against the server named by PA_TEST_SITES_DB_HOST (PA_TEST_SITES_DB_USER, default root, and
 * PA_TEST_SITES_DB_PASSWORD), as the root account the engine uses on sites-db, and skips without it.
 */
class SsoAccountSitesDbTest extends TestCase
{
    use InMemoryDatabase;

    private const PASSWORD = 'Sso-account-test-1';

    private string $host;

    private Mysql $mysql;

    private User $user;

    private string $sso;

    protected function setUp(): void
    {
        parent::setUp();
        $host = getenv('PA_TEST_SITES_DB_HOST');
        if (! is_string($host) || $host === '') {
            $this->markTestSkipped('PA_TEST_SITES_DB_HOST names no MariaDB server to grant on.');
        }
        $this->host = $host;
        config([
            'env.USERS_DB_HOST' => $host,
            'env.USERS_DB_USERNAME' => getenv('PA_TEST_SITES_DB_USER') ?: 'root',
            'env.USERS_DB_PASSWORD' => (string) getenv('PA_TEST_SITES_DB_PASSWORD'),
        ]);
        $this->bootInMemoryDatabase();
        $this->mysql = new Mysql;

        $username = 'ssot'.substr(bin2hex(random_bytes(4)), 0, 6);
        $this->user = $this->makeUser($username, ['mysql_prefix' => $username.'_']);
        $this->sso = SsoAccount::nameFor($this->user);
        foreach (['a', 'b'] as $name) {
            $this->mysql->databases()->createDatabase($this->database($name));
            $this->user->mysqlDatabases()->create(['database' => $this->database($name)]);
        }
        $this->user->refresh();
    }

    protected function tearDown(): void
    {
        if (isset($this->user)) {
            foreach (['a', 'b'] as $name) {
                $this->mysql->databases()->deleteDatabase($this->database($name));
            }
            $this->mysql->users()->deleteUser($this->sso);
        }
        parent::tearDown();
    }

    public function test_an_import_cannot_reach_another_database_of_the_project(): void
    {
        $account = new SsoAccount($this->mysql);
        $account->provision($this->user);

        $account->provision($this->user, $this->database('b'));
        $this->mysql->users()->changeUserPassword($this->sso, self::PASSWORD);
        $import = $this->signIn($this->database('b'));

        $import->exec('CREATE TABLE imported (id INT)');
        $this->assertRefused(fn () => $import->exec('USE `'.$this->database('a').'`'));
        $this->assertRefused(fn () => $import->exec('CREATE TABLE `'.$this->database('a').'`.leaked (id INT)'));
        $this->assertSame([], $this->mysql->databases()->tables($this->database('a')));
        $this->assertSame([$this->database('b')], array_keys($this->mysql->privileges()->showPrivileges($this->sso)));
    }

    public function test_the_end_of_an_import_gives_back_every_database_of_the_project(): void
    {
        $account = new SsoAccount($this->mysql);
        $account->provision($this->user, $this->database('b'));

        $account->endImport($this->user);
        $this->mysql->users()->changeUserPassword($this->sso, self::PASSWORD);

        $this->signIn($this->database('b'))->exec('USE `'.$this->database('a').'`');
        $granted = array_keys($this->mysql->privileges()->showPrivileges($this->sso));
        sort($granted);
        $this->assertSame([$this->database('a'), $this->database('b')], $granted);
    }

    public function test_a_deleted_database_leaves_no_grant_on_the_account(): void
    {
        (new SsoAccount($this->mysql))->provision($this->user);
        $this->serveThroughTheApi();

        $this->deleteJson("/api/projects/{$this->user->username}/mysql/databases/a")->assertOk();

        $this->assertSame([$this->database('b')], array_keys($this->mysql->privileges()->showPrivileges($this->sso)));
    }

    public function test_a_database_the_project_no_longer_has_is_not_granted_again(): void
    {
        $account = new SsoAccount($this->mysql);
        $account->provision($this->user);
        $this->user->mysqlDatabases()->getQuery()->where('database', $this->database('a'))->delete();

        $account->provision($this->user->refresh());

        $this->assertSame([$this->database('b')], array_keys($this->mysql->privileges()->showPrivileges($this->sso)));
    }

    /**
     * MariaDB reads `_` in a database grant as any one character, also inside backticks: granted `<project>__b`
     * unescaped, the account also reached `<project>_ab`, which a project named `<project>_a` could own.
     */
    public function test_a_database_name_with_wildcard_characters_grants_that_database_alone(): void
    {
        $wildcard = $this->database('_b');
        $other = $this->database('ab');
        $this->mysql->databases()->createDatabase($wildcard);
        $this->mysql->databases()->createDatabase($other);
        try {
            $this->user->mysqlDatabases()->create(['database' => $wildcard]);
            (new SsoAccount($this->mysql))->provision($this->user->refresh());
            $this->mysql->users()->changeUserPassword($this->sso, self::PASSWORD);

            $this->signIn($wildcard)->exec('CREATE TABLE own (id INT)');
            $this->assertRefused(fn () => $this->signIn($other));
            $this->assertContains($wildcard, array_keys($this->mysql->privileges()->showPrivileges($this->sso)));
        } finally {
            $this->mysql->databases()->deleteDatabase($wildcard);
            $this->mysql->databases()->deleteDatabase($other);
        }
    }

    private function database(string $name): string
    {
        return $this->user->username.'_'.$name;
    }

    private function signIn(string $database): PDO
    {
        return new PDO("mysql:host={$this->host};dbname={$database}", $this->sso, self::PASSWORD, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    private function assertRefused(callable $statement): void
    {
        try {
            $statement();
            $this->fail('the statement should have been refused');
        } catch (PDOException $e) {
            $this->assertMatchesRegularExpression('/\b(1044|1142)\]? .*denied/', $e->getMessage());
        }
    }

    private function serveThroughTheApi(): void
    {
        $this->withoutMiddleware(Authenticate::class);
        $mysql = $this->mysql;
        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly Mysql $sitesDb) {}

            public function mysql(): Mysql
            {
                return $this->sitesDb;
            }
        });
        $this->app->instance(SiteDatabase::class, new class extends SiteDatabase
        {
            public function nameOf(User $user): ?string
            {
                return null;
            }
        });
    }
}
