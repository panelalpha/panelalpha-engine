<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProjectBusyException;
use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Limits\CreateLock;
use App\Lib\Project\ProjectDeleter;
use App\Models\FtpAccount;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\PgsqlDatabase;
use App\Models\PgsqlUser;
use App\Models\User;
use App\Support\PgsqlFeature;
use App\System;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakePgsqlServer;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * FTP accounts and MySQL and PostgreSQL databases and users created while their project is deleted: a create sent once
 * the delete holds the project is refused before it writes, and the delete waits for one already writing before it
 * removes anything, so no login, database or user outlives the project for the next one given its name.
 */
class AccountChangesDuringProjectDeleteTest extends TestCase
{
    use InMemoryDatabase;

    private FakePgsqlServer $server;

    private string $name;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->server = new FakePgsqlServer;
        $this->app->instance(System::class, $this->server->system());
        $this->app->instance(PgsqlFeature::class, new class extends PgsqlFeature
        {
            public function __construct() {}

            public function enabled(): bool
            {
                return true;
            }
        });
        $this->name = 'accdel'.bin2hex(random_bytes(3));
        $this->user = $this->makeUser($this->name, ['mysql_prefix' => $this->name.'_', 'ftp_accounts_limit' => 5]);
        $this->makeMainDomain($this->user, $this->name.'.test');
    }

    protected function tearDown(): void
    {
        DeployLogger::deleteUserLogs($this->name);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function creates(): iterable
    {
        yield 'FTP account' => ['ftp-accounts', ['user' => 'late', 'domain' => '{domain}', 'password' => 'secret-pass-1']];
        yield 'MySQL database' => ['mysql/databases', ['name' => 'late']];
        yield 'MySQL user' => ['mysql/users', ['name' => 'late', 'password' => 'long-enough-1']];
        yield 'PostgreSQL database' => ['pgsql/databases', ['name' => 'late']];
        yield 'PostgreSQL user' => ['pgsql/users', ['name' => 'late', 'password' => 'long-enough-1']];
    }

    /** @param  array<string, string>  $body */
    #[DataProvider('creates')]
    public function test_a_create_sent_while_the_project_is_being_deleted_is_refused_and_writes_nothing(string $endpoint, array $body): void
    {
        $body = array_map(fn (string $value): string => str_replace('{domain}', $this->name.'.test', $value), $body);
        $delete = DeployLock::acquireFor($this->name, DeployLock::HOLDER_DELETE);

        try {
            $this->postJson("/api/projects/{$this->name}/{$endpoint}", $body)
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
        } finally {
            $delete->release();
        }

        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertSame(0, MysqlDatabase::query()->count());
        $this->assertSame(0, MysqlUser::query()->count());
        $this->assertSame(0, PgsqlDatabase::query()->count());
        $this->assertSame(0, PgsqlUser::query()->count());
        $this->assertSame([], $this->server->sql());
    }

    /** @return iterable<string, array{string}> */
    public static function locks(): iterable
    {
        foreach (['ftp_accounts', 'mysql_databases', 'mysql_users', 'pgsql_databases', 'pgsql_users'] as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('locks')]
    public function test_a_delete_does_not_remove_anything_while_a_create_is_writing(string $kind): void
    {
        $writing = Cache::lock(CreateLock::key($this->user, $kind), CreateLock::SECONDS);
        $this->assertTrue($writing->get());

        try {
            app(ProjectDeleter::class)->delete($this->user);
            $this->fail("the project was deleted while a create holding {$kind} was writing");
        } catch (ProjectBusyException $e) {
            $this->assertSame(['code' => ProjectBusyException::CODE], $e->problem());
        } finally {
            $writing->release();
        }

        $this->assertTrue(User::query()->whereKey($this->user->id)->exists());
        $this->assertNull(DeployLock::heldBy($this->name));
    }
}
