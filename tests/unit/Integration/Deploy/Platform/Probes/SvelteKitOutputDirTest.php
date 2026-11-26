<?php

namespace Tests\Integration\Deploy\Platform\Probes;

use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Platform\Probes\SvelteKitOutputDir;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The directory nginx serves a SvelteKit static build from. leaningtech/browsercode gives adapter-static
 * `pages: 'dist'`, and its site was served from an empty build/ that answered 403.
 */
class SvelteKitOutputDirTest extends ProbeTestCase
{
    private function project(string $config, string $file = 'svelte.config.js'): void
    {
        $this->writeJson('package.json', [
            'scripts' => ['build' => 'vite build'],
            'devDependencies' => ['@sveltejs/kit' => '^2.0.0', '@sveltejs/adapter-static' => '^3.0.0', 'svelte' => '^5.0.0'],
        ]);
        $this->write($file, $config);
    }

    public function test_the_pages_option_is_where_the_site_is_served_from(): void
    {
        $this->project("import adapter from '@sveltejs/adapter-static';\nexport default {\n  kit: {\n    adapter: adapter({\n      pages: 'dist',\n      assets: 'dist',\n      fallback: '200.html'\n    })\n  }\n};\n");

        $decision = DetectProjectStrategy::detect($this->dir);

        $this->assertSame('nginx', $decision['runtime']);
        $this->assertSame('dist', $decision['output_directory']);
    }

    public function test_without_a_pages_option_the_site_is_in_build(): void
    {
        $this->project("import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: adapter({ fallback: '404.html' }) } };\n");

        $this->assertSame('build', DetectProjectStrategy::detect($this->dir)['output_directory']);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function configs(): array
    {
        return [
            'a leading ./' => ["adapter({ pages: './public/' })", 'public'],
            'a commented-out option' => ["adapter({\n  // pages: 'dist',\n})", 'build'],
            'an absolute path' => ["adapter({ pages: '/srv/site' })", 'build'],
            'a path out of the project' => ["adapter({ pages: '../site' })", 'build'],
            'a computed path' => ['adapter({ pages: `${out}/site` })', 'build'],
        ];
    }

    #[DataProvider('configs')]
    public function test_only_a_literal_path_in_the_project_is_taken(string $call, string $expected): void
    {
        $this->project("import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: {$call} } };\n");

        $this->assertSame($expected, SvelteKitOutputDir::outputDir($this->dir));
    }

    public function test_the_adapter_vite_config_passes_is_read_too(): void
    {
        $this->project("import { sveltekit } from '@sveltejs/kit/vite';\nimport adapter from '@sveltejs/adapter-static';\nexport default { plugins: [sveltekit({ adapter: adapter({ pages: 'site' }) })] };\n", 'vite.config.js');

        $this->assertSame('site', SvelteKitOutputDir::outputDir($this->dir));
    }

    /** @return array<string, array{0: string, 1: ?bool}> */
    public static function fallbacks(): array
    {
        return [
            'a literal fallback' => ["adapter({ fallback: '200.html' })", true],
            'the front page as the fallback' => ['adapter({ fallback: "index.html" })', true],
            'no options' => ['adapter()', false],
            'options without one' => ["adapter({ pages: 'build', precompress: true })", false],
            'a commented-out one' => ["adapter({\n  // fallback: '200.html',\n})", false],
            'a computed one' => ['adapter({ fallback: process.env.FALLBACK })', null],
        ];
    }

    #[DataProvider('fallbacks')]
    public function test_a_fallback_page_is_read_only_when_the_config_names_it_plainly(string $call, ?bool $expected): void
    {
        $this->project("import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: {$call} } };\n");

        $this->assertSame($expected, SvelteKitOutputDir::writesFallback($this->dir));
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function fallbackPages(): array
    {
        return [
            'a literal fallback' => ["adapter({ fallback: '200.html' })", '200.html'],
            'another name' => ['adapter({ fallback: "app.html" })', 'app.html'],
            'no options' => ['adapter()', null],
            'a commented-out one' => ["adapter({\n  // fallback: '200.html',\n})", null],
            'a computed one' => ['adapter({ fallback: process.env.FALLBACK })', null],
        ];
    }

    #[DataProvider('fallbackPages')]
    public function test_the_fallback_page_is_named_only_when_the_config_names_it_plainly(string $call, ?string $expected): void
    {
        $this->project("import adapter from '@sveltejs/adapter-static';\nexport default { kit: { adapter: {$call} } };\n");

        $this->assertSame($expected, SvelteKitOutputDir::fallbackPage($this->dir));
    }

    public function test_another_adapter_says_nothing_of_a_fallback(): void
    {
        $this->project("import adapter from '@sveltejs/adapter-node';\nexport default { kit: { adapter: adapter() } };\n");

        $this->assertNull(SvelteKitOutputDir::writesFallback($this->dir));
    }
}
