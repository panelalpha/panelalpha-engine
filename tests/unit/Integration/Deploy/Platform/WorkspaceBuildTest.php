<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\WorkspaceBuild;
use PHPUnit\Framework\TestCase;

/**
 * TuraIDC: a PHP app's pnpm workspace holds a VitePress docs site in docs-web/ that does not compile, and building the
 * whole workspace failed the deploy on pages the app never serves.
 */
class WorkspaceBuildTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/workspace-build-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_pnpm_filters_a_vitepress_docs_member_out_by_name(): void
    {
        $this->write('package.json', '{"name":"turaidc","private":true}');
        $this->write('pnpm-workspace.yaml', "packages:\n  - docs-web\n  - frontend-admin\n  - shared\n");
        $this->vitepress('docs-web', 'turaidc-docs-web');
        $this->vite('frontend-admin', 'turaidc-admin');
        $this->write('shared/package.json', '{"name":"@turaidc/shared"}');

        $build = $this->build('pnpm');

        $this->assertSame("pnpm -r --if-present --filter '!turaidc-docs-web' run build", $build->command);
        $this->assertSame(
            'Leaving the documentation site out of the workspace build, as the application does not serve it: '
            .'turaidc-docs-web in docs-web/ (VitePress)',
            $build->describe()
        );
    }

    public function test_npm_runs_the_build_in_every_member_but_the_docusaurus_website(): void
    {
        $this->write('package.json', '{"private":true,"workspaces":["packages/*","website"]}');
        $this->vite('packages/app', 'app');
        $this->write('packages/README.md', "# packages\n");
        $this->docusaurus('website', 'site');

        $this->assertSame("npm run build --if-present --workspace='packages/app'", $this->build('npm')->command);
        $this->assertSame("bun run --filter './packages/app' build", $this->build('bun')->command);
    }

    public function test_npm_keeps_the_whole_workspace_when_a_pattern_cannot_be_listed(): void
    {
        $this->write('package.json', '{"private":true,"workspaces":["packages/**","docs"]}');
        $this->vitepress('docs', 'docs');

        $build = $this->build('yarn');

        $this->assertSame('npm run build --workspaces --if-present', $build->command);
        $this->assertNull($build->describe());
    }

    public function test_a_site_in_a_folder_that_names_no_site_stays_in_the_build(): void
    {
        $this->write('package.json', '{"private":true}');
        $this->write('pnpm-workspace.yaml', "packages:\n  - guide\n  - www\n");
        $this->vitepress('guide', 'guide');
        $this->vite('www', 'www');

        $build = $this->build('pnpm');

        $this->assertSame('pnpm -r --if-present run build', $build->command);
        $this->assertSame([], $build->skipped);
    }

    private function build(string $packageManager): WorkspaceBuild
    {
        return WorkspaceBuild::of(ProjectContext::at($this->dir), $packageManager, 'build');
    }

    private function vitepress(string $folder, string $name): void
    {
        $this->write($folder.'/package.json', json_encode(['name' => $name, 'scripts' => ['build' => 'vitepress build'], 'devDependencies' => ['vitepress' => '^1.6.4']]));
        $this->write($folder.'/.vitepress/config.mts', "export default {};\n");
    }

    private function docusaurus(string $folder, string $name): void
    {
        $this->write($folder.'/package.json', json_encode(['name' => $name, 'scripts' => ['build' => 'docusaurus build'], 'dependencies' => ['@docusaurus/core' => '^3.0.0']]));
        $this->write($folder.'/docusaurus.config.js', "module.exports = {};\n");
    }

    private function vite(string $folder, string $name): void
    {
        $this->write($folder.'/package.json', json_encode(['name' => $name, 'scripts' => ['build' => 'vite build'], 'devDependencies' => ['vite' => '^6.0.0']]));
        $this->write($folder.'/vite.config.js', "export default {};\n");
        $this->write($folder.'/index.html', "<div id=\"app\"></div>\n");
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->dir.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
