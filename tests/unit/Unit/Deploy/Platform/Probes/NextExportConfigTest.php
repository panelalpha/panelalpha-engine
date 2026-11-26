<?php

namespace Tests\Unit\Deploy\Platform\Probes;

use App\Lib\Deploy\Platform\Probes\NextExportConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * haim-ai/tamhil sets `output: "export"` only when GITHUB_PAGES=1; its `build` is a plain `next build`, which writes
 * `.next/` and no `out/`, and the static recipe served an empty directory as a 403.
 */
class NextExportConfigTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function exporting(): array
    {
        return [
            'plain object' => ['const nextConfig = { output: "export", images: { unoptimized: true } };'],
            'single quotes' => ["module.exports = {\n  output: 'export',\n}"],
            'typed config' => ['const nextConfig: NextConfig = { output: "export" as const };'],
            'wrapped' => ['export default withMDX({ output: "export", pageExtensions: ["mdx"] });'],
            'returned' => ['export default () => ({ output: "export" });'],
            'after a nested object' => ['const c = { images: { unoptimized: true }, output: "export" };'],
            'one unconditional of two' => ['const a = dev ? { output: "export" } : {}; const c = { output: "export" };'],
            'url before it' => ['const c = { assetPrefix: "https://cdn.example.com", output: "export" };'],
            'quoted key' => ['module.exports = { "output": "export" };'],
            'single-quoted key' => ["module.exports = { 'output': 'export' };"],
            'slashes in a string before it' => ["module.exports = { title: 'a // b', output: 'export' };"],
        ];
    }

    #[DataProvider('exporting')]
    public function test_an_export_for_every_build_counts(string $config): void
    {
        $this->assertTrue(NextExportConfig::exportsUnconditionally($config));
    }

    /** @return array<string, array{string}> */
    public static function notExporting(): array
    {
        return [
            'tamhil spread' => [
                "const pages = process.env.GITHUB_PAGES === \"1\";\nconst nextConfig: NextConfig = {\n"
                ."  ...(pages ? { output: \"export\" as const, basePath: base, trailingSlash: true } : {}),\n"
                ."  images: { unoptimized: true },\n};",
            ],
            'and spread' => ['module.exports = { ...(isStatic && { output: "export" }), reactStrictMode: true };'],
            'else branch' => ['module.exports = dev ? {} : { output: "export" };'],
            'or default' => ['module.exports = custom || { output: "export" };'],
            'line comment' => ["module.exports = {\n  // output: 'export',\n  reactStrictMode: true,\n};"],
            'block comment' => ['module.exports = { /* output: "export", */ reactStrictMode: true };'],
            'nested key' => ['module.exports = { experimental: { output: "export" } };'],
            'if block' => ["module.exports = (phase) => {\n  if (phase === PHASE_EXPORT) { return { output: 'export' } }\n  return {};\n};"],
            'wrapped under a condition' => ['module.exports = pages ? withMDX({ output: "export" }) : withMDX({});'],
            'no export' => ['module.exports = { output: "standalone" };'],
        ];
    }

    #[DataProvider('notExporting')]
    public function test_a_conditional_or_commented_export_does_not(string $config): void
    {
        $this->assertFalse(NextExportConfig::exportsUnconditionally($config));
    }

    /** @return array<string, array{string, ?string}> */
    public static function basePaths(): array
    {
        return [
            'literal' => ['module.exports = { output: "export", basePath: "/nextjs-github-pages" };', '/nextjs-github-pages'],
            'quoted key, trailing slash' => ["module.exports = { 'basePath': '/docs/', output: 'export' };", '/docs'],
            'nested segments' => ['export default { basePath: "/a/b-c_1.2" };', '/a/b-c_1.2'],
            'under a condition' => ['export default { ...(pages ? { basePath: "/tamhil" } : {}) };', null],
            'from a variable' => ['export default { basePath: base };', null],
            'root' => ['export default { basePath: "/" };', null],
            'commented' => ["export default {\n  // basePath: '/old',\n};", null],
            'traversal' => ['export default { basePath: "/a/../b" };', null],
            'none' => ['export default { output: "export" };', null],
        ];
    }

    #[DataProvider('basePaths')]
    public function test_a_base_path_for_every_build_is_read(string $config, ?string $expected): void
    {
        $this->assertSame($expected, NextExportConfig::basePath($config));
    }

    /** @return array<string, array{string, string}> */
    public static function exportDirectories(): array
    {
        return [
            'ai-to-pptx' => ["module.exports = withTM({\n  output: 'export',\n  distDir: 'webroot',\n  trailingSlash: true,\n})", 'webroot'],
            'quoted key, dot slash' => ['export default { "output": "export", "distDir": "./build/" };', 'build'],
            'the default dist dir' => ['export default { output: "export", distDir: ".next" };', 'out'],
            'no dist dir' => ['export default { output: "export" };', 'out'],
            'a server build' => ['export default { distDir: "build" };', 'out'],
            'a dist dir under a condition' => ['export default { output: "export", ...(ci ? { distDir: "ci" } : {}) };', 'out'],
            'a nested dist dir' => ['export default { output: "export", distDir: "dist/web" };', 'out'],
            'commented out' => ["export default {\n  output: 'export',\n  // distDir: 'webroot',\n};", 'out'],
        ];
    }

    /** Next.js 13.4+ writes an `output: "export"` build to a custom `distDir` instead of `out`. */
    #[DataProvider('exportDirectories')]
    public function test_the_export_goes_to_the_dist_dir(string $config, string $expected): void
    {
        $this->assertSame($expected, NextExportConfig::exportDirectory($config, 'out'));
    }

    /** @return array<string, array{string, bool}> */
    public static function standalone(): array
    {
        return [
            'plain object' => ['const nextConfig = { output: "standalone" };', true],
            'typed config' => ["const nextConfig: NextConfig = {\n  output: 'standalone',\n};", true],
            'under a condition' => ['module.exports = { ...(docker ? { output: "standalone" } : {}) };', false],
            'commented' => ["module.exports = {\n  // output: 'standalone',\n};", false],
            'an export' => ['module.exports = { output: "export" };', false],
            'a tracing root of its own' => ['module.exports = { output: "standalone", outputFileTracingRoot: path.join(__dirname, "../../") };', false],
            'none' => ['module.exports = {};', false],
        ];
    }

    #[DataProvider('standalone')]
    public function test_a_standalone_server_where_next_puts_it_is_read_for_every_build(string $config, bool $expected): void
    {
        $this->assertSame($expected, NextExportConfig::buildsDefaultStandalone($config));
    }
}
