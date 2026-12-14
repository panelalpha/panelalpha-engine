<?php

namespace Tests\Integration\Console;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\ApiAccess;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\PublicRouting\HostDomain;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingFirewall;
use Tests\TestCase;

/**
 * The installer creates the panel with `--full-privileges --domain=<the server's own name>` when it is given --domain:
 * the create checks the name against the operator's permission while it provisions, so a grant made only after that
 * left the engine installed and the panel never created.
 */
class ProjectCreateServerNameTest extends TestCase
{
    use InMemoryDatabase;

    private const HOST = '203-0-113-7.nip.io';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        LocalRoot::answerLocally();
        HostMemoryProbe::fake(new HostMemory(8192));
        Queue::fake();
        $this->app->instance(ApiAccess::class, new ApiAccess(firewall: new RecordingFirewall()));
        Setting::set('cert_domain', self::HOST);
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        app(DeployPlanContext::class)->clear();
        app(RecipeChoiceContext::class)->clear();
        parent::tearDown();
    }

    public function test_a_full_privileges_project_may_be_created_on_the_servers_own_name(): void
    {
        $creator = $this->stubProvision();

        $code = Artisan::call('project:create', ['--project' => 'panel', '--domain' => self::HOST, '--template' => 'dind', '--full-privileges' => true, '--quiet-deploy' => true]);

        $this->assertSame(0, $code, Artisan::output());
        $this->assertNull($creator->claim, 'the provision found the name allowed');
        $this->assertSame(self::HOST, User::findByUsername('panel')?->domain);
        $this->assertContains(PublicRoutingGrants::HOST_DOMAIN, app(PublicRoutingGrants::class)->of('panel'));
    }

    public function test_without_full_privileges_the_servers_own_name_is_still_refused(): void
    {
        $creator = $this->stubProvision();

        try {
            Artisan::call('project:create', ['--project' => 'shop', '--domain' => self::HOST, '--template' => 'dind', '--quiet-deploy' => true]);
            $this->fail('the create should have been refused');
        } catch (ProblemException) {
        }

        $this->assertSame(HostDomain::CLAIM_REFUSED, $creator->claim['code'] ?? null);
        $this->assertSame([], app(PublicRoutingGrants::class)->of('shop'));
    }

    public function test_a_refused_create_takes_back_the_name_it_was_granted_for(): void
    {
        $creator = $this->stubProvision();
        $creator->refuseWith = ProblemException::one('username', 'name_unavailable', 'The name is still held on this server.');

        try {
            Artisan::call('project:create', ['--project' => 'panel', '--domain' => self::HOST, '--template' => 'dind', '--full-privileges' => true, '--quiet-deploy' => true]);
            $this->fail('the create should have been refused');
        } catch (ProblemException) {
        }

        $this->assertSame([], app(PublicRoutingGrants::class)->of('panel'));
    }

    public function test_a_refused_create_keeps_a_grant_the_project_already_had(): void
    {
        app(PublicRoutingGrants::class)->allow('panel', [PublicRoutingGrants::HOST_DOMAIN]);
        $creator = $this->stubProvision();
        $creator->refuseWith = ProblemException::one('username', 'name_unavailable', 'The name is still held on this server.');

        try {
            Artisan::call('project:create', ['--project' => 'panel', '--domain' => self::HOST, '--template' => 'dind', '--full-privileges' => true, '--quiet-deploy' => true]);
            $this->fail('the create should have been refused');
        } catch (ProblemException) {
        }

        $this->assertSame([PublicRoutingGrants::HOST_DOMAIN], app(PublicRoutingGrants::class)->of('panel'));
    }

    /** The create with its provision reduced to the check it makes of the server's name, and no deploy. */
    private function stubProvision(): object
    {
        $test = $this;
        $creator = new class ($test) extends ProjectCreator {
            /** @var ?array{code: string, message: string} */
            public ?array $claim = null;

            public ?\Throwable $refuseWith = null;

            public function __construct(private readonly ProjectCreateServerNameTest $test)
            {
            }

            public function provisionForDeploy(NewProjectInput $input): User
            {
                $params = $input->params;
                $this->claim = HostDomain::claimRefusal((string) $params['username'], (string) $params['domain']);
                if ($this->claim !== null) {
                    throw ProblemException::one('domain', $this->claim['code'], $this->claim['message']);
                }
                if ($this->refuseWith !== null) {
                    throw $this->refuseWith;
                }

                return $this->test->provisioned((string) $params['username'], (string) $params['domain']);
            }

            public function startDeployLog(User $user): ?DeployLogger
            {
                return null;
            }

            public function deploy(User $user, ?DeployLogger $deployLogger): void
            {
            }
        };
        $this->app->instance(ProjectCreator::class, $creator);

        return $creator;
    }

    public function provisioned(string $username, string $domain): User
    {
        $user = $this->makeUser($username, ['template' => 'dind'], $domain);
        $this->makeMainDomain($user, $domain);

        return $user;
    }
}
