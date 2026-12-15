<?php

namespace Tests\Integration\Console;

use App\Exceptions\DeployAlreadyRunningException;
use App\Exceptions\ProblemException;
use App\Http\Resources\UserResource;
use App\Lib\Deploy\DeployLog\DeployLogger;
use App\Lib\Deploy\DeployLog\DeployLogStream;
use App\Lib\Deploy\Inspect\Report\DeployVerdict;
use App\Lib\Deploy\Platform\DeployPlan;
use App\Lib\Deploy\Platform\DeployPlanContext;
use App\Lib\Deploy\Platform\RecipeChoiceContext;
use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Host\ProjectMemory;
use App\Jobs\ApplyEnvVars;
use App\Lib\Project\ApiAccess;
use App\Lib\Project\CreateInspection;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\ProjectCreator;
use App\Lib\Project\PublicRouting\PublicRoutingGrants;
use App\Models\Admin;
use App\Models\Domain;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingFirewall;
use Tests\TestCase;

/**
 * `project:create` as a caller sees it: the exact lines, the exit code, and
 * what is left in the database. Paths that need a real deploy run against a
 * stand-in for the create, so the command's own handling is what is pinned.
 */
class ProjectCreateCommandTest extends TestCase
{
    use InMemoryDatabase;

    private const INTRO = 'Creating a project — this takes a few minutes.';

    private ?User $created = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        // User details are encrypted at rest.
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        // Settings are cached statically, across tests.
        Setting::clearRuntimeSettings();
        LocalRoot::answerLocally();
        HostMemoryProbe::fake(new HostMemory(8192));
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

    /** @param array<string, mixed> $args */
    private function create(array $args): array
    {
        $code = Artisan::call('project:create', $args);

        return [$code, Artisan::output()];
    }

    /**
     * A refused create: what the command printed before it gave up, and the
     * lines the console renderer prints for the exception it left behind.
     *
     * @param array<string, mixed> $args
     * @return array{string, list<string>}
     */
    private function refused(array $args): array
    {
        try {
            Artisan::call('project:create', $args);
        } catch (ValidationException | DeployAlreadyRunningException $e) {
            $lines = $e instanceof ValidationException
                ? array_values(array_map('strval', collect($e->errors())->flatten()->all()))
                : [$e->getMessage()];

            return [Artisan::output(), $lines];
        }
        $this->fail('project:create should have been refused');
    }

    private function assertNothingCreated(): void
    {
        $this->assertSame(0, Domain::query()->count(), 'no domain row is left behind');
        $this->assertSame([], User::query()->pluck('username')->diff(['taken'])->values()->all(), 'no project row is left behind');
    }

    public function test_a_worker_with_a_domain_is_refused(): void
    {
        [, $errors] = $this->refused(['--project' => 'fresh', '--domain' => 'fresh.example.test', '--template' => 'dind', '--workload' => 'worker']);

        $this->assertContains('A worker has no domain: leave the domain out, or create a web project.', $errors);
        $this->assertNothingCreated();
    }

    public function test_an_unknown_workload_is_refused(): void
    {
        [, $errors] = $this->refused(['--project' => 'fresh', '--template' => 'dind', '--workload' => 'daemon']);

        $this->assertNotSame([], preg_grep('/workload/i', $errors));
        $this->assertNothingCreated();
    }

    public function test_an_invalid_name_is_refused(): void
    {
        [$out, $errors] = $this->refused(['--project' => 'ab']);

        $this->assertSame('', $out);
        $this->assertSame(["'ab' is not a valid project name. A project name is 3-15 characters: lowercase letters a-z and digits, starting with a letter."], $errors);
        $this->assertNothingCreated();
    }

    public function test_a_duplicate_username_is_refused(): void
    {
        $this->makeUser('taken');

        [$out, $errors] = $this->refused(['--project' => 'taken', '--domain' => 'x.example.test']);

        $this->assertSame('', $out);
        $this->assertSame(["A project named 'taken' already exists. Choose another name."], $errors);
        $this->assertNothingCreated();
    }

