<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\ProjectContext;
use PHPUnit\Framework\TestCase;

/**
 * `extra` is merged into the decision as it stands, so every path it can name is taken inside the project: the
 * Dockerfile, the application root, its document root, the static entry and the workspace.
 */
class ManifestExtraPathsTest extends TestCase
{
    use OutsideTheProject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTree();
    }

    protected function tearDown(): void
    {
        $this->removeTree();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $probed
     * @return array<string, mixed>
     */
    private function describe(array $extra, array $probed = []): array
    {
        return PlatformManifest::fromArray([
            'id' => 'repository-dockerfile',
            'label' => 'Dockerfile',
            'priority' => 970,
            'runtime' => 'dockerfile',
            'detect' => ['file' => 'Dockerfile'],
            'commands' => [],
            'extra' => $extra,
        ])->describe(ProjectContext::at($this->project), $probed);
    }

    public function test_a_dockerfile_in_another_home_is_looked_for_below_the_project(): void
    {
        $this->assertSame(ltrim($this->outside, '/').'/Dockerfile', $this->describe(['dockerfile' => $this->outside.'/Dockerfile'])['dockerfile']);
        $this->assertSame('bob/project/Dockerfile', $this->describe(['dockerfile' => '../../bob/project/Dockerfile'])['dockerfile']);
    }

    public function test_a_dockerfile_behind_a_link_out_keeps_the_one_the_probe_found(): void
    {
        $this->inProject('Dockerfile', "FROM nginx\n");
        $this->linkInProject('docker', $this->outside);

        $this->assertSame('Dockerfile', $this->describe(['dockerfile' => 'docker/Dockerfile'], ['dockerfile' => 'Dockerfile'])['dockerfile']);
    }

    public function test_the_dockerfile_a_recipe_names_is_taken(): void
    {
        $this->inProject('Dockerfile', "FROM httpd:2.4\n");
        $this->inProject('docker/app.Dockerfile', "FROM nginx\n");

        $this->assertSame('Dockerfile', $this->describe(['dockerfile' => 'Dockerfile'])['dockerfile']);
        $this->assertSame('docker/app.Dockerfile', $this->describe(['dockerfile' => './docker/app.Dockerfile'])['dockerfile']);
    }

    public function test_an_app_root_climbing_out_stays_in_the_project(): void
    {
        $this->assertSame('bob/project', $this->describe(['app_root' => '../../bob/project'])['app_root']);
        $this->assertSame('a/b', $this->describe(['app_root' => 'a/../../b'])['app_root']);
    }

    public function test_an_app_root_behind_a_link_out_is_dropped(): void
    {
        $this->linkInProject('escape', $this->outside);

        $this->assertSame('', $this->describe(['app_root' => 'escape'])['app_root']);
    }

    public function test_a_docroot_behind_a_link_out_is_dropped(): void
    {
        $this->dirInProject('www');
        $this->linkInProject('www/public', $this->outside);

        $this->assertSame('', $this->describe(['app_root' => 'www', 'docroot' => 'public'])['docroot']);
    }

    public function test_a_docroot_is_read_below_the_app_root_it_comes_with(): void
    {
        $this->dirInProject('www/public');

        $decision = $this->describe(['app_root' => 'www', 'docroot' => '../../public']);

        $this->assertSame('www', $decision['app_root']);
        $this->assertSame('public', $decision['docroot']);
        $this->assertSame('.', $this->describe(['docroot' => '.'])['docroot']);
    }

    public function test_a_static_index_behind_a_link_out_is_dropped(): void
    {
        $this->linkInProject('site', $this->outside);

        $this->assertNull($this->describe(['static_index' => 'site/.env'])['static_index']);
        $this->assertSame('home.html', $this->describe(['static_index' => '/home.html'])['static_index']);
    }

    public function test_a_workspace_behind_a_link_out_is_dropped(): void
    {
        $this->linkInProject('apps', $this->outside);

        $this->assertArrayNotHasKey('workspace_relative', $this->describe(['workspace_relative' => 'apps/web']));
        $this->assertSame('apps2/web', $this->describe(['workspace_relative' => '../apps2/web'])['workspace_relative']);
    }
}
