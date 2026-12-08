<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Template\FilledProject;
use App\Lib\Project\ClassicAppType;
use App\Models\ProxyRule;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** What a failed fill from a template puts back on the project's row: its app port, its source, and no route it made. */
class FilledProjectTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_a_failed_fill_leaves_no_route_to_the_application_and_the_app_port_it_had(): void
    {
        $project = $this->makeUser('app1', ['template' => 'dind', 'app_port' => 8080]);
        $this->makeMainDomain($project, $project->domain);
        $this->makeUser('other', ['template' => 'dind']);
        ProxyRule::ensureGeneratedHttpPair('other', 'other.example.test', 3000);
        $before = FilledProject::before($project);

        ProxyRule::ensureGeneratedHttpPair('app1', 'app1.example.test', 3000);
        $project->setAppPort(3000);
        $project->setDetails(['deploy_strategy' => 'compose', 'source' => ['type' => 'template', 'container' => 1, 'name' => 'app']]);
        $project->save();
        $before->dropCreatedRoutes();
        $before->restoreFields(new ClassicAppType(static fn (): string => ''));

        $this->assertSame(0, ProxyRule::forUser('app1')->count());
        $this->assertSame(2, ProxyRule::forUser('other')->count());
        $project->refresh();
        $this->assertSame(8080, $project->getAppPort());
        $this->assertNull($project->getDeployStrategy());
        $this->assertNull($project->getDetails()['source'] ?? null);
    }

    public function test_a_route_the_project_had_before_the_fill_is_kept(): void
    {
        $project = $this->makeUser('app1', ['template' => 'dind', 'app_port' => 8080]);
        ProxyRule::ensureGeneratedHttpPair('app1', 'app1.example.test', 8080);
        $before = FilledProject::before($project);

        ProxyRule::ensureGeneratedHttpPair('app1', 'www.app1.example.test', 3000);
        $before->dropCreatedRoutes();

        $this->assertSame(['app1.example.test', 'app1.example.test'], ProxyRule::forUser('app1')->orderBy('id')->pluck('server_name')->all());
    }
}
