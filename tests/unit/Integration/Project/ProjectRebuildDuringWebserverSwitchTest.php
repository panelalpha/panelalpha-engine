<?php

namespace Tests\Integration\Project;

use App\Lib\Project\ProjectRebuild;
use App\Lib\Upload\ArchiveSource;
use App\Lib\Upload\ArchiveSources;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Deployment\DeploymentWorkflow;
use App\System\Services\Webserver;
use Mockery;
use Mockery\MockInterface;
use Tests\Integration\System\Project\Deployment\RecordingDisposition;
use Tests\Integration\System\Project\Deployment\RecordingMechanics;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A PHP webserver switch points the host-state link at the new webserver first and moves the projects onto it after.
 * A deploy that ended in between rendered every site for the new link: every PHP site went to an upstream that did
 * not answer yet, all at once, until its own project was rebuilt.
 */
class ProjectRebuildDuringWebserverSwitchTest extends TestCase
{
    use InMemoryDatabase;

    private Project&MockInterface $project;

    private Webserver&MockInterface $webserver;

    private ArchiveSources&MockInterface $archives;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->webserver = Mockery::mock(Webserver::class);
        $system = Mockery::mock(System::class);
        $system->allows('webserver')->andReturn($this->webserver);
        $this->project = Mockery::mock(Project::class);
        $this->project->allows('system')->andReturn($system);
        $this->archives = Mockery::mock(ArchiveSources::class);
    }

    public function test_a_php_project_rebuilt_during_a_switch_leaves_every_site_where_the_switch_has_it(): void
    {
        $user = $this->makeUser('shop', ['template' => 'php']);
        $this->makeMainDomain($user, 'shop.example.test');
        $this->webserver->allows('isChangeWebserverScriptRunning')->andReturnTrue();
        $this->project->expects('rebuildFromSource');
        $this->webserver->shouldNotReceive('rebuildDomains');
        $this->webserver->shouldNotReceive('routeOnFront');

        $this->assertSame([], $this->rebuild()->run($user, ProjectRebuild::REBUILD, null, null));
    }

    public function test_a_container_project_rebuilt_during_a_switch_routes_only_its_own_sites(): void
    {
        $user = $this->makeUser('app', ['template' => 'dind']);
        $this->makeMainDomain($user, 'app.example.test');
        $this->webserver->allows('isChangeWebserverScriptRunning')->andReturnTrue();
        $this->project->expects('rebuildFromSource');
        $this->webserver->shouldNotReceive('rebuildDomains');
        $routed = null;
        $this->webserver->expects('routeOnFront')->andReturnUsing(static function (Domain ...$domains) use (&$routed): void {
            $routed = array_map(static fn (Domain $domain): string => $domain->domain, $domains);
        });

        $this->rebuild()->run($user, ProjectRebuild::REBUILD, null, null);

        $this->assertSame(['app.example.test'], $routed);
    }

    public function test_an_archive_deployed_during_a_switch_routes_only_its_own_sites(): void
    {
        $user = $this->makeUser('app', ['template' => 'dind']);
        $domain = $this->makeMainDomain($user, 'app.example.test');
        $archive = ArchiveSource::upload('upl_1');
        $this->archives->expects('materialise')->andReturn('/home/app/project/site.zip');
        $this->archives->expects('release');
        $mechanics = new RecordingMechanics($user, $domain);
        $this->project->allows('deployment')->andReturn(DeploymentWorkflow::forMechanics($mechanics, new RecordingDisposition()));
        $this->webserver->allows('isChangeWebserverScriptRunning')->andReturnTrue();
        $this->webserver->shouldNotReceive('rebuildDomains');
        $this->webserver->expects('routeOnFront');

        $this->rebuild()->run($user, ProjectRebuild::DEPLOY_ARCHIVE, null, null, [], $archive);

        $this->assertContains('ingestArchive', $mechanics->calls);
    }

    public function test_without_a_switch_every_site_is_rendered_as_before(): void
    {
        $user = $this->makeUser('shop', ['template' => 'php']);
        $this->webserver->allows('isChangeWebserverScriptRunning')->andReturnFalse();
        $this->project->expects('rebuildFromSource');
        $this->webserver->expects('rebuildDomains');
        $this->webserver->shouldNotReceive('routeOnFront');

        $this->rebuild()->run($user, ProjectRebuild::REBUILD, null, null);
    }

    private function rebuild(): ProjectRebuild
    {
        return new class ($this->project, $this->archives) extends ProjectRebuild {
            public function __construct(private readonly Project $fake, private readonly ArchiveSources $fakeArchives) {}

            protected function project(User $user): Project
            {
                return $this->fake;
            }

            protected function archives(): ArchiveSources
            {
                return $this->fakeArchives;
            }
        };
    }
}
