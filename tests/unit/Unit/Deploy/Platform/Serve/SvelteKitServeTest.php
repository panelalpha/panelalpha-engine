<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\ServePlan;
use App\Lib\Deploy\Platform\Serve\SvelteKitServe;
use PHPUnit\Framework\TestCase;

/** adapter-node writes `build/index.js`, adapter-static the site's pages: the adapter the build ran decides, not the one read. */
class SvelteKitServeTest extends TestCase
{
    use BuiltTree;

    private const STATIC = ['strategy' => 'sveltekit', 'runtime' => 'nginx', 'output_directory' => 'build', 'start_command' => 'node build/index.js'];

    private const NODE = ['runtime' => 'node'] + self::STATIC;

    public function test_a_node_server_predicted_as_static_runs_on_node(): void
    {
        $this->built('build/index.js');
        $this->built('build/handler.js');
        $this->built('build/client/_app/version.json');

        $plan = $this->resolve(self::STATIC);

        $this->assertSame(['node', 'build'], [$plan->runtime, $plan->root]);
        $this->assertSame('Running node build/index.js: the build wrote build/index.js, a Node server', $plan->describe(self::STATIC));
    }

    public function test_a_static_site_predicted_as_a_server_is_served_by_nginx(): void
    {
        $this->built('build/index.html');

        $plan = $this->resolve(self::NODE);

        $this->assertSame(['nginx', 'build', ServePlan::SITE_SPA], [$plan->runtime, $plan->root, $plan->site]);
    }

    public function test_adapter_statics_pages_option_is_read(): void
    {
        $this->put('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter({ pages: 'site' }) } };\n");
        $this->built('site/index.html');

        $this->assertSame('site', $this->resolve(self::NODE)->root);
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new SvelteKitServe)->resolve($this->buildOf($decision));
    }
}
