<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Limits\CreateLock;
use App\Models\Domain;
use App\Models\FtpAccount;
use App\Models\MysqlDatabase;
use App\Models\MysqlUser;
use App\Models\SftpAccount;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A create counts and adds its row while it holds the project's lock for that kind, so two creates sent together cannot
 * both pass the limit: a second one waits, and one that cannot get the lock in time is answered 409 without creating
 * anything.
 */
class CreateLockHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->broker = new ScriptedBroker;
        $this->alice = $this->makeUser('alice', [
            'template' => 'default', 'UID' => 1001, 'GID' => 1001, 'mysql_prefix' => 'alice_',
            'addon_domains_limit' => 3, 'mysql_databases_limit' => 3, 'ftp_accounts_limit' => 3, 'sftp_accounts_limit' => 3,
        ], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function creates(): iterable
    {
        yield 'addon domain' => ['domains', '/api/projects/alice/domains', ['domain' => 'two.test', 'type' => 'addon']];
        yield 'MySQL database' => ['mysql_databases', '/api/projects/alice/mysql/databases', ['name' => 'second']];
        yield 'MySQL user' => ['mysql_users', '/api/projects/alice/mysql/users', ['name' => 'second', 'password' => 'secret-pass-1']];
        yield 'FTP account' => ['ftp_accounts', '/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1']];
        yield 'SFTP account' => ['sftp_accounts', '/api/projects/alice/sftp-accounts', ['sftp_username' => 'second', 'auth_method' => 'password', 'password' => 'secret-pass']];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('creates')]
    public function test_a_create_waits_for_the_one_running_and_gives_up_with_409(string $kind, string $uri, array $body): void
    {
        $running = Cache::lock(CreateLock::key($this->alice, $kind), CreateLock::SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->postJson($uri, $body)
                ->assertStatus(409)
                ->assertExactJson([
                    'message' => 'Another create of the same kind is still running for this project; try again.',
                    'error_type' => 'create_in_progress',
                ]);
        } finally {
            $running->release();
        }

        $this->assertSame(1, Domain::query()->count(), 'only the main domain');
        $this->assertSame(0, MysqlDatabase::query()->count());
        $this->assertSame(0, MysqlUser::query()->count());
        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertSame(0, SftpAccount::query()->count());
        $this->assertSame([], $this->broker->requests(), 'nothing was asked of the host');
    }

    public function test_a_domain_is_not_added_to_a_project_being_deleted(): void
    {
        $name = 'dom' . bin2hex(random_bytes(4));
        $this->beforeApplicationDestroyed(static fn () => DeployLogger::deleteUserLogs($name));
        $this->makeUser($name, ['template' => 'default', 'UID' => 1003, 'GID' => 1003]);
        $delete = DeployLock::acquireFor($name, DeployLock::HOLDER_DELETE);

        try {
            $this->postJson("/api/projects/{$name}/domains", ['domain' => 'extra.test', 'type' => 'addon'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'project_busy');
        } finally {
            $delete->release();
        }

        $this->assertSame(1, Domain::query()->count(), 'only the main domain');
    }

    /** The limit is counted under the lock, so a row the create before it added counts. */
    public function test_the_limit_is_counted_while_the_lock_is_held(): void
    {
        $this->alice->setFtpAccountsLimit(1);
        $this->alice->save();

        $counted = CreateLock::hold($this->alice, 'ftp_accounts', function (): int {
            $this->alice->ftpAccounts()->create(['user' => 'first@shop.test', 'directory' => '/', 'details' => ['unlimited_quota' => true, 'quota' => -1]]);

            return $this->alice->ftpAccounts()->count();
        });
        $this->assertSame(1, $counted);

        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1'])
            ->assertUnprocessable()
            ->assertJsonPath('error_type', 'ftp_accounts_limit_reached');
        $this->assertTrue(Cache::lock(CreateLock::key($this->alice, 'ftp_accounts'), 1)->get(), 'a refused create releases the lock');
    }

    public function test_a_lock_holds_one_project_and_one_kind(): void
    {
        $bob = $this->makeUser('bob', ['template' => 'default', 'UID' => 1002, 'GID' => 1002]);
        $running = Cache::lock(CreateLock::key($this->alice, 'ftp_accounts'), CreateLock::SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->assertSame('bob', CreateLock::hold($bob, 'ftp_accounts', fn (): string => 'bob'));
            $this->assertSame('sftp', CreateLock::hold($this->alice, 'sftp_accounts', fn (): string => 'sftp'));
        } finally {
            $running->release();
        }

        $this->assertSame('after', CreateLock::hold($this->alice, 'ftp_accounts', fn (): string => 'after'));
    }
}
