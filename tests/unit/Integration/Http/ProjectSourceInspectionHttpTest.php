<?php

namespace Tests\Integration\Http;

use App\Exceptions\DeployBusyException;
use App\Http\Middleware\Authenticate;
use App\Jobs\DeployProject;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Workload\Workload;
use App\Models\Task;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * Inspecting a project's own checkout, through /projects/{project}/inspect and through /source/inspect with a
 * project name: the report reads the files in the home, and a source the engine cannot read is refused by field.
 */
class ProjectSourceInspectionHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->home = sys_get_temp_dir() . '/pa-inspect-home-' . bin2hex(random_bytes(4));
        mkdir($this->home . '/project/public', 0777, true);
        file_put_contents($this->home . '/project/composer.json', json_encode(['require' => ['php' => '^8.2']]));
        file_put_contents($this->home . '/project/public/index.php', "<?php echo 'hi';\n");
        $this->makeUser('shop', ['template' => 'dind', 'home_dir' => $this->home, 'git_repo' => 'https://github.com/acme/shop']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
        parent::tearDown();
    }

    public function test_a_project_is_inspected_from_its_checkout(): void
    {
        $response = $this->getJson('/api/projects/shop/inspect');

        $response->assertOk()
            ->assertJsonPath('data.source.type', 'project')
            ->assertJsonPath('data.source.reference', 'shop')
            ->assertJsonPath('data.source.path', realpath($this->home . '/project'))
            ->assertJsonPath('data.source.subdirectory', 'project')
            ->assertJsonStructure(['data' => ['deployment', 'drift', 'ports', 'application']]);
    }

    public function test_an_app_config_file_path_outside_the_project_is_a_finding_not_a_server_error(): void
    {
        mkdir($this->home . '/project/.panelalpha');
        file_put_contents($this->home . '/project/.panelalpha/panelalpha.yaml', "files:\n  \"../x\": \"x\"\n");

        $response = $this->getJson('/api/projects/shop/inspect');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $response->assertJsonPath('data.application.issue.code', 'manifest_invalid');
        $this->assertStringContainsString("'../x' is not a path inside the project", (string) $response->json('data.application.issue.message'));
    }

    public function test_a_project_named_as_a_source_is_inspected_the_same_way(): void
    {
        $this->postJson('/api/source/inspect', ['source' => 'shop'])
            ->assertOk()
            ->assertJsonPath('data.source.type', 'project')
            ->assertJsonPath('data.source.path', realpath($this->home . '/project'));
    }

    public function test_a_projects_plan_is_planned_with_the_serve_settings_its_next_deploy_reads(): void
    {
        $home = $this->home.'/site';
        mkdir($home.'/project', 0777, true);
        file_put_contents($home.'/project/package.json', '{"name":"site","private":true,"scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');
        file_put_contents($home.'/project/index.html', '<!doctype html>');
        $project = $this->makeUser('site', ['template' => 'dind', 'home_dir' => $home, ServeOverride::KEY => ServeOverride::STATIC, ServeOverride::OUTPUT_KEY => 'public-site']);
        $decision = DetectProjectStrategy::detect($home.'/project');
        $deploys = DeploySpec::fromDecision(ServeOverride::withSettingsOf($project, $decision), ProjectContext::at($home.'/project'))->toArray();

        $byName = $this->getJson('/api/projects/site/inspect')->assertOk();
        $asSource = $this->postJson('/api/source/inspect', ['source' => 'site'])->assertOk();

        $this->assertSame([DeploySpec::SERVE_STATIC, 'public-site'], [$byName->json('data.plan.serve_mode'), $byName->json('data.plan.output_dir')]);
        $this->assertSame($deploys, $byName->json('data.plan'));
        $this->assertSame($deploys, $asSource->json('data.plan'));
    }

    public function test_a_project_set_to_run_as_a_worker_is_planned_as_one(): void
    {
        $home = $this->home.'/bot';
        mkdir($home.'/project', 0777, true);
        file_put_contents($home.'/project/package.json', '{"name":"bot","scripts":{"start":"node bot.js"},"dependencies":{"discord.js":"^14.0.0"}}');
        file_put_contents($home.'/project/bot.js', 'require("discord.js");');
        $bot = $this->makeUser('bot', ['template' => 'dind', 'home_dir' => $home]);
        $bot->setWorkload(Workload::WORKER);
        $bot->save();

        $plan = $this->getJson('/api/projects/bot/inspect')->assertOk()->json('data.plan');

        $this->assertSame([Workload::WORKER, null, null], [$plan['workload'], $plan['serve_mode'], $plan['port']]);
    }

    public function test_a_subdirectory_of_the_project_is_inspected_on_its_own(): void
    {
        $this->getJson('/api/projects/shop/inspect?subdirectory=project/public')
            ->assertOk()
            ->assertJsonPath('data.source.path', realpath($this->home . '/project/public'))
            ->assertJsonPath('data.source.subdirectory', 'project/public');
    }

    public function test_what_a_subdirectory_cannot_deploy_is_inspected_again_in_that_subdirectory(): void
    {
        mkdir($this->home . '/project/docs');
        file_put_contents($this->home . '/project/docs/README.md', "# Docs\n");

        $response = $this->postJson('/api/source/inspect', ['source' => 'shop', 'subdirectory' => 'project/docs']);

        $response->assertOk()->assertJsonPath('data.application.issue.hints.0.action', 'inspect_with_recipe');
        $this->assertSame(
            ['source' => 'shop', 'subdirectory' => 'project/docs', 'recipe' => null],
            $response->json('data.application.issue.hints.0.body'),
        );
    }

    public function test_a_subdirectory_that_is_not_there_is_refused(): void
    {
        $this->getJson('/api/projects/shop/inspect?subdirectory=missing')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'project');
    }

    /**
     * A create's deploy writes ~/project part way through. Before that the project is being deployed, not a project
     * whose files cannot be read.
     */
    public function test_a_project_whose_deploy_has_not_written_its_files_yet_is_busy_with_that_deploy(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home . '/project'));
        $deploy = Task::start(jobType: DeployProject::class, queue: 'default', username: 'shop', details: []);

        foreach ([
            $this->getJson('/api/projects/shop/inspect'),
            $this->postJson('/api/source/inspect', ['source' => 'shop', 'type' => 'project']),
        ] as $response) {
            $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
            $response->assertJsonPath('code', DeployBusyException::TASK)
                ->assertJsonPath('task_id', $deploy->id)
                ->assertJsonPath('problems.0.task_id', $deploy->id);
        }
    }

    public function test_a_project_with_no_files_and_no_deploy_is_still_unreadable(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home . '/project'));
        Task::start(jobType: DeployProject::class, queue: 'default', username: 'other', details: []);

        $this->getJson('/api/projects/shop/inspect')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'project_unreadable');
    }

    public function test_a_subdirectory_that_is_not_there_is_refused_while_a_deploy_runs_too(): void
    {
        Task::start(jobType: DeployProject::class, queue: 'default', username: 'shop', details: []);

        $this->getJson('/api/projects/shop/inspect?subdirectory=missing')
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.field', 'project');
    }

    public function test_a_server_directory_is_not_inspected(): void
    {
        $this->postJson('/api/source/inspect', ['source' => $this->home])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'source_type_unsupported');
    }

    public function test_a_source_that_names_nothing_is_refused(): void
    {
        $this->postJson('/api/source/inspect', ['source' => 'Not A Source!'])
            ->assertUnprocessable()
            ->assertJsonPath('problems.0.code', 'source_unrecognised');
    }

    public function test_an_unknown_project_is_not_found(): void
    {
        $this->getJson('/api/projects/nobody/inspect')->assertNotFound();
    }
}
