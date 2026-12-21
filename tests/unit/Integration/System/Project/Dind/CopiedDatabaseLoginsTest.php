<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User;
use App\System\Project;
use App\System\Project\Dind\CopiedDatabaseLogins;
use App\System\Services\Mysql\DatabaseCopyResult;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A container staging copy or clone has its own MySQL databases beside the application's, with the same passwords, so
 * its files name them and not the live ones; a push points the files it brings at the other side's own again.
 */
class CopiedDatabaseLoginsTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingAppMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->mysql = new RecordingAppMysql;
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
            ["The files could not all be pointed at this project's MySQL databases, so some still name live's: sed: permission denied"],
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
        return new CopiedDatabaseLogins($this->mysql);
    }
}
