<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\AstroServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use PHPUnit\Framework\TestCase;

/** The Node adapter writes `dist/server/entry.mjs`, a static build its pages: Node runs the one, nginx serves the other. */
class AstroServeTest extends TestCase
{
    use BuiltTree;

    private const STATIC = ['strategy' => 'astro', 'runtime' => 'nginx', 'output_directory' => 'dist', 'start_command' => 'node ./dist/server/entry.mjs'];

    private const SERVER = ['runtime' => 'node'] + self::STATIC;

    public function test_a_node_server_predicted_as_static_runs_its_entry(): void
    {
        $this->put('astro.config.mjs', "import node from '@astrojs/node';\nexport default { adapter: node({ mode: 'standalone' }) };\n");
        $this->built('dist/server/entry.mjs');
        $this->built('dist/client/favicon.svg');

        $plan = $this->resolve(self::STATIC);

        $this->assertSame(['node', 'dist', 'node ./dist/server/entry.mjs'], [$plan->runtime, $plan->root, $plan->startCommand]);
        $this->assertSame('the build wrote dist/server/entry.mjs, a Node server', $plan->reason);
    }

    public function test_static_pages_predicted_as_a_server_are_served_by_nginx(): void
    {
        $this->built('dist/index.html');

        $plan = $this->resolve(self::SERVER);

        $this->assertSame(['nginx', 'dist', ServePlan::SITE_PAGES], [$plan->runtime, $plan->root, $plan->site]);
    }

    public function test_an_adapters_pages_are_served_from_its_client_half(): void
    {
        $this->put('astro.config.mjs', "export default { adapter: vercel() };\n");
        $this->built('dist/client/index.html');

        $this->assertSame('dist/client', $this->resolve(self::SERVER)->root);
    }

    public function test_the_projects_own_start_is_kept_unless_it_is_the_dev_server(): void
    {
        $this->built('dist/server/entry.mjs');
        $this->put('package.json', '{"scripts":{"start":"node server.mjs"}}');
        $this->assertNull($this->resolve(self::SERVER)->startCommand);

        $this->put('package.json', '{"scripts":{"start":"astro dev"}}');
        $this->assertSame('node ./dist/server/entry.mjs', $this->resolve(self::SERVER)->startCommand);
    }

    public function test_the_out_dir_goes_before_the_build_whichever_half_holds_the_pages(): void
    {
        $this->assertSame(['dist' => []], (new AstroServe)->outputFolders([], $this->dir));
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new AstroServe)->resolve($this->buildOf($decision));
    }
}
