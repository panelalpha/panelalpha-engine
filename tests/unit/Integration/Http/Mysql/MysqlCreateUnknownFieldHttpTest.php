<?php

namespace Tests\Integration\Http\Mysql;

use App\Http\Middleware\Authenticate;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\System;
use App\System\Services\Mysql;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\RecordingMysql;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * POST /projects/{username}/mysql/databases and /mysql/users take only the fields they have, as every other create
 * does. A `charset`, `collation`, `host` or `role` is a 422 that names it before sites-db is asked for anything,
 * never a 201 for a database or user that ignored it.
 */
class MysqlCreateUnknownFieldHttpTest extends TestCase
{
    use InMemoryDatabase;

    private RecordingMysql $mysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->mysql = new RecordingMysql;
        $this->app->instance(System::class, new class($this->mysql) extends System
        {
            public function __construct(private readonly RecordingMysql $recording) {}

            public function mysql(): Mysql
            {
                return $this->recording;
            }
        });
        $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
    }

    public function test_a_charset_or_collation_on_a_database_create_is_refused_by_name(): void
    {
        $response = $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'charsettest', 'charset' => 'latin1', 'collation' => 'latin1_swedish_ci']);

        $this->assertUnknown($response, ['charset', 'collation']);
        $this->assertSame([], $this->mysql->calls->getArrayCopy());
        $this->assertSame(0, MysqlDatabase::query()->count());
    }

    public function test_a_host_or_role_on_a_user_create_is_refused_by_name(): void
    {
        $response = $this->postJson('/api/projects/shop/mysql/users', ['name' => 'app', 'password' => 'secret-pass', 'host' => TestNetwork::private(9), 'role' => 'admin']);

        $this->assertUnknown($response, ['host', 'role']);
        $this->assertSame([], $this->mysql->calls->getArrayCopy());
        $this->assertSame(0, MysqlUser::query()->count());
    }

    public function test_the_documented_bodies_still_create(): void
    {
        $this->postJson('/api/projects/shop/mysql/databases', ['name' => 'main'])
            ->assertCreated()
            ->assertJsonPath('data.database', 'shop_main');
        $this->postJson('/api/projects/shop/mysql/users', ['name' => 'app', 'password' => 'secret-pass'])
            ->assertCreated()
            ->assertJsonPath('data.user', 'shop_app');

        $this->assertSame(['shop_main'], MysqlDatabase::query()->pluck('database')->all());
        $this->assertSame(['shop_app'], MysqlUser::query()->pluck('user')->all());
    }

    /** @param list<string> $fields */
    private function assertUnknown(TestResponse $response, array $fields): void
    {
        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(
            array_map(static fn (string $field): array => [$field, 'unknown_field'], $fields),
            array_map(static fn (array $problem): array => [$problem['field'], $problem['code']], $response->json('problems') ?? []),
        );
    }
}
