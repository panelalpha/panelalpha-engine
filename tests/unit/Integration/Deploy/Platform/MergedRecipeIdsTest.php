<?php

namespace Tests\Integration\Deploy\Platform;

use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Platform\PlatformRegistry;
use Tests\Integration\Deploy\Platform\Probes\ProbeTestCase;

/**
 * nextjs-export, sveltekit-static and astro-ssr were recipes of their own that served a framework one way; a request's
 * `build.recipe`, an app config's `extends` and a project's stored decision may still name them.
 */
class MergedRecipeIdsTest extends ProbeTestCase
{
    public function test_each_removed_id_finds_the_recipe_it_was_merged_into(): void
    {
        $found = array_map(
            static fn (string $id): ?string => PlatformRegistry::find($id)?->id,
            ['nextjs-export' => 'nextjs-export', 'sveltekit-static' => 'sveltekit-static', 'astro-ssr' => 'astro']
        );

        $this->assertSame(['nextjs-export' => 'nextjs', 'sveltekit-static' => 'sveltekit', 'astro-ssr' => 'astro'], $found);
    }

    public function test_a_request_pinning_nextjs_export_deploys_with_the_nextjs_recipe(): void
    {
        $this->writeJson('package.json', ['scripts' => ['build' => 'next build'], 'dependencies' => ['next' => '15.0.0']]);
        $this->write('next.config.mjs', 'export default { output: "export" };');

        $decision = DetectProjectStrategy::detect($this->dir, null, 'nextjs-export');

        $this->assertSame(['nextjs', 'nginx', 'out', 'nextjs'], [$decision['platform'], $decision['runtime'], $decision['output_directory'], $decision['serve_from']]);
    }

    public function test_a_request_pinning_astro_ssr_deploys_with_the_astro_recipe(): void
    {
        $this->writeJson('package.json', ['scripts' => ['build' => 'astro build'], 'dependencies' => ['astro' => '5.0.0', '@astrojs/node' => '9.0.0']]);
        $this->write('astro.config.mjs', "import node from '@astrojs/node';\nexport default { output: 'server', adapter: node({ mode: 'standalone' }) };\n");

        $decision = DetectProjectStrategy::detect($this->dir, null, 'astro-ssr');

        $this->assertSame(['astro', 'node'], [$decision['platform'], $decision['runtime']]);
    }

    public function test_a_stored_decision_naming_a_removed_id_reads_the_merged_recipe(): void
    {
        $this->assertSame('sveltekit', PlatformRegistry::forDecision(['platform' => 'sveltekit-static'])?->id);
    }
}
