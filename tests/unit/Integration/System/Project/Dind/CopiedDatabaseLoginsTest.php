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

    /** @return array{0: User, 1: User} the live project and its staging copy, each with its PostgreSQL database and role */
    private function pgsqlPair(string $liveVerifier, string $copyVerifier): array
    {
        $shop = $this->user('shop');
        $stg = $this->user('stg');
        foreach ([[$shop, $liveVerifier], [$stg, $copyVerifier]] as [$project, $verifier]) {
            $prefix = $project->username;
            $project->pgsqlDatabases()->create(['database' => "{$prefix}_shop"]);
            $project->pgsqlUsers()->create(['user' => "{$prefix}_web"]);
            $this->pgsql->roles["{$prefix}_web"] = ['login' => true, 'password' => $verifier];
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
