<?php

namespace Tests\Unit\Deploy\Platform\Serve;

use App\Lib\Deploy\Platform\Serve\NitroServe;
use App\Lib\Deploy\Platform\Serve\ServePlan;
use PHPUnit\Framework\TestCase;

/**
 * Nitro writes `.output/server` and `.output/public`; `nuxt generate` only the latter. wemux keeps its Vite root in
 * apps/web, so its build wrote apps/web/.output, which is served there.
 */
class NitroServeTest extends TestCase
{
    use BuiltTree;

    private const NUXT = ['strategy' => 'nuxt', 'runtime' => 'node', 'output_directory' => '.output', 'start_command' => 'node panelalpha.serve.mjs'];

    public function test_a_nitro_server_runs_on_node(): void
    {
        $this->built('.output/server/index.mjs');
        $this->built('.output/public/favicon.ico');

        $plan = $this->resolve(self::NUXT);

        $this->assertSame(['node', '.output'], [$plan->runtime, $plan->root]);
        $this->assertSame('Running node panelalpha.serve.mjs: the build wrote .output/server/index.mjs, a Nitro server', $plan->describe(self::NUXT));
    }

    public function test_a_generated_site_is_served_by_nginx_as_pages(): void
    {
        $this->built('.output/public/index.html');
        $this->built('.output/public/about.html');
        $this->built('.output/public/about/_payload.json');

        $plan = $this->resolve(self::NUXT);

        $this->assertSame(['nginx', '.output/public', ServePlan::SITE_PAGES], [$plan->runtime, $plan->root, $plan->site]);
        $this->assertSame('the build wrote .output/public/index.html and no server, with a page per route', $plan->reason);
    }

    /** `ssr: false` generates one page and a `200.html` every other route falls back to. */
    public function test_a_generated_single_page_app_falls_back_to_its_front_page(): void
    {
        $this->built('.output/public/index.html');
        $this->built('.output/public/200.html');
        $this->built('.output/public/404.html');

        $this->assertSame(ServePlan::SITE_SPA, $this->resolve(self::NUXT)->site);
    }

    public function test_a_workspace_apps_server_is_served_where_it_was_written(): void
    {
        $this->built('apps/web/.output/server/index.mjs');

        $plan = $this->resolve(self::NUXT, ['apps/web/.output']);

        $this->assertSame('apps/web/.output', $plan->root);
        $this->assertSame('the build wrote apps/web/.output/server/index.mjs, a Nitro server', $plan->reason);
    }

    public function test_several_workspace_servers_are_named_rather_than_guessed(): void
    {
        $this->built('apps/a/.output/server/index.mjs');
        $this->built('apps/b/.output/server/index.mjs');

        $this->expectExceptionMessage('several workspace apps built one: apps/a/.output, apps/b/.output');

        $this->resolve(self::NUXT, ['apps/a/.output', 'apps/b/.output']);
    }

    public function test_a_server_left_from_before_is_still_served(): void
    {
        $this->put('.output/server/index.mjs');

        $this->assertSame('.output', $this->resolve(self::NUXT)->root);
    }

    public function test_a_build_that_wrote_no_server_fails_by_name(): void
    {
        $this->expectExceptionMessage('Build finished but no server entry was produced');

        $this->resolve(self::NUXT);
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  list<string>  $nested
     */
    private function resolve(array $decision, array $nested = []): ServePlan
    {
        return (new NitroServe)->resolve($this->buildOf($decision, '', $nested));
    }
}
