<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\ImportMysqlDatabase;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * POST /projects/{username}/mysql/databases/{dbname}/import checks, as the project's account, that the dump is a
 * regular file inside its home, refuses a busy project and a database it does not own, and queues the import with a
 * task naming the database and the file the path lands on.
 */
class MysqlDatabaseImportHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const UID = 1001;

    /** @var list<array{0: string, 1: list<string>}> each account request: its action and its values */
    public array $asked = [];

    /** Exit code of the account's regular-file check. */
    public int $isFileExit = 0;

    /** Where the account's resolution of the path lands; null answers the path itself. */
    public ?string $resolvesTo = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();

        $test = $this;
        $this->app->instance(System::class, new class($test) extends System
        {
            public function __construct(private readonly MysqlDatabaseImportHttpTest $test) {}

            public function projectHomeDirPath(string $username): string
            {
                return '/home/'.$username;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $action = is_array($cmd) ? LocalRoot::action($cmd) : null;
                if ($action === null || ! str_starts_with($action, 'account.')) {
                    return FakeProcess::ok();
                }
                $values = LocalRoot::values($cmd);
                $this->test->asked[] = [$action, $values];

                return match ($action) {
                    'account.isFile' => FakeProcess::of($this->test->isFileExit),
                    'account.resolvedFile' => FakeProcess::ok(($this->test->resolvesTo ?? end($values))."\n"),
                    default => FakeProcess::ok(),
                };
            }
        });
    }

    public function test_an_import_is_queued_with_its_task(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');

        $response = $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => 'dumps/shop.sql']);

        $response->assertStatus(202);
        $response->assertJsonPath('data.details.action', 'mysql_database_import');
        $response->assertJsonPath('data.details.database', 'shop_db');
        $response->assertJsonPath('data.details.file', '/home/shop/dumps/shop.sql');
        Queue::assertPushed(
            ImportMysqlDatabase::class,
            static fn (ImportMysqlDatabase $job): bool => $job->username === 'shop'
                && $job->database === 'shop_db'
                && $job->file === '/home/shop/dumps/shop.sql',
        );
    }

    public function test_the_file_is_checked_as_the_account_inside_its_home(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => '/home/shop/shop.sql'])
            ->assertStatus(202);

        $ids = [(string) self::UID, (string) self::UID];
        $this->assertSame([
            ['account.confine', [...$ids, '/home/shop', 'F:/home/shop/shop.sql']],
            ['account.isFile', [...$ids, '/home/shop/shop.sql']],
            ['account.resolvedFile', [...$ids, '/home/shop/shop.sql']],
        ], $this->asked);
    }

    public function test_a_link_is_imported_from_the_file_it_lands_on(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');
        $this->resolvesTo = '/home/shop/releases/7/shop.sql';

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => 'current.sql'])
            ->assertStatus(202)
            ->assertJsonPath('data.details.file', '/home/shop/releases/7/shop.sql');
    }

    public function test_a_link_that_lands_outside_the_home_is_refused(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');
        $this->resolvesTo = '/home/shopper/shop.sql';

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => 'shop.sql'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'file_not_found');

        Queue::assertNothingPushed();
    }

    /**
     * A `.sql.gz`, as the engine's own export writes, was queued and then failed the task on MySQL's syntax error,
     * which quotes the compressed bytes; it is refused by name before anything is queued.
     */
    public function test_a_compressed_dump_is_refused_by_name_before_anything_is_queued(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => 'exports/shop_db-20261213T050000Z.sql.gz'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'file')
            ->assertJsonPath('problems.0.code', 'compressed_dump');

        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_a_path_that_is_not_a_file_in_the_home_is_refused(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');
        $this->isFileExit = 1;

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => 'missing.sql'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'file')
            ->assertJsonPath('problems.0.code', 'file_not_found');

        Queue::assertNothingPushed();
    }

    public function test_a_path_above_the_home_is_refused_without_looking(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => '../../etc/shadow'])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.code', 'file_not_found');

        $this->assertSame([], $this->asked);
        Queue::assertNothingPushed();
    }

    public function test_the_file_is_required(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', [])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_a_database_of_another_project_is_not_found(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');
        $this->projectWithDatabase('other', 'other_db', 'other_');

        $this->postJson('/api/projects/shop/mysql/databases/other_db/import', ['file' => 'shop.sql'])
            ->assertStatus(404);

        Queue::assertNothingPushed();
    }

    public function test_a_project_busy_with_another_job_is_refused(): void
    {
        $this->projectWithDatabase('shop', 'shop_db');
        Task::start(jobType: 'App\\Jobs\\RebuildProject', queue: 'default', username: 'shop')
            ->markRunning();

        $this->postJson('/api/projects/shop/mysql/databases/shop_db/import', ['file' => 'shop.sql'])
            ->assertStatus(409);

        $this->assertSame([], $this->asked);
        Queue::assertNothingPushed();
    }

    public function test_an_unknown_project_is_not_found(): void
    {
        $this->postJson('/api/projects/nobody/mysql/databases/db/import', ['file' => 'shop.sql'])
            ->assertStatus(404);
    }

    private function projectWithDatabase(string $username, string $database, string $prefix = 'shop_'): User
    {
        $user = $this->makeUser($username, ['mysql_prefix' => $prefix, 'UID' => self::UID, 'GID' => self::UID]);
        $user->mysqlDatabases()->create(['database' => $database]);

        return $user->refresh();
    }
}
