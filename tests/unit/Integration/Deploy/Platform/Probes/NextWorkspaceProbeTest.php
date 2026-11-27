<?php

namespace Tests\Integration\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\Probes\NextWorkspaceProbe;

/**
 * Which package in a monorepo is the Next.js app being deployed.
 *
 * The root package.json of a Turborepo says nothing useful, and several
 * workspaces may declare `next` at once. Building `apps/docs` instead of
 * `apps/web` deploys successfully and serves the wrong site.
 */
class NextWorkspaceProbeTest extends ProbeTestCase
{
    private function probe(): NextWorkspaceProbe
    {
        return new NextWorkspaceProbe();
    }

    public function test_a_root_next_dependency_means_a_single_package_app(): void
    {
        $this->writeJson('package.json', ['dependencies' => ['next' => '^14.0.0']]);

        $this->assertSame(['workspace_relative' => ''], $this->probe()->evaluate($this->context()));
    }

    public function test_a_root_next_config_means_a_single_package_app(): void
    {
        $this->writeJson('package.json', ['dependencies' => []]);
        $this->write('next.config.js', 'module.exports = {};');

        $this->assertSame(['workspace_relative' => ''], $this->probe()->evaluate($this->context()));
    }

    public function test_a_root_with_routes_ignores_a_workspace_hit(): void
    {
        // The root has the routes of a Next app, so it is the app; the
        // workspace that also declares Next is a second one.
        $this->writeJson('package.json', ['dependencies' => ['next' => '^14.0.0']]);
        $this->writeJson('apps/web/package.json', ['dependencies' => ['next' => '^14.0.0']]);
        $this->write('pages/index.tsx', 'export default () => null;');

        $this->assertSame(['workspace_relative' => ''], $this->probe()->evaluate($this->context()));
    }

    public function test_a_root_that_only_lists_next_as_a_dev_dependency_is_not_the_app(): void
    {
        // gaia, playnite-web, bitcoin-abc: the root lists `next` for
        // `eslint-config-next` and the app lives in a workspace. The root has
        // no pages/ or app/, so `next build` there can only fail.
        $this->writeJson('package.json', ['devDependencies' => ['next' => '16.4.5']]);
        $this->writeJson('apps/web/package.json', ['dependencies' => ['next' => '16.4.5']]);
        $this->write('apps/web/src/app/page.tsx', 'export default () => null;');

        $this->assertSame([
            'workspace_relative' => 'apps/web',
            'workspace_slug' => 'web',
        ], $this->probe()->evaluate($this->context()));
    }

    public function test_the_app_in_a_projects_directory_is_found(): void
    {
        // FastGPT: `projects/app` holds next.config.ts and src/pages, while
        // `packages/web` and `packages/next` are component libraries that list
        // Next and sort first under `packages/`.
        $this->write('pnpm-workspace.yaml', "packages:\n  - packages/*\n  - projects/app\n");
        $this->writeJson('package.json', ['private' => true]);
        $this->writeJson('packages/web/package.json', ['name' => '@acme/web', 'dependencies' => ['next' => 'catalog:']]);
        $this->writeJson('packages/next/package.json', ['name' => '@acme/next', 'dependencies' => ['next' => 'catalog:']]);
        $this->writeJson('projects/app/package.json', ['name' => '@acme/app', 'dependencies' => ['next' => 'catalog:']]);
        $this->write('projects/app/next.config.ts', 'export default {};');
        $this->write('projects/app/src/pages/index.tsx', 'export default () => null;');

        $this->assertSame([
            'workspace_relative' => 'projects/app',
            'workspace_package' => '@acme/app',
            'workspace_slug' => 'app',
        ], $this->probe()->evaluate($this->context()));
    }

