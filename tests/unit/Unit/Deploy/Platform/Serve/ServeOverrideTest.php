<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\GenericServe;
use App\Lib\Deploy\Platform\Serve\NextjsServe;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\Serve\ServeResolver;
use App\Lib\Deploy\Platform\Serve\SvelteKitServe;
use App\Models\User;
use PHPUnit\Framework\TestCase;

/** One setting says how a host build is served, short of a recipe; the build still has to have written it. */
class ServeOverrideTest extends TestCase
{
    use BuiltTree;

    private const HUGO = ['strategy' => 'hugo', 'runtime' => 'nginx', 'output_directory' => 'public'];

    private const VITE = ['strategy' => 'vite', 'runtime' => 'nginx', 'output_directory' => 'dist'];

    public function test_spa_serves_a_site_of_pages_with_every_path_answered_by_its_index(): void
    {
        $this->built('public/index.html');
        $this->built('public/about/index.html');

        $plan = $this->final(new GenericServe, ['serve' => 'spa'] + self::HUGO);

        $this->assertSame(['nginx', 'public', ServePlan::SITE_SPA], [$plan->runtime, $plan->root, $plan->site]);
        $this->assertSame("Serving public/ as a single-page app: the project's serve setting is spa, from public/", $plan->describe(self::HUGO));
    }

    public function test_spa_keeps_the_fallback_page_a_single_page_app_the_resolver_found_is_answered_by(): void
    {
        $this->put('package.json', '{"devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0"}}');
        $this->put('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter({ fallback: '200.html' }) } };\n");
        $this->built('build/200.html');

        $plan = $this->final(new SvelteKitServe, ['serve' => 'spa', 'strategy' => 'sveltekit', 'runtime' => 'nginx', 'output_directory' => 'build']);

        $this->assertSame(['build', ServePlan::SITE_SPA, '200.html'], [$plan->root, $plan->site, $plan->fallback]);
        $this->assertStringContainsString('/200.html', $plan->nginxConfig());
    }

    public function test_static_serves_pages_from_the_folder_it_names_though_the_build_wrote_several(): void
    {
        $this->built('dist/index.html');
        $this->built('storybook/index.html');
        $this->built('docs/index.html');

        $plan = $this->final(new GenericServe, ['serve' => 'static', 'output_directory' => 'docs'] + self::VITE);

        $this->assertSame(['docs', ServePlan::SITE_PAGES], [$plan->root, $plan->site]);
    }

    public function test_static_keeps_a_next_exports_base_path_where_the_resolver_found_it(): void
    {
        $this->put('next.config.js', "module.exports = { output: 'export', basePath: '/docs' };\n");
        $this->built('out/index.html');

        $plan = $this->final(new NextjsServe, ['serve' => 'static', 'strategy' => 'nextjs', 'runtime' => 'node', 'output_directory' => '.next']);

        $this->assertSame(['out', ServePlan::SITE_NEXT_EXPORT, '/docs'], [$plan->root, $plan->site, $plan->basePath]);
        $this->assertStringStartsWith("the project's serve setting is static; the build wrote out/index.html", $plan->reason);
    }

    public function test_files_the_build_did_not_put_where_the_setting_says_fail_naming_the_folder(): void
    {
        $this->built('dist/index.html');

        $this->expectExceptionMessage('serve is static, but site/index.html is missing: set output-directory to the folder the build writes its pages to');

        $this->final(new GenericServe, ['serve' => 'static', 'output_directory' => 'site', 'strategy' => 'express', 'runtime' => 'node']);
    }

    public function test_server_runs_a_static_recipes_start_script(): void
    {
        $this->put('package.json', '{"scripts":{"start":"vite preview --host"}}');
        $this->built('dist/index.html');

        $plan = $this->final(new GenericServe, ['serve' => 'server', 'package_manager' => 'npm'] + self::VITE);

        $this->assertSame(['node', 'npm start'], [$plan->runtime, $plan->startCommand]);
        $this->assertSame(ServePlan::NODE_SERVER_STRATEGY, $plan->applyTo(self::VITE)['strategy']);
    }

    public function test_server_without_a_start_command_fails_saying_so(): void
    {
        $this->put('package.json', '{}');
        $this->built('dist/index.html');

        $this->expectExceptionMessage('serve is server, but the project has no start command');

        $this->final(new GenericServe, ['serve' => 'server'] + self::VITE);
    }

    public function test_server_keeps_the_server_the_build_wrote(): void
    {
        $this->built('.next/BUILD_ID');

        $plan = $this->final(new NextjsServe, ['serve' => 'server', 'strategy' => 'nextjs', 'runtime' => 'node', 'output_directory' => '.next', 'start_command' => 'npm start']);

        $this->assertSame(['node', '.next', null], [$plan->runtime, $plan->root, $plan->startCommand]);
        $this->assertSame("the project's serve setting is server; the build wrote .next/BUILD_ID, a Next.js server build", $plan->reason);
    }

    public function test_without_a_setting_the_resolver_decides(): void
    {
        $this->built('dist/index.html');

        $this->assertSame('the build wrote dist/index.html', $this->final(new GenericServe, self::VITE)->reason);
    }

    public function test_the_projects_settings_win_over_its_app_config(): void
    {
        $project = new User;
        $project->details = ['serve' => 'spa', 'output_directory' => 'site'];

        $decision = ServeOverride::withSettingsOf($project, ['serve' => 'static', 'output_directory' => 'dist', 'runtime' => 'nginx']);

        $this->assertSame(['spa', 'site'], [$decision['serve'], $decision['output_directory']]);
        $this->assertSame(['output_directory' => 'dist'], ServeOverride::withSettingsOf(new User, ['output_directory' => 'dist']));
    }

    /** @param  array<string, mixed>  $decision */
    private function final(ServeResolver $resolver, array $decision): ServePlan
    {
        return ServeOverride::finalPlan($resolver, $this->buildOf($decision));
    }
}
