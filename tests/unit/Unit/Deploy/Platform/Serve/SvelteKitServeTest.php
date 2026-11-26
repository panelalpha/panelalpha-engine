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

    public function test_prerendered_routes_are_served_as_pages_of_their_own(): void
    {
        $this->built('build/index.html');
        $this->built('build/about.html');
        $this->built('build/blog/first-post.html');

        $plan = $this->resolve(self::STATIC);

        $this->assertSame(ServePlan::SITE_PAGES, $plan->site);
        $this->assertSame('Serving build/ as a static site: the build wrote build/index.html, with a page per route', $plan->describe(self::STATIC));
    }

    public function test_prerendered_routes_beside_a_200_fallback_route_in_the_browser(): void
    {
        $this->built('build/index.html');
        $this->built('build/about.html');
        $this->built('build/200.html');

        $this->assertSame(ServePlan::SITE_SPA, $this->resolve(self::STATIC)->site);
    }

    public function test_a_page_an_earlier_build_left_is_no_route_of_this_one(): void
    {
        $this->built('build/index.html');
        $this->put('build/about.html');

        $this->assertSame(ServePlan::SITE_SPA, $this->resolve(self::STATIC)->site);
    }

    public function test_adapter_statics_pages_option_is_read(): void
    {
        $this->put('svelte.config.js', "import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter({ pages: 'site' }) } };\n");
        $this->built('site/index.html');

        $this->assertSame('site', $this->resolve(self::NODE)->root);
    }

    public function test_the_build_folder_goes_before_the_build(): void
    {
        $this->assertSame(['build' => []], (new SvelteKitServe)->outputFolders([], $this->dir));
    }

    /** @param  array<string, mixed>  $decision */
    private function resolve(array $decision): ServePlan
    {
        return (new SvelteKitServe)->resolve($this->buildOf($decision));
    }
}