    public function test_a_workspace_glob_the_repository_declares_is_followed(): void
    {
        // A repository that keeps its app outside the names the probe guesses.
        $this->writeJson('package.json', ['workspaces' => ['services/*']]);
        $this->writeJson('services/site/package.json', ['dependencies' => ['next' => '15']]);
        $this->write('services/site/app/page.tsx', 'export default () => null;');

        $this->assertSame('services/site', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_a_nested_pnpm_workspace_glob_is_followed(): void
    {
        $this->write('pnpm-workspace.yaml', "packages:\n  - 'apps/**/*'\n\nonlyBuiltDependencies:\n  - esbuild\n");
        $this->writeJson('package.json', ['private' => true]);
        $this->writeJson('apps/group/storefront/package.json', ['dependencies' => ['next' => '15']]);
        $this->write('apps/group/storefront/app/page.tsx', 'export default () => null;');

        $this->assertSame('apps/group/storefront', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_a_package_that_only_lists_next_is_not_an_app(): void
    {
        // A workspace holding nothing but libraries that import Next: no
        // pages/, no app/, no next.config, so there is nothing to build or
        // serve and the root is a better answer than `packages/web`.
        $this->writeJson('package.json', ['workspaces' => ['packages/*'], 'devDependencies' => ['next' => '15']]);
        $this->writeJson('packages/web/package.json', ['name' => '@acme/web', 'dependencies' => ['next' => '15']]);

        $this->assertSame(['workspace_relative' => ''], $this->probe()->evaluate($this->context()));
    }

    public function test_a_single_workspace_app_is_found(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['apps/*']]);
        $this->writeJson('apps/web/package.json', [
            'name' => '@acme/web',
            'dependencies' => ['next' => '^14.0.0'],
        ]);

        $this->assertSame([
            'workspace_relative' => 'apps/web',
            'workspace_package' => '@acme/web',
            'workspace_slug' => 'web',
        ], $this->probe()->evaluate($this->context()));
    }

    public function test_the_site_beats_the_documentation(): void
    {
        // Both are real Next apps. `docs` is scored down because deploying a
        // storefront's documentation in place of the storefront is the
        // failure nobody notices.
        $this->writeJson('package.json', ['workspaces' => ['apps/*']]);
        $this->writeJson('apps/docs/package.json', ['dependencies' => ['next' => '^14.0.0']]);
        $this->writeJson('apps/web/package.json', ['dependencies' => ['next' => '^14.0.0']]);

        $this->assertSame('apps/web', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_an_unrecognised_workspace_name_still_beats_a_deprioritised_one(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['apps/*']]);
        $this->writeJson('apps/admin/package.json', ['dependencies' => ['next' => '^14.0.0']]);
        $this->writeJson('apps/shop/package.json', ['dependencies' => ['next' => '^14.0.0']]);

        $this->assertSame('apps/shop', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_a_config_stub_beats_a_package_that_merely_depends_on_next(): void
    {
        // A package that only depends on next is a library; the one with a
        // next.config is the app (Teable's nextjs-app over nestjs-backend).
        $this->writeJson('package.json', ['workspaces' => ['apps/*', 'packages/*']]);
        $this->writeJson('apps/site/package.json', ['dependencies' => []]);
        $this->write('apps/site/next.config.js', 'module.exports = {};');
        $this->writeJson('packages/site/package.json', ['dependencies' => ['next' => '^14.0.0']]);

        $this->assertSame('apps/site', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_the_app_with_its_own_next_config_beats_a_server_that_imports_next(): void
    {
        // Teable: nestjs-backend depends on next to serve the app
        // and sorts first; nextjs-app is the app.
        $this->writeJson('package.json', ['name' => '@teable/teable']);
        $this->write('pnpm-workspace.yaml', "packages:\n  - apps/*\n");
        $this->writeJson('apps/nestjs-backend/package.json', ['dependencies' => ['next' => '14.2.0']]);
        $this->writeJson('apps/nextjs-app/package.json', ['name' => '@teable/app', 'dependencies' => ['next' => '14.2.0']]);
        $this->write('apps/nextjs-app/next.config.js', 'module.exports = {};');

        $this->assertSame('apps/nextjs-app', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_a_web_directory_that_is_itself_the_package_is_found(): void
    {
        // `web/` holding the app directly, rather than `web/<name>/`.
        $this->writeJson('package.json', ['private' => true]);
        $this->writeJson('web/package.json', [
            'name' => 'frontend',
            'dependencies' => ['next' => '^14.0.0'],
        ]);

        $this->assertSame([
            'workspace_relative' => 'web',
            'workspace_package' => 'frontend',
            'workspace_slug' => 'web',
        ], $this->probe()->evaluate($this->context()));
    }

    public function test_a_workspace_without_next_is_no_match(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['apps/*']]);
        $this->writeJson('apps/api/package.json', ['dependencies' => ['express' => '^4.18.0']]);

        $this->assertFalse($this->probe()->evaluate($this->context()));
    }

    public function test_a_directory_without_a_package_json_is_skipped(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['apps/*']]);
        $this->write('apps/web/next.config.js', 'module.exports = {};');

        $this->assertFalse($this->probe()->evaluate($this->context()));
    }

    /** highlight/highlight declares `e2e/*` before its own site, and the e2e Next.js sample was built. */
    public function test_a_package_in_a_test_or_example_group_is_never_the_app(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['e2e/*', 'examples/*', 'highlight.io']]);
        foreach (['e2e/nextjs', 'examples/with-auth', 'highlight.io'] as $app) {
            $this->writeJson($app.'/package.json', ['dependencies' => ['next' => '^14.0.0']]);
            $this->write($app.'/src/app/page.tsx', 'export default function Page() {}');
        }

        $this->assertSame('highlight.io', $this->probe()->evaluate($this->context())['workspace_relative']);
    }

    public function test_only_sample_apps_are_no_match(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['e2e/*']]);
        $this->writeJson('e2e/nextjs/package.json', ['dependencies' => ['next' => '^14.0.0']]);
        $this->write('e2e/nextjs/src/app/page.tsx', 'export default function Page() {}');

        $this->assertFalse($this->probe()->evaluate($this->context()));
    }

    public function test_a_documentation_package_is_still_an_app_of_its_own(): void
    {
        $this->writeJson('package.json', ['workspaces' => ['apps/*']]);
        $this->writeJson('apps/docs/package.json', ['dependencies' => ['next' => '^14.0.0']]);
        $this->write('apps/docs/pages/index.tsx', 'export default function Page() {}');

        $this->assertSame('apps/docs', $this->probe()->evaluate($this->context())['workspace_relative']);
    }
}
