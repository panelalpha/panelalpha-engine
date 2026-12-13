<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use App\System\Services\Mysql;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\TestCase;

/**
 * DELETE /projects/{username}/mysql/privileges/{dbuser}/{dbname} refuses the grant the project's WordPress runs on,
 * as deleting that user or database is refused. A PUT that narrows it is refused the same way.
 */
class MysqlSiteGrantRevokeHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    /** @var array{0: ?string, 1: ?string} DB_NAME and DB_USER of the site's wp-config.php */
    private array $site = [null, null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->mysql = new RecordingMysql;
        $mysql = $this->mysql;
        $this->app->instance(System::class, new class($mysql) extends System
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->app->instance(SiteDatabase::class, new class($this) extends SiteDatabase
        {
            public function __construct(private readonly MysqlSiteGrantRevokeHttpTest $test) {}

            public function nameOf(User $user): ?string
            {
                return $this->test->site()[0];
            }

            public function userOf(User $user): ?string
            {
                return $this->test->site()[1];
            }
        });
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->mysqlUsers()->create(['user' => 'shop_wpuser']);
        $shop->mysqlUsers()->create(['user' => 'shop_other']);
        $shop->mysqlDatabases()->create(['database' => 'shop_wpdb']);
        $shop->mysqlDatabases()->create(['database' => 'shop_spare']);
    }

    /** @return array{0: ?string, 1: ?string} */
    public function site(): array
    {
        return $this->site;
    }

    public function test_the_grant_wordpress_runs_on_is_refused_and_kept(): void
    {
        $this->site = ['shop_wpdb', 'shop_wpuser'];

        $this->deleteJson('/api/projects/shop/mysql/privileges/wpuser/wpdb')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'privileges')
            ->assertJsonPath('problems.0.code', 'managed_database');

        $this->assertSame([], $this->mysql->recorded());
    }

    public function test_other_grants_of_a_wordpress_project_are_revoked(): void
    {
        $this->site = ['shop_wpdb', 'shop_wpuser'];

        $this->deleteJson('/api/projects/shop/mysql/privileges/other/wpdb')->assertOk();
        $this->deleteJson('/api/projects/shop/mysql/privileges/wpuser/spare')->assertOk();

        $this->assertSame([
            ['revokeAllOnDatabase', 'shop_other', 'shop_wpdb'],
            ['revokeAllOnDatabase', 'shop_wpuser', 'shop_spare'],
        ], $this->mysql->recorded());
    }

    /** Read-only would leave WordPress unable to save a post, a comment or an option while its pages serve. */
    public function test_narrowing_the_grant_wordpress_runs_on_is_refused_and_kept(): void
    {
        $this->site = ['shop_wpdb', 'shop_wpuser'];

        foreach (['SELECT', 'SELECT,INSERT,UPDATE,DELETE'] as $privileges) {
            $this->putJson('/api/projects/shop/mysql/privileges/wpuser/wpdb', ['privileges' => $privileges])
                ->assertUnprocessable()
                ->assertJsonPath('problems.0.field', 'privileges')
                ->assertJsonPath('problems.0.code', 'managed_database');
        }

        $this->assertSame([], $this->mysql->recorded());
    }

    public function test_the_grant_wordpress_runs_on_can_be_saved_in_full_and_other_grants_narrowed(): void
    {
        $this->site = ['shop_wpdb', 'shop_wpuser'];

        $this->putJson('/api/projects/shop/mysql/privileges/wpuser/wpdb', ['privileges' => 'ALL PRIVILEGES'])->assertOk();
        $this->putJson('/api/projects/shop/mysql/privileges/other/wpdb', ['privileges' => 'SELECT'])->assertOk();
        $this->putJson('/api/projects/shop/mysql/privileges/wpuser/spare', ['privileges' => 'SELECT'])->assertOk();

        $this->assertSame([
            ['updatePrivileges', 'shop_wpuser', 'shop_wpdb', 'ALL PRIVILEGES'],
            ['updatePrivileges', 'shop_other', 'shop_wpdb', 'SELECT'],
            ['updatePrivileges', 'shop_wpuser', 'shop_spare', 'SELECT'],
        ], $this->mysql->recorded());
    }
}