    public function test_every_problem_is_printed_on_its_own_line(): void
    {
        $this->makeUser('taken');

        [$out, $errors] = $this->refused(['--project' => 'taken', '--domain' => 'x.example.test', '--template' => 'nope']);

        $this->assertSame('', $out);
        $this->assertSame([
            "A project named 'taken' already exists. Choose another name.",
            "There is no template 'nope'.",
        ], $errors);
        $this->assertNothingCreated();
    }

    public function test_an_invalid_domain_is_refused(): void
    {
        [$out, $errors] = $this->refused(['--project' => 'fresh', '--domain' => 'bad_domain']);

        $this->assertSame('', $out);
        $this->assertSame(['The domain format is invalid.'], $errors);
        $this->assertNothingCreated();
    }

    public function test_json_mode_prints_no_intro_and_the_same_error(): void
    {
        [$out, $errors] = $this->refused(['--project' => 'fresh', '--domain' => 'bad_domain', '--json' => true]);

        $this->assertSame('', $out);
        $this->assertSame(['The domain format is invalid.'], $errors);
    }

    public function test_an_unknown_template_is_refused(): void
    {
        [$out, $errors] = $this->refused(['--project' => 'fresh', '--domain' => 'fresh.example.test', '--template' => 'nope']);

        $this->assertSame('', $out);
        $this->assertSame(["There is no template 'nope'."], $errors);
        $this->assertNothingCreated();
    }

    public function test_a_malformed_recipe_is_refused_before_anything_is_created(): void
    {
        [$out, $errors] = $this->refused(['--project' => 'fresh', '--domain' => 'fresh.example.test', '--recipe' => 'Bad']);

        $this->assertSame('', $out);
        $this->assertSame(["'Bad' is not a recipe id. Inspect the source and pick one of the ids under application.candidates."], $errors);
        $this->assertNothingCreated();
    }

    public function test_a_malformed_env_var_is_refused_without_a_request(): void
    {
        [$code, $out] = $this->create(['--env-var' => ['NOEQ']]);

        $this->assertSame(1, $code);
        $this->assertSame("--env-var expects KEY=VALUE, got: NOEQ\n", $out);

        [$code, $out] = $this->create(['--env-var' => ['=v']]);
        $this->assertSame(1, $code);
        $this->assertSame("--env-var expects KEY=VALUE, got: =v\n", $out);
        $this->assertNothingCreated();
    }

    /** Armed before provisioning, as the API does, so a refused create still leaves them set. */
    public function test_the_recipe_and_an_empty_plan_are_armed_for_the_deploy(): void
    {
        $this->makeUser('taken');
        app(DeployPlanContext::class)->set(DeployPlan::fromArray(['build' => [['id' => 'b', 'run' => 'make']]]));

        $this->refused(['--project' => 'taken', '--recipe' => 'php']);

        $this->assertNull(app(DeployPlanContext::class)->get());
        $this->assertSame('php', app(RecipeChoiceContext::class)->get());
    }

    /** Refused before anything was deployed: no progress line, and no deploy log to point at. */
    public function test_a_refused_create_from_a_repository_prints_only_the_refusal(): void
    {
        [$out, $errors] = $this->refused(['--repo' => 'git@github.com:a/b.git', '--project' => 'fresh']);

        $this->assertSame('', $out);
        $this->assertSame(['An SSH remote clones only with a project\'s deploy key, and a project has none until it '
            . 'exists. Create the project without a repository, create its deploy key, add the public key to the '
            . 'repository as a deploy key, then connect the SSH remote. '
            . 'Or use https://github.com/a/b.git, with a token if it is private.'], $errors);
        $this->assertNothingCreated();
    }

    /** A refusal from provisioning (the remote probe, the domain) is as silent as a validation one. */
    public function test_a_create_refused_while_provisioning_prints_only_the_refusal(): void
    {
        $this->stubCreate(fn (): never => $this->fail('a refused create must not deploy'));
        $this->app->make(ProjectCreator::class)->refuseWith = ProblemException::one(
            'git_repo',
            'git_repo_unreachable',
            'The repository could not be reached.'
        );

        [$out, $errors] = $this->refused(['--repo' => 'https://github.com/acme/app.git', '--project' => 'acme']);

        $this->assertSame('', $out);
        $this->assertSame(['The repository could not be reached.'], $errors);
    }

