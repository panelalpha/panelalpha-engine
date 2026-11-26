<?php

namespace Tests\Unit\Deploy\Plan;

use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Plan\PlanCorrection;
use App\Lib\Deploy\Plan\PlanCorrections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The diff of a deploy's plan and its outcome, and the line the deploy log gives each correction.
 */
class PlanCorrectionsTest extends TestCase
{
    public function test_a_deploy_that_went_as_planned_has_no_corrections(): void
    {
        $this->assertSame([], PlanCorrections::between($this->staticSite(), $this->staticSite()));
    }

    public function test_a_planned_site_that_became_a_server_corrects_the_serve_mode_and_the_start_command_from_none(): void
    {
        $planned = $this->staticSite();
        $actual = $this->spec(['runtime' => 'node', 'serveMode' => DeploySpec::SERVE_PROCESS, 'outputDir' => null, 'startCommand' => 'node build/index.js']);

        $corrections = PlanCorrections::between($planned, $actual);

        $this->assertSame([
            ['kind' => 'serve_mode', 'planned' => 'spa', 'actual' => 'process'],
            ['kind' => 'start_command', 'planned' => PlanCorrection::NONE, 'actual' => 'node build/index.js'],
        ], $this->arrays($corrections));
        $this->assertSame(
            'Plan said a single-page app in build/, the build wrote a Node server: running node build/index.js',
            PlanCorrections::describe($corrections[0], $planned, $actual)
        );
        $this->assertSame('Plan said no process to start, running node build/index.js instead', PlanCorrections::describe($corrections[1], $planned, $actual));
    }

    public function test_a_planned_server_built_as_a_site_corrects_the_serve_mode_and_the_folder_from_none(): void
    {
        $planned = $this->spec(['runtime' => 'node', 'serveMode' => DeploySpec::SERVE_PROCESS, 'outputDir' => null, 'startCommand' => 'next start']);
        $actual = $this->spec(['serveMode' => DeploySpec::SERVE_STATIC, 'outputDir' => 'out']);

        $corrections = PlanCorrections::between($planned, $actual);

        $this->assertSame([
            ['kind' => 'serve_mode', 'planned' => 'process', 'actual' => 'static'],
            ['kind' => 'output_dir', 'planned' => PlanCorrection::NONE, 'actual' => 'out'],
        ], $this->arrays($corrections));
        $this->assertSame('Plan said no folder to serve, the build wrote out/', PlanCorrections::describe($corrections[1], $planned, $actual));
    }

    public function test_every_field_that_moved_is_one_correction_in_a_fixed_order(): void
    {
        $planned = $this->spec([
            'recipe' => 'nextjs', 'packageManager' => 'pnpm', 'buildPath' => DeploySpec::BUILD_HOST,
            'serveMode' => DeploySpec::SERVE_PROCESS, 'outputDir' => '.next', 'startCommand' => 'next start', 'port' => 3000,
        ]);
        $actual = $this->spec([
            'recipe' => 'node', 'packageManager' => 'npm', 'buildPath' => DeploySpec::BUILD_IMAGE,
            'serveMode' => DeploySpec::SERVE_PROCESS, 'outputDir' => 'dist', 'startCommand' => 'npm start', 'port' => 8080,
        ]);

        $kinds = array_column($this->arrays(PlanCorrections::between($planned, $actual)), 'kind');

        $this->assertSame(['recipe', 'package_manager', 'build_path', 'output_dir', 'start_command', 'port'], $kinds);
    }

    public function test_a_field_one_side_says_nothing_about_is_no_correction(): void
    {
        $planned = $this->staticSite();
        $actual = $this->spec(['serveMode' => DeploySpec::SERVE_SPA, 'outputDir' => null, 'port' => null, 'packageManager' => 'npm']);

        $this->assertSame([], PlanCorrections::between($planned, $actual));
    }

    public function test_a_worker_is_never_corrected_for_how_it_serves_or_its_port(): void
    {
        $planned = $this->worker(['serveMode' => DeploySpec::SERVE_PROCESS, 'port' => 3000]);
        $actual = $this->worker(['serveMode' => DeploySpec::SERVE_STATIC, 'outputDir' => 'dist', 'port' => 8080]);

        $this->assertSame([], PlanCorrections::between($planned, $actual));
    }

