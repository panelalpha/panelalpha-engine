<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProblemException;
use App\Http\Middleware\Authenticate;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectCopier;
use App\Lib\Project\ProjectCreator;
use App\Models\Domain;
use App\Models\Task;
use App\Models\User;
use App\System;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Tests\Support\CopiesNothing;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * `www.foo` passed the two-label check and lost its `www.` afterwards, so a clone or staging copy (and a new project)
 * was made on the bare name `foo` and answered every request for that Host. The name left is checked again.
 */
class CopyDomainSingleLabelTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        // The copying itself is not what is tested: a clone the checks let through stops here.
        $this->app->instance(ProjectCopier::class, new class extends ProjectCopier
        {
            protected function copyFiles(User $source, User $copy, bool $copyDatabases): array
            {
                return [];
            }
        });
        $source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $this->makeMainDomain($source, 'shop.example.test');
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_clone_on_www_and_a_single_label_is_refused(): void
    {
        $this->assertRefused($this->postJson('/api/projects/shop/clone', ['new_username' => 'asl', 'domain' => 'www.hssolo']), 'hssolo');
    }

    public function test_a_staging_copy_on_www_and_a_single_label_is_refused(): void
    {
        $this->assertRefused($this->postJson('/api/projects/shop/staging', ['new_username' => 'css', 'domain' => 'www.hssingle']), 'hssingle');
    }

    public function test_the_staging_command_refuses_it_too(): void
    {
        $this->app->instance(System::class, CopiesNothing::system());

        $this->artisan('project:staging', ['project' => 'shop', '--new-username' => 'css', '--domain' => 'www.hssingle'])
            ->expectsOutputToContain('hssingle, which is not a domain name of at least two labels')
            ->assertExitCode(1);

        $this->assertNull(User::findByUsername('css'));
        $this->assertFalse(Domain::domainOrAliasExists('hssingle'));
    }

    public function test_www_in_front_of_two_labels_still_gives_the_bare_name(): void
    {
        $this->postJson('/api/projects/shop/staging', ['new_username' => 'css', 'domain' => 'www.copy.example.test'])->assertStatus(202);

        $this->assertSame('copy.example.test', User::findByUsername('css')?->domain);
    }

    public function test_a_new_project_on_www_and_a_single_label_is_refused(): void
    {
        $named = new ReflectionMethod(ProjectCreator::class, 'namedParams');
        $problem = null;
        try {
            $named->invoke(null, new NewProjectInput(['username' => 'solo', 'domain' => 'www.hssolo']));
        } catch (ProblemException $e) {
            $problem = $e->problems[0];
        }

        $this->assertSame('domain', $problem['field'] ?? null);
        $this->assertSame('domain_regex', $problem['code'] ?? null);
        $this->assertSame('shop.example.test', $named->invoke(null, new NewProjectInput(['username' => 'solo', 'domain' => 'www.shop.example.test']))['domain']);
    }

    private function assertRefused(TestResponse $response, string $bare): void
    {
        $response->assertStatus(422);
        $response->assertJsonPath('problems.0.field', 'domain');
        $response->assertJsonPath('problems.0.code', 'domain_regex');
        $this->assertSame(['shop'], User::query()->pluck('username')->all());
        $this->assertFalse(Domain::domainOrAliasExists($bare));
        $this->assertSame(0, Task::query()->count());
        Queue::assertNothingPushed();
    }
}
