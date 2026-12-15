<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\CopyProject;
use App\Lib\Domains\CopyDomain;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\ProjectCopier;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A project created with the default memory limit stores the ceiling of that moment, 23934 MB on a host whose MemTotal
 * read 24446 MB; with MemTotal at 24346 MB the ceiling is 23834 MB. Every copy still goes ahead, at that ceiling.
 */
class CopyMemoryLimitTest extends TestCase
{
    use InMemoryDatabase;

    private const STORED_DEFAULT_MB = 23934;

    private const CEILING_MB = 23834;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        HostMemoryProbe::fake(new HostMemory(24346));
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_create_copy_of_a_project_made_with_the_default_gets_the_ceiling(): void
    {
        $this->source(self::STORED_DEFAULT_MB);

        $this->postJson('/api/projects', ['name' => 'shopcopy', 'source' => ['type' => 'project', 'from' => 'shopsrc']])
            ->assertStatus(202);

        $this->assertSame(self::CEILING_MB, User::findByUsername('shopcopy')?->getMemoryLimit());
    }

    public function test_a_staging_copy_of_a_project_made_with_the_default_gets_the_ceiling(): void
    {
        $this->source(self::STORED_DEFAULT_MB);

        $this->postJson('/api/projects/shopsrc/staging', ['new_username' => 'shopstage', 'domain' => 'staging.shop.example.test'])
            ->assertStatus(202);

        $this->assertSame(self::CEILING_MB, User::findByUsername('shopstage')?->getMemoryLimit());
    }

    public function test_a_clone_of_a_project_made_with_the_default_is_prepared_at_the_ceiling(): void
    {
        $source = $this->source(self::STORED_DEFAULT_MB);

        $copy = app(ProjectCopier::class)->prepare($source, 'shopclone', null);

        $this->assertSame(self::CEILING_MB, $copy->fresh()?->getMemoryLimit());
    }

    public function test_a_console_staging_copy_of_a_project_made_with_the_default_gets_the_ceiling(): void
    {
        $source = $this->source(self::STORED_DEFAULT_MB);
        $domain = CopyDomain::forStaging($source->domain, 'staging.shop.example.test');
        $this->assertNotNull($domain);

        $copy = $source->makePendingStaging('shopcli', $domain, 'artisan');

        $this->assertSame(self::CEILING_MB, $copy->fresh()?->getMemoryLimit());
    }

    public function test_a_copy_keeps_a_limit_within_the_ceiling(): void
    {
        $this->source(1024);

        $this->postJson('/api/projects', ['name' => 'shopcopy', 'source' => ['type' => 'project', 'from' => 'shopsrc']])
            ->assertStatus(202);
        // A staging copy is refused while a copy still reads the source.
        Task::query()->where('job_type', CopyProject::class)->update(['status' => Task::STATUS_COMPLETED]);
        $this->postJson('/api/projects/shopsrc/staging', ['new_username' => 'shopstage', 'domain' => 'staging.shop.example.test'])
            ->assertStatus(202);

        $this->assertSame(1024, User::findByUsername('shopcopy')?->getMemoryLimit());
        $this->assertSame(1024, User::findByUsername('shopstage')?->getMemoryLimit());
    }

    private function source(int $memoryLimitMb): User
    {
        $source = $this->makeUser('shopsrc', ['template' => 'default', 'memory_limit' => $memoryLimitMb], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');

        return $source;
    }
}