    /** The user row and its main domain are one transaction: a failed domain insert takes the user with it. */
    public function test_a_provision_failure_leaves_no_half_created_account(): void
    {
        DB::statement("CREATE TRIGGER refuse_domains BEFORE INSERT ON domains BEGIN SELECT RAISE(ABORT, 'refused'); END");

        try {
            $this->create(['--project' => 'fresh', '--domain' => 'fresh.example.test']);
            $this->fail('the refused insert should reach artisan');
        } catch (QueryException $e) {
            $this->assertStringContainsString('refused', $e->getMessage());
        }
        $this->assertNothingCreated();
    }

    public function test_a_deploy_failure_is_reported_with_the_deploy_log_hint(): void
    {
        $this->stubCreate(function (): never {
            throw ProblemException::one('deploy', 'deploy_failed', 'The build failed: npm ci exited with code 1.', [
                'stage' => 'build',
                'deploy_log_offset' => 0,
            ]);
        });

        [$out, $errors] = $this->refused(['--repo' => 'https://github.com/acme/app.git', '--project' => 'acme']);

        $this->assertSame("Creating a project for https://github.com/acme/app.git — this takes a few minutes.\n"
            . "Deploy log: pae project:deploy:list\n", $out);
        $this->assertSame(['The build failed: npm ci exited with code 1.'], $errors);
    }

    /**
     * What installer.sh reads: under --json the hint is on stdout, and the
     * deploy log and then the reason are on stderr.
     */
    public function test_a_failed_json_create_through_artisan_puts_the_reason_last_on_stderr(): void
    {
        $this->stubCreate(function (): never {
            DeployLogStream::emit(['type' => 'line', 'ts' => time(), 'stage' => null, 'level' => 'error', 'msg' => 'Deploy failed: npm ci exited with code 1.']);
            throw ProblemException::one('deploy', 'deploy_failed', 'The build failed: npm ci exited with code 1.');
        });

        $stdout = new StreamOutput(fopen('php://memory', 'w+'));
        $stderr = new StreamOutput(fopen('php://memory', 'w+'));
        $output = new class ($stdout, $stderr) extends ConsoleOutput {
            public function __construct(private StreamOutput $out, StreamOutput $err)
            {
                parent::__construct();
                $this->setErrorOutput($err);
            }

            public function doWrite(string $message, bool $newline): void
            {
                $this->out->doWrite($message, $newline);
            }
        };

        $exit = $this->app->make(Kernel::class)->handle(new ArrayInput([
            'command' => 'project:create',
            '--repo' => 'https://github.com/acme/app.git',
            '--project' => 'acme',
            '--json' => true,
        ]), $output);

        $read = static function (StreamOutput $o): string {
            rewind($o->getStream());
            return (string) stream_get_contents($o->getStream());
        };
        $this->assertSame(1, $exit);
        $this->assertSame("Deploy log: pae project:deploy:list\n", $read($stdout));
        $this->assertSame("    0:00 Deploy failed: npm ci exited with code 1.\n"
            . "The build failed: npm ci exited with code 1.\n", $this->plain($read($stderr)));
    }

    public function test_a_running_deploy_is_reported_by_its_message(): void
    {
        $this->stubCreate(function (): never {
            throw new DeployAlreadyRunningException('A deployment is already running for this user.');
        });

        [$out, $errors] = $this->refused(['--repo' => 'https://github.com/acme/app.git', '--project' => 'acme']);

        $this->assertSame("Creating a project for https://github.com/acme/app.git — this takes a few minutes.\n"
            . "Deploy log: pae project:deploy:list\n", $out);
        $this->assertSame(['A deployment is already running for this user.'], $errors);
    }

