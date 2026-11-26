<?php

namespace Tests\Integration\Deploy\Plan;

use App\Lib\Deploy\DetectAppPort;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Serve\ServeOverride;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use Tests\Integration\Deploy\Inspect\Report\ReportTestCase;

/**
 * The plan a deploy starts from, made from detection's own decision over real project files.
 */
class DeploySpecTest extends ReportTestCase
{
    public function test_a_folder_of_pages_plans_static_files_and_no_build(): void
    {
        $this->write('index.html', '<title>site</title>');

        $plan = $this->plan();

        $this->assertSame(['static', DeploySpec::SERVE_STATIC, DeploySpec::BUILD_NONE], [$plan['strategy'], $plan['serve_mode'], $plan['build_path']]);
        $this->assertNull($plan['start_command']);
        $this->assertNull($plan['package_manager']);
    }

    public function test_a_next_server_plans_a_process_started_by_its_start_script(): void
    {
        $this->write('package.json', '{"name":"shop","dependencies":{"next":"^15.0.0","react":"^19.0.0","react-dom":"^19.0.0"},"scripts":{"build":"next build","start":"next start"}}');
        $this->write('pnpm-lock.yaml', "lockfileVersion: '9.0'\n");

        $plan = $this->plan();

        $this->assertSame(['nextjs', 'nextjs', 'node'], [$plan['recipe'], $plan['strategy'], $plan['runtime']]);
        $this->assertSame(DeploySpec::SERVE_PROCESS, $plan['serve_mode']);
        $this->assertSame('pnpm', $plan['package_manager']);
        $this->assertNotNull($plan['start_command']);
        $this->assertNull($plan['output_dir']);
        $this->assertSame(3000, $plan['port']);
        $this->assertContains('nextjs', $plan['candidates']);
    }

