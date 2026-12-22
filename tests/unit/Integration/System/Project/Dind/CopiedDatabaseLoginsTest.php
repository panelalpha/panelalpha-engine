<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User;
use App\System\Project;
use App\System\Project\Dind\CopiedDatabaseLogins;
use App\System\Services\Mysql\DatabaseCopyResult;
use App\System\Services\Mysql\RenamedNames;
use App\System\Services\Pgsql\ProjectDatabaseCopier;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A container staging copy or clone has its own MySQL databases beside the application's and its own PostgreSQL
 * databases, with the same passwords, so its files name them and not the live ones; a push points the files it brings
 * at the other side's own again.
 */
class CopiedDatabaseLoginsTest extends TestCase
{
    use InMemoryDatabase;

    private const VERIFIER = 'SCRAM-SHA-256$4096:c2FsdA==$a:b';

    private RecordingAppMysql $mysql;

    private FakePgsqlServer $pgsql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->mysql = new RecordingAppMysql;
        $this->pgsql = new FakePgsqlServer;
    }

    public function test_a_copy_names_its_own_databases_and_users_but_not_its_application_database(): void
    {
        $live = $this->user('live');
        $copy = $this->createMock(Project::class);
        $names = ['live_shop' => 'stg_shop', 'live_shopuser' => 'stg_shopuser'];
        $copy->expects($this->once())->method('renameDatabaseLoginsInFiles')->with($names);
        $copy->expects($this->once())->method('renameDatabaseLoginsInEnvVars')->with($names);

        $result = $this->logins()->pointCopyAtItsOwn($copy, $live, new DatabaseCopyResult(
            ['live_app' => 'stg_app', 'live_shop' => 'stg_shop'],
            ['live_shopuser' => 'stg_shopuser'],
        ));

        $this->assertSame([], $result->warnings);
    }

    public function test_a_file_that_cannot_be_rewritten_is_a_warning_on_the_copy(): void
    {
        $copy = $this->createStub(Project::class);
        $copy->method('renameDatabaseLoginsInFiles')->willThrowException(new \RuntimeException('sed: permission denied'));

        $result = $this->logins()->pointCopyAtItsOwn($copy, $this->user('live'), new DatabaseCopyResult(['live_shop' => 'stg_shop']));

        $this->assertSame(
            ["The files could not all be pointed at this project's databases, so some still name live's: sed: permission denied"],
            $result->warnings
        );
    }

    public function test_a_push_names_the_targets_own_databases_and_users(): void
    {
        [$stg, $live] = $this->pushPair('same-secret', 'same-secret');

        $logins = $this->logins()->forPush($stg, $live, ['stg_app' => 'live_app', 'stg_shop' => 'live_shop', 'stg_new' => 'live_new']);

        $this->assertSame(['stg_shop' => 'live_shop', 'stg_shopuser' => 'live_shopuser'], $logins['names']);
        $this->assertSame(["live has no MySQL database 'live_new', so the pushed files that name 'stg_new' still name it."], $logins['warnings']);
    }

    public function test_a_push_into_a_copy_whose_user_has_another_password_renames_nothing(): void
    {
        [$live, $stg] = $this->pushPair('copy-made-before', 'live-secret', reversed: true);

        $logins = $this->logins()->forPush($live, $stg, ['live_shop' => 'stg_shop']);

        $this->assertSame([], $logins['names']);
        $this->assertSame(
            ["Where the pushed files name live's MySQL databases, they still do: user 'live_shopuser' signs in with another "
                ."password than 'stg_shopuser' on stg, so the files' login would not work under stg's names. Give both the "
                ."same password and push again, or change the names in stg's settings."],
            $logins['warnings']
        );
    }

    public function test_a_copy_names_its_own_postgresql_database_and_role_and_a_push_names_the_targets_again(): void
    {
        [$shop, $stg] = $this->pgsqlPair(self::VERIFIER, self::VERIFIER);
        $live = 'postgres://shop_web:secret@database-pgsql.shared-hosting.palocal:5432/shop_shop';
        $url = $live;
        $copy = $this->createMock(Project::class);
        $copy->expects($this->once())->method('renameDatabaseLoginsInFiles')->with(['shop_shop' => 'stg_shop', 'shop_web' => 'stg_web']);
        $copy->expects($this->once())->method('renameDatabaseLoginsInEnvVars')->willReturnCallback(
            static function (array $names) use (&$url): void {
                $url = strtr($url, $names);
            }
        );

        $this->logins()->pointCopyAtItsOwn($copy, $shop, ProjectDatabaseCopier::namesInCopy($shop, $stg));
        $this->assertSame('postgres://stg_web:secret@database-pgsql.shared-hosting.palocal:5432/stg_shop', $url);

        $logins = $this->logins()->forPush($stg, $shop, []);
        $this->assertSame(['stg_shop' => 'shop_shop', 'stg_web' => 'shop_web'], $logins['names']);
        $this->assertSame([], $logins['warnings']);
        $this->assertSame($live, strtr($url, $logins['names']));
    }

    public function test_a_push_names_the_postgresql_database_and_role_the_target_renamed(): void
    {
        [$shop, $stg] = $this->pgsqlPair(self::VERIFIER, self::VERIFIER);
        RenamedNames::rename($shop->pgsqlDatabases()->sole(), 'database', 'shop_prod');
        RenamedNames::rename($shop->pgsqlUsers()->sole(), 'user', 'shop_admin');
        $this->pgsql->roles['shop_admin'] = $this->pgsql->roles['shop_web'];
        unset($this->pgsql->roles['shop_web']);
        $this->pgsql->databases['shop_prod'] = true;
        $this->pgsql->members['shop_prod:owner']['shop_admin'] = true;

        $logins = $this->logins()->forPush($stg, $shop, []);

        $this->assertSame(['stg_shop' => 'shop_prod', 'stg_web' => 'shop_admin'], $logins['names']);
        $this->assertSame([], $logins['warnings']);
    }

    public function test_a_push_whose_postgresql_role_has_another_password_renames_no_postgresql_name(): void
    {
        [$shop, $stg] = $this->pgsqlPair('SCRAM-SHA-256$4096:bmV3$c:d', self::VERIFIER);

        $logins = $this->logins()->forPush($stg, $shop, []);

        $this->assertSame([], $logins['names']);
        $this->assertSame(
            ["Where the pushed files name stg's PostgreSQL databases, they still do: user 'stg_web' signs in with another "
                ."password than 'shop_web' on shop, so the files' login would not work under shop's names. Give both the "
                ."same password and push again, or change the names in shop's settings."],
            $logins['warnings']
        );
    }

    public function test_a_name_a_database_and_its_user_share_stays_when_the_target_renamed_only_one(): void
    {
        [$shop, $stg] = $this->pgsqlPair(self::VERIFIER, self::VERIFIER, database: 'crm', user: 'crm');
        RenamedNames::rename($shop->pgsqlDatabases()->sole(), 'database', 'shop_prod');
        $this->pgsql->databases['shop_prod'] = true;
        $this->pgsql->members['shop_prod:owner']['shop_crm'] = true;

        $logins = $this->logins()->forPush($stg, $shop, []);

        $this->assertSame([], $logins['names']);
        $this->assertSame(
            ["The pushed files still name stg's 'stg_crm': 'stg_crm' is 'shop_prod' and 'shop_crm' there. Put that right on shop "
                ."and push again, or change the names in shop's settings."],
            $logins['warnings']
        );
    }

    public function test_a_name_both_servers_have_stays_when_the_target_calls_them_differently(): void
    {
        [$stg, $live] = $this->pushPair('same-secret', 'same-secret');
        $stg->pgsqlDatabases()->create(['database' => 'stg_shop']);
        RenamedNames::rename($live->pgsqlDatabases()->create(['database' => 'live_shop']), 'database', 'live_prod');

        $logins = $this->logins()->forPush($stg, $live, ['stg_shop' => 'live_shop']);

        $this->assertArrayNotHasKey('stg_shop', $logins['names']);
        $this->assertStringContainsString("'stg_shop' is 'live_shop' and 'live_prod' there", $logins['warnings'][0]);
    }

    public function test_a_database_whose_user_the_target_does_not_have_keeps_its_name_with_it(): void
    {
        [$shop, $stg] = $this->pgsqlPair(self::VERIFIER, self::VERIFIER);
        $stg->pgsqlDatabases()->create(['database' => 'stg_shop_new']);
        $stg->pgsqlUsers()->create(['user' => 'stg_new']);
        $shop->pgsqlDatabases()->create(['database' => 'shop_shop_new']);
        $this->pgsql->databases += ['stg_shop_new' => true, 'shop_shop_new' => true];
        $this->pgsql->members['stg_shop_new:owner']['stg_new'] = true;

        $logins = $this->logins()->forPush($stg, $shop, []);

        $this->assertSame(['stg_shop' => 'shop_shop', 'stg_web' => 'shop_web', 'stg_shop_new' => 'stg_shop_new'], $logins['names']);
        $this->assertSame(
            ["The pushed files still name stg's 'stg_shop_new': shop has no PostgreSQL user for 'stg_new'. Put that right on shop "
                ."and push again, or change the names in shop's settings."],
            $logins['warnings']
        );
    }

    public function test_a_database_the_targets_user_cannot_open_keeps_its_name_and_so_does_the_user(): void
    {
        [$shop, $stg] = $this->pgsqlPair(self::VERIFIER, self::VERIFIER);
        $this->pgsql->members['shop_shop:owner'] = [];

        $logins = $this->logins()->forPush($stg, $shop, []);

        $this->assertSame([], $logins['names']);
        $this->assertSame(
            ["The pushed files still name stg's 'stg_shop', 'stg_web': PostgreSQL user 'shop_web' has no access to 'shop_shop' on "
                ."shop. Put that right on shop and push again, or change the names in shop's settings."],
            $logins['warnings']
        );
    }

    public function test_a_mysql_database_whose_user_the_target_renamed_keeps_its_name(): void
    {
        [$stg, $live] = $this->pushPair('same-secret', 'same-secret');
        $live->mysqlUsers()->where('user', 'live_shopuser')->update(['user' => 'live_sales']);
        $this->mysql->users['live_sales'] = $this->mysql->users['live_shopuser'];
        unset($this->mysql->users['live_shopuser']);

        $logins = $this->logins()->forPush($stg, $live, ['stg_shop' => 'live_shop']);

        $this->assertSame([], $logins['names']);
        $this->assertStringContainsString("live has no MySQL user for 'stg_shopuser'", $logins['warnings'][0]);
    }

    /** @return array{0: User, 1: User} the live project and its staging copy, each with its PostgreSQL database and role */
    private function pgsqlPair(string $liveVerifier, string $copyVerifier, string $database = 'shop', string $user = 'web'): array
    {
        $shop = $this->user('shop');
        $stg = $this->user('stg');
        foreach ([[$shop, $liveVerifier], [$stg, $copyVerifier]] as [$project, $verifier]) {
            $prefix = $project->username;
            $project->pgsqlDatabases()->create(['database' => "{$prefix}_{$database}"]);
            $project->pgsqlUsers()->create(['user' => "{$prefix}_{$user}"]);
            $this->pgsql->roles["{$prefix}_{$user}"] = ['login' => true, 'password' => $verifier];
            $this->pgsql->databases["{$prefix}_{$database}"] = true;
            $this->pgsql->members["{$prefix}_{$database}:owner"]["{$prefix}_{$user}"] = true;
        }

        return [$shop, $stg];
    }

    /** @return array{0: User, 1: User} the push's source and target */
    private function pushPair(string $stgPassword, string $livePassword, bool $reversed = false): array
    {
        $stg = $this->user('stg');
        $live = $this->user('live');
        foreach ([[$stg, $stgPassword], [$live, $livePassword]] as [$project, $password]) {
            $prefix = $project->username;
            $project->mysqlDatabases()->create(['database' => "{$prefix}_app"]);
            $project->mysqlDatabases()->create(['database' => "{$prefix}_shop"]);
            $project->mysqlUsers()->create(['user' => "{$prefix}_shopuser"]);
            $this->mysql->users["{$prefix}_shopuser"] = $password;
            $this->mysql->grants[] = ["{$prefix}_shopuser", "{$prefix}_shop", 'ALL PRIVILEGES'];
        }

        return $reversed ? [$live, $stg] : [$stg, $live];
    }

    private function user(string $username): User
    {
        return $this->makeUser($username, ['template' => 'dind', 'mysql_prefix' => $username.'_']);
    }

    private function logins(): CopiedDatabaseLogins
    {
        return new CopiedDatabaseLogins($this->mysql, $this->pgsql->pgsql());
    }
}
