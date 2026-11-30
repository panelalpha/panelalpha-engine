<?php

namespace Tests\Integration\Project;

use App\Auth\TokenAbilities;
use App\Lib\Project\ProjectDeleter;
use App\Models\Admin;
use App\Models\PersonalAccessToken;
use App\Models\SecretVaultEntry;
use App\Models\User;
use ArrayObject;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use PDO;
use PDOException;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * What a deleted project leaves bound to its name is forgotten after the project is gone: a locked database is
 * retried, a step that still fails is logged on its own and never fails the delete, and every step runs.
 */
class ProjectDeleterCleanupTest extends TestCase
{
    use InMemoryDatabase;

    private string $name;

    private ?string $databaseFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Queue::fake();
        Sleep::fake();
        $this->name = 'delcln'.bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        PersonalAccessToken::flushEventListeners();
        DB::purge('sqlite');
        if ($this->databaseFile !== null) {
            array_map(unlink(...), glob($this->databaseFile.'*') ?: []);
        }
        parent::tearDown();
    }

    public function test_a_scope_write_refused_once_as_locked_is_retried_and_the_delete_succeeds(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $shared = $this->token([$this->name, 'other']);
        $vault = $this->vaultEntry();
        $refusals = $this->scopeWritesRefused(times: 1, failure: $this->lockedDatabase());
        $destroyed = new ArrayObject;
        Log::spy();

        $this->deleter($destroyed)->delete($user);

        $this->assertSame([$this->name], $destroyed->getArrayCopy());
        $this->assertSame(1, $refusals['count']);
        $this->assertSame(['other'], TokenAbilities::of($shared->refresh())->projects());
        $this->assertNull(SecretVaultEntry::query()->find($vault->id));
        Sleep::assertSleptTimes(1);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_a_scope_write_that_keeps_failing_is_logged_and_the_vault_entries_still_go(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $only = $this->token([$this->name]);
        $vault = $this->vaultEntry();
        $this->scopeWritesRefused(times: PHP_INT_MAX, failure: $this->lockedDatabase());
        $destroyed = new ArrayObject;
        Log::spy();

        $this->deleter($destroyed)->delete($user);

        $this->assertSame([$this->name], $destroyed->getArrayCopy());
        $this->assertSame([$this->name], TokenAbilities::of($only->refresh())->projects());
        $this->assertNull(SecretVaultEntry::query()->find($vault->id));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_starts_with($message, "Could not forget the token scopes of deleted project '{$this->name}': ")
                && str_contains($message, 'database is locked'),
        )->once();
    }

    public function test_a_failure_that_is_not_a_lock_is_not_retried(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $this->token([$this->name]);
        $refusals = $this->scopeWritesRefused(times: PHP_INT_MAX, failure: new \RuntimeException('disk full'));
        Log::spy();

        $this->deleter()->delete($user);

        $this->assertSame(1, $refusals['count']);
        Sleep::assertNeverSlept();
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => $message === "Could not forget the token scopes of deleted project '{$this->name}': disk full",
        )->once();
    }

    public function test_a_metrics_table_that_is_missing_leaves_the_rest_of_the_cleanup_running(): void
    {
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $shared = $this->token([$this->name, 'other']);
        $vault = $this->vaultEntry();
        DB::statement('drop table project_metrics');
        Log::spy();

        $this->deleter()->delete($user);

        $this->assertSame(['other'], TokenAbilities::of($shared->refresh())->projects());
        $this->assertNull(SecretVaultEntry::query()->find($vault->id));
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message): bool => str_starts_with($message, "Could not forget the metrics of deleted project '{$this->name}': "),
        )->once();
    }

    /**
     * In WAL mode a connection that writes while its own read is still open is refused at once when another
     * connection committed since that read began; busy_timeout does not apply. The tokens are read in full first.
     */
    public function test_a_commit_from_another_connection_during_the_scope_writes_is_not_a_lock(): void
    {
        $this->bootFileDatabase();
        $user = $this->makeUser($this->name, ['template' => 'dind']);
        $first = $this->token([$this->name, 'other']);
        $second = $this->token([$this->name]);
        $this->token(['other']);
        $other = new PDO('sqlite:'.$this->databaseFile);
        $other->exec('create table concurrent_writes (at integer)');
        PersonalAccessToken::updating(static function () use ($other): void {
            $other->exec('insert into concurrent_writes values (1)');
        });
        Log::spy();

        $this->deleter()->delete($user);

        $this->assertSame(['other'], TokenAbilities::of($first->refresh())->projects());
        $this->assertSame([], TokenAbilities::of($second->refresh())->projects());
        Sleep::assertNeverSlept();
        Log::shouldNotHaveReceived('warning');
    }

    private function bootFileDatabase(): void
    {
        $this->databaseFile = tempnam(sys_get_temp_dir(), 'delcln');
        config([
            'database.connections.sqlite.database' => $this->databaseFile,
            'database.connections.sqlite.journal_mode' => 'wal',
            'database.connections.sqlite.busy_timeout' => 5000,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Artisan::call('migrate', ['--force' => true]);
    }

    /** @return ArrayObject<string, int> how many scope writes were refused */
    private function scopeWritesRefused(int $times, \Throwable $failure): ArrayObject
    {
        $refusals = new ArrayObject(['count' => 0]);
        PersonalAccessToken::updating(static function () use ($refusals, $times, $failure): void {
            if ($refusals['count'] < $times) {
                $refusals['count']++;
                throw $failure;
            }
        });

        return $refusals;
    }

    private function lockedDatabase(): QueryException
    {
        return new QueryException(
            'sqlite',
            'update "personal_access_tokens" set "abilities" = ? where "id" = ?',
            [],
            new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'),
        );
    }

    /** @param  list<string>  $projects */
    private function token(array $projects): PersonalAccessToken
    {
        /** @var PersonalAccessToken */
        return Admin::rootAccount()
            ->createToken('scoped', TokenAbilities::build(api: true, mcp: true, projects: $projects))
            ->accessToken;
    }

    private function vaultEntry(): SecretVaultEntry
    {
        return SecretVaultEntry::create(['ref_hash' => 'h'.$this->name, 'type' => 'env_vars', 'scope' => 'project', 'project' => $this->name]);
    }

    private function deleter(?ArrayObject $destroyed = null): ProjectDeleter
    {
        return new class($destroyed ?? new ArrayObject) extends ProjectDeleter
        {
            public function __construct(private ArrayObject $destroyed)
            {
                parent::__construct();
            }

            protected function destroy(User $user, bool $keepBackups): array
            {
                $this->destroyed->append($user->username);

                return [];
            }
        };
    }
}
