<?php

namespace Tests\Integration\Deploy\Platform\Probes;

use App\Lib\Deploy\Detect\DeployabilityCheck;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Platform\Probes\SvelteKitAdapter;
use InvalidArgumentException;

/**
 * The adapter svelte.config imports decides what a SvelteKit build writes.
 *
 * golty lists adapter-static in devDependencies but configures adapter-auto,
 * and cogsend's adapter-cloudflare never writes `build/index.js`.
 */
class SvelteKitAdapterTest extends ProbeTestCase
{
    /**
     * @param  array<string, string>  $deps
     */
    private function project(string $adapterImport, array $deps): void
    {
        $this->writeJson('package.json', [
            'scripts' => ['build' => 'vite build'],
            'devDependencies' => ['@sveltejs/kit' => '^2.0.0', 'svelte' => '^5.0.0'] + $deps,
        ]);
        $this->write('svelte.config.js', $adapterImport === ''
            ? "export default { kit: {} };\n"
            : "import adapter from '{$adapterImport}';\nexport default { kit: { adapter: adapter() } };\n");
    }

    private function refusal(): ?string
    {
        $decision = DetectProjectStrategy::detect($this->dir);
        try {
            DeployabilityCheck::assert($decision, $this->dir);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function test_the_configured_adapter_is_read(): void
    {
        $this->project('@sveltejs/adapter-cloudflare', []);
        $this->assertSame('cloudflare', SvelteKitAdapter::configured($this->context()));

        $this->write('svelte.config.js', "const adapter = require(\"@sveltejs/adapter-node\");\nmodule.exports = {};\n");
        $this->assertSame('node', SvelteKitAdapter::configured($this->context()));
    }

    /** A config choosing between two adapters by environment names no single one. */
    public function test_two_adapters_or_none_is_no_answer(): void
    {
        $this->write('svelte.config.js', "import a from '@sveltejs/adapter-node';\nimport b from '@sveltejs/adapter-static';\n");
        $this->assertNull(SvelteKitAdapter::configured($this->context()));

        $this->write('svelte.config.js', 'export default {};');
        $this->assertNull(SvelteKitAdapter::configured($this->context()));
    }

    /** A commented-out adapter-node import beside adapter-static, with both installed, is still a static site. */
    public function test_a_commented_out_adapter_is_not_imported(): void
    {
        $this->project('@sveltejs/adapter-static', ['@sveltejs/adapter-static' => '^3.0.0', '@sveltejs/adapter-node' => '^5.0.0']);
        $this->write('svelte.config.js', "// import adapter from '@sveltejs/adapter-node';\n/* import adapter from \"@sveltejs/adapter-node\"; */\n"
            ."import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter() } };\n");

        $this->assertSame('static', SvelteKitAdapter::configured($this->context()));
        $this->assertSame('nginx', DetectProjectStrategy::detect($this->dir)['runtime']);
    }

    public function test_golty_adapter_auto_with_adapter_static_installed_is_refused(): void
    {
        $this->project('@sveltejs/adapter-auto', ['@sveltejs/adapter-auto' => '^3.0.0', '@sveltejs/adapter-static' => '^3.0.0']);

        $decision = DetectProjectStrategy::detect($this->dir);
        $this->assertNotSame('nginx', $decision['runtime']);
        $this->assertStringContainsString('adapter-auto', (string) $this->refusal());
    }

    public function test_cogsend_adapter_cloudflare_is_refused(): void
    {
        $this->project('@sveltejs/adapter-cloudflare', ['@sveltejs/adapter-cloudflare' => '^7.0.0']);

        $refusal = (string) $this->refusal();
        $this->assertStringContainsString('Cloudflare', $refusal);
        $this->assertStringContainsString('@sveltejs/adapter-node', $refusal);
    }

    public function test_adapter_static_is_the_static_recipe_even_with_adapter_node_installed(): void
    {
        $this->project('@sveltejs/adapter-static', ['@sveltejs/adapter-static' => '^3.0.0', '@sveltejs/adapter-node' => '^5.0.0']);

        $decision = DetectProjectStrategy::detect($this->dir);
        $this->assertSame('nginx', $decision['runtime']);
        $this->assertNull($this->refusal());
    }

    public function test_adapter_node_is_the_node_recipe(): void
    {
        $this->project('@sveltejs/adapter-node', ['@sveltejs/adapter-node' => '^5.0.0', '@sveltejs/adapter-static' => '^3.0.0']);

        $decision = DetectProjectStrategy::detect($this->dir);
        $this->assertSame('SvelteKit', $decision['label']);
        $this->assertNull($this->refusal());
    }

    /** No adapter named in the config: the dependencies decide, as before. */
    public function test_without_a_configured_adapter_the_dependencies_decide(): void
    {
        $this->project('', ['@sveltejs/adapter-static' => '^3.0.0']);
        $this->assertSame('nginx', DetectProjectStrategy::detect($this->dir)['runtime']);
        $this->assertNull($this->refusal());

        $this->project('', ['@sveltejs/adapter-static' => '^3.0.0', '@sveltejs/adapter-node' => '^5.0.0']);
        $this->assertSame('SvelteKit', DetectProjectStrategy::detect($this->dir)['label']);
    }

    /**
     * @param  array<string, string>  $deps
     */
    private function viteConfiguredProject(string $adapter, array $deps): void
    {
        $this->writeJson('package.json', [
            'scripts' => ['build' => 'vite build'],
            'devDependencies' => ['@sveltejs/kit' => '^3.2.0', 'svelte' => '^5.57.0'] + $deps,
        ]);
        $this->write('vite.config.ts', "import adapter from '@sveltejs/adapter-{$adapter}';\n"
            ."import { sveltekit } from '@sveltejs/kit/vite';\n"
            ."export default { plugins: [sveltekit({ adapter: adapter() })] };\n");
    }

    /** cogsend dropped svelte.config and passes adapter-cloudflare to the Vite plugin; it restart-looped on build/index.js. */
    public function test_an_adapter_passed_to_the_vite_plugin_is_refused_by_name(): void
    {
        $this->viteConfiguredProject('cloudflare', ['@sveltejs/adapter-cloudflare' => '^8.0.0']);

        $this->assertSame('SvelteKit', DetectProjectStrategy::detect($this->dir)['label']);
        $this->assertSame(
            'vite.config.ts uses @sveltejs/adapter-cloudflare, which builds for Cloudflare only. Switch it to '
            .'@sveltejs/adapter-node (a Node server) or @sveltejs/adapter-static (a static site) to deploy it here.',
            $this->refusal()
        );
    }

    public function test_adapter_static_in_the_vite_config_is_the_static_recipe(): void
    {
        $this->viteConfiguredProject('static', ['@sveltejs/adapter-static' => '^3.0.0', '@sveltejs/adapter-node' => '^5.0.0']);

        $this->assertSame('nginx', DetectProjectStrategy::detect($this->dir)['runtime']);
        $this->assertNull($this->refusal());
    }

    /** svelte.config naming the adapter still decides over a vite.config that names another. */
    public function test_svelte_config_wins_over_the_vite_config(): void
    {
        $this->viteConfiguredProject('cloudflare', ['@sveltejs/adapter-node' => '^5.0.0']);
        $this->write('svelte.config.js', "import adapter from '@sveltejs/adapter-node';\nexport default { kit: { adapter: adapter() } };\n");

        $this->assertSame(['adapter' => 'node', 'file' => 'svelte.config.js'], SvelteKitAdapter::configuredIn($this->context()));
        $this->assertNull($this->refusal());
    }

    /** A svelte.config choosing between two adapters is no answer, whatever vite.config imports. */
    public function test_two_adapters_in_svelte_config_are_not_overruled_by_the_vite_config(): void
    {
        $this->viteConfiguredProject('cloudflare', []);
        $this->write('svelte.config.js', "import a from '@sveltejs/adapter-node';\nimport b from '@sveltejs/adapter-static';\n");

        $this->assertNull(SvelteKitAdapter::configured($this->context()));
    }

    /**
     * cogsend's wrangler.jsonc binds a D1 database and an R2 bucket: swapping in adapter-node would still leave an app
     * that needs Workers services, so the refusal says that instead of advising the swap.
     */
    public function test_a_cloudflare_project_bound_to_workers_services_is_told_it_runs_only_on_cloudflare(): void
    {
        $this->viteConfiguredProject('cloudflare', ['@sveltejs/adapter-cloudflare' => '^8.0.0']);
        $this->write('wrangler.jsonc', "{\n\t\"name\": \"cogsend\",\n\t// \"kv_namespaces\": [],\n"
            ."\t\"d1_databases\": [{ \"binding\": \"DB\" }],\n\t\"r2_buckets\": [{ \"binding\": \"MEDIA\" }]\n}\n");

        $this->assertSame(
            'vite.config.ts uses @sveltejs/adapter-cloudflare, and the app is built on Cloudflare Workers services '
            .'(wrangler.jsonc binds a D1 database and an R2 bucket), so it runs only on Cloudflare: switching the adapter '
            .'is not enough. Deploy it to Cloudflare, or port it to @sveltejs/adapter-node with a database and file storage '
            .'a Node server can use.',
            $this->refusal()
        );
    }

    public function test_workers_services_are_read_from_wrangler_toml_and_from_a_cloudflare_module_in_the_config(): void
    {
        $this->viteConfiguredProject('cloudflare', []);
        $this->write('wrangler.toml', "name = \"x\"\n# [[r2_buckets]]\n[[kv_namespaces]]\nbinding = \"KV\"\n");
        $this->assertSame(
            'wrangler.toml binds a KV namespace',
            SvelteKitAdapter::workersRuntime($this->context(), ['adapter' => 'cloudflare', 'file' => 'vite.config.ts'])
        );

        $this->project('@sveltejs/adapter-cloudflare', []);
        $this->write('wrangler.toml', "name = \"x\"\n");
        $this->write('svelte.config.js', "import adapter from '@sveltejs/adapter-cloudflare';\n"
            ."const alias = { 'cloudflare:workers': './stub.ts' };\nexport default { kit: { adapter: adapter(), alias } };\n");
        $this->assertSame(
            'svelte.config.js names cloudflare:workers',
            SvelteKitAdapter::workersRuntime($this->context(), ['adapter' => 'cloudflare', 'file' => 'svelte.config.js'])
        );
    }

    /** Nothing ties it to Workers (no bindings, only a commented-out one), or another adapter: the advice to switch stays. */
    public function test_without_workers_services_the_refusal_still_advises_switching_the_adapter(): void
    {
        $this->viteConfiguredProject('cloudflare', []);
        $this->write('wrangler.jsonc', "{ \"name\": \"x\",\n  // \"d1_databases\": []\n  \"vars\": {}\n}\n");
        $this->assertNull(SvelteKitAdapter::workersRuntime($this->context(), ['adapter' => 'cloudflare', 'file' => 'vite.config.ts']));
        $this->assertStringContainsString('Switch it to @sveltejs/adapter-node', (string) $this->refusal());

        $this->viteConfiguredProject('vercel', []);
        $this->write('wrangler.jsonc', "{ \"d1_databases\": [] }\n");
        $this->assertNull(SvelteKitAdapter::workersRuntime($this->context(), ['adapter' => 'vercel', 'file' => 'vite.config.ts']));
        $this->assertStringContainsString('builds for Vercel only', (string) $this->refusal());
    }

    /**
     * sveltejs/realworld configures adapter-vercel and loads data in +page.server.js and hooks.server.js: adapter-static
     * cannot build that, so the refusal names adapter-node alone and the file that needs it.
     */
    public function test_a_platform_adapter_app_with_server_routes_is_told_to_use_adapter_node(): void
    {
        $this->project('@sveltejs/adapter-vercel', ['@sveltejs/adapter-vercel' => '^6.3.2']);
        $this->write('src/routes/+page.svelte', '');
        $this->write('src/routes/login/+page.server.js', '');

        $this->assertSame('src/routes/login/+page.server.js', SvelteKitAdapter::serverCode($this->context()));
        $this->assertSame(
            'svelte.config.js uses @sveltejs/adapter-vercel, which builds for Vercel only. The app has server code '
            .'(src/routes/login/+page.server.js), which @sveltejs/adapter-static cannot build: switch it to '
            .'@sveltejs/adapter-node (a Node server) in package.json and svelte.config.js to deploy it here.',
            $this->refusal()
        );

        $this->write('src/hooks.server.js', '');
        $this->assertSame('src/hooks.server.js', SvelteKitAdapter::serverCode($this->context()));
    }

    /** The shallowest server file is named, whatever order the directory lists in; +server endpoints and layouts count. */
    public function test_the_shallowest_server_route_is_named(): void
    {
        $this->write('src/routes/a/b/+page.server.ts', '');
        $this->write('src/routes/z/+layout.server.ts', '');
        $this->assertSame('src/routes/z/+layout.server.ts', SvelteKitAdapter::serverCode($this->context()));

        $this->write('src/routes/+server.js', '');
        $this->assertSame('src/routes/+server.js', SvelteKitAdapter::serverCode($this->context()));
    }

    /** Pages, universal loads (+page.js) and a server file inside node_modules do not need a server. */
    public function test_client_routes_alone_keep_both_adapters_in_the_advice(): void
    {
        $this->project('@sveltejs/adapter-auto', ['@sveltejs/adapter-auto' => '^3.0.0']);
        $this->write('src/routes/+page.svelte', '');
        $this->write('src/routes/blog/+page.js', '');
        $this->write('src/routes/node_modules/x/+page.server.js', '');
        $this->write('src/lib/server.js', '');

        $this->assertNull(SvelteKitAdapter::serverCode($this->context()));
        $this->assertStringContainsString('or @sveltejs/adapter-static (a static site)', (string) $this->refusal());
    }

    /** Workers services still decide the message: switching adapters would not be enough for them. */
    public function test_workers_services_win_over_server_routes(): void
    {
        $this->viteConfiguredProject('cloudflare', ['@sveltejs/adapter-cloudflare' => '^8.0.0']);
        $this->write('wrangler.toml', "[[d1_databases]]\nbinding = \"DB\"\n");
        $this->write('src/routes/+page.server.ts', '');

        $this->assertStringContainsString('runs only on Cloudflare', (string) $this->refusal());
    }
}
