<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\NextjsServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use PHPUnit\Framework\TestCase;

/**
 * `next build` writes an export's pages, a standalone server or `.next/BUILD_ID` for `next start` from the same command;
 * what it wrote is served, whichever the next.config led detection to expect.
 */
class NextjsServeTest extends TestCase
{
    use BuiltTree;

    private const SERVER = ['strategy' => 'nextjs', 'runtime' => 'node', 'output_directory' => '.next', 'start_command' => 'npm run start'];

    private const EXPORT = ['strategy' => 'nextjs', 'runtime' => 'nginx', 'output_directory' => 'out', 'start_command' => 'npm run start'];

    public function test_an_export_predicted_as_a_server_is_served_as_pages(): void
    {
        $this->put('next.config.mjs', "const config = { output: process.env.EXPORT ? 'export' : undefined };\nexport default config;\n");
        $this->built('.next/BUILD_ID');
        $this->built('out/index.html');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['nginx', 'out', ServePlan::SITE_NEXT_EXPORT], [$plan->runtime, $plan->root, $plan->site]);
        $this->assertSame('Serving out/ as a static site: the build wrote out/index.html, a static export', $plan->describe(self::SERVER));
    }

    public function test_a_server_build_predicted_as_an_export_runs_next_start(): void
    {
        $this->put('out/index.html');
        $this->built('.next/BUILD_ID');

        $plan = $this->resolve(self::EXPORT);

        $this->assertSame(['node', '.next', null], [$plan->runtime, $plan->root, $plan->startCommand]);
        $this->assertSame('Running npm run start: the build wrote .next/BUILD_ID, a Next.js server build', $plan->describe(self::EXPORT));
        $this->assertSame('npm run start', $plan->applyTo(self::EXPORT)['start_command']);
    }

    public function test_an_export_to_its_dist_dir_keeps_its_base_path(): void
    {
        $this->put('next.config.js', "module.exports = { output: 'export', distDir: 'build', basePath: '/docs' };\n");
        $this->built('build/index.html');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['build', '/docs'], [$plan->root, $plan->basePath]);
        $this->assertStringContainsString('/docs', $plan->nginxConfig());
    }

    public function test_a_standalone_server_is_run_with_its_assets_beside_it(): void
    {
        $this->built('.next/BUILD_ID');
        $this->built('.next/standalone/server.js');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['node', '.next'], [$plan->runtime, $plan->root]);
        $this->assertSame(
            'mkdir -p .next/standalone/.next && cp -R .next/static .next/standalone/.next/'
            .' && if [ -d public ]; then cp -R public .next/standalone/; fi && exec node .next/standalone/server.js',
            $plan->startCommand
        );
        $this->assertSame('the build wrote .next/standalone/server.js, a standalone Next.js server', $plan->reason);
    }

    public function test_a_workspace_apps_build_is_read_in_its_workspace(): void
    {
        $this->built('apps/web/.next/BUILD_ID');
        $this->built('apps/web/.next/standalone/apps/web/server.js');

        $plan = $this->resolve(['workspace_relative' => 'apps/web', 'output_directory' => 'apps/web/.next'] + self::SERVER);

        $this->assertSame('apps/web/.next', $plan->root);
        $this->assertStringEndsWith('exec node apps/web/.next/standalone/apps/web/server.js', (string) $plan->startCommand);
        $this->assertStringContainsString('cp -R apps/web/.next/static apps/web/.next/standalone/apps/web/.next/', (string) $plan->startCommand);
    }

    public function test_a_workspace_apps_export_is_served_from_its_workspace(): void
    {
        $this->built('apps/www/out/index.html');

        $this->assertSame('apps/www/out', $this->resolve(['workspace_relative' => 'apps/www'] + self::SERVER)->root);
    }

    public function test_pages_from_an_earlier_build_are_not_this_builds(): void
    {
        $this->put('out/index.html');
        $this->put('.next/BUILD_ID');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['node', null], [$plan->runtime, $plan->root]);
        $this->assertSame("the recipe's own start command", $plan->reason);
    }

    public function test_an_export_that_wrote_nothing_fails_as_a_static_build(): void
    {
        $this->expectExceptionMessage('Static build finished but out/index.html is missing');

        $this->resolve(self::EXPORT);
    }

    /** relativeAppDir places server.js in the traced tree where no workspace in the decision says so. */
    public function test_a_recorded_standalone_server_is_run_where_the_record_places_it(): void
    {
        $this->built('.next/BUILD_ID');
        $this->built('.next/required-server-files.json', json_encode(['version' => 1, 'config' => ['output' => 'standalone'], 'appDir' => '/app/apps/web', 'relativeAppDir' => 'apps/web']));
        $this->built('.next/standalone/apps/web/server.js');

        $plan = $this->resolve(self::SERVER);

        $this->assertStringEndsWith('exec node .next/standalone/apps/web/server.js', (string) $plan->startCommand);
        $this->assertSame('the build recorded a standalone server, .next/standalone/apps/web/server.js, in .next/required-server-files.json', $plan->reason);
    }

    /** A distDir the config computes cannot be read from it; the export names its folder itself. */
    public function test_a_recorded_export_is_served_from_the_folder_it_names(): void
    {
        $this->put('next.config.js', "module.exports = { output: 'export', distDir: process.env.DIST };\n");
        $this->built('.next/BUILD_ID');
        $this->built('.next/required-server-files.json', json_encode(['config' => ['output' => 'export'], 'appDir' => '/app', 'relativeAppDir' => '']));
        $this->built('.next/export-detail.json', json_encode(['version' => 1, 'outDirectory' => '/app/site', 'success' => true]));
        $this->built('site/index.html');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['nginx', 'site', ServePlan::SITE_NEXT_EXPORT], [$plan->runtime, $plan->root, $plan->site]);
        $this->assertSame('the build recorded its export to site/ in .next/export-detail.json', $plan->reason);
    }

    public function test_a_recorded_export_outside_the_app_or_without_its_pages_is_not_believed(): void
    {
        $this->built('.next/BUILD_ID');
        $this->built('.next/required-server-files.json', json_encode(['config' => ['output' => 'export'], 'appDir' => '/app']));
        $this->built('.next/export-detail.json', json_encode(['outDirectory' => '/etc', 'success' => true]));
        $this->built('out/index.html');

        $this->assertSame('the build wrote out/index.html, a static export', $this->resolve(self::SERVER)->reason);
    }

    public function test_a_record_from_an_earlier_build_is_not_this_builds(): void
    {
        $this->put('.next/required-server-files.json', json_encode(['config' => ['output' => 'standalone'], 'relativeAppDir' => 'apps/web']));
        $this->built('.next/BUILD_ID');

        $this->assertSame('the build wrote .next/BUILD_ID, a Next.js server build', $this->resolve(self::SERVER)->reason);
    }

    public function test_a_recorded_server_build_runs_next_start(): void
    {
        $this->built('.next/BUILD_ID');
        $this->built('.next/required-server-files.json', json_encode(['config' => ['output' => null], 'appDir' => '/app', 'relativeAppDir' => '']));

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['node', '.next', null], [$plan->runtime, $plan->root, $plan->startCommand]);
        $this->assertSame('the build recorded a server for next start in .next/required-server-files.json', $plan->reason);
    }

    public function test_the_build_folder_goes_before_the_build_but_its_cache(): void
    {
        $this->put('next.config.js', "module.exports = { output: 'export', distDir: 'site' };\n");

        $this->assertSame(
            ['.next' => ['cache'], 'site' => [], 'out' => []],
            (new NextjsServe)->outputFolders(self::SERVER, $this->dir)
        );
        $this->assertSame(
            ['apps/web/.next' => ['cache'], 'apps/web/out' => []],
            (new NextjsServe)->outputFolders(['workspace_relative' => 'apps/web'] + self::SERVER, $this->dir)
        );
    }

    public function test_a_standalone_config_is_predicted_with_the_start_its_build_is_then_run_with(): void
    {
        $this->put('next.config.mjs', "export default { output: 'standalone' };\n");
        $predicted = (new NextjsServe)->predict(self::SERVER, $this->dir);
        $this->built('.next/BUILD_ID');
        $this->built('.next/required-server-files.json', json_encode(['config' => ['output' => 'standalone'], 'appDir' => $this->dir, 'relativeAppDir' => '']));
        $this->built('.next/standalone/server.js');

        $built = $this->resolve(self::SERVER);

        $this->assertSame(['node', '.next', $built->startCommand], [$predicted->runtime, $predicted->root, $predicted->startCommand]);
        $this->assertStringEndsWith('exec node .next/standalone/server.js', (string) $predicted->startCommand);
    }

    public function test_a_workspace_apps_standalone_server_is_predicted_below_its_workspace_path(): void
    {
        $this->put('apps/web/next.config.js', "module.exports = { output: 'standalone' };\n");

        $plan = (new NextjsServe)->predict(['workspace_relative' => 'apps/web'] + self::SERVER, $this->dir);

        $this->assertSame('apps/web/.next', $plan->root);
        $this->assertStringEndsWith('exec node apps/web/.next/standalone/apps/web/server.js', (string) $plan->startCommand);
    }

    public function test_a_standalone_output_the_config_chooses_by_environment_is_predicted_as_the_recipe_starts_it(): void
    {
        $this->put('next.config.mjs', "export default { ...(process.env.DOCKER ? { output: 'standalone' } : {}) };\n");

        $plan = (new NextjsServe)->predict(self::SERVER, $this->dir);

        $this->assertSame(['node', null, null], [$plan->runtime, $plan->root, $plan->startCommand]);
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new NextjsServe)->resolve($this->buildOf($decision));
    }
}
