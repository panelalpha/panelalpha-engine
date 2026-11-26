<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\ReactRouterServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use PHPUnit\Framework\TestCase;

/** React Router and Remix write `build/server/index.js`, or with `ssr: false` only `build/client/index.html`. */
class ReactRouterServeTest extends TestCase
{
    use BuiltTree;

    private const SERVER = ['strategy' => 'remix', 'runtime' => 'node', 'output_directory' => 'build', 'start_command' => 'npm run start'];

    private const SPA = ['runtime' => 'nginx', 'output_directory' => 'build/client'] + self::SERVER;

    public function test_a_server_build_predicted_as_an_spa_runs_on_node(): void
    {
        $this->built('build/server/index.js');
        $this->built('build/client/assets/entry.js');

        $plan = $this->resolve(self::SPA);

        $this->assertSame(['node', 'build'], [$plan->runtime, $plan->root]);
        $this->assertSame('Running npm run start: the build wrote build/server/index.js, a Node server', $plan->describe(self::SPA));
    }

    public function test_a_client_only_build_predicted_as_a_server_is_an_spa(): void
    {
        $this->built('build/client/index.html');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['nginx', 'build/client', ServePlan::SITE_SPA], [$plan->runtime, $plan->root, $plan->site]);
        $this->assertSame('the build wrote build/client/index.html and no server', $plan->reason);
    }

    public function test_a_remix_1_server_runs_on_node(): void
    {
        $this->built('build/index.js');

        $this->assertSame('node', $this->resolve(self::SERVER)->runtime);
    }

    public function test_the_build_folder_goes_before_the_build(): void
    {
        $this->assertSame(['build' => []], (new ReactRouterServe)->outputFolders([], $this->dir));
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new ReactRouterServe)->resolve($this->buildOf($decision));
    }
}