    public function test_a_sveltekit_spa_on_adapter_static_plans_a_single_page_app_in_its_build_folder(): void
    {
        $this->write('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"vite build"}}');
        $this->write('package-lock.json', '{}');
        $this->write('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter({ fallback: '200.html' }) } };\n");

        $plan = $this->plan();

        $this->assertSame(['sveltekit', 'nginx'], [$plan['recipe'], $plan['runtime']]);
        $this->assertSame([DeploySpec::SERVE_SPA, 'build', DeploySpec::BUILD_HOST], [$plan['serve_mode'], $plan['output_dir'], $plan['build_path']]);
        $this->assertSame('npm', $plan['package_manager']);
        $this->assertNull($plan['start_command']);
    }

    public function test_a_sveltekit_site_on_adapter_static_without_a_fallback_plans_its_prerendered_pages(): void
    {
        $this->write('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"vite build"}}');
        $this->write('package-lock.json', '{}');
        $this->write('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter() } };\n");

        $plan = $this->plan();

        $this->assertSame([DeploySpec::SERVE_STATIC, 'build', ServePlan::NGINX_PORT], [$plan['serve_mode'], $plan['output_dir'], $plan['port']]);
    }

    public function test_a_next_standalone_build_plans_the_start_of_its_standalone_server(): void
    {
        $this->write('package.json', '{"name":"site","dependencies":{"next":"^16.0.0","react":"^19.0.0","react-dom":"^19.0.0"},"scripts":{"build":"next build","start":"next start"}}');
        $this->write('package-lock.json', '{}');
        $this->write('next.config.ts', "const nextConfig = { output: 'standalone' };\nexport default nextConfig;\n");

        $plan = $this->plan();

        $this->assertSame([DeploySpec::SERVE_PROCESS, ServePlan::NODE_PORT], [$plan['serve_mode'], $plan['port']]);
        $this->assertStringEndsWith('exec node .next/standalone/server.js', (string) $plan['start_command']);
    }

    public function test_a_next_export_plans_its_pages_on_the_port_the_prepare_publishes_a_site_on(): void
    {
        $this->write('package.json', '{"name":"site","dependencies":{"next":"^15.0.0","react":"^19.0.0","react-dom":"^19.0.0"},"scripts":{"build":"next build"}}');
        $this->write('package-lock.json', '{}');
        $this->write('next.config.mjs', "export default { output: 'export' };\n");
        $decision = DetectProjectStrategy::detect($this->tmpDir);

        $plan = DeploySpec::fromDecision($decision, $this->context())->toArray();

        $this->assertSame(['nginx', DeploySpec::SERVE_STATIC, 'out'], [$plan['runtime'], $plan['serve_mode'], $plan['output_dir']]);
        $this->assertSame(ServePlan::predictedPort($decision), $plan['port']);
        $this->assertSame(ServePlan::NGINX_PORT, $plan['port'], 'not the 3000 the recipe names for its server');
    }

    public function test_an_astro_site_plans_the_pages_astro_writes_rather_than_a_single_page_app(): void
    {
        $this->write('package.json', '{"name":"site","type":"module","dependencies":{"astro":"^5.0.0"},"scripts":{"build":"astro build"}}');
        $this->write('package-lock.json', '{}');
        $this->write('astro.config.mjs', "export default {};\n");

        $plan = $this->plan();

        $this->assertSame([DeploySpec::SERVE_STATIC, 'dist'], [$plan['serve_mode'], $plan['output_dir']]);
    }

    public function test_the_folder_vercel_json_publishes_is_the_planned_folder_as_the_build_looks_there_first(): void
    {
        $this->write('package.json', '{"name":"site","private":true,"scripts":{"build":"vite build"},"devDependencies":{"vite":"^5.0.0"}}');
        $this->write('package-lock.json', '{}');
        $this->write('index.html', '<!doctype html>');
        $this->write('vercel.json', '{"outputDirectory":"public-site"}');

        $this->assertSame('public-site', $this->plan()['output_dir']);
    }

    public function test_a_serve_setting_is_planned_as_the_project_said_it_before_the_build(): void
    {
        $this->write('package.json', '{"name":"site","private":true,"scripts":{"build":"vite build","start":"node server.js"},"devDependencies":{"vite":"^5.0.0"}}');
        $this->write('package-lock.json', '{}');
        $this->write('index.html', '<!doctype html>');
        $decision = DetectProjectStrategy::detect($this->tmpDir);

        $server = DeploySpec::fromDecision([ServeOverride::KEY => ServeOverride::SERVER] + $decision, $this->context());
        $files = DeploySpec::fromDecision([ServeOverride::KEY => ServeOverride::STATIC, ServeOverride::OUTPUT_KEY => 'site'] + $decision, $this->context());

        $this->assertSame(['node', DeploySpec::SERVE_PROCESS, 'npm start', ServePlan::NODE_PORT], [$server->runtime, $server->serveMode, $server->startCommand, $server->port]);
        $this->assertSame([DeploySpec::SERVE_STATIC, 'site', ServePlan::NGINX_PORT], [$files->serveMode, $files->outputDir, $files->port]);
    }

    public function test_a_project_no_recipe_claims_plans_the_placeholder_and_no_build(): void
    {
        $this->write('notes.txt', 'nothing to run');

        $plan = $this->plan();

        $this->assertSame(['fallback', DeploySpec::SERVE_STATIC, DeploySpec::BUILD_NONE], [$plan['strategy'], $plan['serve_mode'], $plan['build_path']]);
        $this->assertSame([], $plan['candidates']);
    }

    public function test_a_repository_dockerfile_plans_an_image_build(): void
    {
        $this->write('Dockerfile', "FROM nginx:alpine\nEXPOSE 80\n");

        $plan = $this->plan();

        $this->assertSame(['dockerfile', DeploySpec::BUILD_IMAGE, DeploySpec::SERVE_PROCESS], [$plan['strategy'], $plan['build_path'], $plan['serve_mode']]);
    }

    public function test_a_routed_port_stands_in_only_where_the_decision_names_none(): void
    {
        $this->write('Dockerfile', "FROM nginx:alpine\n");
        $decision = DetectProjectStrategy::detect($this->tmpDir);

        $routed = DeploySpec::fromDecision(['port_hint' => null] + $decision, $this->context())->withRoutedPort(8081);
        $named = DeploySpec::fromDecision(['port_hint' => 3000] + $decision, $this->context())->withRoutedPort(8081);

        $this->assertSame([8081, 3000], [$routed->port, $named->port]);
    }

    public function test_a_compose_project_plans_the_port_the_prepare_routes_it_to(): void
    {
        $this->write('docker-compose.yml', "services:\n  web:\n    image: nginx:alpine\n    ports:\n      - '\${WEB_PORT:-5173}:80'\n");
        $this->write('.env', "WEB_PORT=5200\n");
        $compose = $this->tmpDir.'/docker-compose.yml';

        $plan = $this->plan();

        $this->assertSame('compose', $plan['strategy']);
        $this->assertSame(DetectAppPort::detectPrimaryPort($compose, ['WEB_PORT' => '5200']), $plan['port']);
        $this->assertSame(5200, $plan['port']);
    }

    public function test_a_build_that_wrote_a_server_turns_the_planned_site_into_a_process(): void
    {
        $this->write('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"vite build"}}');
        $this->write('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter() } };\n");
        $decision = DetectProjectStrategy::detect($this->tmpDir);
        $served = ServePlan::node('build', 'node build/index.js', 'the build wrote build/index.js, a Node server');

        $actual = DeploySpec::fromDecision($decision, $this->context())->withServing($served, $served->applyTo($decision), $served->port($decision));

        $this->assertSame(['node', DeploySpec::SERVE_PROCESS, 'node build/index.js'], [$actual->runtime, $actual->serveMode, $actual->startCommand]);
        $this->assertNull($actual->outputDir, 'a process is served by its command, not a folder');
    }

    public function test_a_stored_plan_reads_back_as_it_was_written(): void
    {
        $this->write('package.json', '{"name":"shop","dependencies":{"next":"^15.0.0"},"scripts":{"build":"next build","start":"next start"}}');
        $spec = DeploySpec::fromDecision(DetectProjectStrategy::detect($this->tmpDir), $this->context());

        $this->assertEquals($spec, DeploySpec::fromArray(json_decode((string) json_encode($spec->toArray()), true)));
        $this->assertNull(DeploySpec::fromArray(['recipe' => 'nextjs']));
    }

    public function test_a_worker_plans_its_process_and_nothing_a_website_is_served_with(): void
    {
        $this->write('package.json', '{"name":"bot","dependencies":{"express":"^4.0.0"},"scripts":{"start":"node bot.js"}}');
        $decision = DetectProjectStrategy::detect($this->tmpDir);

        $worker = DeploySpec::fromDecision($decision, $this->context())->runAs('worker', ['app']);

        $this->assertSame(['worker', ['app'], null, null, null], [$worker->workload, $worker->workerServices, $worker->serveMode, $worker->outputDir, $worker->port]);
        $this->assertNotNull($worker->startCommand);
        $this->assertSame([null, null], [$worker->withPort(8080)->port, $worker->withRoutedPort(8081)->port]);
        $this->assertEquals($worker, DeploySpec::fromArray(json_decode((string) json_encode($worker->toArray()), true)));
    }

    public function test_a_host_build_served_for_a_worker_keeps_no_folder_and_no_port(): void
    {
        $this->write('package.json', '{"name":"app","type":"module","devDependencies":{"@sveltejs/kit":"^2.0.0","@sveltejs/adapter-static":"^3.0.0","svelte":"^5.0.0","vite":"^5.0.0"},"scripts":{"build":"vite build"}}');
        $this->write('svelte.config.js', "import adapter from '@sveltejs/adapter-static';
export default { kit: { adapter: adapter() } };
");
        $decision = DetectProjectStrategy::detect($this->tmpDir);
        $served = ServePlan::staticSite('build', 'the build wrote build/index.html');

        $worker = DeploySpec::fromDecision($decision, $this->context())->runAs('worker', ['app'])->withServing($served, $served->applyTo($decision), $served->port($decision));

        $this->assertSame([null, null, null], [$worker->serveMode, $worker->outputDir, $worker->port]);
    }

    public function test_a_stored_plan_that_names_no_workload_reads_back_as_a_website(): void
    {
        $stored = DeploySpec::fromArray(['strategy' => 'express', 'serve_mode' => 'process', 'port' => 3000]);

        $this->assertSame(['web', [], 'process', 3000], [$stored?->workload, $stored?->workerServices, $stored?->serveMode, $stored?->port]);
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return DeploySpec::fromDecision(DetectProjectStrategy::detect($this->tmpDir), ProjectContext::at($this->tmpDir))->toArray();
    }
}
