<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Deploy\Source\GitRemoteProbe;
use App\Lib\Http\OutboundUrl;
use App\Lib\Project\CreateInspection;
use App\Lib\Project\CreateInspector;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Models\SecretVaultEntry;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A create reads its vault references, which binds a project entry to the requested name, before the repository is
 * checked; a create refused after that must not leave the entry held by a project that was never made.
 */
class ProjectCreateVaultClaimTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
        $this->inspectorThatSkips();
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        Setting::clearRuntimeSettings();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_a_create_the_repository_check_refuses_gives_the_token_back_for_another_name(): void
    {
        $entry = $this->gitTokenEntry();

        $this->probeAnswering(['field' => 'git_token', 'code' => 'git_token_rejected', 'message' => 'The token was refused.']);
        $this->create('mradar', $entry)->assertStatus(422)->assertJsonPath('problems.0.code', 'git_token_rejected');

        $this->assertNull(User::findByUsername('mradar'));
        $this->assertNull($entry->refresh()->project);

        $this->probeAnswering(null);
        $this->create('mradartwo', $entry)->assertStatus(202);

        $this->assertSame('mradartwo', $entry->refresh()->project);
    }

    public function test_an_entry_another_project_already_holds_stays_with_it_when_the_create_is_refused(): void
    {
        $entry = $this->gitTokenEntry();
        $entry->forceFill(['project' => 'owner'])->save();

        $this->probeAnswering(null);
        $this->create('mradar', $entry)->assertStatus(422);

        $this->assertSame('owner', $entry->refresh()->project);
    }

    private function create(string $name, SecretVaultEntry $entry): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/projects', [
            'name' => $name,
            'domain' => $name . '.example.test',
            'tunnel' => 'none',
            'git_repo' => 'https://github.com/vvolv/market-radar.git',
            'git_token' => $entry->reference(),
        ]);
    }

    private function gitTokenEntry(): SecretVaultEntry
    {
        /** @var SecretVaultEntry $entry */
        $entry = SecretVaultEntry::create([
            'ref_hash' => SecretVaultEntry::hashRef('ref' . bin2hex(random_bytes(8))),
            'type' => SecretVaultEntry::TYPE_GIT_TOKEN,
            'scope' => SecretVaultEntry::SCOPE_PROJECT,
            'link_expires_at' => now()->addSeconds(SecretVaultEntry::TTL_SECONDS),
        ]);
        $entry->setSecret('ghp_' . str_repeat('a', 36));
        $entry->save();

        return $entry->refresh();
    }

    /** @param ?array{field: string, code: string, message: string} $problem */
    private function probeAnswering(?array $problem): void
    {
        $this->app->instance(GitRemoteProbe::class, new class ($problem) extends GitRemoteProbe {
            public function __construct(private readonly ?array $answer)
            {
            }

            public function problem(
                string $repoField,
                string $repoUrl,
                ?string $token,
                string $tokenField = 'git_token',
                ?string $branch = null,
                string $branchField = 'git_branch',
                ?array $deployKey = null,
            ): ?array {
                return $this->answer;
            }
        });
    }

    private function inspectorThatSkips(): void
    {
        $this->app->instance(CreateInspector::class, new class extends CreateInspector {
            public function __construct()
            {
            }

            public function inspect(
                string $repoUrl,
                ?string $branch = null,
                ?string $token = null,
                ?string $recipe = null,
                ?DeployPlan $plan = null
            ): CreateInspection {
                return CreateInspection::skipped('the test does not read the repository.');
            }
        });
    }
}
