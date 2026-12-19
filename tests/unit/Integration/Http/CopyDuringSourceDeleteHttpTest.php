<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CopyProject;
use App\Jobs\FillProject;
use App\Lib\Deploy\DeployLog\DeployLock;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectRebuild;
use App\Models\Setting;
use App\Models\Task;
use App\Models\User;
use App\System\Project\EmptyTarget;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A delete of a project that starts after a copy or fill of it passed its checks, and before its task existed, did not
 * see that task: both were accepted, and the copy failed late on a missing home or copied a project made again under
 * the name. Whichever of the two comes second is refused.
 */
class CopyDuringSourceDeleteHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ?DeployLock $delete = null;

    /** @var list<int> the copies thrown away */
    public array $discarded = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        $this->delete?->release();
        foreach (['shop', 'tpl', 'dst'] as $name) {
            DeployLogger::deleteUserLogs($name);
        }
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_whose_source_delete_began_while_it_was_set_up_is_refused_and_leaves_nothing(): void
    {
        $this->copierThatMeetsADelete();

        $response = $this->postJson('/api/projects/shop/clone', ['new_username' => 'shopcopy']);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project 'shop' is being deleted. Wait for it to finish.", $response->json('message'));
        $this->assertCount(1, $this->discarded);
        $this->assertNull(User::findByUsername('shopcopy'));
        $copy = Task::query()->where('job_type', CopyProject::class)->sole();
        $this->assertSame(Task::STATUS_FAILED, $copy->status);
    }

    public function test_a_typed_copy_whose_source_delete_began_while_it_was_set_up_is_refused_and_not_queued(): void
    {
        $this->copierThatMeetsADelete();

        $response = $this->postJson('/api/projects', [
            'name' => 'shopcopy',
            'domain' => ['name' => 'copy.example.test'],
            'source' => ['type' => 'project', 'from' => 'shop'],
        ]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project 'shop' is being deleted. Wait for it to finish.", $response->json('message'));
        $this->assertCount(1, $this->discarded);
        $this->assertSame(Task::STATUS_FAILED, Task::query()->where('job_type', CopyProject::class)->sole()->status);
        Queue::assertNotPushed(CopyProject::class);
    }

    public function test_a_fill_whose_source_delete_began_while_it_was_set_up_is_refused_and_not_queued(): void
    {
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild
        {
            protected function lockQueue(DeployLogPaths $paths)
            {
                return fopen('php://memory', 'r');
            }
        });
        $this->app->instance(EmptyTarget::class, new EmptyTarget(function (): bool {
            $this->delete ??= DeployLock::acquireFor('tpl', DeployLock::HOLDER_DELETE);

            return true;
        }));
        $this->makeMainDomain($this->makeUser('tpl', ['mysql_prefix' => 'tpl_']), 'tpl.example.test');
        $this->makeMainDomain($this->makeUser('dst', ['mysql_prefix' => 'dst_']), 'dst.example.test');

        $response = $this->putJson('/api/projects/dst/source', ['source' => ['type' => 'project', 'from' => 'tpl']]);

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame("Project 'tpl' is being deleted. Wait for it to finish.", $response->json('message'));
        $this->assertSame(Task::STATUS_FAILED, Task::query()->where('job_type', FillProject::class)->sole()->status);
        $this->assertNull(User::findByUsernameOrFail('dst')->getDetails()['source'] ?? null);
        Queue::assertNotPushed(FillProject::class);
    }

    /** The source's delete takes its lock while the copy's rows are being prepared, after the copy's idle check. */
    private function copierThatMeetsADelete(): void
    {
        LocalRoot::answerLocally();
        $test = $this;
        $this->app->instance(ProjectCopier::class, new class($test) extends ProjectCopier
        {
            public function __construct(private readonly CopyDuringSourceDeleteHttpTest $test) {}

            public function prepare(User $source, ?string $name, ?string $domain, bool $copyDatabases = true): User
            {
                $this->test->deleteBegins($source->username);

                return parent::prepare($source, $name, $domain, $copyDatabases);
            }

            public function discard(int $copyId): void
            {
                $this->test->discarded[] = $copyId;
                User::query()->whereKey($copyId)->delete();
            }

            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                return [];
            }
        });
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');
    }

    public function deleteBegins(string $username): void
    {
        $this->delete ??= DeployLock::acquireFor($username, DeployLock::HOLDER_DELETE);
    }
}
