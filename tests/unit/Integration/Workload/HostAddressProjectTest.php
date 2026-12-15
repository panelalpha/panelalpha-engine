<?php

namespace Tests\Integration\Workload;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Workload\Workload;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\ApiAccess;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\ProvisionEnvironment;
use App\Lib\Project\SystemProvisionEnvironment;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingFirewall;
use Tests\TestCase;

/**
 * `project:create --no-domain`, for the engine-hosted panel: the project is served on the server's own address, so like
 * a worker it gets no domain, only its name reserved, and nothing reports or shows a name no one is sent to. A main
 * domain added later serves it again.
 */
class HostAddressProjectTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        HostMemoryProbe::fake(new HostMemory(8192));
        $this->app->instance(ProvisionEnvironment::class, new class(new SystemProvisionEnvironment) implements ProvisionEnvironment
        {
            public function __construct(private readonly ProvisionEnvironment $host) {}

            public function usernameRowExists(string $username): bool
            {
                return $this->host->usernameRowExists($username);
            }

            public function usernameAvailableOnHost(string $username): bool
            {
                return $this->host->usernameAvailableOnHost($username);
            }

            public function usernameHolders(string $username): array
            {
                return $this->host->usernameHolders($username);
            }

            public function templates(): array
            {
                return ['default', 'dind'];
            }

            public function domainOrAliasExists(string $domain): bool
            {
                return $this->host->domainOrAliasExists($domain);
            }

            public function freeDedicatedIpExists(int $family): bool
            {
                return $this->host->freeDedicatedIpExists($family);
            }
        });
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_project_with_no_domain_only_reserves_its_name(): void
    {
        app(ProjectCreator::class)->queue(NewProjectInput::fromArray(['username' => 'panel', 'template' => 'dind', 'no_domain' => true]));

        $user = User::findByUsernameOrFail('panel');
        $this->assertNull($user->getMainDomain());
        $this->assertSame(0, Domain::query()->count());
        $this->assertNotSame('', (string) $user->domain, 'the name stays reserved for the project');
        $this->assertTrue(Workload::servedOnHostAddress($user));
        $this->assertTrue(Workload::hasNoDomain($user));
        $this->assertNull(Workload::shownDomain($user));
        $this->assertSame([], $user->getDetails()['domain'], 'no allocation for a public URL check to warn about');
        $this->assertFalse(Workload::domainWithdrawn($user), 'a web deploy does not give it a domain back');
        Queue::assertPushed(DeployProject::class);
    }

    public function test_without_no_domain_a_project_still_gets_its_main_domain(): void
    {
        app(ProjectCreator::class)->queue(NewProjectInput::fromArray(['username' => 'shop', 'template' => 'dind']));

        $user = User::findByUsernameOrFail('shop');
        $this->assertNotNull($user->getMainDomain());
        $this->assertFalse(Workload::hasNoDomain($user));
        $this->assertSame($user->domain, Workload::shownDomain($user));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function contradictions(): array
    {
        return [
            'a domain' => [['domain' => 'panel.example.test']],
            'a panelalpha.online tunnel' => [['tunnel' => 'panelalpha']],
            'a worker' => [['workload' => 'worker']],
            'a PHP hosting project' => [['template' => 'default']],
        ];
    }

    /** @param  array<string, mixed>  $extra */
    #[\PHPUnit\Framework\Attributes\DataProvider('contradictions')]
    public function test_no_domain_is_refused_with(array $extra): void
    {
        try {
            NewProjectInput::fromArray(['username' => 'panel', 'template' => 'dind', 'no_domain' => true, ...$extra]);
            $this->fail('the create should have been refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('no_domain', $e->errors());
        }
        $this->assertNull(User::findByUsername('panel'));
    }

    public function test_no_domain_with_tunnel_none_is_accepted(): void
    {
        $input = NewProjectInput::fromArray(['username' => 'panel', 'template' => 'dind', 'no_domain' => true, 'tunnel' => 'none']);

        $this->assertTrue($input->params['no_domain']);
    }

    public function test_the_api_takes_no_no_domain(): void
    {
        $this->postJson('/api/users', ['username' => 'panel', 'template' => 'dind', 'no_domain' => true])->assertStatus(422);

        $this->assertNull(User::findByUsername('panel'));
    }

    public function test_the_cli_takes_it_only_with_full_privileges(): void
    {
        $code = Artisan::call('project:create', ['--project' => 'panel', '--template' => 'dind', '--no-domain' => true, '--quiet-deploy' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('--no-domain needs --full-privileges', Artisan::output());
        $this->assertNull(User::findByUsername('panel'));
    }

    public function test_the_cli_creates_the_panel_on_the_servers_address(): void
    {
        $this->app->instance(ApiAccess::class, new ApiAccess(firewall: new RecordingFirewall()));
        $this->app->instance(ProjectCreator::class, new class extends ProjectCreator
        {
            public function startDeployLog(User $user): ?DeployLogger
            {
                return null;
            }

            public function deploy(User $user, ?DeployLogger $deployLogger): void {}
        });

        $code = Artisan::call('project:create', ['--project' => 'panel', '--template' => 'dind', '--full-privileges' => true, '--no-domain' => true, '--quiet-deploy' => true]);

        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString("It has no domain: it is served on the server's own address.", $output);
        $this->assertStringNotContainsString('Live at', $output);
        $user = User::findByUsernameOrFail('panel');
        $this->assertTrue(Workload::servedOnHostAddress($user));
        $this->assertSame(0, Domain::query()->count());
    }

    public function test_it_is_shown_with_no_domain_and_no_public_url(): void
    {
        $this->makeUser('panel', ['template' => 'dind', Workload::DETAIL_HOST_ADDRESS_ONLY => true], 'panel.198-51-100-10.panelalpha.direct');

        $this->getJson('/api/projects/panel')
            ->assertOk()
            ->assertJsonPath('data.domain', null)
            ->assertJsonPath('data.app.public_url', null);
    }

    public function test_a_main_domain_added_later_serves_it_again(): void
    {
        $user = $this->makeUser('panel', ['template' => 'dind', Workload::DETAIL_HOST_ADDRESS_ONLY => true], 'cp.example.test');
        $this->makeMainDomain($user, 'cp.example.test');

        $this->assertFalse(Workload::servedOnHostAddress($user));
        $this->assertFalse(Workload::hasNoDomain($user));
        $this->assertSame('cp.example.test', Workload::shownDomain($user));
        $this->getJson('/api/projects/panel')->assertOk()->assertJsonPath('data.domain', 'cp.example.test');
    }
}