    public function test_a_worker_run_again_as_a_website_corrects_only_the_workload(): void
    {
        $planned = $this->worker([]);
        $actual = $this->spec(['runtime' => 'node', 'serveMode' => DeploySpec::SERVE_PROCESS, 'outputDir' => null, 'startCommand' => 'node worker.js', 'port' => 3000]);

        $corrections = PlanCorrections::between($planned, $actual);

        $this->assertSame([['kind' => 'workload', 'planned' => 'worker', 'actual' => 'web']], $this->arrays($corrections));
        $this->assertSame(
            'Plan said run as a worker, the previous version runs again as a web project',
            PlanCorrections::describe($corrections[0], $planned, $actual)
        );
    }

    public function test_a_website_run_again_as_a_worker_keeps_its_planned_port_out_of_the_corrections(): void
    {
        $planned = $this->spec(['runtime' => 'node', 'serveMode' => DeploySpec::SERVE_PROCESS, 'outputDir' => null, 'startCommand' => 'node worker.js', 'port' => 3000]);

        $kinds = array_column($this->arrays(PlanCorrections::between($planned, $this->worker([]))), 'kind');

        $this->assertSame(['workload'], $kinds);
    }

    /**
     * @return iterable<string, array{PlanCorrection, string}>
     */
    public static function lines(): iterable
    {
        yield 'output' => [new PlanCorrection('output_dir', 'dist', 'build'), 'Plan said output dist/, the build wrote build/'];
        yield 'start' => [new PlanCorrection('start_command', 'npm start', 'node server.js'), 'Plan said start with npm start, running node server.js instead'];
        yield 'port' => [new PlanCorrection('port', 3000, 8080), 'Plan said port 3000, the application listens on 8080'];
        yield 'recipe' => [new PlanCorrection('recipe', 'php', 'node'), 'Plan said recipe php, deployed with node after it failed'];
        yield 'manager' => [new PlanCorrection('package_manager', 'bun', 'npm'), 'Plan said install with bun, installed with npm'];
        yield 'build' => [new PlanCorrection('build_path', 'host', 'image'), 'Plan said a build on the host, built an image instead'];
    }

    #[DataProvider('lines')]
    public function test_each_kind_has_its_own_log_line(PlanCorrection $correction, string $line): void
    {
        $this->assertSame($line, PlanCorrections::describe($correction, $this->staticSite(), $this->staticSite()));
    }

    public function test_each_kind_signals_as_a_slug_monitoring_accepts(): void
    {
        foreach (PlanCorrection::KINDS as $kind) {
            $this->assertMatchesRegularExpression('/^plan-[a-z0-9-]{1,59}$/', (new PlanCorrection($kind, 'a', 'b'))->signal());
        }
        $this->assertSame('plan-serve-mode', (new PlanCorrection('serve_mode', 'spa', 'process'))->signal());
    }

    private function staticSite(): DeploySpec
    {
        return $this->spec([]);
    }

    /** @param  array<string, mixed>  $fields */
    private function worker(array $fields): DeploySpec
    {
        return $this->spec(array_merge([
            'runtime' => 'node', 'serveMode' => null, 'outputDir' => null, 'startCommand' => 'node worker.js', 'port' => null,
            'workload' => 'worker', 'workerServices' => ['app'],
        ], $fields));
    }

    /** @param  array<string, mixed>  $fields */
    private function spec(array $fields): DeploySpec
    {
        return new DeploySpec(...array_merge([
            'recipe' => 'sveltekit',
            'strategy' => 'sveltekit',
            'runtime' => 'nginx',
            'candidates' => ['sveltekit', 'vite'],
            'packageManager' => 'npm',
            'buildPath' => DeploySpec::BUILD_HOST,
            'installCommand' => 'npm ci',
            'buildCommand' => 'npm run build',
            'serveMode' => DeploySpec::SERVE_SPA,
            'outputDir' => 'build',
            'startCommand' => null,
            'port' => 3000,
            'appRoot' => null,
        ], $fields));
    }

    /**
     * @param  list<PlanCorrection>  $corrections
     * @return list<array<string, mixed>>
     */
    private function arrays(array $corrections): array
    {
        return array_map(static fn (PlanCorrection $correction): array => $correction->toArray(), $corrections);
    }
}