    /** Not caught: artisan reports and renders it, and exits 1. */
    public function test_an_unexpected_failure_is_left_to_artisan(): void
    {
        $this->stubCreate(function (): never {
            throw new \RuntimeException('docker: not found');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('docker: not found');

        $this->create(['--project' => 'acme']);
    }

    public function test_success_prints_the_deploy_log_and_where_the_project_lives(): void
    {
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create(['--project' => 'acme', '--domain' => 'acme.example.test']);

        $this->assertSame(0, $code, $out);
        $this->assertSame(self::INTRO . "\n"
            . "    0:00 Deploy started (source: dind template)\n"
            . "Project acme created.\n"
            . "Live at https://acme.example.test\n", $this->plain($out));
    }

    public function test_success_in_json_mode_prints_the_project_resource(): void
    {
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create(['--project' => 'acme', '--domain' => 'acme.example.test', '--json' => true, '--quiet-deploy' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertNotNull($this->created);
        $expected = (new UserResource($this->created))->response();
        $data = $expected->getData(true);
        // A create without a repository inspected nothing.
        $data['data']['inspection'] = null;
        $this->assertSame($expected->setData($data)->getContent() . "\n", $out);
    }

    public function test_options_reach_the_create_as_its_fields(): void
    {
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        $this->create([
            '--repo' => 'acme/app',
            '--branch' => ' main ',
            '--git-token' => 'tok',
            '--project' => 'acme',
            '--domain' => 'acme.example.test',
            '--email' => 'ops@example.com',
            '--template' => 'dind',
            '--recipe' => 'php',
            '--env-var' => ['A=1', 'B=x=y'],
            '--quiet-deploy' => true,
        ]);

        $expected = [
            'username' => 'acme',
            'domain' => 'acme.example.test',
            'email' => 'ops@example.com',
            'template' => 'dind',
            'recipe' => 'php',
            'git_branch' => 'main',
            'git_token' => 'tok',
            'git_repo' => 'https://github.com/acme/app',
            'env_vars' => ['A' => '1', 'B' => 'x=y'],
            // Filled in by validation, as the API does.
            'memory_limit' => ProjectMemory::defaultMb(),
        ];
        $input = app(ProjectCreator::class)->input;
        $seen = $input->params;
        ksort($expected);
        ksort($seen);
        $this->assertSame($expected, $seen);

        $this->assertSame('tok', $input->gitToken);
        $this->assertSame(['A' => '1', 'B' => 'x=y'], $input->envVars);
        $this->assertSame('php', $input->recipe);
        $this->assertNull($input->stages);
        $this->assertSame('username', $input->nameField);
    }

    public function test_the_tunnel_option_reaches_the_create(): void
    {
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        $this->create(['--template' => 'dind', '--project' => 'panel', '--tunnel' => 'none']);

        $this->assertSame('none', app(ProjectCreator::class)->input->params['tunnel'] ?? null);
    }

    public function test_an_unknown_tunnel_is_refused(): void
    {
        [, $errors] = $this->refused(['--project' => 'fresh', '--template' => 'dind', '--tunnel' => 'cloudflare']);

        $this->assertNotSame([], preg_grep('/tunnel/i', $errors));
        $this->assertNothingCreated();
    }

    public function test_full_privileges_without_a_container_project_is_refused_before_anything_is_created(): void
    {
        [$code, $out] = $this->create(['--project' => 'acme', '--domain' => 'acme.example.test', '--full-privileges' => true]);

        $this->assertSame(1, $code);
        $this->assertSame("--full-privileges needs a container project: give --repo, or --template=dind.\n", $out);
        $this->assertNothingCreated();
    }

    public function test_full_privileges_are_granted_before_the_deploy_and_the_project_made_system_after_it(): void
    {
        Queue::fake();
        $firewall = new RecordingFirewall();
        $this->app->instance(ApiAccess::class, new ApiAccess(firewall: $firewall));
        $atDeploy = [];
        $this->stubCreate(function (User $user) use (&$atDeploy): void {
            $atDeploy = [
                'scope' => app(ApiAccess::class)->entryFor($user)['scope'] ?? null,
                'mcp' => app(ApiAccess::class)->entryFor($user)['mcp'] ?? null,
                'routing' => app(PublicRoutingGrants::class)->of($user->username),
                'system' => $user->fresh()->isSystem(),
            ];
            $this->deployed($user);
        });

        [$code, $out] = $this->create(['--project' => 'acme', '--domain' => 'acme.example.test', '--template' => 'dind', '--full-privileges' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(ApiAccess::SCOPE_ALL, $atDeploy['scope'], 'the first deploy already delivers an all-projects token');
        $this->assertTrue($atDeploy['mcp'], 'the panel mints the MCP tokens of Connect AI and its OAuth connections');
        $this->assertEqualsCanonicalizing([PublicRoutingGrants::PORTS, PublicRoutingGrants::HOST_DOMAIN], $atDeploy['routing']);
        $this->assertFalse($atDeploy['system'], 'system only once the application is live');
        $this->assertSame(['acme'], $firewall->last());
        Queue::assertNotPushed(ApplyEnvVars::class);
        $this->assertTrue(User::findByUsername('acme')->isSystem());
        $this->assertTrue(User::findByUsername('acme')->isProtected());
        $this->assertSame(self::INTRO . "\n"
            . "Allowed acme to use the Engine API and MCP for every project, and to take the server's own name and public ports.\n"
            . "    0:00 Deploy started (source: dind template)\n"
            . "Project 'acme' is a system project: no API or MCP token but its own sees or reaches it, and it is protected.\n"
            . "Project acme created.\n"
            . "Live at https://acme.example.test\n", $this->plain($out));
    }

    public function test_a_failed_deploy_with_full_privileges_leaves_the_project_ordinary(): void
    {
        Queue::fake();
        $this->app->instance(ApiAccess::class, new ApiAccess(firewall: new RecordingFirewall()));
        $this->stubCreate(fn () => throw ValidationException::withMessages(['deploy' => 'The build failed.']));

        [, $errors] = $this->refused(['--project' => 'acme', '--domain' => 'acme.example.test', '--template' => 'dind', '--full-privileges' => true]);

        $this->assertSame(['The build failed.'], $errors);
        $this->assertFalse(User::findByUsername('acme')->isSystem());
        $this->assertFalse(User::findByUsername('acme')->isProtected());
    }

    public function test_update_existing_deploys_the_project_that_already_runs_the_repository_again(): void
    {
        Queue::fake();
        $this->app->instance(ApiAccess::class, new ApiAccess(firewall: new RecordingFirewall()));
        $panel = $this->makeUser('panel', ['template' => 'dind', 'git_repo' => 'https://github.com/panelalpha/panel.git'], 'panel.example.test');
        $this->makeMainDomain($panel, $panel->domain);
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create([
            '--repo' => 'github.com/PanelAlpha/panel', '--full-privileges' => true, '--update-existing' => true,
            '--env-var' => ['PANELALPHA_USER_PASSWORD=new'], '--json' => true,
        ]);

        $this->assertSame(0, $code, $out);
        $stub = app(ProjectCreator::class);
        $this->assertNull($stub->input, 'nothing is provisioned');
        $this->assertSame('panel', $stub->redeployed?->username);
        $this->assertSame(1, User::query()->count());
        $this->assertSame(ApiAccess::SCOPE_ALL, app(ApiAccess::class)->entryFor($panel)['scope'] ?? null);
        $this->assertTrue(app(ApiAccess::class)->entryFor($panel)['mcp'] ?? null);
        $this->assertTrue($panel->fresh()->isSystem());
        Queue::assertNotPushed(ApplyEnvVars::class);
        $json = json_decode((string) collect(explode("\n", $this->plain($out)))->last(fn (string $line) => str_starts_with($line, '{"data":')), true);
        $this->assertSame('panel', $json['data']['username']);
        $this->assertSame('panel.example.test', $json['data']['domain']);
        $this->assertTrue($json['data']['updated']);
    }

    public function test_update_existing_says_which_project_it_updated(): void
    {
        $panel = $this->makeUser('panel', ['template' => 'dind', 'git_repo' => 'https://github.com/panelalpha/panel'], 'panel.example.test');
        $this->makeMainDomain($panel, $panel->domain);
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/panelalpha/panel.git', '--update-existing' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame("Updating project panel, which already deploys https://github.com/panelalpha/panel.git — this takes a few minutes.\n"
            . "    0:00 Deploy started (source: dind template)\n"
            . "Project panel updated.\n"
            . "Live at https://panel.example.test\n", $this->plain($out));
    }

    public function test_update_existing_creates_a_project_when_none_deploys_the_repository(): void
    {
        $this->makeUser('other', ['template' => 'dind', 'git_repo' => 'https://github.com/panelalpha/other']);
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/panelalpha/panel', '--project' => 'acme', '--domain' => 'acme.example.test', '--update-existing' => true]);

        $this->assertSame(0, $code, $out);
        $stub = app(ProjectCreator::class);
        $this->assertNotNull($stub->input);
        $this->assertNull($stub->redeployed);
        $this->assertStringContainsString('Project acme created.', $this->plain($out));
    }

    public function test_update_existing_refuses_when_more_than_one_project_deploys_the_repository(): void
    {
        $this->makeUser('panel', ['template' => 'dind', 'git_repo' => 'https://github.com/panelalpha/panel']);
        $this->makeUser('panel2', ['template' => 'dind', 'git_repo' => 'git@github.com:panelalpha/panel.git']);
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/panelalpha/panel', '--update-existing' => true]);

        $this->assertSame(1, $code);
        $this->assertSame("More than one project deploys https://github.com/panelalpha/panel (panel, panel2): update the one you mean with pae project:rebuild --project=<name>.\n", $out);
        $stub = app(ProjectCreator::class);
        $this->assertNull($stub->input);
        $this->assertNull($stub->redeployed);
    }

    public function test_without_update_existing_a_second_project_is_created_for_the_same_repository(): void
    {
        $this->makeUser('panel', ['template' => 'dind', 'git_repo' => 'https://github.com/panelalpha/panel']);
        $this->stubCreate(fn (User $user) => $this->deployed($user));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/panelalpha/panel', '--project' => 'acme', '--domain' => 'acme.example.test']);

        $this->assertSame(0, $code, $out);
        $this->assertNull(app(ProjectCreator::class)->redeployed);
        $this->assertNotNull(User::findByUsername('acme'));
    }

    public function test_projects_deploying_a_repository_match_it_however_its_address_is_written(): void
    {
        foreach ([
            'a' => 'https://github.com/PanelAlpha/Panel.git',
            'b' => 'git@github.com:panelalpha/panel.git',
            'c' => 'https://x-access-token:secret@github.com/panelalpha/panel',
            'd' => 'github.com/panelalpha/panel/',
            'other-owner' => 'https://github.com/someone/panel',
            'other-host' => 'https://gitlab.com/panelalpha/panel',
            'no-repo' => null,
        ] as $name => $repo) {
            $this->makeUser($name, array_filter(['template' => 'dind', 'git_repo' => $repo]));
        }

        $found = array_map(static fn (User $user): string => $user->username, app(ProjectCreator::class)->projectsDeploying('https://github.com/panelalpha/panel'));

        $this->assertSame(['a', 'b', 'c', 'd'], $found);
        $this->assertSame([], app(ProjectCreator::class)->projectsDeploying('not a repository'));
    }

    /** The CLI does not go through the HTTP router, so no root admin row is minted either. */
    public function test_the_command_does_not_touch_the_router(): void
    {
        Event::listen(RouteMatched::class, fn () => $this->fail('project:create dispatched an API route'));

        $this->refused(['--project' => 'ab']);

        $this->stubCreate(fn (User $user) => $this->deployed($user));
        [$code] = $this->create(['--project' => 'acme', '--domain' => 'acme.example.test', '--quiet-deploy' => true]);
        $this->assertSame(0, $code);

        $this->assertSame(0, Admin::query()->count());
    }

    /** The inspection before the clone never stops the create; what it found is said. */
    public function test_a_repository_that_may_not_deploy_is_warned_about_and_created(): void
    {
        $this->stubInspectedCreate(CreateInspection::fromReport([
            'application' => ['strategy' => 'fallback', 'label' => 'Unknown', 'verdict' => DeployVerdict::PLACEHOLDER, 'deployable' => false, 'issue' => DeployVerdict::UNRECOGNISED],
        ]));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/acme/lib', '--project' => 'acme', '--domain' => 'acme.example.test', '--quiet-deploy' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Project acme created.', $out);
        $this->assertStringContainsString('The repository may not deploy as it stands: No recipe recognises it', $out);
    }

    public function test_json_mode_carries_the_inspection(): void
    {
        $this->stubInspectedCreate(CreateInspection::fromReport([
            'application' => ['strategy' => 'static', 'label' => 'Static', 'verdict' => DeployVerdict::DEPLOYABLE, 'deployable' => true, 'issue' => null],
        ]));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/acme/site', '--project' => 'acme', '--domain' => 'acme.example.test', '--json' => true, '--quiet-deploy' => true]);

        $this->assertSame(0, $code, $out);
        $json = json_decode($out, true);
        $this->assertSame(['verdict' => 'deployable', 'strategy' => 'static'], $json['data']['inspection'] ?? null);
    }

    public function test_json_mode_hints_at_inspecting_the_repository_it_read(): void
    {
        $this->stubInspectedCreate(CreateInspection::fromReport([
            'application' => ['strategy' => 'fallback', 'label' => 'Unknown', 'verdict' => DeployVerdict::PLACEHOLDER, 'deployable' => false, 'issue' => DeployVerdict::UNRECOGNISED],
        ], 'https://github.com/acme/lib', 'next'));

        [$code, $out] = $this->create(['--repo' => 'https://github.com/acme/lib', '--project' => 'acme', '--domain' => 'acme.example.test', '--json' => true, '--quiet-deploy' => true]);

        $this->assertSame(0, $code, $out);
        $json = json_decode($out, true);
        $this->assertSame(
            ['source' => 'https://github.com/acme/lib', 'branch' => 'next', 'recipe' => null],
            $json['data']['inspection']['hints'][0]['body'] ?? null,
            $out,
        );
    }

    /** A create that succeeds with $inspection, however the command drives it. */
    private function stubInspectedCreate(CreateInspection $inspection): void
    {
        $make = function (array $params): User {
            $user = $this->makeUser((string) $params['username'], ['template' => 'dind'], (string) $params['domain']);
            $this->makeMainDomain($user, $user->domain);

            return $this->created = $user;
        };
        $this->app->instance(ProjectCreator::class, new class ($make, $inspection) extends ProjectCreator {
            public function __construct(private readonly \Closure $make, private readonly CreateInspection $found)
            {
            }

            public function create(NewProjectInput $input): User
            {
                return ($this->make)($input->params);
            }

            public function provisionForDeploy(NewProjectInput $input): User
            {
                return ($this->make)($input->params);
            }

            public function startDeployLog(User $user): ?DeployLogger
            {
                return null;
            }

            public function deploy(User $user, ?DeployLogger $deployLogger): void
            {
            }

            public function inspection(): ?CreateInspection
            {
                return $this->found;
            }
        });
    }

    /** Strip the console colour tags the deploy lines carry. */
    private function plain(string $out): string
    {
        return (string) preg_replace('#</?(?:fg|bg|options)=[^>]*>|</>#', '', $out);
    }

    /** What a successful deploy leaves behind: a deploy log line on the live stream. */
    private function deployed(User $user): void
    {
        DeployLogStream::emit(['type' => 'line', 'ts' => time(), 'stage' => null, 'level' => 'info', 'msg' => 'Deploy started (source: dind template)']);
        $this->created = $user;
    }

    /**
     * Stand in for the create itself: provisioning records the input and
     * leaves the rows (or throws `refuseWith`), and `$deploy` gets the
     * provisioned project and returns, or throws what the deploy would.
     *
     * @param \Closure(User): void $deploy
     */
    private function stubCreate(\Closure $deploy): void
    {
        $test = $this;
        $this->app->instance(ProjectCreator::class, new class ($deploy, $test) extends ProjectCreator {
            public ?NewProjectInput $input = null;

            public ?\Throwable $refuseWith = null;

            public function __construct(private readonly \Closure $deploy, private readonly ProjectCreateCommandTest $test)
            {
            }

            public function provisionForDeploy(NewProjectInput $input): User
            {
                $this->input = $input;
                if ($this->refuseWith !== null) {
                    throw $this->refuseWith;
                }

                return $this->test->provisioned($input->params);
            }

            public function startDeployLog(User $user): ?DeployLogger
            {
                return null;
            }

            public function deploy(User $user, ?DeployLogger $deployLogger): void
            {
                ($this->deploy)($user);
            }

            public ?User $redeployed = null;

            public function redeploy(User $user): void
            {
                $this->redeployed = $user;
                ($this->deploy)($user);
            }
        });
    }

    /**
     * The rows a provisioned create leaves.
     *
     * @param array<string, mixed> $params
     */
    public function provisioned(array $params): User
    {
        $user = $this->makeUser((string) $params['username'], ['template' => 'dind'], (string) ($params['domain'] ?? 'acme.example.test'));
        $this->makeMainDomain($user, $user->domain);

        return $user;
    }
}
