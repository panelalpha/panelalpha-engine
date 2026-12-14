<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\Inspect\Report\DeployVerdict;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Deploy\Source\GitRemoteProbe;
use App\Lib\Http\OutboundUrl;
use App\Lib\Project\CreateInspection;
use App\Lib\Project\CreateInspector;
use App\Lib\Project\ProjectCreator;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * POST /users and POST /projects, byte for byte, on every path that stops
 * before a deploy: what the API answers is a contract with the panel, the MCP
 * tools and every script, and the CLI shares the code behind it.
 */
class ProjectCreateHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        Setting::clearRuntimeSettings();
        $this->withoutMiddleware(Authenticate::class);
        Queue::fake();
        LocalRoot::answerLocally();
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        Setting::clearRuntimeSettings();
        app(DeployPlanContext::class)->clear();
        app(RecipeChoiceContext::class)->clear();
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, Domain::query()->count());
        $this->assertSame([], User::query()->pluck('username')->diff(['taken'])->values()->all());
        Queue::assertNothingPushed();
    }

    /** @return list<string> */
    private static function uris(): array
    {
        return ['/api/users', '/api/projects'];
    }

    private function assertBody(TestResponse $response, int $status, array $body): void
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($body, json_decode((string) $response->getContent(), true));
    }

    public function test_an_invalid_name(): void
    {
        foreach (self::uris() as $uri) {
            $this->assertBody($this->postJson($uri, ['name' => 'ab']), 422, [
                'message' => "'ab' is not a valid project name. A project name is 3-15 characters: lowercase letters a-z and digits, starting with a letter.",
                'errors' => ['name' => ["'ab' is not a valid project name. A project name is 3-15 characters: lowercase letters a-z and digits, starting with a letter."]],
                'problems' => [[
                    'field' => 'name',
                    'code' => 'name_invalid',
                    'message' => "'ab' is not a valid project name. A project name is 3-15 characters: lowercase letters a-z and digits, starting with a letter.",
                    'expected' => '3-15 characters: lowercase letters a-z and digits, starting with a letter',
                    'pattern' => '^[a-z][a-z0-9]{2,14}$',
                    'examples' => ['shop', 'blog2', 'myapp01'],
                    'hints' => [],
                ]],
            ]);
        }
        $this->assertNothingCreated();
    }

    public function test_a_duplicate_username_and_a_bad_template_together(): void
    {
        $this->makeUser('taken');

        foreach (self::uris() as $uri) {
            $this->assertBody($this->postJson($uri, ['username' => 'taken', 'domain' => 'x.example.test', 'template' => 'nope']), 422, [
                'message' => "A project named 'taken' already exists. Choose another name. (and 1 more error)",
                'errors' => [
                    'username' => ["A project named 'taken' already exists. Choose another name."],
                    'template' => ["There is no template 'nope'."],
                ],
                'problems' => [
                    ['field' => 'username', 'code' => 'name_taken', 'message' => "A project named 'taken' already exists. Choose another name.", 'hints' => []],
                    ['field' => 'template', 'code' => 'template_not_found', 'message' => "There is no template 'nope'.", 'hints' => []],
                ],
            ]);
        }
        $this->assertNothingCreated();
    }

    public function test_an_invalid_domain(): void
    {
        foreach (self::uris() as $uri) {
            $this->assertBody($this->postJson($uri, ['username' => 'fresh', 'domain' => 'Bad_Domain']), 422, [
                'message' => 'The domain format is invalid.',
                'errors' => ['domain' => ['The domain format is invalid.']],
                'problems' => [[
                    'field' => 'domain',
                    'code' => 'domain_regex',
                    'message' => 'The domain format is invalid.',
                    'expected' => 'a hostname, lowercase, without scheme or path',
                    'examples' => ['shop.example.com'],
                    'hints' => [],
                ]],
            ]);
        }
        $this->assertNothingCreated();
    }

    public function test_a_malformed_plan_and_recipe(): void
    {
        foreach (self::uris() as $uri) {
            $this->assertBody($this->postJson($uri, ['username' => 'fresh', 'stages' => ['nonsense' => []]]), 422, [
                'message' => "stages: 'nonsense' is not a stage; expected one of precheck, prepare, build, install, upgrade, start",
                'errors' => ['stages' => ["stages: 'nonsense' is not a stage; expected one of precheck, prepare, build, install, upgrade, start"]],
                'problems' => [['field' => 'stages', 'code' => 'stages_invalid', 'message' => "stages: 'nonsense' is not a stage; expected one of precheck, prepare, build, install, upgrade, start", 'hints' => []]],
            ]);
            $this->assertBody($this->postJson($uri, ['username' => 'fresh', 'recipe' => 'Bad']), 422, [
                'message' => "'Bad' is not a recipe id. Inspect the source and pick one of the ids under application.candidates.",
                'errors' => ['recipe' => ["'Bad' is not a recipe id. Inspect the source and pick one of the ids under application.candidates."]],
                'problems' => [['field' => 'recipe', 'code' => 'recipe_invalid', 'message' => "'Bad' is not a recipe id. Inspect the source and pick one of the ids under application.candidates.", 'hints' => []]],
            ]);
        }
        $this->assertNothingCreated();
    }

    public function test_an_unknown_vault_reference(): void
    {
        foreach (self::uris() as $uri) {
            $this->assertBody($this->postJson($uri, ['username' => 'fresh', 'domain' => 'fresh.example.test', 'git_repo' => 'https://github.com/acme/app.git', 'git_token' => 'vault:999']), 422, [
                'message' => "No vault entry for 'vault:999'. Use the `vault:<key>` the vault returned when the secret was created.",
                'errors' => ['git_token' => ["No vault entry for 'vault:999'. Use the `vault:<key>` the vault returned when the secret was created."]],
                'problems' => [['field' => 'git_token', 'code' => 'git_token_invalid', 'message' => "No vault entry for 'vault:999'. Use the `vault:<key>` the vault returned when the secret was created.", 'hints' => []]],
            ]);
            $this->assertBody($this->postJson($uri, ['username' => 'fresh', 'domain' => 'fresh.example.test', 'env_vars' => ['A' => 'vault:999']]), 422, [
                'message' => "No vault entry for 'vault:999'. Use the `vault:<key>` the vault returned when the secret was created.",
                'errors' => ['env_vars' => ["No vault entry for 'vault:999'. Use the `vault:<key>` the vault returned when the secret was created."]],
                'problems' => [['field' => 'env_vars', 'code' => 'env_vars_invalid', 'message' => "No vault entry for 'vault:999'. Use the `vault:<key>` the vault returned when the secret was created.", 'hints' => []]],
            ]);
        }
        $this->assertNothingCreated();
    }

    /** A create and the env-vars endpoint take the same name grammar (`A\nB` is refused by both). */
    public function test_an_env_var_name_the_env_vars_endpoint_refuses(): void
    {
        foreach (self::uris() as $uri) {
            foreach (["A\nB", 'A B', '1A', 'A-B'] as $name) {
                $response = $this->postJson($uri, ['username' => 'fresh', 'domain' => 'fresh.example.test', 'env_vars' => [$name => 'c']]);
                $response->assertStatus(422);
                $this->assertSame('env_vars_invalid_key', $response->json('problems.0.code'), $name);
            }
        }
        $this->assertNothingCreated();
    }

    public function test_a_provision_failure_is_a_500_and_leaves_nothing(): void
    {
        DB::statement("CREATE TRIGGER refuse_domains BEFORE INSERT ON domains BEGIN SELECT RAISE(ABORT, 'refused'); END");

        foreach (self::uris() as $uri) {
            $this->assertBody($this->postJson($uri, ['username' => 'fresh', 'domain' => 'fresh.example.test']), 500, [
                'message' => 'Server Error',
            ]);
        }
        $this->assertNothingCreated();
    }

    public function test_the_stream_opt_in(): void
    {
        $this->assertBody($this->postJson('/api/users', ['name' => 'fresh'], ['X-Deploy-Stream' => 'xml']), 400, [
            'message' => 'Unsupported X-Deploy-Stream value: xml',
        ]);
        $this->assertBody($this->postJson('/api/projects', ['name' => 'fresh'], ['X-Deploy-Stream' => 'ndjson']), 400, [
            'message' => 'X-Deploy-Stream is not supported on POST /projects; use POST /users for a synchronous create.',
        ]);
        // Validation still answers as plain JSON when a stream was asked for.
        $this->assertSame(422, $this->postJson('/api/users', ['name' => 'ab'], ['X-Deploy-Stream' => 'ndjson'])->getStatusCode());
        $this->assertBody($this->postJson('/api/users', ['name' => 'fresh', 'domain' => 'fresh.example.test'], ['X-Deploy-Stream' => 'ndjson']), 400, [
            'message' => 'X-Deploy-Stream needs a container project (template dind or a git_repo): classic hosting has no deploy to stream.',
        ]);
        $this->assertNothingCreated();
    }

    public function test_a_repository_on_an_address_the_project_cannot_reach(): void
    {
        foreach (self::uris() as $uri) {
            $this->postJson($uri, ['username' => 'fresh', 'domain' => 'fresh.example.test', 'git_repo' => 'http://'.TestNetwork::private(25).':18660/r7.git'])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.field', 'git_repo')
                ->assertJsonPath('problems.0.code', 'host_refused')
                ->assertJsonPath('problems.0.message', TestNetwork::private(25).' is an address this engine does not fetch from.'
                    .' Set EGRESS_ALLOW_PRIVATE=true to allow a private address.');
            $this->postJson($uri, ['username' => 'fresh', 'domain' => 'fresh.example.test', 'git_repo' => 'http://localhost/acme/app.git'])
                ->assertStatus(422)
                ->assertJsonPath('problems.0.code', 'host_refused');
        }
        $this->assertNothingCreated();
    }

    /** The flat body refuses a build the create would never run, as the typed body refuses build.recipe and build.stages. */
    public function test_a_recipe_or_stages_on_classic_hosting_are_refused(): void
    {
        $stages = ['build' => [['id' => 'b', 'run' => 'make']]];
        foreach (self::uris() as $uri) {
            foreach ([['recipe' => 'wordpress'], ['stages' => $stages]] as $build) {
                $field = array_key_first($build);
                $response = $this->postJson($uri, ['username' => 'fresh', ...$build]);

                $this->assertSame(422, $response->getStatusCode(), $uri.' '.$response->getContent());
                $response->assertJsonPath('problems.0.field', $field);
                $response->assertJsonPath('problems.0.code', 'field_not_allowed');
                $response->assertJsonPath('problems.0.message', "{$field} applies to a container project; a php_hosting project builds nothing.");
            }
        }
        $this->assertNothingCreated();
    }

    public function test_a_recipe_or_stages_on_an_empty_container_project_are_refused(): void
    {
        foreach (self::uris() as $uri) {
            $response = $this->postJson($uri, ['username' => 'fresh', 'template' => 'dind', 'recipe' => 'php', 'stages' => ['build' => [['id' => 'b', 'run' => 'make']]]]);

            $this->assertSame(422, $response->getStatusCode(), $uri.' '.$response->getContent());
            $this->assertSame(
                [['recipe', 'field_not_allowed'], ['stages', 'field_not_allowed']],
                array_map(static fn (array $p): array => [$p['field'], $p['code']], $response->json('problems')),
            );
            $response->assertJsonPath('problems.0.message', 'An empty project deploys nothing yet; send recipe with the source that brings its files.');
        }
        $this->assertNothingCreated();
    }

    /** The sync path arms the deploy before provisioning; the async one leaves it to the job. */
    public function test_the_plan_and_recipe_reach_the_deploy_context(): void
    {
        $this->makeUser('taken');
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
        $body = ['username' => 'taken', 'git_repo' => 'https://github.com/acme/app.git', 'stages' => ['build' => [['id' => 'b', 'run' => 'make']]], 'recipe' => 'php'];

        $this->postJson('/api/projects', $body)->assertStatus(422)->assertJsonPath('problems.0.field', 'username');
        $this->assertNull(app(DeployPlanContext::class)->get());
        $this->assertNull(app(RecipeChoiceContext::class)->get());

        $this->postJson('/api/users', $body)->assertStatus(422)->assertJsonPath('problems.0.field', 'username');
        $this->assertNotNull(app(DeployPlanContext::class)->get());
        $this->assertSame('php', app(RecipeChoiceContext::class)->get());
    }

    /**
     * The inspection before the clone never refuses: a repository it finds
     * will not deploy is created all the same, and the answer and the
     * queued deploy carry what it found.
     */
    #[\PHPUnit\Framework\Attributes\Group('network')]
    public function test_a_repository_that_may_not_deploy_is_created_with_the_inspection(): void
    {
        $asked = $this->inspectorFindingNothingDeployable();

        $response = $this->postJson('/api/projects', [
            'name' => 'inspected',
            'domain' => 'inspected.example.test',
            'tunnel' => 'none',
            'git_repo' => 'https://github.com/octocat/Spoon-Knife',
        ]);

        $response->assertStatus(202);
        $response->assertJsonPath('data.inspection.verdict', CreateInspection::PLACEHOLDER);
        $response->assertJsonPath('data.inspection.strategy', 'fallback');
        $this->assertNotEmpty($response->json('data.inspection.reason'));
        $this->assertNotEmpty($response->json('data.inspection.suggestion'));
        // The rest of the answer is the task, as before.
        $response->assertJsonPath('data.job_type', DeployProject::class);
        $this->assertSame([['https://github.com/octocat/Spoon-Knife', null, null, null]], $asked->getArrayCopy());
        $this->assertTrue(User::query()->where('username', 'inspected')->exists());
        Queue::assertPushed(
            DeployProject::class,
            static fn (DeployProject $job): bool => ($job->inspection['verdict'] ?? null) === CreateInspection::PLACEHOLDER
        );
    }

    public function test_the_hint_of_a_create_that_may_not_deploy_inspects_the_repository_again(): void
    {
        $this->repositoryAnswersOffline();
        $this->inspectorFindingNothingDeployable();

        $response = $this->postJson('/api/projects', [
            'name' => 'refused',
            'domain' => 'refused.example.test',
            'tunnel' => 'none',
            'git_repo' => 'https://github.com/octocat/Spoon-Knife',
            'git_branch' => 'test-branch',
        ]);

        $response->assertStatus(202);
        $this->assertSame('inspect_with_recipe', $response->json('data.inspection.hints.0.action'));
        $this->assertSame(
            ['source' => 'https://github.com/octocat/Spoon-Knife', 'branch' => 'test-branch', 'recipe' => null],
            $response->json('data.inspection.hints.0.body'),
        );
        $this->assertSame(['name' => 'refused', 'recipe' => null], $response->json('data.inspection.hints.3.arguments'));
    }

    /** github.com resolves to a public address and its remote is never asked. */
    private function repositoryAnswersOffline(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
        $this->app->instance(GitRemoteProbe::class, new class extends GitRemoteProbe {
            public function __construct()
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
                return null;
            }
        });
    }

    /** The inspection before the clone, finding that nothing would deploy, and what each create asked it. */
    private function inspectorFindingNothingDeployable(): \ArrayObject
    {
        $asked = new \ArrayObject();
        $this->app->instance(CreateInspector::class, new class ($asked) extends CreateInspector {
            public function __construct(private readonly \ArrayObject $asked)
            {
            }

            public function inspect(
                string $repoUrl,
                ?string $branch = null,
                ?string $token = null,
                ?string $recipe = null,
                ?DeployPlan $plan = null
            ): CreateInspection {
                $this->asked[] = [$repoUrl, $branch, $token, $recipe];

                return CreateInspection::fromReport([
                    'application' => ['strategy' => 'fallback', 'label' => 'Unknown', 'verdict' => DeployVerdict::PLACEHOLDER, 'deployable' => false, 'issue' => DeployVerdict::UNRECOGNISED],
                ], $repoUrl, $branch);
            }
        });

        return $asked;
    }

    /** The file list holds the repository's own recipes, so an id neither it nor the engine has could only fail the deploy. */
    public function test_a_recipe_the_inspected_repository_cannot_have_is_refused_before_anything_is_created(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
        $this->app->instance(GitRemoteProbe::class, new class extends GitRemoteProbe {
            public function __construct()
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
                return null;
            }
        });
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
                return CreateInspection::fromReport([
                    'application' => ['strategy' => 'fallback', 'label' => 'Unknown', 'verdict' => DeployVerdict::NOT_DEPLOYABLE, 'deployable' => false, 'issue' => [
                        'code' => 'recipe_unknown',
                        'message' => "No recipe called '{$recipe}'. Inspect the source to see which recipes can deploy it.",
                    ]],
                ], $repoUrl, $branch);
            }
        });

        $this->postJson('/api/projects', [
            'name' => 'norecipe',
            'domain' => 'norecipe.example.test',
            'tunnel' => 'none',
            'git_repo' => 'https://github.com/getgrav/grav.git',
            'recipe' => 'nosuchrecipe',
        ])
            ->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'recipe')
            ->assertJsonPath('problems.0.code', 'recipe_unknown')
            ->assertJsonPath('problems.0.message', "No recipe called 'nosuchrecipe'. Inspect the source to see which recipes can deploy it.");

        $this->assertFalse(User::query()->where('username', 'norecipe')->exists());
        Queue::assertNotPushed(DeployProject::class);
    }

    private function probeNoRemote(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'codeberg.org' ? [TestNetwork::routable(4)] : []);
        $this->app->instance(GitRemoteProbe::class, new class extends GitRemoteProbe {
            public function __construct()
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
                return null;
            }
        });
    }

    /**
     * A repository on another host than github.com is not read before the clone: an id this engine does not have would
     * be accepted, the account made, and only the deploy refuse it. An empty project takes no recipe at all.
     */
    public function test_a_recipe_the_engine_does_not_have_is_refused_when_nothing_of_the_source_is_read(): void
    {
        $this->probeNoRemote();

        $response = $this->postJson('/api/projects', [
            'name' => 'norecipegit',
            'domain' => 'norecipegit.example.test',
            'tunnel' => 'none',
            'recipe' => 'nosuchrecipe',
            'git_repo' => 'https://codeberg.org/alamantus/featherwiki',
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'recipe');
        $response->assertJsonPath('problems.0.code', 'recipe_unknown');
        $response->assertJsonPath('problems.0.recipe', 'nosuchrecipe');
        $this->assertStringStartsWith("No recipe called 'nosuchrecipe'.", (string) $response->json('problems.0.message'));

        $response = $this->postJson('/api/projects', [
            'name' => 'norecipedind',
            'domain' => 'norecipedind.example.test',
            'tunnel' => 'none',
            'recipe' => 'nosuchrecipe',
            'template' => 'dind',
        ]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('problems.0.field', 'recipe');
        $response->assertJsonPath('problems.0.code', 'field_not_allowed');

        $this->assertNothingCreated();
    }

    public function test_a_recipe_the_engine_has_or_railpack_still_creates_a_repository_not_inspected(): void
    {
        $this->probeNoRemote();

        foreach (['shippedrecipe' => 'php', 'railpackrecipe' => 'railpack', 'mergedrecipe' => 'nextjs-export'] as $name => $recipe) {
            $response = $this->postJson('/api/projects', [
                'name' => $name,
                'domain' => $name . '.example.test',
                'tunnel' => 'none',
                'git_repo' => 'https://codeberg.org/alamantus/featherwiki',
                'recipe' => $recipe,
            ]);

            $this->assertSame(202, $response->getStatusCode(), $recipe . ': ' . $response->getContent());
        }
        Queue::assertPushed(DeployProject::class, 3);
    }

    public function test_a_create_without_a_repository_inspects_nothing(): void
    {

        $response = $this->postJson('/api/projects', [
            'name' => 'plainone',
            'domain' => 'plainone.example.test',
            'tunnel' => 'none',
        ]);

        $response->assertStatus(202);
        $this->assertNull($response->json('data.inspection'));
        $this->assertArrayHasKey('inspection', (array) $response->json('data'));
    }

    /** A new project is active from the start, and the create answers so. */
    public function test_a_synchronous_create_answers_the_status_the_project_has(): void
    {
        $this->app->instance(ProjectCreator::class, new class extends ProjectCreator
        {
            public function deploy(User $user, ?DeployLogger $deployLogger): void {}
        });

        $response = $this->postJson('/api/users', ['username' => 'syncone', 'domain' => 'syncone.example.test', 'tunnel' => 'none']);

        $response->assertStatus(201);
        $response->assertJsonPath('data.status', 'active');
        $this->assertSame('active', User::findByUsername('syncone')?->status);
    }

    /**
     * The remote probe is resolved from the container, so a test can answer for
     * it: the same probe an attach runs through.
     */
    public function test_the_create_probes_the_repository_through_the_container(): void
    {
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === 'github.com' ? [TestNetwork::routable(4)] : []);
        $asked = new \ArrayObject();
        $this->app->instance(GitRemoteProbe::class, new class ($asked) extends GitRemoteProbe {
            public function __construct(private readonly \ArrayObject $asked)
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
                $this->asked[] = [$repoField, $repoUrl, $branch];

                return null;
            }
        });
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

        $response = $this->postJson('/api/projects', [
            'name' => 'probed',
            'domain' => 'probed.example.test',
            'tunnel' => 'none',
            'git_repo' => 'https://github.com/octocat/Hello-World.git',
            'git_branch' => 'main',
        ]);

        $response->assertStatus(202);
        $this->assertSame(
            [['git_repo', 'https://github.com/octocat/Hello-World.git', 'main']],
            $asked->getArrayCopy()
        );
    }
}
