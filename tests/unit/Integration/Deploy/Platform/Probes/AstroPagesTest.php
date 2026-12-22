<?php

namespace Tests\Integration\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\Probes\AstroPages;

/**
 * Why an Astro build wrote no pages at all: the config it ran from has no pages directory, and where the project's
 * real site is (a stub root config with the site in a nested package that no workspace declaration names).
 */
class AstroPagesTest extends ProbeTestCase
{
    public function test_a_config_with_pages_of_its_own_says_nothing(): void
    {
        $this->config('');
        $this->write('src/pages/index.astro', '<h1>hi</h1>');

        $this->assertNull(AstroPages::noPagesNote($this->dir));
    }

    public function test_a_stub_root_config_names_the_nested_site_it_does_not_build(): void
    {
        $this->toolbox();

        $this->assertSame(
            'The astro.config at the repository root has no src/pages, so Astro built 0 pages. '
            .'The Astro site is in apps/ddd-toolbox/ (its own astro.config and src/pages), '
            .'which this build does not run: build that folder, or move the site to the repository root.',
            AstroPages::noPagesNote($this->dir)
        );
    }

    public function test_no_nested_site_leaves_only_the_missing_pages(): void
    {
        $this->config('');
        $this->write('src/styles.css', '');

        $this->assertSame(
            'The astro.config at the repository root has no src/pages, so Astro built 0 pages.',
            AstroPages::noPagesNote($this->dir)
        );
    }

    public function test_without_a_root_config_it_names_the_root_the_build_ran_in(): void
    {
        $this->writeJson('package.json', ['dependencies' => ['astro' => '^5.14.1']]);

        $this->assertSame(
            'The build ran at the repository root, which has no astro.config and no src/pages, so Astro built 0 pages.',
            AstroPages::noPagesNote($this->dir)
        );
    }

    public function test_a_literal_src_dir_names_its_own_pages_directory(): void
    {
        $this->config("export default defineConfig({ srcDir: './site/' });");

        $this->assertSame(
            'The astro.config at the repository root has no site/pages, so Astro built 0 pages.',
            AstroPages::noPagesNote($this->dir)
        );
    }

    public function test_a_workspace_member_with_pages_is_named(): void
    {
        $this->writeJson('package.json', ['private' => true, 'workspaces' => ['apps/*'], 'dependencies' => ['astro' => '^5.0.0']]);
        $this->config('');
        $this->writeJson('apps/web/package.json', ['name' => 'web', 'scripts' => ['build' => 'astro build']]);
        $this->write('apps/web/astro.config.mjs', 'export default {};');
        $this->write('apps/web/src/pages/index.astro', '<h1>hi</h1>');

        $this->assertStringContainsString('The Astro site is in apps/web/ (its own astro.config and src/pages)', (string) AstroPages::noPagesNote($this->dir));
    }

    /** Two sites and no way to tell which one is the project's: name neither. */
    public function test_several_nested_sites_are_not_guessed_between(): void
    {
        $this->config('');
        foreach (['apps/a', 'apps/b'] as $dir) {
            $this->writeJson($dir.'/package.json', ['name' => basename($dir)]);
            $this->write($dir.'/astro.config.mjs', 'export default {};');
            $this->write($dir.'/src/pages/index.astro', '<h1>hi</h1>');
        }

        $this->assertSame(
            'The astro.config at the repository root has no src/pages, so Astro built 0 pages.',
            AstroPages::noPagesNote($this->dir)
        );
    }

    /** sndrec/poulainpi/ddd-toolbox: a stub root config and dependency, the site in apps/ddd-toolbox. */
    private function toolbox(): void
    {
        $this->writeJson('package.json', [
            'name' => 'ddd-toolbox',
            'private' => true,
            'scripts' => ['postinstall' => 'cd apps/ddd-toolbox && pnpm install'],
            'dependencies' => ['astro' => '5.14.1'],
        ]);
        $this->config('');
        $this->writeJson('apps/ddd-toolbox/package.json', ['name' => 'ddd-toolbox-app', 'scripts' => ['build' => 'astro build']]);
        $this->write('apps/ddd-toolbox/astro.config.mjs', 'export default defineConfig({});');
        $this->write('apps/ddd-toolbox/src/pages/index.astro', '<h1>hi</h1>');
    }

    private function config(string $contents): void
    {
        $this->write('astro.config.mjs', $contents);
    }
}
