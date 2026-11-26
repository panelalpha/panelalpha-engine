<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\GenericServe;
use App\Lib\Deploy\Platform\Serve\NodeProcessServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use PHPUnit\Framework\TestCase;

/**
 * A Node app with no framework resolver starts as Railpack would start it, and the file its start runs is looked for once
 * the build is done: a NestJS build that wrote no dist/main.js fails naming it instead of a container that never answers.
 */
class NodeProcessServeTest extends TestCase
{
    use BuiltTree;

    private const NEST = ['strategy' => 'nestjs', 'runtime' => 'node', 'output_directory' => 'dist', 'start_command' => 'npm start'];

    private const NEST_DEFAULT = ['strategy' => 'nestjs', 'runtime' => 'node', 'output_directory' => 'dist', 'start_command' => 'node dist/main.js'];

    private const VITE = ['strategy' => 'vite', 'runtime' => 'nginx', 'output_directory' => 'dist', 'package_manager' => 'pnpm'];

    public function test_the_file_the_start_script_runs_is_this_builds(): void
    {
        $this->put('package.json', '{"scripts":{"start":"node dist/main"}}');
        $this->built('dist/main.js');

        $plan = $this->resolve(self::NEST);

        $this->assertSame(['node', null, null], [$plan->runtime, $plan->root, $plan->startCommand]);
        $this->assertSame('Running npm start: the build wrote dist/main.js, which npm start runs', $plan->describe(self::NEST));
    }

    public function test_a_build_that_did_not_write_what_the_start_script_runs_fails_naming_it(): void
    {
        $this->put('package.json', '{"scripts":{"start":"node dist/main","build":"tsc -p tsconfig.build.json"}}');
        $this->built('build/main.js');

        $this->expectExceptionMessage('Build finished but dist/main.js is missing, which the start command (npm start) runs with node');

        $this->resolve(self::NEST);
    }

    public function test_without_a_start_script_package_json_main_comes_before_index_js(): void
    {
        $this->put('package.json', '{"main":"dist/server.js"}');
        $this->put('index.js');
        $this->built('dist/server.js');

        $plan = $this->resolve(self::NEST_DEFAULT);

        $this->assertSame('node dist/server.js', $plan->startCommand);
        $this->assertSame('node dist/server.js', $plan->applyTo(self::NEST_DEFAULT)['start_command']);
        $this->assertSame('nestjs', $plan->applyTo(self::NEST_DEFAULT)['strategy']);
    }

    public function test_then_index_js_or_index_ts(): void
    {
        $this->put('package.json', '{"main":"lib/gone.js","dependencies":{"tsx":"^4"}}');
        $this->put('index.ts');

        $this->assertSame('npx tsx index.ts', $this->resolve(self::NEST_DEFAULT)->startCommand);
    }

    public function test_nothing_to_start_fails_naming_what_was_looked_for(): void
    {
        $this->put('package.json', '{}');

        $this->expectExceptionMessage("Build finished but dist/main.js is missing, which the start command (node dist/main.js) runs with node, and neither package.json's main nor index.js nor index.ts is there to start instead");

        $this->resolve(self::NEST_DEFAULT);
    }

    public function test_a_start_that_names_no_file_is_left_to_run(): void
    {
        $this->put('package.json', '{"scripts":{"start":"nest start"}}');

        $this->assertSame("the recipe's own start command", $this->resolve(self::NEST)->reason);
    }

    public function test_a_static_recipes_build_that_wrote_its_start_scripts_server_runs_it(): void
    {
        $this->put('package.json', '{"scripts":{"build":"vite build && vite build --ssr src/server.ts --outDir dist/server","start":"node dist/server/server.js"}}');
        $this->built('dist/index.html');
        $this->built('dist/server/server.js');

        $plan = $this->resolve(self::VITE);
        $decision = $plan->applyTo(self::VITE);

        $this->assertSame(['node', '.', 'pnpm start'], [$plan->runtime, $plan->root, $plan->startCommand]);
        $this->assertSame(['node', ServePlan::NODE_SERVER_STRATEGY, 'pnpm start'], [$decision['runtime'], $decision['strategy'], $decision['start_command']]);
        $this->assertSame('Running pnpm start: the build wrote dist/server/server.js, the server its start script runs', $plan->describe(self::VITE));
    }

    public function test_an_ssr_build_for_the_server_the_start_script_runs_from_source_runs_it(): void
    {
        $this->put('package.json', '{"scripts":{"build":"npm run build:client && npm run build:server","build:client":"vite build --outDir dist/client","build:server":"vite build --ssr src/entry-server.js --outDir dist/server","start":"cross-env NODE_ENV=production node server"}}');
        $this->put('server.js');
        $this->built('dist/client/index.html');
        $this->built('dist/server/entry-server.js');

        $this->assertSame('the build renders on the server (--ssr) for server.js, which its start script runs', $this->resolve(self::VITE)->reason);
    }

    public function test_a_static_build_whose_start_only_serves_its_files_is_served_as_files(): void
    {
        $this->put('package.json', '{"scripts":{"build":"vite build","start":"node serve-static.js"}}');
        $this->put('serve-static.js');
        $this->built('dist/index.html');

        $this->assertSame(['nginx', 'dist'], [$this->resolve(self::VITE)->runtime, $this->resolve(self::VITE)->root]);
    }

    public function test_a_static_build_may_be_a_server_only_when_its_start_script_runs_a_file(): void
    {
        $this->put('package.json', '{"scripts":{"start":"npm run serve","serve":"node server.js"}}');
        $this->assertTrue(NodeProcessServe::mayBeServer($this->dir));

        $this->put('package.json', '{"scripts":{"start":"vite preview"}}');
        $this->assertFalse(NodeProcessServe::mayBeServer($this->dir));
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new GenericServe)->resolve($this->buildOf($decision));
    }
}
